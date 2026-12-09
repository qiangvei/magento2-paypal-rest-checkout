<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model\Webhook;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Mohan\PaypalRest\Model\Client;
use Psr\Log\LoggerInterface;

/**
 * Verifies a PayPal webhook notification.
 *
 * Two paths, one strict rule: LIVE ALWAYS VERIFIES. The opt-out exists solely for
 * sandbox development and is gated by BOTH the API mode and an explicit config
 * flag (skip_verification_sandbox, default No). Even on the skip path the event
 * must be structurally complete, and the skip is written to the module log so it
 * can never be silent.
 */
class Verifier
{
    private const CONFIG_SANDBOX = 'mohan_paypalrest/api/sandbox';
    private const CONFIG_WEBHOOK_ID = 'mohan_paypalrest/api/webhook_id';
    private const CONFIG_SKIP_SANDBOX = 'mohan_paypalrest/api/skip_verification_sandbox';
    private const VERIFY_PATH = '/v1/notifications/verify-webhook-signature';

    /** @var string[] */
    private const REQUIRED_HEADERS = [
        'auth_algo',
        'cert_url',
        'transmission_id',
        'transmission_sig',
        'transmission_time',
    ];

    public function __construct(
        private readonly Client $client,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>  $event   decoded body, used for structure checks
     * @param string               $rawBody unmodified body, used for verification
     * @return string|null null = accepted; otherwise a log-safe rejection reason
     */
    public function verify(array $headers, array $event, string $rawBody): ?string
    {
        $structureError = $this->validateStructure($event);
        if ($structureError !== null) {
            return $structureError;
        }

        if ($this->skipAllowed()) {
            $this->logger->warning(
                'PaypalRest webhook signature verification SKIPPED (sandbox opt-in enabled); '
                . 'event_id=' . (string)($event['id'] ?? '')
            );
            return null;
        }

        foreach (self::REQUIRED_HEADERS as $key) {
            if (trim((string)($headers[$key] ?? '')) === '') {
                return 'missing_header:' . $key;
            }
        }

        $webhookId = trim((string)$this->scopeConfig->getValue(
            self::CONFIG_WEBHOOK_ID,
            ScopeInterface::SCOPE_STORE
        ));
        if ($webhookId === '') {
            return 'webhook_id_not_configured';
        }

        // Keep the event as the original JSON object: PayPal re-serialises
        // webhook_event when verifying, so decoding to stdClass preserves the
        // field order of the signed body.
        $webhookEvent = json_decode($rawBody, false);
        if (!$webhookEvent instanceof \stdClass) {
            return 'invalid_raw_event';
        }

        $payload = [
            'auth_algo'         => $headers['auth_algo'],
            'cert_url'          => $headers['cert_url'],
            'transmission_id'   => $headers['transmission_id'],
            'transmission_sig'  => $headers['transmission_sig'],
            'transmission_time' => $headers['transmission_time'],
            'webhook_id'        => $webhookId,
            'webhook_event'     => $webhookEvent,
        ];

        try {
            $token = $this->client->getAccessToken();
            [$status, $body] = $this->client->postJsonRaw(self::VERIFY_PATH, $token, $payload);
        } catch (\Throwable $e) {
            $this->logger->error('PaypalRest webhook verify transport error: ' . $e->getMessage());
            return 'verify_transport_error';
        }

        if ($status !== 200 || !is_array($body)) {
            return 'verify_http_' . $status;
        }

        if (($body['verification_status'] ?? '') !== 'SUCCESS') {
            return 'verification_status_' . (string)($body['verification_status'] ?? 'unknown');
        }

        return null;
    }

    private function validateStructure(array $event): ?string
    {
        $id = $event['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return 'missing_event_id';
        }
        if (!isset($event['event_type']) || !is_string($event['event_type']) || $event['event_type'] === '') {
            return 'missing_event_type';
        }
        if (!isset($event['resource']) || !is_array($event['resource'])) {
            return 'missing_resource';
        }
        return null;
    }

    private function skipAllowed(): bool
    {
        // fail closed: a non-sandbox (live) store never skips, regardless of flag.
        $sandbox = (bool)$this->scopeConfig->getValue(self::CONFIG_SANDBOX, ScopeInterface::SCOPE_STORE);
        if (!$sandbox) {
            return false;
        }
        return (bool)$this->scopeConfig->getValue(self::CONFIG_SKIP_SANDBOX, ScopeInterface::SCOPE_STORE);
    }
}
