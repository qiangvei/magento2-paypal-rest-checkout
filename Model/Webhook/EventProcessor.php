<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model\Webhook;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Mohan\PaypalRest\Model\CaptureResult;
use Mohan\PaypalRest\Model\CaptureService;
use Mohan\PaypalRest\Model\Client;
use Psr\Log\LoggerInterface;

/**
 * Maps verified PayPal events onto the existing money services.
 *
 * The event table is the idempotency boundary: one event_id is claimed once and
 * processed at most once. A handler failure resets the row to "processing" so a
 * PayPal retry can take it again; a successful row is final. CaptureService owns
 * all order/invoice/transaction writes and their state machine (ARCH D3/D6/D7).
 *
 * Refund events are deliberately log-only in this release: no credit memo is
 * created from a webhook. They are kept in the audit table for a later release.
 */
class EventProcessor
{
    private const TABLE = 'mohan_paypalrest_webhook_event';

    private const EVENT_APPROVED = 'CHECKOUT.ORDER.APPROVED';
    private const EVENT_CAPTURE_COMPLETED = 'PAYMENT.CAPTURE.COMPLETED';
    private const EVENT_CAPTURE_REFUNDED = 'PAYMENT.CAPTURE.REFUNDED';
    private const EVENT_CAPTURE_REVERSED = 'PAYMENT.CAPTURE.REVERSED';

    private const CAPTURE_PATH = '/v2/payments/captures/%s';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CaptureService $captureService,
        private readonly Client $client,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string,mixed> $event
     * @return string duplicate|processed|failed:<event_type>
     */
    public function process(array $event, string $rawBody): string
    {
        $eventId = (string)($event['id'] ?? '');
        $eventType = (string)($event['event_type'] ?? '');
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];

        if (!$this->claim($eventId, $eventType, $resource)) {
            return 'duplicate';
        }

        $paypalOrderId = '';
        $status = 'processed';
        $error = null;

        try {
            switch ($eventType) {
                case self::EVENT_APPROVED:
                    $paypalOrderId = (string)($resource['id'] ?? '');
                    if ($paypalOrderId !== '') {
                        $result = $this->captureService->captureOnce($paypalOrderId);
                        $this->logger->info(sprintf(
                            'PaypalRest webhook APPROVED %s => %s (%s)',
                            $paypalOrderId,
                            $result->getOutcome(),
                            $result->getSummary()
                        ));
                    }
                    break;

                case self::EVENT_CAPTURE_COMPLETED:
                    $paypalOrderId = $this->resolveOrderId($resource);
                    if ($paypalOrderId !== '') {
                        $result = $this->captureService->settleAlreadyCaptured($paypalOrderId);
                        $this->logger->info(sprintf(
                            'PaypalRest webhook CAPTURE.COMPLETED %s => %s (%s)',
                            $paypalOrderId,
                            $result->getOutcome(),
                            $result->getSummary()
                        ));
                    }
                    break;

                case self::EVENT_CAPTURE_REFUNDED:
                case self::EVENT_CAPTURE_REVERSED:
                    $this->logger->warning(sprintf(
                        'PaypalRest webhook %s received for capture %s; refund booking not implemented in this release',
                        $eventType,
                        (string)($resource['id'] ?? '')
                    ));
                    break;

                default:
                    $this->logger->info('PaypalRest webhook ignored event type: ' . $eventType);
            }
        } catch (\Throwable $e) {
            $status = 'failed';
            $error = $e->getMessage();
            $this->logger->error('PaypalRest webhook handler error: ' . $eventType . ' :: ' . $e->getMessage());
        }

        $this->finish($eventId, $status, $error, $paypalOrderId);

        return $status === 'failed' ? 'failed:' . $eventType : 'processed';
    }

    private function claim(string $eventId, string $eventType, array $resource): bool
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $current = $connection->fetchOne(
            $connection->select()->from($table, ['status'])->where('event_id = ?', $eventId)
        );
        if ($current !== false && $current !== null) {
            if ((string)$current === 'failed') {
                // Let PayPal's retry re-claim a previously failing event.
                $connection->update($table, ['status' => 'processing', 'last_error' => null], ['event_id = ?' => $eventId]);
                return true;
            }
            return false;
        }

        try {
            $connection->insert($table, [
                'event_id'       => $eventId,
                'event_type'     => $this->short($eventType, 64) ?? 'UNKNOWN',
                'paypal_order_id' => $this->short($resource['id'] ?? '', 64),
                'status'         => 'processing',
            ]);
            return true;
        } catch (\Throwable $e) {
            if ($e instanceof DuplicateException
                || stripos($e->getMessage(), 'duplicate') !== false
                || (int)$e->getCode() === 1062
            ) {
                return false;
            }
            throw $e;
        }
    }

    private function finish(string $eventId, string $status, ?string $error, string $paypalOrderId): void
    {
        $data = [
            'status'      => $status,
            'last_error'  => $error === null ? null : $this->short($error, 255),
            'processed_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($paypalOrderId !== '') {
            $data['paypal_order_id'] = $this->short($paypalOrderId, 64);
        }
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            $data,
            ['event_id = ?' => $eventId]
        );
    }

    private function resolveOrderId(array $resource): string
    {
        $related = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        if (is_string($related) && $related !== '') {
            return $related;
        }

        $captureId = (string)($resource['id'] ?? '');
        if ($captureId === '') {
            return '';
        }

        try {
            $token = $this->client->getAccessToken();
            [$status, $body] = $this->client->get(sprintf(self::CAPTURE_PATH, $captureId), $token);
            if ($status === 200 && is_array($body)) {
                $id = $body['supplementary_data']['related_ids']['order_id'] ?? '';
                return is_string($id) ? $id : '';
            }
        } catch (\Throwable $e) {
            $this->logger->warning('PaypalRest webhook capture lookup failed: ' . $e->getMessage());
        }

        return '';
    }

    private function short($value, int $length): ?string
    {
        $s = trim((string)$value);
        return $s === '' ? null : mb_substr($s, 0, $length);
    }
}
