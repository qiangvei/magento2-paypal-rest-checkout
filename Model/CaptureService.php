<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Payment\Transaction as PaymentTransaction;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface as TransactionBuilder;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\ScopeInterface;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;
use Psr\Log\LoggerInterface;

/**
 * The one and only capture entry point (ARCH D3 / D5 / D7).
 *
 * Responsibilities:
 *  - take the capture claim with a conditional UPDATE (affected rows decide),
 *  - call PayPal at most once per claim,
 *  - classify the response per the ARCH D3 branch table,
 *  - validate the amount and the currency exactly (ARCH §10.1, three segments),
 *  - write sales_payment_transaction, the invoice and the order state.
 *
 * Nothing else in the module may write order state, invoices or transactions.
 * Controllers and the cron only call the three public entry points below and map
 * the returned CaptureResult to a redirect plus a message.
 *
 * Money (ARCH §10.1.4). Three separate segments, three different failure modes:
 *   segment 1  order.grand_total -> amount_requested   lives in PaypalOrderManager,
 *              at Start, before the customer leaves the site;
 *   segment 2  amount_requested <-> capture.amount     zero tolerance, both values
 *              really travelled between us and PayPal;
 *   segment 3  order.grand_total <-> amount_requested   audit only: a difference
 *              means the order was re-priced after the PayPal order existed.
 * Segments 2 and 3 share one disposition (payment_review, no invoice, no
 * transaction, critical alert) but keep distinct causes for the operator.
 *
 * Write ordering and transaction boundary (ARCH §10.2.7). The order-side write is
 * ONE database transaction:
 *
 *     BEGIN
 *       SELECT state, status FROM sales_order WHERE entity_id = ? FOR UPDATE
 *       -- canceled/closed here => ROLLBACK, orphan_captured
 *       sales_payment_transaction (built, persisted with the order)
 *       invoice + order (one save)
 *     COMMIT
 *
 * The previous shape ("commit the invoice, then save the order") had a window in
 * which the invoice existed while canCancel() was still true, so sales_clean_orders
 * could cancel a paid order. The FOR UPDATE re-read is what makes "the state I
 * validated" and "the state I write" the same row version.
 *
 * Link state is written last, on purpose: if that write is lost the row stays in
 * "capturing", the claim times out, the next attempt receives
 * ORDER_ALREADY_CAPTURED and converges without a second invoice (canInvoice() /
 * last_trans_id guards). The opposite order would leave a "captured" row that
 * short-circuits forever without an invoice.
 */
class CaptureService
{
    private const CONFIG_CLAIM_TIMEOUT = 'mohan_paypalrest/advanced/capture_claim_timeout_minutes';
    private const DEFAULT_CLAIM_TIMEOUT = 10;

    private const CAPTURE_PATH = '/v2/checkout/orders/%s/capture';
    private const ORDER_PATH = '/v2/checkout/orders/%s';
    private const CAPTURE_LOOKUP_PATH = '/v2/payments/captures/%s';

    /** ARCH D3: determinate "no funds moved" outcomes that allow cancelling the order. */
    private const ISSUE_ORDER_NOT_APPROVED = 'ORDER_NOT_APPROVED';
    private const ISSUE_ORDER_ALREADY_CAPTURED = 'ORDER_ALREADY_CAPTURED';
    private const ISSUE_INSTRUMENT_DECLINED = 'INSTRUMENT_DECLINED';
    private const ISSUE_PAYER_ACTION_REQUIRED = 'PAYER_ACTION_REQUIRED';
    private const ISSUE_INVALID_RESOURCE_ID = 'INVALID_RESOURCE_ID';

    /** Order disposition for a failed capture. */
    private const DISPOSITION_CANCEL = 'cancel';
    private const DISPOSITION_KEEP = 'keep';
    private const DISPOSITION_REVIEW = 'review';

    /** Outcomes of recordCapture() - what the locked write actually achieved. */
    private const RECORD_INVOICED = 'invoiced';
    private const RECORD_COMPLETE = 'complete';
    private const RECORD_INVOICE_FAILED = 'invoice_failed';
    private const RECORD_ORPHAN_CAPTURED = 'orphan_captured';
    private const RECORD_ORDER_GONE = 'order_gone';

    public function __construct(
        private readonly Client $client,
        private readonly PaypalOrderLinkResource $linkResource,
        private readonly AmountValidator $amountValidator,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderConfig $orderConfig,
        private readonly OrderManagementInterface $orderManagement,
        private readonly InvoiceService $invoiceService,
        private readonly TransactionBuilder $transactionBuilder,
        private readonly TransactionFactory $dbTransactionFactory,
        private readonly OrderSender $orderSender,
        private readonly NotifierInterface $notifier,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * ARCH D3: the capture path used by the customer return URL.
     *
     * Steps 1-2 (token to link) are done by the caller; this method owns steps 3-6.
     */
    public function captureOnce(string $paypalOrderId): CaptureResult
    {
        $link = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
        if ($link === null) {
            $this->logger->error(sprintf(
                'PaypalRest capture: no link row for PayPal order %s; nothing was captured.',
                $paypalOrderId
            ));

            return CaptureResult::notFound($paypalOrderId);
        }

        $terminal = $this->terminalResult($link);
        if ($terminal !== null) {
            return $terminal;
        }

        if (!$this->linkResource->claim($paypalOrderId, $this->claimTimeoutMinutes())) {
            // ARCH D3 step 4, affectedRows = 0: never retry, never call PayPal.
            $fresh = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
            if ($fresh === null) {
                return CaptureResult::notFound($paypalOrderId);
            }
            $terminal = $this->terminalResult($fresh);
            if ($terminal !== null) {
                return $terminal;
            }
            $this->logger->warning(sprintf(
                'PaypalRest capture: claim for %s is held by another process (link state "%s"); '
                . 'not retrying, the reconciler will converge it.',
                $paypalOrderId,
                $fresh->getState()
            ));

            return CaptureResult::inProgress(
                $paypalOrderId,
                $fresh->getOrderId(),
                $this->incrementId($fresh->getOrderId())
            );
        }

        return $this->doCapture($link);
    }

    /**
     * ARCH D3 "ORDER_ALREADY_CAPTURED" recovery and ARCH D5 "status = COMPLETED"
     * branch: the money is already captured, so read it back and record it
     * without issuing a second capture request.
     */
    public function settleAlreadyCaptured(string $paypalOrderId): CaptureResult
    {
        $link = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
        if ($link === null) {
            return CaptureResult::notFound($paypalOrderId);
        }

        $terminal = $this->terminalResult($link);
        if ($terminal !== null) {
            return $terminal;
        }

        if (!$this->linkResource->claim($paypalOrderId, $this->claimTimeoutMinutes())) {
            $fresh = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
            if ($fresh === null) {
                return CaptureResult::notFound($paypalOrderId);
            }
            $terminal = $this->terminalResult($fresh);

            return $terminal ?? CaptureResult::inProgress(
                $paypalOrderId,
                $fresh->getOrderId(),
                $this->incrementId($fresh->getOrderId())
            );
        }

        return $this->fetchAndApplyCaptured($link);
    }

    /**
     * ARCH D5: poll one capture that was left in pending_settlement (eCheck).
     */
    public function settlePendingSettlement(string $paypalOrderId): CaptureResult
    {
        $link = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
        if ($link === null) {
            return CaptureResult::notFound($paypalOrderId);
        }

        // pending_settlement is exactly the state this method has to advance, so
        // it must not short-circuit on it.
        $terminal = $this->terminalResult($link, false);
        if ($terminal !== null) {
            return $terminal;
        }

        if (!$this->linkResource->claimFromPendingSettlement($paypalOrderId)) {
            return CaptureResult::inProgress(
                $paypalOrderId,
                $link->getOrderId(),
                $this->incrementId($link->getOrderId())
            );
        }

        $captureId = (string)$link->getPaypalCaptureId();
        if ($captureId === '') {
            $this->linkResource->releaseClaim($paypalOrderId);

            return CaptureResult::indeterminate(
                $paypalOrderId,
                $link->getOrderId(),
                $this->incrementId($link->getOrderId()),
                'PENDING_SETTLEMENT_WITHOUT_CAPTURE_ID'
            );
        }

        try {
            $token = $this->client->getAccessToken();
            [$status, $body] = $this->client->get(sprintf(self::CAPTURE_LOOKUP_PATH, $captureId), $token);
        } catch (\Throwable $e) {
            $this->linkResource->restorePendingSettlement($paypalOrderId, 15, 'SETTLEMENT_LOOKUP_FAILED');
            $this->logger->warning(sprintf(
                'PaypalRest settlement lookup failed for capture %s: %s',
                $captureId,
                $e->getMessage()
            ));

            return CaptureResult::indeterminate(
                $paypalOrderId,
                $link->getOrderId(),
                $this->incrementId($link->getOrderId()),
                'SETTLEMENT_LOOKUP_FAILED'
            );
        }

        if ($body === null) {
            $this->linkResource->markAbandoned($paypalOrderId, [PaypalOrderLink::STATE_CAPTURING]);

            return CaptureResult::abandoned(
                $paypalOrderId,
                $link->getOrderId(),
                $this->incrementId($link->getOrderId()),
                'SETTLEMENT_CAPTURE_NOT_FOUND'
            );
        }

        $captureStatus = strtoupper((string)($body['status'] ?? ''));
        if ($captureStatus === 'COMPLETED') {
            return $this->applyCaptured($link, $body, 'COMPLETED');
        }
        if ($captureStatus === 'PENDING') {
            $this->linkResource->restorePendingSettlement($paypalOrderId, 60, 'CAPTURE_STILL_PENDING');

            return CaptureResult::pendingSettlement(
                $paypalOrderId,
                $link->getOrderId(),
                $this->incrementId($link->getOrderId()),
                $captureId
            );
        }

        // DECLINED / FAILED / REFUNDED after settlement: money never arrived.
        return $this->applyFailure(
            $link,
            sprintf('CAPTURE_%s', $captureStatus === '' ? 'UNKNOWN' : $captureStatus),
            self::DISPOSITION_REVIEW
        );
    }

    private function doCapture(PaypalOrderLink $link): CaptureResult
    {
        $paypalOrderId = $link->getPaypalOrderId();
        $incrementId = $this->incrementId($link->getOrderId());

        $payload = $this->buildCapturePayload($link);
        if ($payload === null) {
            // amount_requested is not a usable decimal. It is written by
            // PaypalOrderManager only, so this means the row was tampered with:
            // never send a capture request we cannot verify afterwards.
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest capture aborted for %s: amount_requested "%s" is not a valid amount.',
                $paypalOrderId,
                $link->getAmountRequested()
            ));

            return CaptureResult::indeterminate(
                $paypalOrderId,
                $link->getOrderId(),
                $incrementId,
                'INVALID_AMOUNT_REQUESTED'
            );
        }

        try {
            $token = $this->client->getAccessToken();
        } catch (\Throwable $e) {
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest capture aborted for %s: %s',
                $paypalOrderId,
                $e->getMessage()
            ));

            return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, 'NO_ACCESS_TOKEN');
        }

        try {
            [$status, $body] = $this->client->postJsonRaw(
                sprintf(self::CAPTURE_PATH, $paypalOrderId),
                $token,
                $payload,
                $paypalOrderId . '-cap-1'
            );
        } catch (\Throwable $e) {
            // Transport failure: the money may or may not have moved. Keep the
            // order, release the claim, let the reconciler and the next return
            // attempt decide (ARCH D6).
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest capture transport failure for %s: %s',
                $paypalOrderId,
                $e->getMessage()
            ));

            return CaptureResult::indeterminate(
                $paypalOrderId,
                $link->getOrderId(),
                $incrementId,
                'TRANSPORT_ERROR'
            );
        }

        return $this->handleCaptureResponse($link, $status, $body);
    }

    /**
     * @param array<string,mixed>|null $body
     */
    private function handleCaptureResponse(PaypalOrderLink $link, int $status, ?array $body): CaptureResult
    {
        $paypalOrderId = $link->getPaypalOrderId();
        $incrementId = $this->incrementId($link->getOrderId());
        $paypalStatus = strtoupper((string)($body['status'] ?? ''));

        if ($status >= 200 && $status < 300) {
            $capture = $this->extractCapture($body);
            $captureId = (string)($capture['id'] ?? '');
            $captureStatus = strtoupper((string)($capture['status'] ?? ''));

            if ($captureId === '') {
                // A 2xx without a capture id tells us nothing about the money.
                $this->linkResource->releaseClaim($paypalOrderId);
                $this->logger->error(sprintf(
                    'PaypalRest capture: HTTP %d for %s without a capture id; treated as undeterminable.',
                    $status,
                    $paypalOrderId
                ));

                return CaptureResult::indeterminate(
                    $paypalOrderId,
                    $link->getOrderId(),
                    $incrementId,
                    sprintf('HTTP_%d_NO_CAPTURE_ID', $status)
                );
            }

            if ($captureStatus === 'COMPLETED') {
                return $this->applyCaptured($link, $capture, $paypalStatus);
            }
            if ($captureStatus === 'PENDING') {
                return $this->applyPendingSettlement($link, $capture);
            }

            return $this->applyFailure(
                $link,
                sprintf('CAPTURE_%s', $captureStatus === '' ? 'UNKNOWN' : $captureStatus),
                self::DISPOSITION_CANCEL
            );
        }

        $issue = $this->extractIssue($body);
        $summary = sprintf('HTTP_%d_%s', $status, $issue === '' ? 'UNKNOWN' : $issue);

        switch ($issue) {
            case self::ISSUE_ORDER_ALREADY_CAPTURED:
                // Money is in, we simply missed it. Read it back and record it.
                $this->logger->warning(sprintf(
                    'PaypalRest capture: %s was already captured on the PayPal side; recovering.',
                    $paypalOrderId
                ));

                return $this->fetchAndApplyCaptured($link);

            case self::ISSUE_ORDER_NOT_APPROVED:
                return $this->applyFailure($link, $summary, self::DISPOSITION_CANCEL);

            case self::ISSUE_INSTRUMENT_DECLINED:
            case self::ISSUE_PAYER_ACTION_REQUIRED:
                return $this->applyFailure($link, $summary, self::DISPOSITION_KEEP);

            case self::ISSUE_INVALID_RESOURCE_ID:
                return $this->applyFailure($link, $summary, self::DISPOSITION_KEEP, true);
        }

        if ($status === 404) {
            return $this->applyFailure($link, $summary, self::DISPOSITION_KEEP, true);
        }

        if ($status >= 400 && $status < 500) {
            // Any other 4xx is not on ARCH D6's "proven no funds moved" list.
            // Release the claim and let the reconciler look again.
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest capture: unclassified 4xx %s for %s; treated as undeterminable.',
                $summary,
                $paypalOrderId
            ));

            return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, $summary);
        }

        // 5xx and anything else: undeterminable, keep the order (ARCH D6).
        $this->linkResource->releaseClaim($paypalOrderId);
        $this->logger->error(sprintf(
            'PaypalRest capture: server error %s for %s; order kept for reconciliation.',
            $summary,
            $paypalOrderId
        ));

        return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, $summary);
    }

    /**
     * Reads the capture back from PayPal and records it. Claim must already be held.
     */
    private function fetchAndApplyCaptured(PaypalOrderLink $link): CaptureResult
    {
        $paypalOrderId = $link->getPaypalOrderId();
        $incrementId = $this->incrementId($link->getOrderId());

        try {
            $token = $this->client->getAccessToken();
            [$status, $body] = $this->client->get(sprintf(self::ORDER_PATH, $paypalOrderId), $token);
        } catch (\Throwable $e) {
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest recovery read failed for %s: %s',
                $paypalOrderId,
                $e->getMessage()
            ));

            return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, 'RECOVERY_READ_FAILED');
        }

        if ($body === null) {
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest recovery read returned HTTP %d for %s; link left in created.',
                $status,
                $paypalOrderId
            ));

            return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, 'RECOVERY_NOT_FOUND');
        }

        $capture = $this->extractCapture($body);
        $captureId = (string)($capture['id'] ?? '');
        if ($captureId === '') {
            $this->linkResource->releaseClaim($paypalOrderId);
            $this->logger->error(sprintf(
                'PaypalRest recovery: PayPal order %s reports status "%s" but carries no capture.',
                $paypalOrderId,
                (string)($body['status'] ?? '')
            ));

            return CaptureResult::indeterminate($paypalOrderId, $link->getOrderId(), $incrementId, 'RECOVERY_NO_CAPTURE');
        }

        $captureStatus = strtoupper((string)($capture['status'] ?? ''));
        if ($captureStatus === 'PENDING') {
            return $this->applyPendingSettlement($link, $capture);
        }
        if ($captureStatus !== 'COMPLETED') {
            return $this->applyFailure(
                $link,
                sprintf('RECOVERED_CAPTURE_%s', $captureStatus === '' ? 'UNKNOWN' : $captureStatus),
                self::DISPOSITION_REVIEW
            );
        }

        return $this->applyCaptured($link, $capture, strtoupper((string)($body['status'] ?? 'COMPLETED')));
    }

    /**
     * ARCH §10.1 + §4.2: the single success write path.
     *
     * @param array<string,mixed> $capture
     */
    private function applyCaptured(PaypalOrderLink $link, array $capture, string $paypalStatus): CaptureResult
    {
        $paypalOrderId = $link->getPaypalOrderId();
        $captureId = (string)($capture['id'] ?? '');
        $captureStatus = strtoupper((string)($capture['status'] ?? ''));
        $captureValue = (string)($capture['amount']['value'] ?? '');
        $captureCurrency = (string)($capture['amount']['currency_code'] ?? '');
        $amountCaptured = $this->storableAmount($captureValue, $captureCurrency);
        $order = $this->loadOrder($link->getOrderId());
        $incrementId = $order !== null ? (string)$order->getIncrementId() : $this->incrementId($link->getOrderId());

        if ($order === null) {
            // ARCH §10.3 C3: the order row is physically gone. This is not the same
            // incident as "the order exists but is canceled", so it gets its own
            // terminal state.
            return $this->applyOrphanDeleted($link, $captureId, $captureStatus, $captureValue, $captureCurrency, $amountCaptured);
        }

        $orderState = (string)$order->getState();
        if ($orderState === Order::STATE_CANCELED || $orderState === Order::STATE_CLOSED) {
            // ARCH §4.2 S6: never bend a canceled/closed order back. Report it.
            return $this->applyOrphanCaptured(
                $link,
                $order,
                $captureId,
                $captureStatus,
                $captureValue,
                $captureCurrency,
                $amountCaptured,
                sprintf('ORPHAN_CAPTURED order_state=%s', $orderState)
            );
        }

        // ARCH §10.1.4 segments 2 + 3, fixed judgment order.
        $verdict = $this->amountValidator->validateCapture(
            $link->getAmountRequested(),
            $link->getCurrencyCode(),
            $captureValue,
            $captureCurrency,
            (string)$order->getGrandTotal()
        );

        if ($verdict['ok'] !== true) {
            return $this->applyAmountMismatch(
                $link,
                $order,
                $captureId,
                $amountCaptured,
                $captureStatus,
                (string)$verdict['cause'],
                $verdict['diff_scaled'],
                $captureValue,
                $captureCurrency
            );
        }

        $record = $this->recordCapture($order, $link, $captureId, $captureStatus, $captureValue, $captureCurrency);

        if ($record === self::RECORD_ORDER_GONE) {
            // The FOR UPDATE re-read found the row gone after we had loaded it.
            return $this->applyOrphanDeleted($link, $captureId, $captureStatus, $captureValue, $captureCurrency, $amountCaptured);
        }

        if ($record === self::RECORD_ORPHAN_CAPTURED) {
            // The state came back canceled/closed under the lock: the order was
            // cancelled while the capture was in flight.
            return $this->applyOrphanCaptured(
                $link,
                $order,
                $captureId,
                $captureStatus,
                $captureValue,
                $captureCurrency,
                $amountCaptured,
                'ORPHAN_CAPTURED order_state=canceled_under_lock'
            );
        }

        if (!$this->linkResource->markCaptured($paypalOrderId, $captureId, $amountCaptured, $captureStatus, $paypalStatus)) {
            $this->logger->warning(sprintf(
                'PaypalRest capture %s recorded on order #%s but the link row was not updated '
                . '(state is no longer "capturing"); the next attempt will converge.',
                $captureId,
                $incrementId
            ));
        }

        $summary = $this->amountValidator->describe($captureValue, $captureCurrency);

        if ($record === self::RECORD_INVOICED) {
            $this->sendOrderEmail($order);

            return CaptureResult::captured($paypalOrderId, $order->getEntityId(), $incrementId, $captureId, $summary);
        }

        if ($record === self::RECORD_INVOICE_FAILED) {
            // recordCapture already parked the order and raised a critical alert.
            return CaptureResult::captured(
                $paypalOrderId,
                $order->getEntityId(),
                $incrementId,
                $captureId,
                'CAPTURED_INVOICE_PENDING ' . $summary
            );
        }

        return CaptureResult::captured($paypalOrderId, $order->getEntityId(), $incrementId, $captureId, $summary);
    }

    /**
     * ARCH §10.3: money moved, order row physically gone.
     *
     * Segment 3 cannot run (there is no grand_total to compare against), segment 2
     * still can, and the result is folded into the alert text so the operator knows
     * whether the amount that arrived is the amount we asked for.
     */
    private function applyOrphanDeleted(
        PaypalOrderLink $link,
        string $captureId,
        string $captureStatus,
        string $captureValue,
        string $captureCurrency,
        ?string $amountCaptured
    ): CaptureResult {
        $paypalOrderId = $link->getPaypalOrderId();
        $orderId = $link->getOrderId();
        $incrementId = $this->incrementId($orderId);

        $requestedScaled = $this->amountValidator->toScaledInt($link->getAmountRequested());
        $captureScaled = $this->amountValidator->toScaledInt($captureValue);
        $amountMatches = $requestedScaled !== null
            && $captureScaled !== null
            && $this->amountValidator->isSameCurrency($link->getCurrencyCode(), $captureCurrency)
            && $requestedScaled === $captureScaled;

        $summary = sprintf(
            'ORPHAN_DELETED order_row_missing paypal=%s requested=%s amount_match=%d capture=%s',
            $this->amountValidator->describe($captureValue, $captureCurrency),
            $this->amountValidator->describe($link->getAmountRequested(), $link->getCurrencyCode()),
            $amountMatches ? 1 : 0,
            $captureId
        );

        $this->linkResource->markOrphanDeleted($paypalOrderId, $captureId, $amountCaptured, $captureStatus, $summary);

        $this->notifier->addCritical(
            'PayPal capture without a Magento order',
            sprintf(
                'PayPal order %s was captured (%s, capture %s) but Magento order id %d no longer exists. '
                . 'Refund it in the PayPal dashboard; a credit memo is impossible.',
                $paypalOrderId,
                $this->amountValidator->describe($captureValue, $captureCurrency),
                $captureId,
                $orderId
            )
        );
        $this->logger->critical(sprintf('PaypalRest %s for order_id %d', $summary, $orderId));

        return CaptureResult::orphanDeleted($paypalOrderId, $orderId, $incrementId, $captureId, $summary);
    }

    /**
     * ARCH §4.2 S6: the order exists but is canceled/closed. Never bend it back.
     */
    private function applyOrphanCaptured(
        PaypalOrderLink $link,
        Order $order,
        string $captureId,
        string $captureStatus,
        string $captureValue,
        string $captureCurrency,
        ?string $amountCaptured,
        string $prefix
    ): CaptureResult {
        $paypalOrderId = $link->getPaypalOrderId();
        $incrementId = (string)$order->getIncrementId();
        $summary = sprintf(
            '%s %s capture=%s',
            $prefix,
            $this->amountValidator->describe($captureValue, $captureCurrency),
            $captureId
        );

        $this->linkResource->markOrphanCaptured($paypalOrderId, $captureId, $amountCaptured, $captureStatus, $summary);

        $this->notifier->addCritical(
            'PayPal captured an order that Magento already closed',
            sprintf(
                'Order #%s is "%s" but PayPal order %s was captured (%s, capture %s). Manual refund required.',
                $incrementId,
                (string)$order->getState(),
                $paypalOrderId,
                $this->amountValidator->describe($captureValue, $captureCurrency),
                $captureId
            )
        );
        $this->logger->critical(sprintf('PaypalRest %s for order #%s', $summary, $incrementId));

        return CaptureResult::orphanCaptured($paypalOrderId, $order->getEntityId(), $incrementId, $captureId, $summary);
    }

    /**
     * ARCH §10.1: the only disposition for an amount or currency mismatch.
     * No invoice, no sales_payment_transaction, no processing, critical alert.
     *
     * @param int|null $diffScaled capture-minus-requested or requested-minus-order, in 1e-4
     */
    private function applyAmountMismatch(
        PaypalOrderLink $link,
        Order $order,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus,
        string $cause,
        ?int $diffScaled,
        string $captureValue,
        string $captureCurrency
    ): CaptureResult {
        $paypalOrderId = $link->getPaypalOrderId();
        $incrementId = (string)$order->getIncrementId();
        $paypalAmount = $this->amountValidator->describe($captureValue, $captureCurrency);
        $requestedAmount = $this->amountValidator->describe($link->getAmountRequested(), $link->getCurrencyCode());
        $orderAmount = $this->amountValidator->describe((string)$order->getGrandTotal(), (string)$order->getOrderCurrencyCode());

        $summary = sprintf(
            'AMOUNT_MISMATCH cause=%s diff_scaled=%s paypal=%s requested=%s order=%s capture=%s',
            $cause,
            $diffScaled === null ? 'n/a' : (string)$diffScaled,
            $paypalAmount,
            $requestedAmount,
            $orderAmount,
            $captureId
        );

        $order->setState(Order::STATE_PAYMENT_REVIEW)
            ->setStatus($this->defaultStatus(Order::STATE_PAYMENT_REVIEW))
            ->addCommentToStatusHistory(sprintf(
                'PayPal capture %s received but the amount could not be verified (%s): PayPal %s, requested %s, order %s. '
                . 'No invoice was created and no payment transaction was recorded. Manual review required.',
                $captureId,
                $cause,
                $paypalAmount,
                $requestedAmount,
                $orderAmount
            ));
        $this->orderRepository->save($order);

        $this->linkResource->markAmountMismatch($paypalOrderId, $captureId, $amountCaptured, $captureStatus, $summary);

        $this->notifier->addCritical(
            'PayPal amount mismatch',
            sprintf(
                'Order #%s: PayPal captured %s but we requested %s (order total %s, cause %s, capture %s, PayPal order %s). '
                . 'The order was moved to payment_review and no invoice was created.',
                $incrementId,
                $paypalAmount,
                $requestedAmount,
                $orderAmount,
                $cause,
                $captureId,
                $paypalOrderId
            )
        );
        $this->logger->critical(sprintf('PaypalRest %s for order #%s', $summary, $incrementId));

        return CaptureResult::amountMismatch($paypalOrderId, $order->getEntityId(), $incrementId, $captureId, $summary);
    }

    /**
     * @param array<string,mixed> $capture
     */
    private function applyPendingSettlement(PaypalOrderLink $link, array $capture): CaptureResult
    {
        $paypalOrderId = $link->getPaypalOrderId();
        $captureId = (string)($capture['id'] ?? '');
        $captureStatus = strtoupper((string)($capture['status'] ?? 'PENDING'));
        $amountCaptured = $this->storableAmount(
            (string)($capture['amount']['value'] ?? ''),
            (string)($capture['amount']['currency_code'] ?? $link->getCurrencyCode())
        );

        $this->linkResource->markPendingSettlement($paypalOrderId, $captureId, $amountCaptured, $captureStatus);

        $order = $this->loadOrder($link->getOrderId());
        if ($order !== null) {
            $order->setState(Order::STATE_PAYMENT_REVIEW)
                ->setStatus($this->defaultStatus(Order::STATE_PAYMENT_REVIEW))
                ->addCommentToStatusHistory(sprintf(
                    'PayPal capture %s is pending settlement. No invoice was created; '
                    . 'the reconciler will pick the final status up.',
                    $captureId
                ));
            $this->orderRepository->save($order);
        }

        $this->logger->warning(sprintf(
            'PaypalRest capture %s for PayPal order %s is pending settlement.',
            $captureId,
            $paypalOrderId
        ));

        return CaptureResult::pendingSettlement(
            $paypalOrderId,
            $link->getOrderId(),
            $order !== null ? (string)$order->getIncrementId() : $this->incrementId($link->getOrderId()),
            $captureId
        );
    }

    private function applyFailure(
        PaypalOrderLink $link,
        string $summary,
        string $disposition,
        bool $abandon = false
    ): CaptureResult {
        $paypalOrderId = $link->getPaypalOrderId();
        $order = $this->loadOrder($link->getOrderId());
        $incrementId = $order !== null ? (string)$order->getIncrementId() : $this->incrementId($link->getOrderId());

        if ($abandon) {
            $this->linkResource->markAbandoned($paypalOrderId, [PaypalOrderLink::STATE_CAPTURING]);
        } else {
            $this->linkResource->markFailed($paypalOrderId, $summary);
        }

        if ($order !== null && $disposition === self::DISPOSITION_CANCEL) {
            if ($order->canCancel()) {
                try {
                    $this->orderManagement->cancel((int)$order->getEntityId());
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf(
                        'PaypalRest could not cancel order #%s after %s: %s',
                        $incrementId,
                        $summary,
                        $e->getMessage()
                    ));
                }
            }
        } elseif ($order !== null && $disposition === self::DISPOSITION_REVIEW) {
            $order->setState(Order::STATE_PAYMENT_REVIEW)
                ->setStatus($this->defaultStatus(Order::STATE_PAYMENT_REVIEW))
                ->addCommentToStatusHistory(sprintf(
                    'PayPal reported %s. No invoice was created; manual review required.',
                    $summary
                ));
            $this->orderRepository->save($order);
        }

        $this->logger->error(sprintf('PaypalRest capture failed for order #%s: %s', $incrementId, $summary));

        if ($abandon) {
            return CaptureResult::abandoned($paypalOrderId, $order?->getEntityId(), $incrementId, $summary);
        }

        if ($disposition === self::DISPOSITION_CANCEL) {
            return CaptureResult::failedCancelled($paypalOrderId, $order?->getEntityId(), $incrementId, $summary);
        }

        return CaptureResult::failedRetryOther($paypalOrderId, $order?->getEntityId(), $incrementId, $summary);
    }

    /**
     * ARCH §10.2.7: one database transaction for the whole order-side write.
     *
     *  - the FOR UPDATE re-read makes "the state I validated" and "the state I
     *    write" the same row version, so a concurrent cancel cannot slip in
     *    between the check and the invoice;
     *  - the transaction row, the invoice and the order are saved once, so there is
     *    no intermediate commit where an invoice exists while canCancel() is true
     *    (which is what allowed sales_clean_orders to produce "invoiced + canceled");
     *  - a canceled/closed row found under the lock rolls back and becomes
     *    orphan_captured instead of being bent back.
     *
     * @return string one of the RECORD_* constants
     */
    private function recordCapture(
        Order $order,
        PaypalOrderLink $link,
        string $captureId,
        string $captureStatus,
        string $captureValue,
        string $captureCurrency
    ): string {
        $orderId = (int)$order->getEntityId();
        if ($orderId <= 0) {
            return self::RECORD_ORDER_GONE;
        }

        $connection = $this->linkResource->getConnection();
        $orderTable = $this->linkResource->getTable('sales_order');

        $connection->beginTransaction();
        try {
            $locked = $connection->fetchRow(
                sprintf('SELECT state, status FROM %s WHERE entity_id = ? FOR UPDATE', $orderTable),
                [$orderId]
            );

            if (!is_array($locked) || $locked === []) {
                $connection->rollBack();

                return self::RECORD_ORDER_GONE;
            }

            $lockedState = (string)($locked['state'] ?? '');
            if ($lockedState === Order::STATE_CANCELED || $lockedState === Order::STATE_CLOSED) {
                $connection->rollBack();

                return self::RECORD_ORPHAN_CAPTURED;
            }

            // Adopt the locked values so the save below cannot resurrect a state
            // that was changed by somebody else after we loaded the order.
            $order->setState($lockedState);
            $order->setStatus((string)($locked['status'] ?? $order->getStatus()));

            $this->buildTransaction($order, $link, $captureId, $captureStatus, $captureValue, $captureCurrency);

            if ((string)$order->getState() === Order::STATE_COMPLETE) {
                // ARCH §4.2: already shipped, record only.
                $order->addCommentToStatusHistory(sprintf(
                    'PayPal capture %s recorded on an order that is already complete. No state change.',
                    $captureId
                ));
                $this->saveOrderBundle($order, null);
                $connection->commit();
                $this->logger->warning(sprintf(
                    'PaypalRest capture %s recorded on completed order #%s.',
                    $captureId,
                    (string)$order->getIncrementId()
                ));

                return self::RECORD_COMPLETE;
            }

            if ($order->isPaymentReview()) {
                // The amount is now validated, so the review hold can be lifted;
                // canInvoice() refuses to run while the state is payment_review.
                $order->setState(Order::STATE_PROCESSING)->setStatus($this->defaultStatus(Order::STATE_PROCESSING));
            }

            $invoice = null;
            if ($order->canInvoice()) {
                $invoice = $this->invoiceService->prepareInvoice($order);
                $invoice->setTransactionId($captureId);
                $invoice->register();
                $invoice->pay();
            }

            $order->setState(Order::STATE_PROCESSING)
                ->setStatus($this->defaultStatus(Order::STATE_PROCESSING))
                ->addCommentToStatusHistory(sprintf(
                    'PayPal capture %s completed (%s).',
                    $captureId,
                    $this->amountValidator->describe($captureValue, $captureCurrency)
                ));

            $this->saveOrderBundle($order, $invoice);
            $connection->commit();

            return $invoice === null ? self::RECORD_COMPLETE : self::RECORD_INVOICED;
        } catch (\Throwable $e) {
            try {
                $connection->rollBack();
            } catch (\Throwable $rollbackError) {
                $this->logger->critical(sprintf(
                    'PaypalRest could not roll back the capture write for order #%s: %s',
                    (string)$order->getIncrementId(),
                    $rollbackError->getMessage()
                ));
            }

            $this->logger->critical(sprintf(
                'PaypalRest captured %s on order #%s but the order-side write failed: %s',
                $captureId,
                (string)$order->getIncrementId(),
                $e->getMessage()
            ));
            $this->parkForManualInvoice($orderId, $captureId);

            return self::RECORD_INVOICE_FAILED;
        }
    }

    /**
     * Saves the invoice (when there is one) and the order in one go, inside the
     * caller's transaction. The payment is added explicitly: saving an order does
     * not cascade to sales_order_payment, and the capture id has to land.
     *
     * @param Order $order
     * @param Order\Invoice|null $invoice
     */
    private function saveOrderBundle(Order $order, ?Order\Invoice $invoice): void
    {
        $bundle = $this->dbTransactionFactory->create();
        if ($invoice !== null) {
            $bundle->addObject($invoice);
        }
        $bundle->addObject($order);

        $payment = $order->getPayment();
        if ($payment !== null && $payment->getEntityId()) {
            $bundle->addObject($payment);
        }

        $bundle->save();
    }

    /**
     * Writes the payment transaction and the ARCH D1 compatibility keys.
     * build() only creates the object and attaches it to the order as a related
     * object, so it is persisted by the order save inside the same transaction.
     */
    private function buildTransaction(
        Order $order,
        PaypalOrderLink $link,
        string $captureId,
        string $captureStatus,
        string $captureValue,
        string $captureCurrency
    ): void {
        $payment = $order->getPayment();
        if ($payment === null) {
            return;
        }

        if ((string)$payment->getLastTransId() !== $captureId) {
            $this->transactionBuilder
                ->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($captureId)
                ->setAdditionalInformation([PaymentTransaction::RAW_DETAILS => [
                    'Capture ID'   => $captureId,
                    'Status'       => $captureStatus,
                    'Amount'       => $this->amountValidator->describe($captureValue, $captureCurrency),
                    'PayPal Order' => $link->getPaypalOrderId(),
                ]])
                ->setFailSafe(true)
                ->build(PaymentTransaction::TYPE_CAPTURE);
        }

        // ARCH D1 compatibility double write; PaymentMethod::capture()/refund()
        // read these two keys. Never used for reverse lookup or idempotency.
        $payment->setTransactionId($captureId)
            ->setIsTransactionClosed(true)
            ->setAdditionalInformation('paypal_capture_id', $captureId)
            ->setAdditionalInformation('paypal_order_id', $link->getPaypalOrderId());
    }

    /**
     * The order-side write failed after the money moved. Park the order for a
     * manual invoice and keep the capture id on the payment so the operator can
     * find it. Deliberately outside the rolled-back transaction.
     */
    private function parkForManualInvoice(int $orderId, string $captureId): void
    {
        $order = $this->loadOrder($orderId);
        if ($order === null) {
            return;
        }

        try {
            $payment = $order->getPayment();
            if ($payment !== null) {
                $payment->setAdditionalInformation('paypal_capture_id', $captureId);
            }
            $order->setState(Order::STATE_PAYMENT_REVIEW)
                ->setStatus($this->defaultStatus(Order::STATE_PAYMENT_REVIEW))
                ->addCommentToStatusHistory(sprintf(
                    'PayPal capture %s succeeded but the invoice could not be created automatically. '
                    . 'Create the invoice manually.',
                    $captureId
                ));
            $this->saveOrderBundle($order, null);
        } catch (\Throwable $e) {
            $this->logger->critical(sprintf(
                'PaypalRest could not park order #%s for manual invoicing after capture %s: %s',
                (string)$order->getIncrementId(),
                $captureId,
                $e->getMessage()
            ));
        }

        $this->notifier->addCritical(
            'PayPal capture without invoice',
            sprintf(
                'Order #%s: capture %s succeeded but invoicing failed. Create the invoice manually.',
                (string)$order->getIncrementId(),
                $captureId
            )
        );
    }

    private function sendOrderEmail(Order $order): void
    {
        if ($order->getEmailSent()) {
            return;
        }

        try {
            $this->orderSender->send($order);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'PaypalRest could not send the order email for #%s: %s',
                (string)$order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Terminal states short-circuit before any PayPal call (ARCH D3 step 3).
     * A refresh of the return URL therefore costs zero API calls.
     */
    private function terminalResult(PaypalOrderLink $link, bool $includePendingSettlement = true): ?CaptureResult
    {
        $orderId = $link->getOrderId();
        $incrementId = $this->incrementId($orderId);

        switch ($link->getState()) {
            case PaypalOrderLink::STATE_CAPTURED:
                return CaptureResult::alreadyCaptured(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    $link->getPaypalCaptureId()
                );
            case PaypalOrderLink::STATE_AMOUNT_MISMATCH:
                return CaptureResult::amountMismatch(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    $link->getPaypalCaptureId(),
                    (string)$link->getLastError()
                );
            case PaypalOrderLink::STATE_PENDING_SETTLEMENT:
                if (!$includePendingSettlement) {
                    return null;
                }

                return CaptureResult::pendingSettlement(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    $link->getPaypalCaptureId()
                );
            case PaypalOrderLink::STATE_ORPHAN_CAPTURED:
                return CaptureResult::orphanCaptured(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    $link->getPaypalCaptureId(),
                    (string)$link->getLastError()
                );
            case PaypalOrderLink::STATE_ORPHAN_DELETED:
                return CaptureResult::orphanDeleted(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    $link->getPaypalCaptureId(),
                    (string)$link->getLastError()
                );
            case PaypalOrderLink::STATE_FAILED:
                return CaptureResult::failedRetryOther(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    (string)$link->getLastError()
                );
            case PaypalOrderLink::STATE_ABANDONED:
                return CaptureResult::abandoned(
                    $link->getPaypalOrderId(),
                    $orderId,
                    $incrementId,
                    (string)$link->getLastError()
                );
        }

        return null;
    }

    /**
     * The capture request repeats amount_requested verbatim (ARCH D2/D4). The value
     * was normalised at Start, so this only re-renders it at the currency precision;
     * it never rounds a fresh number.
     *
     * @return array<string,mixed>|null null when amount_requested is unusable
     */
    private function buildCapturePayload(PaypalOrderLink $link): ?array
    {
        $scaled = $this->amountValidator->toScaledInt($link->getAmountRequested());
        if ($scaled === null) {
            return null;
        }

        return [
            'amount' => [
                'value' => $this->amountValidator->formatScaled($scaled, $link->getCurrencyCode()),
                'currency_code' => $link->getCurrencyCode(),
            ],
        ];
    }

    /**
     * Renders a PayPal-reported amount for storage. Never throws: a malformed
     * amount must not lose the fact that the money moved.
     */
    private function storableAmount(string $value, string $currencyCode): ?string
    {
        $scaled = $this->amountValidator->toScaledInt($value);
        if ($scaled === null) {
            return null;
        }

        return $this->amountValidator->formatScaled($scaled, $currencyCode);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function extractCapture(?array $body): array
    {
        $capture = $body['purchase_units'][0]['payments']['captures'][0] ?? null;

        return is_array($capture) ? $capture : [];
    }

    /**
     * PayPal reports the machine-readable reason in details[].issue and the
     * envelope name in "name" (ARCH §7-2).
     *
     * @param array<string,mixed>|null $body
     */
    private function extractIssue(?array $body): string
    {
        $details = $body['details'] ?? null;
        if (is_array($details)) {
            foreach ($details as $detail) {
                $issue = strtoupper(trim((string)($detail['issue'] ?? '')));
                if ($issue !== '') {
                    return $issue;
                }
            }
        }

        return strtoupper(trim((string)($body['name'] ?? '')));
    }

    private function loadOrder(int $orderId): ?Order
    {
        if ($orderId <= 0) {
            return null;
        }

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('PaypalRest cannot load order %d: %s', $orderId, $e->getMessage()));

            return null;
        }

        return $order instanceof Order ? $order : null;
    }

    private function incrementId(int $orderId): ?string
    {
        $order = $this->loadOrder($orderId);

        return $order === null ? null : (string)$order->getIncrementId();
    }

    /**
     * Default status of a state, honouring any merchant customisation of
     * sales_order_status_state. Falls back to the state code itself.
     */
    private function defaultStatus(string $state): string
    {
        $status = $this->orderConfig->getStateDefaultStatus($state);

        return $status === null || $status === '' ? $state : (string)$status;
    }

    private function claimTimeoutMinutes(): int
    {
        $value = (int)$this->scopeConfig->getValue(
            self::CONFIG_CLAIM_TIMEOUT,
            ScopeInterface::SCOPE_STORE
        );

        return $value > 0 ? $value : self::DEFAULT_CLAIM_TIMEOUT;
    }
}
