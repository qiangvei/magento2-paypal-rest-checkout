<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\StateException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;
use Psr\Log\LoggerInterface;

/**
 * ARCH D2: create-or-reuse orchestration for the PayPal order of a Magento order.
 *
 * This is the only place in the module that holds LockManagerInterface and the
 * only place that calls POST /v2/checkout/orders, so the future admin re-attempt
 * and the cron share one implementation.
 *
 * Reuse predicate (all three must hold):
 *   1. a link row for this order_id with state = "created",
 *   2. created_at newer than reuse_ttl_minutes,
 *   3. a non-empty paypal_order_id.
 * Otherwise a new PayPal order is created with attempt_seq = max(attempt_seq)+1.
 *
 * Concurrency: LockManagerInterface serialises the common case, and the unique
 * key MOHAN_PAYPALREST_ORDER_ID_SEQ is the hard guarantee. The loser of that race
 * falls back to the reuse read path (ARCH §8).
 *
 * Money (ARCH §10.1, Amendment 1): the order total is normalised exactly once by
 * AmountValidator::normalize() and that single string is used verbatim for the
 * PayPal payload AND the link row. There is no second formatting path and no
 * float anywhere in this class, so "what we sent" and "what we will capture"
 * cannot drift. A rounding that would move the amount by
 * one minor unit or more is a LocalizedException here - i.e. before the customer
 * leaves the site - never a post-hoc payment_review (ARCH §10.1.5).
 *
 * Failure signalling to the controller (ARCH D6): a 4xx from create-order proves
 * no funds can move, so it is raised as LocalizedException and Start may cancel
 * the order. Everything else (5xx, timeout, transport, our own write failure) is
 * raised as RuntimeException and the order must be kept.
 */
class PaypalOrderManager
{
    private const SANDBOX_CONFIG = 'mohan_paypalrest/api/sandbox';
    private const DEBUG_ENABLED_CONFIG = 'mohan_paypalrest/advanced/debug_enabled';
    private const TRANSFER_LINE_ITEMS_CONFIG = 'mohan_paypalrest/advanced/transfer_line_items';
    private const TRANSFER_SHIPPING_CONFIG = 'mohan_paypalrest/advanced/transfer_shipping';
    private const REUSE_TTL_CONFIG = 'mohan_paypalrest/advanced/reuse_ttl_minutes';

    private const DEFAULT_REUSE_TTL_MINUTES = 180;
    private const LOCK_TIMEOUT_SECONDS = 5;
    private const CREATE_ORDER_PATH = '/v2/checkout/orders';

    /**
     * ARCH §10.2.3: a fresh "created" row is not due before created_at + 5min, so
     * the reconciler never races the customer who is still on the PayPal page.
     */
    private const FIRST_RECONCILE_DELAY_MINUTES = 5;

    private bool $debugEnabled = false;

    public function __construct(
        private readonly Client $client,
        private readonly PaypalOrderLinkResource $linkResource,
        private readonly AmountValidator $amountValidator,
        private readonly LockManagerInterface $lockManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly UrlInterface $urlBuilder,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Returns the PayPal checkout URL the browser has to be sent to.
     *
     * @throws StateException     Temporary: the same order is being prepared elsewhere (keep the order).
     * @throws LocalizedException  The amount is not representable in its currency, or PayPal
     *                             definitively rejected the request (no funds moved).
     * @throws \RuntimeException   Outcome undeterminable or local write failed (keep the order).
     */
    public function getRedirectUrl(Order $order): string
    {
        $orderId = (int)$order->getEntityId();
        if ($orderId <= 0) {
            throw new \RuntimeException('PaypalRest: cannot start PayPal for an order without an id.');
        }

        $this->debugEnabled = (bool)$this->scopeConfig->getValue(
            self::DEBUG_ENABLED_CONFIG,
            ScopeInterface::SCOPE_STORE
        );

        $reusable = $this->linkResource->findReusable($orderId, $this->reuseTtlMinutes());
        if ($reusable !== null) {
            $this->debugLog('Reusing existing PayPal order', [
                'order_id' => $orderId,
                'attempt_seq' => $reusable->getAttemptSeq(),
                'paypal_id' => $reusable->getPaypalOrderId(),
            ]);
            $this->syncAdditionalInformation($order, $reusable->getPaypalOrderId());

            return $this->buildPaypalUrl($reusable->getPaypalOrderId());
        }

        $lockName = 'mohan_paypalrest_start_' . $orderId;
        $locked = $this->lockManager->lock($lockName, self::LOCK_TIMEOUT_SECONDS);

        try {
            if (!$locked) {
                // ARCH D2: read-only reuse path, no retry loop.
                $latest = $this->linkResource->loadLatestByOrderId($orderId);
                if ($latest !== null
                    && $latest->getState() === PaypalOrderLink::STATE_CREATED
                    && $latest->getPaypalOrderId() !== ''
                ) {
                    $this->debugLog('Lock not acquired, reusing latest created order', [
                        'order_id' => $orderId,
                        'paypal_id' => $latest->getPaypalOrderId(),
                    ]);
                    $this->syncAdditionalInformation($order, $latest->getPaypalOrderId());

                    return $this->buildPaypalUrl($latest->getPaypalOrderId());
                }

                // Temporary condition, not a rejection: StateException tells
                // Start that the order must be kept.
                throw new StateException(
                    __('Your payment is being prepared. Please try again in a moment.')
                );
            }

            // Re-check under the lock: a concurrent request may have just created one.
            $reusable = $this->linkResource->findReusable($orderId, $this->reuseTtlMinutes());
            if ($reusable !== null) {
                $this->syncAdditionalInformation($order, $reusable->getPaypalOrderId());

                return $this->buildPaypalUrl($reusable->getPaypalOrderId());
            }

            return $this->createOrder($order);
        } finally {
            if ($locked) {
                $this->lockManager->unlock($lockName);
            }
        }
    }

    private function createOrder(Order $order): string
    {
        $orderId = (int)$order->getEntityId();
        $incrementId = (string)$order->getIncrementId();
        $attemptSeq = $this->linkResource->getNextAttemptSeq($orderId);
        $currencyCode = (string)$order->getOrderCurrencyCode();

        // ARCH §10.1 segment 1 - the send boundary. Throws LocalizedException when
        // the grand total cannot be represented in its currency without changing
        // it by a minor unit: that must stop here, before any PayPal call.
        $normalized = $this->amountValidator->normalize((string)$order->getGrandTotal(), $currencyCode);
        $amountRequested = $normalized['value'];

        try {
            $token = $this->client->getAccessToken();
        } catch (\Throwable $e) {
            // Credentials missing or PayPal unreachable: no funds can have moved.
            throw new \RuntimeException('PaypalRest: cannot obtain a PayPal access token. ' . $e->getMessage(), 0, $e);
        }

        $payload = $this->buildCreateOrderPayload($order, $amountRequested);
        $this->debugLog('PayPal create-order request', [
            'order_id' => $incrementId,
            'attempt_seq' => $attemptSeq,
            'invoice_id' => $payload['purchase_units'][0]['invoice_id'] ?? '',
            'custom_id' => $payload['purchase_units'][0]['custom_id'] ?? '',
            'amount' => $this->amountValidator->describe($amountRequested, $currencyCode),
            'item_count' => count($payload['purchase_units'][0]['items'] ?? []),
            'has_breakdown' => isset($payload['purchase_units'][0]['amount']['breakdown']) ? 1 : 0,
            'has_shipping' => isset($payload['purchase_units'][0]['shipping']) ? 1 : 0,
            'pref' => $payload['application_context']['shipping_preference'] ?? '',
        ]);

        try {
            [$status, $body] = $this->client->postJsonRaw(self::CREATE_ORDER_PATH, $token, $payload);
        } catch (\Throwable $e) {
            throw new \RuntimeException('PaypalRest: create-order transport failure. ' . $e->getMessage(), 0, $e);
        }

        $paypalOrderId = (string)($body['id'] ?? '');

        if ($status < 200 || $status >= 300) {
            $issue = strtoupper(trim((string)($body['details'][0]['issue'] ?? ($body['name'] ?? ''))));
            $this->logger->error(sprintf(
                'PaypalRest create-order rejected for order #%s: HTTP %d %s',
                $incrementId,
                $status,
                $issue
            ));

            if ($status >= 400 && $status < 500) {
                // ARCH D6: a create-order 4xx proves that no funds moved.
                if ($issue === 'DUPLICATE_INVOICE_ID') {
                    $this->logger->error(sprintf(
                        'PaypalRest create-order hit DUPLICATE_INVOICE_ID for order #%s (attempt %d). '
                        . 'No funds moved; the buyer must not submit a second payment.',
                        $incrementId,
                        $attemptSeq
                    ));
                    throw new LocalizedException(
                        __('This order has already been submitted to PayPal. Do not pay again; please contact the store if you need assistance.')
                    );
                }
                throw new LocalizedException(
                    __('PayPal rejected this payment request. Please try again or choose a different payment method.')
                );
            }

            throw new \RuntimeException(sprintf(
                'PaypalRest: PayPal create-order failed with HTTP %d.',
                $status
            ));
        }

        if ($paypalOrderId === '') {
            throw new \RuntimeException('PayPal did not return an order ID.');
        }

        $this->debugLog('PayPal create-order response', [
            'order_id' => $incrementId,
            'http_status' => $status,
            'paypal_id' => $paypalOrderId,
        ]);

        $affected = $this->linkResource->insertAttempt([
            'order_id' => $orderId,
            'store_id' => (int)$order->getStoreId(),
            'paypal_order_id' => $paypalOrderId,
            'intent' => PaypalOrderLink::INTENT_CAPTURE,
            'state' => PaypalOrderLink::STATE_CREATED,
            'currency_code' => $currencyCode,
            // The exact string that went into the PayPal payload above.
            'amount_requested' => $amountRequested,
            // ARCH §10.1.3: amount_requested - grand_total, in 1e-4 units.
            'rounding_delta' => (int)$normalized['delta_scaled'],
            'attempt_seq' => $attemptSeq,
            'reconcile_count' => 0,
        ]);

        if ($affected === 0) {
            // Lost the (order_id, attempt_seq) race: the winner's PayPal order is
            // the valid one, ours is an orphan that can never be captured.
            $winner = $this->linkResource->loadByOrderIdAndSeq($orderId, $attemptSeq);
            if ($winner === null || $winner->getPaypalOrderId() === '') {
                throw new \RuntimeException('PaypalRest: could not persist the PayPal order link row.');
            }

            $this->logger->warning(sprintf(
                'PaypalRest lost the attempt_seq race for order #%s (attempt %d); '
                . 'reusing PayPal order %s and discarding %s.',
                $incrementId,
                $attemptSeq,
                $winner->getPaypalOrderId(),
                $paypalOrderId
            ));
            $this->syncAdditionalInformation($order, $winner->getPaypalOrderId());

            return $this->buildPaypalUrl($winner->getPaypalOrderId());
        }

        // ARCH §10.2.3: express the grace period on the row itself
        // (next_attempt_at = created_at + 5min) instead of hardcoding it in the
        // scan predicate, so the value travels with the row.
        $this->linkResource->scheduleFirstReconcile($orderId, $attemptSeq, self::FIRST_RECONCILE_DELAY_MINUTES);

        $this->syncAdditionalInformation($order, $paypalOrderId);

        return $this->buildPaypalUrl($paypalOrderId);
    }

    /**
     * ARCH D1 compatibility write. Non-blocking: the link table is the ledger for
     * reverse lookup, additional_information only feeds PaymentMethod::capture()
     * and refund() in the admin.
     */
    private function syncAdditionalInformation(Order $order, string $paypalOrderId): void
    {
        try {
            $payment = $order->getPayment();
            if ($payment === null) {
                return;
            }
            if ((string)$payment->getAdditionalInformation('paypal_order_id') === $paypalOrderId) {
                return;
            }
            $payment->setAdditionalInformation('paypal_order_id', $paypalOrderId);
            $this->orderRepository->save($order);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'PaypalRest could not mirror paypal_order_id into additional_information for order #%s: %s',
                (string)$order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }

    private function buildPaypalUrl(string $paypalOrderId): string
    {
        $sandbox = (bool)$this->scopeConfig->getValue(self::SANDBOX_CONFIG, ScopeInterface::SCOPE_STORE);

        return sprintf(
            'https://www.%spaypal.com/checkoutnow?token=%s&useraction=commit',
            $sandbox ? 'sandbox.' : '',
            urlencode($paypalOrderId)
        );
    }

    /**
     * @param string $amountRequested already normalised for its currency
     * @return array<string,mixed>
     */
    private function buildCreateOrderPayload(Order $order, string $amountRequested): array
    {
        $currencyCode = (string)$order->getOrderCurrencyCode();
        $incrementId = (string)$order->getIncrementId();

        $purchaseUnit = [
            'reference_id' => $incrementId,
            // Match Magento core PayPal (INVNUM): the buyer sees the plain
            // Magento increment id in PayPal. attempt_seq stays local to our
            // link table; it must never be sent as part of the order number.
            'invoice_id' => $incrementId,
            'custom_id' => $incrementId,
            'amount' => [
                'currency_code' => $currencyCode,
                'value' => $amountRequested,
            ],
        ];

        if ((bool)$this->scopeConfig->getValue(self::TRANSFER_LINE_ITEMS_CONFIG, ScopeInterface::SCOPE_STORE)) {
            $lineItems = $this->buildLineItems($order, $currencyCode, $amountRequested);
            if ($lineItems !== null) {
                $purchaseUnit['amount']['breakdown'] = $lineItems['breakdown'];
                $purchaseUnit['items'] = $lineItems['items'];
            }
        }

        $shippingPreference = 'NO_SHIPPING';
        if ((bool)$this->scopeConfig->getValue(self::TRANSFER_SHIPPING_CONFIG, ScopeInterface::SCOPE_STORE)) {
            $shipping = $this->buildShipping($order);
            if ($shipping !== null) {
                $purchaseUnit['shipping'] = $shipping;
                $shippingPreference = 'SET_PROVIDED_ADDRESS';
            }
        }

        return [
            'intent' => PaypalOrderLink::INTENT_CAPTURE,
            'purchase_units' => [$purchaseUnit],
            'application_context' => [
                'return_url' => $this->urlBuilder->getUrl('mohanpaypalrest/express/returnaction'),
                'cancel_url' => $this->urlBuilder->getUrl('mohanpaypalrest/express/cancel'),
                'user_action' => 'PAY_NOW',
                'shipping_preference' => $shippingPreference,
            ],
        ];
    }

    /**
     * Builds PayPal items[] and amount.breakdown at the internal scale (1e-4).
     *
     * ARCH §10.4.2: the equality is checked at scale = 4, not in cents. In a
     * three-decimal currency (KWD) a cents comparison can never be satisfied, so
     * transfer_line_items would silently do nothing forever.
     *
     * Returns null when the PayPal amount equation cannot be satisfied; the
     * caller then keeps the amount-only payload.
     *
     * @return array{items: array<int,array<string,mixed>>, breakdown: array<string,array<string,string>>}|null
     */
    private function buildLineItems(Order $order, string $currencyCode, string $amountRequested): ?array
    {
        $grandScaled = $this->amountValidator->toScaledInt($amountRequested);
        if ($grandScaled === null) {
            return null;
        }

        $items = [];
        $itemTotalScaled = 0;

        foreach ($order->getAllVisibleItems() as $item) {
            $qty = (float)$item->getQtyOrdered();
            if ($qty <= 0) {
                continue;
            }
            $quantity = (int)ceil($qty);
            $unitScaled = $this->scaledAmount($item->getPrice());
            if ($unitScaled === null) {
                $this->debugLog('Line items skipped: unparsable unit price', [
                    'order_id' => (string)$order->getIncrementId(),
                    'sku' => (string)$item->getSku(),
                ]);

                return null;
            }

            $name = trim((string)$item->getName());
            if ($name === '') {
                $name = trim((string)$item->getSku());
            }
            if ($name === '') {
                $name = 'Item';
            }

            $items[] = [
                'name' => mb_substr($name, 0, 127),
                'sku' => mb_substr(trim((string)$item->getSku()), 0, 127),
                'unit_amount' => $this->money($unitScaled, $currencyCode),
                'quantity' => (string)$quantity,
                'category' => 'PHYSICAL_GOODS',
            ];
            $itemTotalScaled += $unitScaled * $quantity;
        }

        if ($items === []) {
            $this->debugLog('Line items skipped: no visible items', [
                'order_id' => (string)$order->getIncrementId(),
            ]);

            return null;
        }

        $shippingScaled = $this->scaledAmount($order->getShippingAmount());
        $taxScaled = $this->scaledAmount($order->getTaxAmount());
        $discountScaled = $this->scaledAmount($order->getDiscountAmount());
        if ($shippingScaled === null || $taxScaled === null || $discountScaled === null) {
            $this->debugLog('Line items skipped: unparsable total component', [
                'order_id' => (string)$order->getIncrementId(),
            ]);

            return null;
        }

        // Magento stores order discount_amount as a negative number; PayPal
        // breakdown.discount is the positive amount to subtract.
        $discountScaled = abs($discountScaled);

        // item_total + shipping + tax_total - discount must equal grand_total,
        // both sides at scale 1e-4.
        $sumScaled = $itemTotalScaled + $shippingScaled + $taxScaled - $discountScaled;

        if ($sumScaled !== $grandScaled) {
            $this->debugLog('Line items skipped: amount mismatch', [
                'order_id' => (string)$order->getIncrementId(),
                'computed_scaled' => $sumScaled,
                'expected_scaled' => $grandScaled,
            ]);

            return null;
        }

        return [
            'items' => $items,
            'breakdown' => [
                'item_total' => $this->money($itemTotalScaled, $currencyCode),
                'shipping' => $this->money($shippingScaled, $currencyCode),
                'tax_total' => $this->money($taxScaled, $currencyCode),
                'discount' => $this->money($discountScaled, $currencyCode),
            ],
        ];
    }

    /**
     * Builds the PayPal shipping object from the order's shipping address.
     * Returns null (=> NO_SHIPPING) if any required data is missing or invalid.
     *
     * @return array<string,mixed>|null
     */
    private function buildShipping(Order $order): ?array
    {
        $orderId = (string)$order->getIncrementId();
        $address = $order->getShippingAddress();

        if ($address === null) {
            $this->debugLog('Shipping skipped: missing shipping address', [
                'order_id' => $orderId,
                'missing' => 'shipping_address',
            ]);

            return null;
        }

        $countryCode = strtoupper(trim((string)$address->getCountryId()));
        if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
            $this->debugLog('Shipping skipped: invalid country code', [
                'order_id' => $orderId,
                'missing' => 'country_code',
            ]);

            return null;
        }

        $street = $address->getStreet();
        $street = is_array($street) ? $street : [];
        $line1 = trim((string)($street[0] ?? ''));
        $line2 = trim((string)($street[1] ?? ''));
        $city = trim((string)$address->getCity());
        $post = trim((string)$address->getPostcode());
        $region = trim((string)$address->getRegionCode());
        if ($region === '') {
            $region = trim((string)$address->getRegion());
        }
        $fullName = trim(trim((string)$address->getFirstname()) . ' ' . trim((string)$address->getLastname()));

        $missing = [];
        if ($fullName === '') {
            $missing[] = 'full_name';
        }
        if ($line1 === '') {
            $missing[] = 'address_line_1';
        }
        if ($city === '') {
            $missing[] = 'admin_area_2';
        }
        if ($post === '') {
            $missing[] = 'postal_code';
        }
        if ($missing !== []) {
            $this->debugLog('Shipping skipped: missing address fields', [
                'order_id' => $orderId,
                'missing' => implode(',', $missing),
            ]);

            return null;
        }

        $addressData = ['address_line_1' => mb_substr($line1, 0, 300)];
        if ($line2 !== '') {
            $addressData['address_line_2'] = mb_substr($line2, 0, 300);
        }
        $addressData['admin_area_2'] = mb_substr($city, 0, 120);
        if ($region !== '') {
            $addressData['admin_area_1'] = mb_substr($region, 0, 300);
        }
        $addressData['postal_code'] = mb_substr($post, 0, 60);
        $addressData['country_code'] = $countryCode;

        return [
            'name' => ['full_name' => $fullName],
            'address' => $addressData,
            'type' => 'SHIPPING',
        ];
    }

    private function reuseTtlMinutes(): int
    {
        $value = (int)$this->scopeConfig->getValue(self::REUSE_TTL_CONFIG, ScopeInterface::SCOPE_STORE);

        return $value > 0 ? $value : self::DEFAULT_REUSE_TTL_MINUTES;
    }

    /**
     * Magento total attributes are decimal strings and may be negative (discount).
     * AmountValidator::toScaledInt() deliberately rejects a sign, so the sign is
     * split off here instead of weakening that guard.
     *
     * @param mixed $value
     */
    private function scaledAmount($value): ?int
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            // Magento returns null for "this component does not exist".
            return 0;
        }

        $negative = str_starts_with($raw, '-');
        $scaled = $this->amountValidator->toScaledInt(ltrim($raw, '+-'));
        if ($scaled === null) {
            return null;
        }

        return $negative ? -$scaled : $scaled;
    }

    /**
     * @return array{currency_code:string, value:string}
     */
    private function money(int $scaled, string $currencyCode): array
    {
        return [
            'currency_code' => $currencyCode,
            'value' => $this->amountValidator->formatScaled($scaled, $currencyCode),
        ];
    }

    /**
     * Writes to the module's dedicated log only when the debug switch is on.
     * Context values are limited to ids, amounts, http status and field names.
     *
     * @param array<string,mixed> $context
     */
    private function debugLog(string $message, array $context = []): void
    {
        if (!$this->debugEnabled) {
            return;
        }
        $this->logger->debug($message, $context);
    }
}
