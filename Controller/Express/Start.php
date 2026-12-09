<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Controller\Express;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\StateException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Mohan\PaypalRest\Model\PaypalOrderManager;
use Mohan\PaypalRest\Model\Throttle\RouteLimiter;
use Psr\Log\LoggerInterface;

/**
 * Entry point of the redirect flow: session order -> PayPal order -> 302.
 *
 * This controller is deliberately thin (ARCH D7): it resolves the order from the
 * checkout session (the only legitimate "inside" entry point, the customer has
 * just placed it), delegates create-or-reuse to PaypalOrderManager and maps the
 * outcome to a redirect. It never builds a PayPal payload, never writes order
 * state and never touches invoices or transactions.
 *
 * It accepts no request parameter at all, so there is no way to enumerate or
 * start a payment for somebody else's order (ARCH §5.2).
 *
 * Gate E29: this is the endpoint that can make us create PayPal orders, so it is
 * rate limited per client (IP + customer id) before any business logic runs. A
 * throttled request has ZERO side effects: no order is cancelled, no link row is
 * touched, no quote is restored. It just tells the customer to wait a minute.
 *
 * Failure handling follows ARCH D6, not "cancel on any exception":
 *   - StateException         -> temporary (another request is preparing the same
 *                               order): keep the order, ask the customer to retry.
 *   - LocalizedException     -> either PayPal definitively rejected the request
 *                               (4xx) or AmountValidator refused the grand total
 *                               because it cannot be represented in its currency
 *                               without moving it by a minor unit (ARCH §10.1.5).
 *                               Both prove no funds moved: cancel the order and
 *                               restore the quote, which is the historical UX.
 *                               This is the only place where a rounding problem may
 *                               stop a payment - never a post-hoc payment_review.
 *   - anything else          -> undeterminable: keep the order untouched.
 */
class Start implements HttpGetActionInterface
{
    private const ROUTE_CODE = 'start';

    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly PaypalOrderManager $orderManager,
        private readonly OrderManagementInterface $orderManagement,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly HttpRequest $request,
        private readonly CustomerSession $customerSession,
        private readonly RouteLimiter $routeLimiter,
        private readonly LoggerInterface $debugLogger
    ) {
    }

    public function execute()
    {
        if (!$this->isAllowed()) {
            return $this->throttled();
        }

        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order->getId()) {
            return $this->redirectFactory->create()->setPath('checkout/cart');
        }

        try {
            return $this->redirectFactory->create()->setUrl($this->orderManager->getRedirectUrl($order));
        } catch (StateException $e) {
            // Temporary: the same order is already being prepared elsewhere.
            $this->debugLogger->warning('PaypalRest Start (busy): ' . $e->getMessage());
            $this->messageManager->addNoticeMessage(
                __('Your payment is being prepared. Please try again in a moment.')
            );

            return $this->redirectFactory->create()->setPath('checkout/cart');
        } catch (LocalizedException $e) {
            // Determinate: PayPal refused the create-order call, or the amount is not
            // representable in its currency. No funds moved in either case.
            $this->debugLogger->error('PaypalRest Start (rejected): ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('We could not start the PayPal payment. Please try again or choose a different payment method.')
            );
            $this->cancelOrder($order);
            $this->checkoutSession->restoreQuote();

            return $this->redirectFactory->create()->setPath('checkout/cart');
        } catch (\Throwable $e) {
            // Undeterminable: never cancel (ARCH D6).
            $this->debugLogger->error('PaypalRest Start (undeterminable): ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('We could not reach PayPal right now. Please try again in a moment.')
            );
            $this->checkoutSession->restoreQuote();

            return $this->redirectFactory->create()->setPath('checkout/cart');
        }
    }

    /**
     * Gate E29 / ARCH §5.2. Fails open inside the limiter, so a broken cache can
     * never block a payment.
     */
    private function isAllowed(): bool
    {
        return $this->routeLimiter->attempt(
            self::ROUTE_CODE,
            (string)$this->request->getServerValue('REMOTE_ADDR'),
            $this->customerId()
        );
    }

    private function customerId(): ?int
    {
        $customerId = (int)$this->customerSession->getCustomerId();

        return $customerId > 0 ? $customerId : null;
    }

    private function throttled()
    {
        $this->debugLogger->warning('PaypalRest Start refused: client is over the rate limit.');
        $this->messageManager->addErrorMessage(
            __('Too many payment attempts from this device. Please wait a minute and try again.')
        );

        return $this->redirectFactory->create()->setPath('checkout/cart');
    }

    private function cancelOrder(Order $order): void
    {
        if (!$order->canCancel()) {
            return;
        }

        try {
            $this->orderManagement->cancel((int)$order->getEntityId());
        } catch (\Throwable $e) {
            $this->debugLogger->error(sprintf(
                'PaypalRest Start could not cancel order #%s: %s',
                (string)$order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }
}
