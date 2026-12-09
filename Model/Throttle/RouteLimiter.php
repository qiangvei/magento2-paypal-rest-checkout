<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model\Throttle;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Gate E29 / ARCH §5.2: a lightweight per-client throttle for the three anonymous
 * entry points (Start, ReturnAction, Cancel).
 *
 * Scope and intent are deliberately small. This is a burst damper, not a quota:
 * it exists so that one client cannot make us hammer the PayPal API (Start creates
 * an order, ReturnAction may capture), and it must never be the reason a paying
 * customer is refused. Hence:
 *
 *  - two dimensions: always the client IP, plus the customer id when logged in, so
 *    a shared NAT does not starve a logged-in buyer and one account cannot rotate
 *    IPs for free;
 *  - 60 s fixed window in Magento's cache, key
 *    mohan_paypalrest_throttle_{routeCode}_{dim}_{sha1(value)}. The raw IP never
 *    appears in a key, a log line or a notification;
 *  - fail-open: any cache or config error allows the request and logs a warning.
 *    A broken throttle component must not block payments;
 *  - `rate_limit_per_minute = 0` disables the whole thing, which is the escape
 *    hatch if the reverse proxy/CDN already throttles and the operator does not
 *    want a second layer.
 *
 * Known, accepted limitations (documented rather than hidden):
 *  - the counter is load-then-save, not atomic, so concurrent requests can under-
 *    count. For a burst damper that is acceptable; a real quota needs Redis INCR.
 *  - REMOTE_ADDR is used as-is. X-Forwarded-For is deliberately NOT trusted
 *    (client-controlled, spoofable). Behind a proxy every request shares the
 *    proxy's bucket, which is exactly why the proxy layer should own the real
 *    throttling.
 *  - if the Magento cache is disabled the limiter degrades to a no-op, i.e. open.
 */
class RouteLimiter
{
    private const CONFIG_PATH = 'mohan_paypalrest/advanced/rate_limit_per_minute';
    private const DEFAULT_LIMIT = 10;
    private const WINDOW_SECONDS = 60;
    private const KEY_PREFIX = 'mohan_paypalrest_throttle_';
    private const DIMENSION_IP = 'ip';
    private const DIMENSION_CUSTOMER = 'customer';

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return bool true = the request may proceed
     */
    public function attempt(string $routeCode, string $clientIp, ?int $customerId): bool
    {
        $limit = $this->limitPerMinute($routeCode);
        if ($limit <= 0) {
            return true;
        }

        $routeCode = $this->sanitise($routeCode);
        $clientIp = trim($clientIp);

        try {
            if ($clientIp !== '' && !$this->hit($routeCode, self::DIMENSION_IP, $clientIp, $limit)) {
                return false;
            }

            if ($customerId !== null && $customerId > 0
                && !$this->hit($routeCode, self::DIMENSION_CUSTOMER, (string)$customerId, $limit)
            ) {
                return false;
            }
        } catch (\Throwable $e) {
            // Fail open: a broken cache must never block a payment.
            $this->logger->warning(sprintf(
                'PaypalRest rate limiter unavailable on route "%s", request allowed: %s',
                $routeCode,
                $e->getMessage()
            ));

            return true;
        }

        return true;
    }

    private function hit(string $routeCode, string $dimension, string $value, int $limit): bool
    {
        $key = sprintf(
            '%s%s_%s_%s',
            self::KEY_PREFIX,
            $routeCode,
            $dimension,
            sha1($value)
        );

        $current = (int)$this->cache->load($key);
        if ($current >= $limit) {
            return false;
        }

        $this->cache->save((string)($current + 1), $key, [], self::WINDOW_SECONDS);

        return true;
    }

    /**
     * `0` means "disabled", which is different from "not configured" (fall back to
     * the default), so the raw value is compared as a string before casting.
     */
    private function limitPerMinute(string $routeCode = ''): int
    {
        // Webhooks have their own budget: a PayPal retry storm must not be
        // throttled by the 10/min buyer-facing setting (ARCH webhook §).
        $webhook = $routeCode === 'webhook';
        $path = $webhook
            ? 'mohan_paypalrest/advanced/webhook_rate_limit_per_minute'
            : self::CONFIG_PATH;
        $default = $webhook ? 60 : self::DEFAULT_LIMIT;

        $raw = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        if ($raw === null || trim((string)$raw) === '') {
            return $default;
        }

        return max(0, (int)$raw);
    }

    private function sanitise(string $routeCode): string
    {
        $clean = preg_replace('/[^a-z0-9_]/', '', strtolower($routeCode)) ?? '';

        return $clean === '' ? 'unknown' : mb_substr($clean, 0, 24);
    }
}
