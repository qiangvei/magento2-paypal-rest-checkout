<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Model\Order;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;
use Psr\Log\LoggerInterface;

/**
 * ARCH D5 + §10.6 (C4): the reconciliation fallback (P0-4).
 *
 * It never writes order state itself. Every money-moving or state-changing
 * decision is delegated to CaptureService, which keeps a single writer of order
 * state (ARCH D7) and a single capture entry point. This class only decides
 * *whether* to look, *what* the current PayPal status is, and how long to wait
 * before looking again.
 *
 * Scan predicate, ordering and limits live in
 * ResourceModel\PaypalOrderLink::fetchReconcileBatch() (ARCH §10.2.3). The batch is
 * deliberately not filtered on the Magento order state: the more abnormal the
 * order, the more we need to look at it. Two things are read from the LEFT JOIN
 * instead:
 *   live_order_id IS NULL   the order row is physically gone (ARCH §10.3);
 *   order_state             canceled/closed means "never capture into it".
 *
 * Two phases (ARCH §10.6.3). The ladder is 5/15/45/120/240/480 minutes, cumulative
 * 5/20/65/185/425/905:
 *   attempts 1..SETTLE_ATTEMPTS (=5)  may capture; the 5th lands at 425 min, i.e.
 *                                     inside the 480 min automatic cancellation
 *                                     window - the last chance to rescue the order;
 *   attempt 6 (905 min)               OBSERVE ONLY. The order has been cancelled at
 *                                     480 min, so a capture could only produce an
 *                                     orphan. This rung exists because it is the one
 *                                     observation point between "order cancelled"
 *                                     and "scan window closes", and it is also where
 *                                     every row must reach a terminal state.
 *
 * The final attempt therefore always ends in one of: captured / orphan_captured /
 * orphan_deleted / abandoned, or - when the outcome is genuinely undeterminable
 * (5xx, timeout) - "non-terminal + critical alert" with reconcile_count pushed to
 * the cap so the scan stops retrying it (ARCH §10.6.10).
 *
 * Bookkeeping goes through bumpAttempt(), which never touches claimed_at
 * (ARCH §10.2.5): a retry counter must not look like a claim heartbeat, or a dead
 * "capturing" row would refresh its own liveness forever.
 */
class Reconciler
{
    private const ORDER_PATH = '/v2/checkout/orders/%s';

    public function __construct(
        private readonly Client $client,
        private readonly CaptureService $captureService,
        private readonly PaypalOrderLinkResource $linkResource,
        private readonly ReconcilePlan $reconcilePlan,
        private readonly NotifierInterface $notifier,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array{
     *     batch_size:int,
     *     window_hours:int,
     *     max_attempts:int,
     *     claim_timeout_minutes:int,
     *     settlement_window_days:int
     * } $options
     */
    public function run(array $options): void
    {
        $batchSize = max(1, (int)$options['batch_size']);
        $windowHours = max(1, (int)$options['window_hours']);
        $maxAttempts = max(1, (int)$options['max_attempts']);
        $claimTimeout = max(1, (int)$options['claim_timeout_minutes']);
        $settlementWindowDays = max(1, (int)$options['settlement_window_days']);

        $rows = $this->linkResource->fetchReconcileBatch(
            $batchSize,
            $windowHours,
            $claimTimeout,
            $settlementWindowDays,
            $maxAttempts
        );

        if ($rows === []) {
            return;
        }

        $this->logger->info(sprintf('PaypalRest reconciler: %d link row(s) to inspect.', count($rows)));

        foreach ($rows as $row) {
            $paypalOrderId = (string)($row['paypal_order_id'] ?? '');
            if ($paypalOrderId === '') {
                continue;
            }

            // reconcile_count is how many attempts already happened, so this row is
            // attempt N = count + 1.
            $attemptNo = (int)($row['reconcile_count'] ?? 0) + 1;

            try {
                $this->reconcileRow($row, $attemptNo, $maxAttempts);
            } catch (\Throwable $e) {
                // A single bad row must never abort the batch.
                $this->logger->error(sprintf(
                    'PaypalRest reconciler failed on %s: %s',
                    $paypalOrderId,
                    $e->getMessage()
                ));
                $this->deferOrEscalate($row, $attemptNo, $maxAttempts, 'RECONCILE_EXCEPTION');
            }
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private function reconcileRow(array $row, int $attemptNo, int $maxAttempts): void
    {
        $paypalOrderId = (string)$row['paypal_order_id'];
        $state = (string)($row['state'] ?? '');

        // ARCH §10.2.3: the LEFT JOIN makes "the order row is gone" observable.
        $orderGone = ($row['live_order_id'] ?? null) === null;
        $orderState = (string)($row['order_state'] ?? '');
        $orderClosed = $orderState === Order::STATE_CANCELED || $orderState === Order::STATE_CLOSED;
        $canSettle = $this->reconcilePlan->isSettleAttempt($attemptNo);
        $isFinalAttempt = $attemptNo >= $maxAttempts;

        if ($state === PaypalOrderLink::STATE_PENDING_SETTLEMENT) {
            $this->reconcilePendingSettlement($row, $attemptNo, $maxAttempts, $isFinalAttempt);

            return;
        }

        try {
            $token = $this->client->getAccessToken();
            [$status, $body] = $this->client->get($this->orderPath($paypalOrderId), $token);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'PaypalRest reconciler cannot read PayPal order %s: %s',
                $paypalOrderId,
                $e->getMessage()
            ));
            $this->deferOrEscalate($row, $attemptNo, $maxAttempts, 'ORDER_READ_FAILED');

            return;
        }

        if ($body === null) {
            // HTTP 404: the PayPal order does not exist any more, so no funds can
            // ever move through it. Nothing to observe, nothing to alert.
            $this->linkResource->markAbandoned($paypalOrderId, [
                PaypalOrderLink::STATE_CREATED,
                PaypalOrderLink::STATE_CAPTURING,
            ]);

            return;
        }

        $paypalStatus = strtoupper((string)($body['status'] ?? ''));
        $this->linkResource->updatePaypalStatus($paypalOrderId, $paypalStatus === '' ? null : $paypalStatus);

        // ARCH §10.2.4 (+ deviation 18): the order row is physically gone and PayPal
        // has not captured anything. There is no order to invoice and no money to
        // record, so waiting for the ladder to expire would only delay the truth.
        if ($orderGone && $paypalStatus !== 'COMPLETED') {
            $this->linkResource->markAbandoned($paypalOrderId, [
                PaypalOrderLink::STATE_CREATED,
                PaypalOrderLink::STATE_CAPTURING,
            ]);
            $this->alertNoCapture($row, 'ORDER_ROW_MISSING');

            return;
        }

        switch ($paypalStatus) {
            case 'COMPLETED':
                // Already captured: read it back and record it, never capture again.
                // When the order row is gone this lands in orphan_deleted (§10.3).
                $result = $this->captureService->settleAlreadyCaptured($paypalOrderId);
                $this->alertOrphans($row, $result);
                $this->handleResult($row, $result, $attemptNo, $maxAttempts);

                return;

            case 'APPROVED':
                if ($orderClosed) {
                    // Capturing here would take money for an order Magento already
                    // cancelled. Stop and let the operator decide.
                    $this->linkResource->markAbandoned($paypalOrderId, [
                        PaypalOrderLink::STATE_CREATED,
                        PaypalOrderLink::STATE_CAPTURING,
                    ]);
                    $this->alertNoCapture($row, 'ORDER_' . strtoupper($orderState));

                    return;
                }

                if (!$canSettle) {
                    // 6th rung: observe only. An approval that was never captured
                    // means zero money moved (ARCH §10.6.12), so this is safe.
                    $this->linkResource->markAbandoned($paypalOrderId, [
                        PaypalOrderLink::STATE_CREATED,
                        PaypalOrderLink::STATE_CAPTURING,
                    ]);
                    $this->alertNoCapture($row, 'SETTLE_WINDOW_EXPIRED');

                    return;
                }

                // Payer approved, money not moved: go through the one capture entry point.
                $result = $this->captureService->captureOnce($paypalOrderId);
                $this->alertOrphans($row, $result);
                $this->handleResult($row, $result, $attemptNo, $maxAttempts);

                return;

            case 'CREATED':
            case 'PAYER_ACTION_REQUIRED':
                if ($isFinalAttempt) {
                    // ARCH §10.6.3: the final rung closes the row. Never paid, so no
                    // money moved and no invoice exists.
                    $this->linkResource->markAbandoned($paypalOrderId, [
                        PaypalOrderLink::STATE_CREATED,
                        PaypalOrderLink::STATE_CAPTURING,
                    ]);
                    $this->alertNoCapture($row, 'LAST_ATTEMPT_UNPAID');

                    return;
                }

                // Not paid yet. Update status, wait, and never cancel the order:
                // Magento's own sales/orders/delete_pending_after owns cancellation.
                $this->backoff($row, $attemptNo, 'PAYPAL_' . $paypalStatus);

                return;

            case 'VOIDED':
            case 'EXPIRED':
                $this->linkResource->markAbandoned($paypalOrderId, [
                    PaypalOrderLink::STATE_CREATED,
                    PaypalOrderLink::STATE_CAPTURING,
                ]);

                return;

            default:
                $summary = 'PAYPAL_STATUS_' . ($paypalStatus === '' ? 'UNKNOWN' : $paypalStatus);
                if ($isFinalAttempt) {
                    // Unknown status at the final rung: still no evidence that money
                    // moved (a capture would show up as COMPLETED), so close it.
                    $this->linkResource->markAbandoned($paypalOrderId, [
                        PaypalOrderLink::STATE_CREATED,
                        PaypalOrderLink::STATE_CAPTURING,
                    ]);
                    $this->alertNoCapture($row, $summary);

                    return;
                }
                $this->backoff($row, $attemptNo, $summary);
        }
    }

    /**
     * eCheck / pending settlement. This path only reads the capture back (GET), so
     * it is safe on every rung; what changes on the final rung is the disposition of
     * a capture that is STILL pending: it must never be abandoned (money is in
     * flight), so it is parked as "non-terminal + critical" and pushed out of the
     * scan (ARCH §10.6.10).
     *
     * @param array<string,mixed> $row
     */
    private function reconcilePendingSettlement(
        array $row,
        int $attemptNo,
        int $maxAttempts,
        bool $isFinalAttempt
    ): void {
        $result = $this->captureService->settlePendingSettlement((string)$row['paypal_order_id']);
        $this->alertOrphans($row, $result);

        if ($result->getOutcome() === CaptureResult::OUTCOME_PENDING_SETTLEMENT) {
            if ($isFinalAttempt) {
                $this->linkResource->bumpAttempt(
                    (int)($row['entity_id'] ?? 0),
                    null,
                    'SETTLEMENT_STILL_PENDING_AT_LAST_ATTEMPT'
                );
                $this->logger->critical(sprintf(
                    'PaypalRest settlement for PayPal order %s is still pending after %d attempts.',
                    (string)$row['paypal_order_id'],
                    $attemptNo
                ));
                $this->notifier->addCritical(
                    'PayPal settlement still pending after the last reconcile attempt',
                    sprintf(
                        'PayPal order %s (Magento order #%s) has a capture that PayPal still reports as '
                        . 'PENDING after %d attempts. It was left in pending_settlement on purpose - '
                        . 'never abandoned, the money may already be in flight. Check the PayPal dashboard.',
                        (string)$row['paypal_order_id'],
                        (string)($row['order_id'] ?? ''),
                        $attemptNo
                    )
                );
            }

            return;
        }

        $this->handleResult($row, $result, $attemptNo, $maxAttempts);
    }

    /**
     * ARCH §10.2.4: the two orphan outcomes are money incidents and get their own
     * alert branch, separate from the retry bookkeeping.
     *
     * @param array<string,mixed> $row
     */
    private function alertOrphans(array $row, CaptureResult $result): void
    {
        $paypalOrderId = (string)$row['paypal_order_id'];
        $outcome = $result->getOutcome();

        if ($outcome === CaptureResult::OUTCOME_ORPHAN_DELETED) {
            // Money is in, the order row is physically gone: refund in the PayPal
            // dashboard, a credit memo is impossible.
            $this->logger->critical(sprintf(
                'PaypalRest reconciler: capture without an order row for PayPal order %s: %s',
                $paypalOrderId,
                $result->getSummary()
            ));
            $this->notifier->addCritical(
                'PayPal capture without a Magento order (reconciler)',
                sprintf(
                    'PayPal order %s was captured but its Magento order row no longer exists. '
                    . 'Refund it in the PayPal dashboard. %s',
                    $paypalOrderId,
                    $result->getSummary()
                )
            );

            return;
        }

        if ($outcome === CaptureResult::OUTCOME_ORPHAN_CAPTURED) {
            // The order exists but is canceled/closed: a credit memo is possible.
            $this->logger->critical(sprintf(
                'PaypalRest reconciler: capture on a closed order for PayPal order %s: %s',
                $paypalOrderId,
                $result->getSummary()
            ));
            $this->notifier->addCritical(
                'PayPal captured an order Magento had already closed (reconciler)',
                sprintf(
                    'PayPal order %s (Magento order #%s) was captured while the order is canceled/closed. '
                    . 'Create a credit memo. %s',
                    $paypalOrderId,
                    (string)($row['order_id'] ?? ''),
                    $result->getSummary()
                )
            );
        }
    }

    /**
     * The row cannot be captured any more and no money moved: no invoice, no
     * refund, but an operator should still know that a payer approval was dropped.
     *
     * @param array<string,mixed> $row
     */
    private function alertNoCapture(array $row, string $reason): void
    {
        $paypalOrderId = (string)$row['paypal_order_id'];
        $this->logger->warning(sprintf(
            'PaypalRest reconciler abandoned PayPal order %s: %s',
            $paypalOrderId,
            $reason
        ));
        $this->notifier->addMajor(
            'PayPal order closed without capture',
            sprintf(
                'PayPal order %s (Magento order #%s) was closed as abandoned (%s). '
                . 'No money was taken and no invoice was created.',
                $paypalOrderId,
                (string)($row['order_id'] ?? ''),
                $reason
            )
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    private function handleResult(array $row, CaptureResult $result, int $attemptNo, int $maxAttempts): void
    {
        if ($result->getOutcome() !== CaptureResult::OUTCOME_INDETERMINATE) {
            return;
        }

        $this->deferOrEscalate($row, $attemptNo, $maxAttempts, $result->getSummary());
    }

    /**
     * Undeterminable outcome. Before the last rung: back off and look again. On the
     * last rung: NEVER write a terminal state (the money may have moved), push the
     * counter to the cap so the scan stops retrying, and hand it to a human.
     *
     * @param array<string,mixed> $row
     */
    private function deferOrEscalate(array $row, int $attemptNo, int $maxAttempts, string $summary): void
    {
        if ($attemptNo < $maxAttempts) {
            $this->backoff($row, $attemptNo, $summary);

            return;
        }

        $this->linkResource->bumpAttempt((int)($row['entity_id'] ?? 0), null, $summary);
        $this->logger->critical(sprintf(
            'PaypalRest reconciler could not determine the outcome for PayPal order %s after %d attempts: %s',
            (string)$row['paypal_order_id'],
            $attemptNo,
            $summary
        ));
        $this->notifier->addCritical(
            'PayPal reconciliation could not determine the outcome',
            sprintf(
                'PayPal order %s (Magento order #%s): the last attempt failed with "%s", so the money '
                . 'state is unknown. The link row was left non-terminal on purpose and will not be '
                . 'retried automatically. Check the PayPal dashboard.',
                (string)$row['paypal_order_id'],
                (string)($row['order_id'] ?? ''),
                $summary
            )
        );
    }

    /**
     * Schedules attempt N+1 at created_at + cumulative[N] (ARCH §10.6.3), never in
     * the past, so the ladder is an absolute schedule rather than a drifting
     * "now + delay": that is what keeps the last rung at 905 min instead of
     * creeping past the scan window.
     *
     * @param array<string,mixed> $row
     */
    private function backoff(array $row, int $attemptNo, string $summary): void
    {
        $nextAttemptNo = $attemptNo + 1;
        $offset = $this->reconcilePlan->attemptOffsetMinutes($nextAttemptNo);
        if ($offset === null) {
            $cumulative = $this->reconcilePlan->cumulativeMinutes();
            $offset = (int)end($cumulative);
        }

        $createdAt = strtotime(trim((string)($row['created_at'] ?? '')) . ' UTC');
        $dueAt = $createdAt === false ? time() + $offset * 60 : max(time(), $createdAt + $offset * 60);

        // ARCH §10.2.5: bookkeeping only - reconcile_count + 1, the next due date
        // and the last error. claimed_at is never written here.
        $this->linkResource->bumpAttempt(
            (int)($row['entity_id'] ?? 0),
            gmdate('Y-m-d H:i:s', $dueAt),
            $summary
        );
    }

    private function orderPath(string $paypalOrderId): string
    {
        return sprintf(self::ORDER_PATH, $paypalOrderId);
    }
}
