<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Controller\Webhooks;

use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Mohan\PaypalRest\Model\Throttle\RouteLimiter;
use Mohan\PaypalRest\Model\Webhook\EventProcessor;
use Mohan\PaypalRest\Model\Webhook\Verifier;
use Psr\Log\LoggerInterface;

/**
 * PayPal webhook receiver (POST /mohanpaypalrest/webhooks/index).
 *
 * A webhook is a server-to-server notification: there is no form key, so CSRF is
 * explicitly waived (CsrfAwareActionInterface). Authenticity is established by
 * Verifier instead, either through PayPal's verify-webhook-signature API or -
 * only in sandbox and only when the merchant opted in - by a documented skip.
 *
 * This controller is deliberately thin (ARCH D7): it reads the raw body once,
 * hands it to the verifier and processor, and maps the outcome to 200/400/429/
 * 503. It never writes order state or invoices itself.
 */
class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const HEADER_MAP = [
        'auth_algo'         => 'HTTP_PAYPAL_AUTH_ALGO',
        'cert_url'          => 'HTTP_PAYPAL_CERT_URL',
        'transmission_id'   => 'HTTP_PAYPAL_TRANSMISSION_ID',
        'transmission_sig'  => 'HTTP_PAYPAL_TRANSMISSION_SIG',
        'transmission_time' => 'HTTP_PAYPAL_TRANSMISSION_TIME',
    ];

    private const MAX_BODY_BYTES = 131072;

    public function __construct(
        private readonly HttpRequest $request,
        private readonly JsonFactory $jsonFactory,
        private readonly Verifier $verifier,
        private readonly EventProcessor $processor,
        private readonly RouteLimiter $routeLimiter,
        private readonly RemoteAddress $remoteAddress,
        private readonly LoggerInterface $logger
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        if (!$this->routeLimiter->attempt('webhook', (string)$this->remoteAddress->getRemoteAddress(), null)) {
            return $this->json(429, ['result' => 'rate_limited']);
        }

        $raw = (string)file_get_contents('php://input');
        if ($raw === '' || strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->json(400, ['result' => 'invalid_body']);
        }

        $event = json_decode($raw, true);
        if (!is_array($event)) {
            return $this->json(400, ['result' => 'invalid_json']);
        }

        $headers = [];
        foreach (self::HEADER_MAP as $key => $serverKey) {
            $headers[$key] = (string)$this->request->getServerValue($serverKey, '');
        }

        $reason = $this->verifier->verify($headers, $event, $raw);
        if ($reason !== null) {
            $this->logger->warning('PaypalRest webhook rejected: ' . $reason);
            return $this->json(400, ['result' => 'verification_failed', 'reason' => $reason]);
        }

        try {
            $result = $this->processor->process($event, $raw);
        } catch (\Throwable $e) {
            // 503 makes PayPal retry the notification; the event is not marked
            // processed, so the retry can claim it again.
            $this->logger->error('PaypalRest webhook processing error: ' . $e->getMessage());
            return $this->json(503, ['result' => 'processing_error']);
        }

        if (str_starts_with($result, 'failed')) {
            return $this->json(503, ['result' => $result]);
        }

        return $this->json(200, ['result' => $result]);
    }

    private function json(int $status, array $payload): Json
    {
        return $this->jsonFactory->create()->setHttpResponseCode($status)->setData($payload);
    }
}
