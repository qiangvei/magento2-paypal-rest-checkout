<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Controller\Express;

use Magento\Sales\Model\Order;
use Mohan\PaypalRest\Model\Client;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class Start implements HttpGetActionInterface
{
    private const SANDBOX_CONFIG = 'mohan_paypalrest/api/sandbox';
    private const DEBUG_ENABLED_CONFIG = 'mohan_paypalrest/advanced/debug_enabled';
    private const TRANSFER_LINE_ITEMS_CONFIG = 'mohan_paypalrest/advanced/transfer_line_items';
    private const TRANSFER_SHIPPING_CONFIG = 'mohan_paypalrest/advanced/transfer_shipping';

    private bool $debugEnabled = false;

    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly Client $client,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly UrlInterface $urlBuilder,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderManagementInterface $orderManagement,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger,
        private readonly LoggerInterface $debugLogger
    ) {}

    public function execute()
    {
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order->getId()) {
            return $this->redirectFactory->create()->setPath('checkout/cart');
        }

        try {
            $this->debugEnabled = (bool)$this->scopeConfig->getValue(
                self::DEBUG_ENABLED_CONFIG,
                ScopeInterface::SCOPE_STORE
            );
            $token   = $this->client->getAccessToken();
            $sandbox = (bool)$this->scopeConfig->getValue(self::SANDBOX_CONFIG, ScopeInterface::SCOPE_STORE);

            $currencyCode = (string)$order->getOrderCurrencyCode();
            $grandTotal   = (float)$order->getGrandTotal();

            $purchaseUnit = [
                'reference_id' => $order->getIncrementId(),
                'invoice_id'   => $order->getIncrementId(),
                'amount'       => [
                    'currency_code' => $currencyCode,
                    'value'         => number_format($grandTotal, 2, '.', ''),
                ],
            ];

            if ((bool)$this->scopeConfig->getValue(self::TRANSFER_LINE_ITEMS_CONFIG, ScopeInterface::SCOPE_STORE)) {
                $lineItems = $this->buildLineItems($order, $currencyCode, $grandTotal);
                if ($lineItems !== null) {
                    $purchaseUnit['amount']['breakdown'] = $lineItems['breakdown'];
                    $purchaseUnit['items'] = $lineItems['items'];
                    $purchaseUnit['amount']['value'] = self::formatCents(self::toCents($grandTotal));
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

            $payload = [
                'intent'              => 'CAPTURE',
                'purchase_units'      => [$purchaseUnit],
                'application_context' => [
                    'return_url'          => $this->urlBuilder->getUrl('mohanpaypalrest/express/returnaction'),
                    'cancel_url'          => $this->urlBuilder->getUrl('mohanpaypalrest/express/cancel'),
                    'user_action'         => 'PAY_NOW',
                    'shipping_preference' => $shippingPreference,
                ],
            ];

            $this->debugLog('PayPal create-order request', [
                'order_id'            => (string)$order->getIncrementId(),
                'item_count'          => count($purchaseUnit['items'] ?? []),
                'has_breakdown'       => isset($purchaseUnit['amount']['breakdown']) ? 1 : 0,
                'has_shipping'        => isset($purchaseUnit['shipping']) ? 1 : 0,
                'pref'                => $shippingPreference,
            ]);

            [$status, $response] = $this->client->postJson('/v2/checkout/orders', $token, $payload);

            $paypalOrderId = (string)($response['id'] ?? '');
            if ($paypalOrderId === '') {
                throw new \RuntimeException('PayPal did not return an order ID.');
            }

            $this->debugLog('PayPal create-order response', [
                'order_id'    => (string)$order->getIncrementId(),
                'http_status' => (int)$status,
                'paypal_id'   => $paypalOrderId,
            ]);

            $order->getPayment()->setAdditionalInformation('paypal_order_id', $paypalOrderId);
            $this->orderRepository->save($order);

            $paypalUrl = sprintf(
                'https://www.%spaypal.com/checkoutnow?token=%s&useraction=commit',
                $sandbox ? 'sandbox.' : '',
                urlencode($paypalOrderId)
            );

            return $this->redirectFactory->create()->setUrl($paypalUrl);

        } catch (\Throwable $e) {
            $this->logger->error('PaypalRest Start: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('We could not connect to PayPal. Please try again or choose a different payment method.')
            );

            if ($order->getId() && $order->canCancel()) {
                $this->orderManagement->cancel((int)$order->getEntityId());
            }
            $this->checkoutSession->restoreQuote();

            return $this->redirectFactory->create()->setPath('checkout/cart');
        }
    }

    /**
     * Builds PayPal items[] and amount.breakdown in integer cents.
     * Returns null when the PayPal amount equation cannot be satisfied; the
     * caller then keeps the legacy amount-only payload.
     *
     * @return array{items: array<int,array<string,mixed>>, breakdown: array<string,array<string,string>>}|null
     */
    private function buildLineItems(Order $order, string $currencyCode, float $grandTotal): ?array
    {
        $items = [];
        $itemTotalCents = 0;

        foreach ($order->getAllVisibleItems() as $item) {
            $qty = (float)$item->getQtyOrdered();
            if ($qty <= 0) {
                continue;
            }
            $quantity  = (int)ceil($qty);
            $unitCents = self::toCents($item->getPrice());

            $name = trim((string)$item->getName());
            if ($name === '') {
                $name = trim((string)$item->getSku());
            }
            if ($name === '') {
                $name = 'Item';
            }

            $items[] = [
                'name'        => mb_substr($name, 0, 127),
                'sku'         => mb_substr(trim((string)$item->getSku()), 0, 127),
                'unit_amount' => self::money($unitCents, $currencyCode),
                'quantity'    => (string)$quantity,
                'category'    => 'PHYSICAL_GOODS',
            ];
            $itemTotalCents += $unitCents * $quantity;
        }

        if ($items === []) {
            $this->debugLog('Line items skipped: no visible items', [
                'order_id' => (string)$order->getIncrementId(),
            ]);
            return null;
        }

        $shippingCents   = self::toCents($order->getShippingAmount());
        $taxCents        = self::toCents($order->getTaxAmount());
        // Magento stores order discount_amount as a negative number; PayPal
        // breakdown.discount is the positive amount to subtract.
        $discountCents   = abs(self::toCents($order->getDiscountAmount()));
        $grandTotalCents = self::toCents($grandTotal);

        // item_total + shipping + tax_total - discount must equal grand_total.
        $sumCents = $itemTotalCents + $shippingCents + $taxCents - $discountCents;

        if ($sumCents !== $grandTotalCents) {
            $this->debugLog('Line items skipped: amount mismatch', [
                'order_id'       => (string)$order->getIncrementId(),
                'computed_cents' => $sumCents,
                'expected_cents' => $grandTotalCents,
            ]);
            return null;
        }

        return [
            'items' => $items,
            'breakdown' => [
                'item_total' => self::money($itemTotalCents, $currencyCode),
                'shipping'   => self::money($shippingCents, $currencyCode),
                'tax_total'  => self::money($taxCents, $currencyCode),
                'discount'   => self::money($discountCents, $currencyCode),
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
                'missing'  => 'shipping_address',
            ]);
            return null;
        }

        $countryCode = strtoupper(trim((string)$address->getCountryId()));
        if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
            $this->debugLog('Shipping skipped: invalid country code', [
                'order_id' => $orderId,
                'missing'  => 'country_code',
            ]);
            return null;
        }

        $street = $address->getStreet();
        $street = is_array($street) ? $street : [];
        $line1  = trim((string)($street[0] ?? ''));
        $line2  = trim((string)($street[1] ?? ''));
        $city   = trim((string)$address->getCity());
        $post   = trim((string)$address->getPostcode());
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
                'missing'  => implode(',', $missing),
            ]);
            return null;
        }

        // Required fields first, optional fields only when present.
        $addressData = ['address_line_1' => mb_substr($line1, 0, 300)];
        if ($line2 !== '') {
            $addressData['address_line_2'] = mb_substr($line2, 0, 300);
        }
        $addressData['admin_area_2'] = mb_substr($city, 0, 120);
        if ($region !== '') {
            $addressData['admin_area_1'] = mb_substr($region, 0, 300);
        }
        $addressData['postal_code']  = mb_substr($post, 0, 60);
        $addressData['country_code'] = $countryCode;

        return [
            'name'    => ['full_name' => $fullName],
            'address' => $addressData,
            'type'    => 'SHIPPING',
        ];
    }

    private static function toCents($amount): int
    {
        return (int)round((float)$amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    private static function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), abs($cents % 100));
    }

    /**
     * @return array{currency_code:string, value:string}
     */
    private static function money(int $cents, string $currencyCode): array
    {
        return [
            'currency_code' => $currencyCode,
            'value'         => self::formatCents($cents),
        ];
    }

    /**
     * Writes to the module's dedicated log only when the debug switch is on.
     * Context values are limited to ids, cents, http status and field names.
     *
     * @param array<string,mixed> $context
     */
    private function debugLog(string $message, array $context = []): void
    {
        if (!$this->debugEnabled) {
            return;
        }
        $this->debugLogger->debug($message, $context);
    }
}
