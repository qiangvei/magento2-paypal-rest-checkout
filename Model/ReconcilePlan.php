<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\StoresConfig;
use Psr\Log\LoggerInterface;

/**
 * ARCH §10.6.5 (C4): the retry ladder and the two invariants that keep it honest.
 *
 * Three numbers used to live independently and silently contradict each other:
 *   reconcile_window_hours (1440 min)  the scan window,
 *   the ladder (5/15/60/240/1440)      cumulative 1760 min,
 *   sales/orders/delete_pending_after  (480 min)  Magento cancels the order here.
 *
 * 1760 > 1440 meant the 5th rung was never reached, and even a reachable 5th rung
 * at 1760 min lands 11.5 h AFTER Magento cancelled the order, so it could never
 * settle anything - it could only manufacture orphan tickets. The shortest edge of
 * that triangle is 480 min, not 1440, hence the ladder is re-scaled so that every
 * settle-capable attempt fits inside the automatic cancellation window:
 *
 *     (I1)  sum(LADDER)                        < window_hours * 60      -> 905 < 1440
 *     (I2)  sum(LADDER[0 .. SETTLE_ATTEMPTS-1]) < min(delete_pending_after) -> 425 < 480
 *
 * Responsibilities are deliberately narrow (ARCH §10.6.5): constants and
 * arithmetic only. Every IO and every decision stays in Reconciler, and every
 * order write stays in CaptureService.
 *
 * delete_pending_after is read through Magento\Store\Model\StoresConfig, i.e. the
 * exact same source CleanExpiredOrders consumes
 * (vendor/magento/module-sales/Model/CronJob/CleanExpiredOrders.php), so the value
 * we assert against is the value that actually cancels orders. ScopeConfigInterface
 * would be wrong here: it answers per-store while the cron iterates all stores.
 */
final class ReconcilePlan
{
    /** Backoff ladder in minutes. Cumulative: 5 / 20 / 65 / 185 / 425 / 905. */
    public const LADDER = [5, 15, 45, 120, 240, 480];

    /**
     * The first SETTLE_ATTEMPTS rungs are settle-capable (they land inside the
     * 480 min automatic cancellation window); every later rung only observes.
     */
    public const SETTLE_ATTEMPTS = 5;

    private const CONFIG_PATH_DELETE_PENDING_AFTER = 'sales/orders/delete_pending_after';
    private const FALLBACK_DELETE_PENDING_AFTER = 480;
    private const MIN_DELETE_PENDING_AFTER = 60;

    public function __construct(
        private readonly StoresConfig $storesConfig,
        private readonly NotifierInterface $notifier,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int[] cumulative minute offsets, one per ladder rung
     */
    public function cumulativeMinutes(): array
    {
        $cumulative = [];
        $sum = 0;
        foreach (self::LADDER as $step) {
            $sum += (int)$step;
            $cumulative[] = $sum;
        }

        return $cumulative;
    }

    /**
     * Absolute offset from created_at at which attempt N is due.
     *
     * @return int|null null when $attemptNo is outside the ladder
     */
    public function attemptOffsetMinutes(int $attemptNo): ?int
    {
        if ($attemptNo < 1 || $attemptNo > count(self::LADDER)) {
            return null;
        }

        return $this->cumulativeMinutes()[$attemptNo - 1];
    }

    public function maxAttempts(): int
    {
        return count(self::LADDER);
    }

    /**
     * ARCH §10.6.3: attempts 1..SETTLE_ATTEMPTS may capture, later ones may only
     * observe. The 6th rung exists because it is the only observation point that
     * falls between "Magento cancelled the order" (480 min) and "the scan window
     * closes" (1440 min), i.e. the only place an orphan capture can still be seen.
     */
    public function isSettleAttempt(int $attemptNo): bool
    {
        return $attemptNo >= 1 && $attemptNo <= self::SETTLE_ATTEMPTS;
    }

    /**
     * Asserts (I1) and (I2) against the live configuration.
     *
     * @throws LocalizedException when either invariant does not hold, or when the
     *         configured delete_pending_after is unusable (< 60 minutes)
     */
    public function assertConsistent(int $windowHours): void
    {
        $this->assertArithmetic($windowHours, $this->deletePendingAfterMinutes());
    }

    /**
     * The pure half of assertConsistent(), split out so it is unit-testable without
     * a booted application (ARCH §10.6.9, 10-H).
     *
     * @throws LocalizedException
     */
    public function assertArithmetic(int $windowHours, int $deletePendingAfter): void
    {
        $cumulative = $this->cumulativeMinutes();
        $total = (int)end($cumulative);
        $windowMinutes = $windowHours * 60;

        if ($windowMinutes <= $total) {
            throw new LocalizedException(__(
                'PayPal reconciliation is misconfigured: the backoff ladder needs %1 minutes but the '
                . 'scan window is only %2 minutes. Raise reconcile_window_hours above %3.',
                $total,
                $windowMinutes,
                (string)ceil($total / 60)
            ));
        }

        $settle = (int)$cumulative[self::SETTLE_ATTEMPTS - 1];
        if ($deletePendingAfter <= $settle) {
            throw new LocalizedException(__(
                'PayPal reconciliation is misconfigured: the settle-capable attempts need %1 minutes but '
                . 'sales/orders/delete_pending_after is %2 minutes, so the order is cancelled before the '
                . 'last settle attempt. Raise delete_pending_after or lower the ladder.',
                $settle,
                $deletePendingAfter
            ));
        }
    }

    /**
     * Minimum usable sales/orders/delete_pending_after across all stores.
     *
     * A missing value falls back to 480 with a critical notification (we refuse to
     * guess silently); an unusable value (< 60 minutes) is a hard stop, because a
     * too-small value means every settle attempt after the first is wasted.
     */
    private function deletePendingAfterMinutes(): int
    {
        $values = [];
        try {
            $values = (array)$this->storesConfig->getStoresConfigByPath(self::CONFIG_PATH_DELETE_PENDING_AFTER);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'PaypalRest cannot read sales/orders/delete_pending_after: %s',
                $e->getMessage()
            ));
        }

        $configured = [];
        foreach ($values as $value) {
            if ($value === null || trim((string)$value) === '') {
                continue;
            }
            $configured[] = (int)$value;
        }

        if ($configured === []) {
            $this->notifier->addCritical(
                'PayPal reconciliation: delete_pending_after is not configured',
                sprintf(
                    'sales/orders/delete_pending_after could not be read, so the retry ladder was checked '
                    . 'against the Magento default of %d minutes. Verify the configuration.',
                    self::FALLBACK_DELETE_PENDING_AFTER
                )
            );

            return self::FALLBACK_DELETE_PENDING_AFTER;
        }

        $minimum = min($configured);
        if ($minimum < self::MIN_DELETE_PENDING_AFTER) {
            $this->notifier->addCritical(
                'PayPal reconciliation: delete_pending_after is too small',
                sprintf(
                    'sales/orders/delete_pending_after is %d minutes (minimum accepted: %d). '
                    . 'Reconciliation was skipped for this run.',
                    $minimum,
                    self::MIN_DELETE_PENDING_AFTER
                )
            );
            $this->logger->error(sprintf(
                'PaypalRest delete_pending_after=%d is below the %d minute floor.',
                $minimum,
                self::MIN_DELETE_PENDING_AFTER
            ));

            throw new LocalizedException(__(
                'sales/orders/delete_pending_after must be at least %1 minutes, got %2.',
                self::MIN_DELETE_PENDING_AFTER,
                $minimum
            ));
        }

        return $minimum;
    }
}
