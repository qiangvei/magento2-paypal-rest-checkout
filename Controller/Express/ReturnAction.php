<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Controller\Express;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Mohan\PaypalRest\Model\CaptureResult;
use Mohan\PaypalRest\Model\CaptureService;
use Psr\Log\LoggerInterface;

/**
 * PayPal return URL.
 *
 * ARCH P0-1: the order is resolved from the link table by "token", never from the
 * checkout session. A lost session, another device or an expired cookie no longer
 * turns a paid order into an abandoned one.
 *
 * ARCH D3: captureOnce() owns the idempotency (local short circuit, then claim,
 * then at most one PayPal call). This controller only maps the returned
 * CaptureResult to a redirect plus a message; it never writes order state, never
 * creates invoices or transactions and never cancels an order (ARCH D6/D7).
 *
 * The checkout session is used for restoreQuote() only, i.e. to give the customer
 * their cart back on a determinate failure.
 *
 * No money formatting happens here: every amount decision is made inside
 * AmountValidator / CaptureService (ARCH §10.1), this controller only maps an
 * outcome to a redirect and a message.
 *
 * Abuse resistance: this endpoint cannot amplify work. A request whose token has
 * no link row costs one indexed lookup and produces no PayPal call at all, and a
 * valid token can trigger at most one capture because the claim turns every later
 * attempt into a read-only local check. Global request pacing is an
 * infrastructure concern (reverse proxy), not a controller concern.
 */
class ReturnAction implements HttpGetActionInterface
{
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly RequestInterface $request,
        private readonly CaptureService $captureService,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $paypalOrderId = trim((string)$this->request->getParam('token'));

        if ($paypalOrderId === '') {
            return $this->redirectFactory->create()->setPath('checkout/cart');
        }

        try {
            $result = $this->captureService->captureOnce($paypalOrderId);
        } catch (\Throwable $e) {
            // Unexpected: nothing is known about the money, so neither cancel nor
            // claim failure (ARCH D6). The reconciler converges the link row.
            $this->logger->error('PaypalRest ReturnAction: ' . $e->getMessage());
            $this->messageManager->addNoticeMessage(
                __('Your payment is being processed. Please check your order history later.')
            );

            return $this->redirectFactory->create()->setPath('checkout/onepage/success');
        }

        return $this->mapResult($result);
    }

    private function mapResult(CaptureResult $result)
    {
        $incrementId = (string)$result->getIncrementId();
        $redirect = $this->redirectFactory->create();

        switch ($result->getOutcome()) {
            case CaptureResult::OUTCOME_CAPTURED:
            case CaptureResult::OUTCOME_ALREADY_CAPTURED:
                $this->messageManager->addSuccessMessage(
                    __('Your PayPal payment has been received. Order number: %1.', $incrementId)
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_IN_PROGRESS:
                $this->messageManager->addNoticeMessage(
                    __(
                        'Your payment is being processed. You can check the result in your order history in a few minutes.'
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_PENDING_SETTLEMENT:
                $this->messageManager->addNoticeMessage(
                    __(
                        'PayPal is still clearing your payment. Order number: %1. We will update it automatically.',
                        $incrementId
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_AMOUNT_MISMATCH:
                $this->messageManager->addErrorMessage(
                    __(
                        'Your payment was received but the amount could not be verified. Our team will review order %1 and contact you.',
                        $incrementId
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_ORPHAN_CAPTURED:
                $this->messageManager->addNoticeMessage(
                    __(
                        'Your payment was received. Our team will contact you about order %1.',
                        $incrementId
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_ORPHAN_DELETED:
                // ARCH §10.3: money is in, but the Magento order row is gone, so
                // there is no order number to quote. Never claim success.
                $this->messageManager->addNoticeMessage(
                    __(
                        'Your payment was received. Our team will contact you shortly about this order.'
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_INDETERMINATE:
                $this->messageManager->addNoticeMessage(
                    __(
                        'Your payment is being processed. Please check your order history in a few minutes before trying again.'
                    )
                );

                return $redirect->setPath('checkout/onepage/success');

            case CaptureResult::OUTCOME_FAILED_CANCELLED:
                $this->messageManager->addErrorMessage(
                    __('Your PayPal payment was not completed. Please try again.')
                );
                $this->checkoutSession->restoreQuote();

                return $redirect->setPath('checkout/cart');

            case CaptureResult::OUTCOME_FAILED_RETRY_OTHER:
                $this->messageManager->addErrorMessage(
                    __('Your PayPal payment was declined. Please try again with a different payment method.')
                );

                return $redirect->setPath('checkout/cart');

            case CaptureResult::OUTCOME_ABANDONED:
            case CaptureResult::OUTCOME_NOT_FOUND:
            default:
                $this->messageManager->addErrorMessage(
                    __('We could not verify this PayPal payment. Please try again.')
                );

                return $redirect->setPath('checkout/cart');
        }
    }
}
