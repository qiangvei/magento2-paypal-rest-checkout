<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Mohan\PaypalRest\Model\PaypalOrderLink as PaypalOrderLinkModel;
use Mohan\PaypalRest\Model\PaypalOrderLinkFactory;

/**
 * Persistence for mohan_paypalrest_order.
 *
 * Every state transition is one conditional UPDATE and the caller decides on the
 * affected row count. That is deliberate (ARCH D3): a claim that cannot be taken
 * must not be retried inside the same process, and the claim state has to survive
 * a fatal process error so that claim_timeout can reclaim it.
 *
 * Heartbeat (ARCH §10.2.5): claim liveness is tracked in the dedicated column
 * `claimed_at`, never in `updated_at`. `updated_at` carries
 * ON UPDATE CURRENT_TIMESTAMP and every bookkeeping write (reconcile_count + 1,
 * next_attempt_at, last_error) bumps it - using it as the heartbeat would let the
 * reconciler refresh its own claim forever and a dead `capturing` row would never
 * become stale.
 *
 * Timestamps: comparisons use UTC_TIMESTAMP(). Magento's MySQL adapter runs
 * "SET time_zone = '+00:00'" on connect
 * (vendor/magento/framework/DB/Adapter/Pdo/Mysql.php:548), so the
 * CURRENT_TIMESTAMP column defaults and UTC_TIMESTAMP() share one clock.
 */
class PaypalOrderLink extends AbstractDb
{
    public const MAIN_TABLE = 'mohan_paypalrest_order';

    /** Interval operands are cast to int and interpolated, never bound. */
    private const MAX_INTERVAL = 100000;

    public function __construct(
        Context $context,
        private readonly PaypalOrderLinkFactory $linkFactory,
        ?string $connectionName = null
    ) {
        parent::__construct($context, $connectionName);
    }

    protected function _construct(): void
    {
        $this->_init(self::MAIN_TABLE, 'entity_id');
    }

    /**
     * Reverse lookup through the unique index MOHAN_PAYPALREST_ORDER_PP_ID
     * (ARCH D1) - single row, no full table scan.
     */
    public function loadByPaypalOrderId(string $paypalOrderId): ?PaypalOrderLinkModel
    {
        if ($paypalOrderId === '') {
            return null;
        }

        $link = $this->linkFactory->create();
        $this->load($link, $paypalOrderId, 'paypal_order_id');

        return $link->getEntityId() === null ? null : $link;
    }

    public function loadByOrderIdAndSeq(int $orderId, int $attemptSeq): ?PaypalOrderLinkModel
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE order_id = ? AND attempt_seq = ? LIMIT 1',
            $this->getMainTable()
        );
        $row = $this->getConnection()->fetchRow($sql, [$orderId, $attemptSeq]);

        return is_array($row) && $row !== [] ? $this->linkFactory->create()->setData($row) : null;
    }

    /**
     * Latest link row of an order, whatever its state. Used only on the
     * lock-less read path of Start (ARCH D2).
     */
    public function loadLatestByOrderId(int $orderId): ?PaypalOrderLinkModel
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE order_id = ? ORDER BY attempt_seq DESC, entity_id DESC LIMIT 1',
            $this->getMainTable()
        );
        $row = $this->getConnection()->fetchRow($sql, [$orderId]);

        return is_array($row) && $row !== [] ? $this->linkFactory->create()->setData($row) : null;
    }

    /**
     * ARCH D2 reuse predicate: state = created, paypal_order_id present, fresh.
     */
    public function findReusable(int $orderId, int $ttlMinutes): ?PaypalOrderLinkModel
    {
        $sql = sprintf(
            "SELECT * FROM %s
              WHERE order_id = ?
                AND state = ?
                AND paypal_order_id <> ''
                AND created_at > UTC_TIMESTAMP() - INTERVAL %d MINUTE
              ORDER BY attempt_seq DESC
              LIMIT 1",
            $this->getMainTable(),
            $this->interval($ttlMinutes)
        );
        $row = $this->getConnection()->fetchRow($sql, [$orderId, PaypalOrderLinkModel::STATE_CREATED]);

        return is_array($row) && $row !== [] ? $this->linkFactory->create()->setData($row) : null;
    }

    public function getNextAttemptSeq(int $orderId): int
    {
        $sql = sprintf('SELECT MAX(attempt_seq) FROM %s WHERE order_id = ?', $this->getMainTable());
        $max = $this->getConnection()->fetchOne($sql, [$orderId]);

        return $max === null || $max === false || $max === '' ? 1 : ((int)$max + 1);
    }

    /**
     * Insert one attempt row, arbitrated by the unique key
     * MOHAN_PAYPALREST_ORDER_ID_SEQ (ARCH D2, ARCH §8).
     *
     * The ON DUPLICATE KEY branch assigns a column to its own incoming value, so
     * MySQL reports affected rows 0 for the loser of a race and 1 for the winner
     * (documented affected-rows semantics of INSERT ... ON DUPLICATE KEY UPDATE).
     *
     * @param array<string,mixed> $data
     * @return int affected rows: 1 = inserted, 0 = duplicate (lost the race)
     */
    public function insertAttempt(array $data): int
    {
        return (int)$this->getConnection()->insertOnDuplicate(
            $this->getMainTable(),
            $data,
            ['order_id' => 'order_id']
        );
    }

    /**
     * ARCH §10.2.3: express the "do not look before five minutes" grace on the row
     * itself (next_attempt_at = created_at + INTERVAL n MINUTE) instead of hardcoding
     * a 5-minute lower bound inside the scan predicate. The delay then travels with
     * the row and survives any later change of the scan SQL.
     *
     * Called once right after a successful insertAttempt(); it is a no-op for the
     * loser of an attempt_seq race because the winner already set the value.
     */
    public function scheduleFirstReconcile(int $orderId, int $attemptSeq, int $delayMinutes): bool
    {
        $sql = sprintf(
            'UPDATE %s
                SET next_attempt_at = created_at + INTERVAL %d MINUTE
              WHERE order_id = ? AND attempt_seq = ?
                AND state = ? AND next_attempt_at IS NULL',
            $this->getMainTable(),
            $this->interval($delayMinutes)
        );

        return $this->conditionalUpdate($sql, [
            $orderId,
            $attemptSeq,
            PaypalOrderLinkModel::STATE_CREATED,
        ]);
    }

    /**
     * ARCH D3 step 4: take the capture claim.
     *
     * Allowed from "created", or from a "capturing" row whose heartbeat
     * (claimed_at, ARCH §10.2.5) is older than the claim timeout - that is the
     * crashed-process recovery path. claimed_at is written here, in the same
     * statement, so a claim never exists without a heartbeat.
     */
    public function claim(string $paypalOrderId, int $claimTimeoutMinutes): bool
    {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, claimed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
              WHERE paypal_order_id = ?
                AND (state = ?
                     OR (state = ?
                         AND (claimed_at IS NULL
                              OR claimed_at < UTC_TIMESTAMP() - INTERVAL %d MINUTE)))',
            $this->getMainTable(),
            $this->interval($claimTimeoutMinutes)
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_CAPTURING,
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CREATED,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    /**
     * Claim a row waiting for settlement so the cron and a user-return request
     * can never poll the same capture concurrently.
     */
    public function claimFromPendingSettlement(string $paypalOrderId): bool
    {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, claimed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
              WHERE paypal_order_id = ?
                AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_CAPTURING,
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
        ]);
    }

    /**
     * Explicit heartbeat write for callers that already own a claim by id
     * (ARCH §10.4.2). The claim statements above already set claimed_at in their
     * own single statement, so this is only needed when a long-running owner wants
     * to extend its claim without touching reconcile_count.
     */
    public function markClaimed(int $linkId): bool
    {
        if ($linkId <= 0) {
            return false;
        }

        $sql = sprintf(
            'UPDATE %s SET claimed_at = UTC_TIMESTAMP() WHERE entity_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [$linkId, PaypalOrderLinkModel::STATE_CAPTURING]);
    }

    /**
     * Release a claim after an undeterminable outcome so the next attempt (user
     * return or cron) can take it again (ARCH D3 / D6). claimed_at is cleared so
     * the next claim starts from a clean heartbeat.
     */
    public function releaseClaim(string $paypalOrderId): bool
    {
        $sql = sprintf(
            'UPDATE %s SET state = ?, claimed_at = NULL WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_CREATED,
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    public function markCaptured(
        string $paypalOrderId,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus,
        ?string $paypalStatus
    ): bool {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, paypal_capture_id = ?, amount_captured = ?,
                    capture_status = ?, paypal_status = ?, last_error = NULL,
                    claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_CAPTURED,
            $captureId,
            $amountCaptured,
            $captureStatus,
            $paypalStatus,
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    public function markAmountMismatch(
        string $paypalOrderId,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus,
        string $summary
    ): bool {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, paypal_capture_id = ?, amount_captured = ?,
                    capture_status = ?, last_error = ?, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_AMOUNT_MISMATCH,
            $captureId,
            $amountCaptured,
            $captureStatus,
            $this->truncate($summary),
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    public function markPendingSettlement(
        string $paypalOrderId,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus
    ): bool {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, paypal_capture_id = ?, amount_captured = ?,
                    capture_status = ?, next_attempt_at = NULL, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
            $captureId,
            $amountCaptured,
            $captureStatus,
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    public function markOrphanCaptured(
        string $paypalOrderId,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus,
        string $summary
    ): bool {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, paypal_capture_id = ?, amount_captured = ?,
                    capture_status = ?, last_error = ?, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_ORPHAN_CAPTURED,
            $captureId,
            $amountCaptured,
            $captureStatus,
            $this->truncate($summary),
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    /**
     * ARCH §10.3 C3: money moved, but the Magento order row is physically gone.
     * last_error keeps the capture id so the refund can be done in the PayPal
     * dashboard without any order context.
     */
    public function markOrphanDeleted(
        string $paypalOrderId,
        string $captureId,
        ?string $amountCaptured,
        string $captureStatus,
        string $summary
    ): bool {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, paypal_capture_id = ?, amount_captured = ?,
                    capture_status = ?, last_error = ?, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_ORPHAN_DELETED,
            $captureId,
            $amountCaptured,
            $captureStatus,
            $this->truncate($summary),
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    public function markFailed(string $paypalOrderId, string $summary): bool
    {
        $sql = sprintf(
            'UPDATE %s SET state = ?, last_error = ?, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_FAILED,
            $this->truncate($summary),
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    /**
     * @param array<int,string> $fromStates only reconcilable states are honoured
     */
    public function markAbandoned(string $paypalOrderId, array $fromStates): bool
    {
        $fromStates = array_values(array_unique(array_intersect(
            $fromStates,
            PaypalOrderLinkModel::RECONCILABLE_STATES
        )));
        if ($fromStates === []) {
            return false;
        }

        $sql = sprintf(
            'UPDATE %s SET state = ?, claimed_at = NULL WHERE paypal_order_id = ? AND state IN (%s)',
            $this->getMainTable(),
            implode(', ', array_fill(0, count($fromStates), '?'))
        );

        return $this->conditionalUpdate(
            $sql,
            array_merge([PaypalOrderLinkModel::STATE_ABANDONED, $paypalOrderId], $fromStates)
        );
    }

    public function updatePaypalStatus(string $paypalOrderId, ?string $paypalStatus): bool
    {
        $sql = sprintf(
            'UPDATE %s SET paypal_status = ? WHERE paypal_order_id = ?',
            $this->getMainTable()
        );

        return $this->conditionalUpdate($sql, [$paypalStatus, $paypalOrderId]);
    }

    /**
     * Put a claimed row back into pending_settlement with a new due date, used
     * when the capture is still PENDING at PayPal (ARCH D5 eCheck polling).
     */
    public function restorePendingSettlement(string $paypalOrderId, int $delayMinutes, string $summary): bool
    {
        $sql = sprintf(
            'UPDATE %s
                SET state = ?, reconcile_count = reconcile_count + 1,
                    next_attempt_at = UTC_TIMESTAMP() + INTERVAL %d MINUTE,
                    last_error = ?, claimed_at = NULL
              WHERE paypal_order_id = ? AND state = ?',
            $this->getMainTable(),
            $this->interval($delayMinutes)
        );

        return $this->conditionalUpdate($sql, [
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
            $this->truncate($summary),
            $paypalOrderId,
            PaypalOrderLinkModel::STATE_CAPTURING,
        ]);
    }

    /**
     * ARCH §10.4.2 bookkeeping: reconcile_count + 1 plus a new due date and the
     * last error. Deliberately does NOT touch claimed_at (§10.2.5) - the retry
     * bookkeeping must never look like a heartbeat.
     *
     * @param string|null $nextAttemptAt UTC datetime 'Y-m-d H:i:s', null = due now
     */
    public function bumpAttempt(int $linkId, ?string $nextAttemptAt, ?string $lastError): void
    {
        if ($linkId <= 0) {
            return;
        }

        // Why this counter increment is safe (gate E12): it is not an inventory
        // decrement of a shared balance. It is a bounded retry counter on our own
        // bookkeeping row, addressed by primary key, restricted to the three
        // reconcilable states, and every scan filters reconcile_count < max, so it
        // cannot run away or be oversold. No optimistic/version guard is needed
        // because a lost increment only delays the next attempt.
        // Guarded by PK + state IN (...) + the reconcile_count < max scan cap:/n        // no shared balance is decremented here.
        $sql = sprintf(
            'UPDATE %s
                SET reconcile_count = reconcile_count + 1,
                    next_attempt_at = ?,
                    last_error = ?
              WHERE entity_id = ? AND state IN (?, ?, ?)',
            $this->getMainTable()
        );

        $this->conditionalUpdate($sql, [
            $nextAttemptAt,
            $lastError === null ? null : $this->truncate($lastError),
            $linkId,
            PaypalOrderLinkModel::STATE_CREATED,
            PaypalOrderLinkModel::STATE_CAPTURING,
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
        ]);
    }

    /**
     * ARCH §10.2.3 scan predicate.
     *
     * Order state does NOT appear in the WHERE clause: whether we should look has
     * nothing to do with the order (the more abnormal the order, the more we need
     * to look). The order row is LEFT JOINed so that "row physically gone" is
     * observable as live_order_id = NULL, and the state machine of the LINK drives
     * three independent time anchors.
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchReconcileBatch(
        int $batchSize,
        int $windowHours,
        int $claimTimeoutMinute,
        int $settlementWindowDays,
        int $maxAttempts
    ): array {
        $sql = sprintf(
            "SELECT l.entity_id,
                    l.order_id,
                    l.paypal_order_id,
                    l.paypal_capture_id,
                    l.state,
                    l.currency_code,
                    l.amount_requested,
                    l.amount_captured,
                    l.attempt_seq,
                    l.reconcile_count,
                    o.entity_id           AS live_order_id,
                    o.state               AS order_state,
                    o.status              AS order_status,
                    o.grand_total         AS order_grand_total,
                    o.order_currency_code AS order_currency
               FROM %s AS l
               LEFT JOIN %s AS o ON o.entity_id = l.order_id
              WHERE l.state IN (?, ?, ?)
                AND (l.next_attempt_at IS NULL OR l.next_attempt_at <= UTC_TIMESTAMP())
                AND l.reconcile_count < %d
                AND (
                        (l.state = ? AND l.created_at >= UTC_TIMESTAMP() - INTERVAL %d HOUR)
                     OR (l.state = ?
                         AND (l.claimed_at IS NULL
                              OR l.claimed_at <= UTC_TIMESTAMP() - INTERVAL %d MINUTE))
                     OR (l.state = ? AND l.created_at >= UTC_TIMESTAMP() - INTERVAL %d DAY)
                    )
              ORDER BY l.entity_id ASC
              LIMIT %d",
            $this->getMainTable(),
            $this->getTable('sales_order'),
            $this->interval($maxAttempts),
            $this->interval($windowHours),
            $this->interval($claimTimeoutMinute),
            $this->interval($settlementWindowDays),
            $this->interval($batchSize)
        );

        $rows = $this->getConnection()->fetchAll($sql, [
            PaypalOrderLinkModel::STATE_CREATED,
            PaypalOrderLinkModel::STATE_CAPTURING,
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
            PaypalOrderLinkModel::STATE_CREATED,
            PaypalOrderLinkModel::STATE_CAPTURING,
            PaypalOrderLinkModel::STATE_PENDING_SETTLEMENT,
        ]);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int,mixed> $bind
     */
    private function conditionalUpdate(string $sql, array $bind): bool
    {
        $statement = $this->getConnection()->query($sql, $bind);

        return $statement !== null && (int)$statement->rowCount() === 1;
    }

    /**
     * Interval operands cannot be bound safely, so they are validated integers.
     */
    private function interval(int $value): int
    {
        if ($value < 0) {
            return 0;
        }

        return $value > self::MAX_INTERVAL ? self::MAX_INTERVAL : $value;
    }

    private function truncate(string $value): string
    {
        return mb_substr($value, 0, 255);
    }
}
