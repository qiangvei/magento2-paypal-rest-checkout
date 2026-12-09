<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

/**
 * Immutable outcome of one CaptureService operation.
 *
 * ARCH §5.1 declares "captureOnce(...): CaptureResult" but does not allocate a
 * file for the type; this class is that type. It carries the decision so that
 * controllers stay thin (ARCH D7): the controller only picks a redirect target
 * and a customer-facing message, it never inspects PayPal payloads or writes
 * order state.
 */
class CaptureResult
{
    /** Money captured, amount and currency matched, invoice and transaction written. */
    public const OUTCOME_CAPTURED = 'captured';

    /** Link was already in a captured terminal state: no PayPal call was made. */
    public const OUTCOME_ALREADY_CAPTURED = 'already_captured';

    /** Another process holds the claim. Nothing was retried, nothing was called. */
    public const OUTCOME_IN_PROGRESS = 'in_progress';

    /** Captured, but amount or currency differs. Order parked in payment_review. */
    public const OUTCOME_AMOUNT_MISMATCH = 'amount_mismatch';

    /** Captured but not settled (eCheck). Order parked in payment_review. */
    public const OUTCOME_PENDING_SETTLEMENT = 'pending_settlement';

    /** Captured on an order that is already canceled/closed. Manual refund. */
    public const OUTCOME_ORPHAN_CAPTURED = 'orphan_captured';

    /**
     * Captured, but the Magento order row is physically gone (ARCH §10.3).
     * A credit memo is impossible: refund in the PayPal dashboard with the
     * capture id, which is kept on the link row.
     */
    public const OUTCOME_ORPHAN_DELETED = 'orphan_deleted';

    /** Determinate failure, order was canceled and the quote restored. */
    public const OUTCOME_FAILED_CANCELLED = 'failed_cancelled';

    /** Determinate failure, order kept: the payer must retry with another funding source. */
    public const OUTCOME_FAILED_RETRY_OTHER = 'failed_retry_other';

    /** PayPal says the order can never be paid (voided, expired, unknown id). */
    public const OUTCOME_ABANDONED = 'abandoned';

    /** No link row for this token: not one of our orders. */
    public const OUTCOME_NOT_FOUND = 'not_found';

    /** Undeterminable (5xx, timeout, malformed body, our own DB error). Order kept. */
    public const OUTCOME_INDETERMINATE = 'indeterminate';

    /** Outcomes where money is (or will be) collected and the customer may see the order. */
    private const SUCCESS_FAMILY = [
        self::OUTCOME_CAPTURED,
        self::OUTCOME_ALREADY_CAPTURED,
        self::OUTCOME_IN_PROGRESS,
        self::OUTCOME_AMOUNT_MISMATCH,
        self::OUTCOME_PENDING_SETTLEMENT,
        self::OUTCOME_ORPHAN_CAPTURED,
        self::OUTCOME_ORPHAN_DELETED,
        self::OUTCOME_INDETERMINATE,
    ];

    private function __construct(
        private readonly string $outcome,
        private readonly string $paypalOrderId,
        private readonly ?int $orderId = null,
        private readonly ?string $incrementId = null,
        private readonly ?string $captureId = null,
        private readonly string $summary = ''
    ) {
    }

    public static function captured(
        string $paypalOrderId,
        ?int $orderId,
        ?string $incrementId,
        ?string $captureId,
        string $summary = ''
    ): self {
        return new self(self::OUTCOME_CAPTURED, $paypalOrderId, $orderId, $incrementId, $captureId, $summary);
    }

    public static function alreadyCaptured(string $paypalOrderId, ?int $orderId, ?string $incrementId, ?string $captureId): self
    {
        return new self(self::OUTCOME_ALREADY_CAPTURED, $paypalOrderId, $orderId, $incrementId, $captureId);
    }

    public static function inProgress(string $paypalOrderId, ?int $orderId, ?string $incrementId): self
    {
        return new self(self::OUTCOME_IN_PROGRESS, $paypalOrderId, $orderId, $incrementId);
    }

    public static function amountMismatch(
        string $paypalOrderId,
        ?int $orderId,
        ?string $incrementId,
        ?string $captureId,
        string $summary
    ): self {
        return new self(self::OUTCOME_AMOUNT_MISMATCH, $paypalOrderId, $orderId, $incrementId, $captureId, $summary);
    }

    public static function pendingSettlement(
        string $paypalOrderId,
        ?int $orderId,
        ?string $incrementId,
        ?string $captureId
    ): self {
        return new self(self::OUTCOME_PENDING_SETTLEMENT, $paypalOrderId, $orderId, $incrementId, $captureId);
    }

    public static function orphanCaptured(
        string $paypalOrderId,
        ?int $orderId,
        ?string $incrementId,
        ?string $captureId,
        string $summary
    ): self {
        return new self(self::OUTCOME_ORPHAN_CAPTURED, $paypalOrderId, $orderId, $incrementId, $captureId, $summary);
    }

    public static function orphanDeleted(
        string $paypalOrderId,
        ?int $orderId,
        ?string $incrementId,
        ?string $captureId,
        string $summary
    ): self {
        return new self(self::OUTCOME_ORPHAN_DELETED, $paypalOrderId, $orderId, $incrementId, $captureId, $summary);
    }

    public static function failedCancelled(string $paypalOrderId, ?int $orderId, ?string $incrementId, string $summary): self
    {
        return new self(self::OUTCOME_FAILED_CANCELLED, $paypalOrderId, $orderId, $incrementId, null, $summary);
    }

    public static function failedRetryOther(string $paypalOrderId, ?int $orderId, ?string $incrementId, string $summary): self
    {
        return new self(self::OUTCOME_FAILED_RETRY_OTHER, $paypalOrderId, $orderId, $incrementId, null, $summary);
    }

    public static function abandoned(string $paypalOrderId, ?int $orderId, ?string $incrementId, string $summary = ''): self
    {
        return new self(self::OUTCOME_ABANDONED, $paypalOrderId, $orderId, $incrementId, null, $summary);
    }

    public static function notFound(string $paypalOrderId): self
    {
        return new self(self::OUTCOME_NOT_FOUND, $paypalOrderId);
    }

    public static function indeterminate(string $paypalOrderId, ?int $orderId, ?string $incrementId, string $summary): self
    {
        return new self(self::OUTCOME_INDETERMINATE, $paypalOrderId, $orderId, $incrementId, null, $summary);
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function getPaypalOrderId(): string
    {
        return $this->paypalOrderId;
    }

    public function getOrderId(): ?int
    {
        return $this->orderId;
    }

    public function getIncrementId(): ?string
    {
        return $this->incrementId;
    }

    public function getCaptureId(): ?string
    {
        return $this->captureId;
    }

    /**
     * Log-safe one-liner: issue codes, amounts and ids only.
     */
    public function getSummary(): string
    {
        return $this->summary;
    }

    /**
     * True when the order exists and the customer may be sent to the success page.
     */
    public function isSuccessFamily(): bool
    {
        return in_array($this->outcome, self::SUCCESS_FAMILY, true);
    }

    public function isCaptured(): bool
    {
        return $this->outcome === self::OUTCOME_CAPTURED;
    }
}
