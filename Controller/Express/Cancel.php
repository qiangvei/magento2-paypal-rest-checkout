<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Controller\Express;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Mohan\PaypalRest\Model\PaypalOrderLink;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;
use Psr\Log\LoggerInterface;

/**
 * PayPal cancel URL.
 *
 * ARCH P0-1: the order is resolved from the link table by "token"; the checkout
 * session is used for restoreQuote() only, never for order resolution.
 *
 * ARCH §5.2: the link is marked abandoned first and the Magento order is only
 * cancelled when this request actually performed that transition. This fixes the
 * case where a completed capture was cancelled because the customer pressed the
 * cancel link afterwards.
 *
 * Only "created" and "failed" links may lead to an order cancellation:
 *  - created : we win the guarded UPDATE, so no capture claim is held;
 *  - failed  : terminal and only reachable when no funds moved (ARCH D3).
 * Everything else (capturing, pending_settlement, amount_mismatch,
 * orphan_captured, abandoned) leaves the order untouched.
 *
 * Abuse resistance: this endpoint cannot amplify work. A request whose token has
 * no link row costs one indexed lookup and produces no PayPal call at all, and a
 * valid token can trigger at most one capture because the claim turns every later
 * attempt into a read-only local check. Global request pacing is an
 * infrastructure concern (reverse proxy), not a controller concern.
 */
class Cancel implements HttpGetActionInterface
{
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly RequestInterface $request,
        private readonly PaypalOrderLinkResource $linkResource,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderManagementInterface $orderManagement,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $paypalOrderId = trim((string)$this->request->getParam('token'));
        $redirect = $this->redirectFactory->create();

        if ($paypalOrderId === '') {
            $this->messageManager->addNoticeMessage(__('You have cancelled your PayPal payment.'));
            $this->restoreQuote();

            return $redirect->setPath('checkout/cart');
        }

        $link = $this->linkResource->loadByPaypalOrderId($paypalOrderId);
        if ($link === null) {
            $this->logger->warning(sprintf(
                'PaypalRest Cancel: no link row for token %s; nothing was changed.',
                $paypalOrderId
            ));
            $this->messageManager->addNoticeMessage(__('You have cancelled your PayPal payment.'));
            $this->restoreQuote();

            return $redirect->setPath('checkout/cart');
        }

        $state = $link->getState();

        if ($state === PaypalOrderLink::STATE_CAPTURED) {
            $this->messageManager->addNoticeMessage(
                __('This PayPal payment has already been completed, so it cannot be cancelled.')
            );

            return $redirect->setPath('checkout/cart');
        }

        if ($state !== PaypalOrderLink::STATE_CREATED && $state !== PaypalOrderLink::STATE_FAILED) {
            // A capture may be in flight, or the money is already in: hands off.
            $this->messageManager->addNoticeMessage(
                __('Your payment is being processed. Please check your order history in a few minutes.')
            );

            return $redirect->setPath('checkout/cart');
        }

        if ($state === PaypalOrderLink::STATE_CREATED
            && !$this->linkResource->markAbandoned($paypalOrderId, [PaypalOrderLink::STATE_CREATED])
        ) {
            // Lost the race against a capture claim taken after our read.
            $this->messageManager->addNoticeMessage(
                __('Your payment is being processed. Please check your order history in a few minutes.')
            );

            return $redirect->setPath('checkout/cart');
        }

        $order = $this->loadOrder($link->getOrderId());
        if ($order !== null && $order->canCancel()) {
            try {
                $this->orderManagement->cancel((int)$order->getEntityId());
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    'PaypalRest Cancel could not cancel order #%s: %s',
                    (string)$order->getIncrementId(),
                    $e->getMessage()
                ));
            }
        }

        $this->restoreQuote();
        $this->messageManager->addNoticeMessage(__('You have cancelled your PayPal payment.'));

        return $redirect->setPath('checkout/cart');
    }

    private function loadOrder(int $orderId): ?Order
    {
        if ($orderId <= 0) {
            return null;
        }

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('PaypalRest Cancel cannot load order %d: %s', $orderId, $e->getMessage()));

            return null;
        }

        return $order instanceof Order ? $order : null;
    }

    private function restoreQuote(): void
    {
        try {
            $this->checkoutSession->restoreQuote();
        } catch (\Throwable $e) {
            $this->logger->warning('PaypalRest Cancel could not restore the quote: ' . $e->getMessage());
        }
    }
}
