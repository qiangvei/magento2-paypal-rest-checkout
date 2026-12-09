<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\Model\AbstractModel;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;

/**
 * Link row between one PayPal Orders v2 order and one Magento sales_order row.
 *
 * This row is the only authoritative reverse lookup index for
 * paypal_order_id -> Magento order (ARCH D1) and the only carrier of the
 * capture claim state machine (ARCH D3). It is not a financial ledger:
 * sales_payment_transaction stays the ledger for money that already moved.
 *
 * All state transitions are performed through
 * Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink with conditional
 * UPDATE statements; this model is the typed read/write carrier.
 */
class PaypalOrderLink extends AbstractModel
{
    public const STATE_CREATED            = 'created';
    public const STATE_CAPTURING          = 'capturing';
    public const STATE_CAPTURED           = 'captured';
    public const STATE_AMOUNT_MISMATCH    = 'amount_mismatch';
    public const STATE_PENDING_SETTLEMENT = 'pending_settlement';
    public const STATE_ORPHAN_CAPTURED    = 'orphan_captured';
    public const STATE_ORPHAN_DELETED     = 'orphan_deleted';
    public const STATE_FAILED             = 'failed';
    public const STATE_ABANDONED          = 'abandoned';

    public const INTENT_CAPTURE = 'CAPTURE';

    /** States the reconciler may still advance (ARCH D5 scan predicate). */
    public const RECONCILABLE_STATES = [
        self::STATE_CREATED,
        self::STATE_CAPTURING,
        self::STATE_PENDING_SETTLEMENT,
    ];

    /**
     * States no automated code may leave again (ARCH §4.1 + §10.3).
     * orphan_captured : the order exists but is canceled/closed -> credit memo.
     * orphan_deleted  : the order row is physically gone -> refund in the PayPal
     *                   dashboard with the capture id; a credit memo is impossible.
     */
    public const TERMINAL_STATES = [
        self::STATE_CAPTURED,
        self::STATE_AMOUNT_MISMATCH,
        self::STATE_ORPHAN_CAPTURED,
        self::STATE_ORPHAN_DELETED,
        self::STATE_FAILED,
        self::STATE_ABANDONED,
    ];

    protected function _construct(): void
    {
        $this->_init(PaypalOrderLinkResource::class);
    }

    public function getEntityId(): ?int
    {
        $value = $this->getData('entity_id');

        return $value === null ? null : (int)$value;
    }

    public function getOrderId(): int
    {
        return (int)$this->getData('order_id');
    }

    public function setOrderId(int $orderId): self
    {
        return $this->setData('order_id', $orderId);
    }

    public function getStoreId(): ?int
    {
        $value = $this->getData('store_id');

        return $value === null ? null : (int)$value;
    }

    public function setStoreId(?int $storeId): self
    {
        return $this->setData('store_id', $storeId);
    }

    public function getPaypalOrderId(): string
    {
        return (string)$this->getData('paypal_order_id');
    }

    public function setPaypalOrderId(string $paypalOrderId): self
    {
        return $this->setData('paypal_order_id', $paypalOrderId);
    }

    public function getPaypalCaptureId(): ?string
    {
        $value = $this->getData('paypal_capture_id');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setPaypalCaptureId(?string $paypalCaptureId): self
    {
        return $this->setData('paypal_capture_id', $paypalCaptureId);
    }

    public function getIntent(): string
    {
        return (string)$this->getData('intent');
    }

    public function setIntent(string $intent): self
    {
        return $this->setData('intent', $intent);
    }

    public function getState(): string
    {
        return (string)$this->getData('state');
    }

    public function setState(string $state): self
    {
        return $this->setData('state', $state);
    }

    public function isTerminal(): bool
    {
        return in_array($this->getState(), self::TERMINAL_STATES, true);
    }

    public function isCaptured(): bool
    {
        return $this->getState() === self::STATE_CAPTURED;
    }

    public function getPaypalStatus(): ?string
    {
        $value = $this->getData('paypal_status');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setPaypalStatus(?string $paypalStatus): self
    {
        return $this->setData('paypal_status', $paypalStatus);
    }

    public function getCaptureStatus(): ?string
    {
        $value = $this->getData('capture_status');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setCaptureStatus(?string $captureStatus): self
    {
        return $this->setData('capture_status', $captureStatus);
    }

    public function getCurrencyCode(): string
    {
        return (string)$this->getData('currency_code');
    }

    public function setCurrencyCode(string $currencyCode): self
    {
        return $this->setData('currency_code', $currencyCode);
    }

    public function getAmountRequested(): string
    {
        return (string)$this->getData('amount_requested');
    }

    public function setAmountRequested(string $amountRequested): self
    {
        return $this->setData('amount_requested', $amountRequested);
    }

    public function getAmountCaptured(): ?string
    {
        $value = $this->getData('amount_captured');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setAmountCaptured(?string $amountCaptured): self
    {
        return $this->setData('amount_captured', $amountCaptured);
    }

    public function getAttemptSeq(): int
    {
        return (int)$this->getData('attempt_seq');
    }

    public function setAttemptSeq(int $attemptSeq): self
    {
        return $this->setData('attempt_seq', $attemptSeq);
    }

    public function getReconcileCount(): int
    {
        return (int)$this->getData('reconcile_count');
    }

    public function setReconcileCount(int $reconcileCount): self
    {
        return $this->setData('reconcile_count', $reconcileCount);
    }

    public function getNextAttemptAt(): ?string
    {
        $value = $this->getData('next_attempt_at');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setNextAttemptAt(?string $nextAttemptAt): self
    {
        return $this->setData('next_attempt_at', $nextAttemptAt);
    }

    public function getLastError(): ?string
    {
        $value = $this->getData('last_error');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setLastError(?string $lastError): self
    {
        return $this->setData('last_error', $lastError);
    }

    public function getRoundingDelta(): int
    {
        return (int)$this->getData('rounding_delta');
    }

    public function setRoundingDelta(int $roundingDelta): self
    {
        return $this->setData('rounding_delta', $roundingDelta);
    }

    public function getClaimedAt(): ?string
    {
        $value = $this->getData('claimed_at');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function setClaimedAt(?string $claimedAt): self
    {
        return $this->setData('claimed_at', $claimedAt);
    }

    public function getCreatedAt(): ?string
    {
        $value = $this->getData('created_at');

        return $value === null || $value === '' ? null : (string)$value;
    }

    public function getUpdatedAt(): ?string
    {
        $value = $this->getData('updated_at');

        return $value === null || $value === '' ? null : (string)$value;
    }
}
