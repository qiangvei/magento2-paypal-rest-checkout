<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\ScopeInterface;
use Mohan\PaypalRest\Model\ReconcilePlan;
use Mohan\PaypalRest\Model\Reconciler;
use Psr\Log\LoggerInterface;

/**
 * ARCH D5 cron entry point.
 *
 * Contains no business judgement: it reads the configuration, applies the kill
 * switch, asserts the retry-plan invariants and hands the thresholds to the
 * reconciler. Everything that touches an order happens in CaptureService.
 *
 * ARCH §10.6.5: the invariant check runs BEFORE any row is touched, and a failure
 * skips the whole batch. A misconfigured ladder would otherwise "work" while
 * silently dropping every row at the window boundary - the exact failure mode C4
 * describes. Doing nothing and shouting is better than doing the wrong thing
 * quietly.
 */
class Reconcile
{
    private const CONFIG_ENABLED = 'mohan_paypalrest/advanced/reconcile_enabled';
    private const CONFIG_BATCH_SIZE = 'mohan_paypalrest/advanced/reconcile_batch_size';
    private const CONFIG_WINDOW_HOURS = 'mohan_paypalrest/advanced/reconcile_window_hours';
    private const CONFIG_MAX_ATTEMPTS = 'mohan_paypalrest/advanced/reconcile_max_attempts';
    private const CONFIG_CLAIM_TIMEOUT = 'mohan_paypalrest/advanced/capture_claim_timeout_minutes';
    private const CONFIG_SETTLEMENT_WINDOW_DAYS = 'mohan_paypalrest/advanced/settlement_window_days';

    private const DEFAULT_BATCH_SIZE = 100;
    private const DEFAULT_WINDOW_HOURS = 24;
    private const DEFAULT_MAX_ATTEMPTS = 6;
    private const DEFAULT_CLAIM_TIMEOUT = 10;
    private const DEFAULT_SETTLEMENT_WINDOW_DAYS = 30;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ReconcilePlan $reconcilePlan,
        private readonly Reconciler $reconciler,
        private readonly NotifierInterface $notifier,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!(bool)$this->scopeConfig->getValue(self::CONFIG_ENABLED, ScopeInterface::SCOPE_STORE)) {
            return;
        }

        $windowHours = $this->intConfig(self::CONFIG_WINDOW_HOURS, self::DEFAULT_WINDOW_HOURS);

        // ARCH §10.6.5: (I1) ladder vs window, (I2) settle attempts vs the automatic
        // cancellation window. Fail closed for the batch, not for the shop.
        try {
            $this->reconcilePlan->assertConsistent($windowHours);
        } catch (\Throwable $e) {
            $this->notifier->addCritical(
                'PayPal reconciliation skipped: retry plan is inconsistent',
                sprintf(
                    '%s No link row was processed in this run. Fix reconcile_window_hours / '
                    . 'reconcile_max_attempts / sales/orders/delete_pending_after and let the next run proceed.',
                    $e->getMessage()
                )
            );
            $this->logger->error('PaypalRest reconcile skipped, plan inconsistent: ' . $e->getMessage());

            return;
        }

        try {
            $this->reconciler->run([
                'batch_size' => $this->intConfig(self::CONFIG_BATCH_SIZE, self::DEFAULT_BATCH_SIZE),
                'window_hours' => $windowHours,
                'max_attempts' => $this->intConfig(self::CONFIG_MAX_ATTEMPTS, self::DEFAULT_MAX_ATTEMPTS),
                'claim_timeout_minutes' => $this->intConfig(self::CONFIG_CLAIM_TIMEOUT, self::DEFAULT_CLAIM_TIMEOUT),
                // ARCH §10.2.3: a third, independent anchor for eCheck settlements,
                // so they are not limited by the 24h "created" backstop.
                'settlement_window_days' => $this->intConfig(
                    self::CONFIG_SETTLEMENT_WINDOW_DAYS,
                    self::DEFAULT_SETTLEMENT_WINDOW_DAYS
                ),
            ]);
        } catch (\Throwable $e) {
            // Never let a cron failure surface as an unhandled exception.
            $this->logger->error('PaypalRest reconcile cron failed: ' . $e->getMessage());
        }
    }

    private function intConfig(string $path, int $default): int
    {
        $value = (int)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);

        return $value > 0 ? $value : $default;
    }
}
