<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\Format;

/**
 * ARCH §10.1 (Amendment 1) - D4 re-layered into three segments.
 *
 * Segment 1 (send boundary, at Start):  order.grand_total -> Link.amount_requested
 *     Rounding to the currency precision is allowed; the guard is "less than one
 *     minor unit". Violating the guard is a hard stop BEFORE the customer leaves
 *     the site, never a post-hoc payment_review.
 * Segment 2 (capture time, zero tolerance):  Link.amount_requested <-> capture.amount.value
 *     Both amounts really travelled between us and PayPal, so they must be equal
 *     to 1e-4 with no exception whatsoever.
 * Segment 3 (capture time, audit only):  order.grand_total <-> Link.amount_requested
 *     A difference here means the order was re-priced after the PayPal order was
 *     created - a different incident from "PayPal took the wrong amount", hence a
 *     different cause, same disposition.
 *
 * All money math is integer at SCALE = 1e-4. No float enters this class.
 *
 * Currency precision comes from Magento\Framework\Locale\Format::getPriceFormat()
 * (the same source the storefront uses to render prices), so it follows ICU and
 * never drifts from a hand-maintained ISO table.
 * Verified on this instance (10-A): USD 2 / JPY 0 / KWD 3 / EUR 2 / CNY 2,
 * identical under en_US/ja_JP/de_DE/ar_KW/zh_CN and under both the "global" and
 * the "crontab" area, i.e. precision is currency-driven, not locale-driven.
 */
final class AmountValidator
{
    /** Internal comparison scale: 1e-4. Every currency precision (0..3) fits losslessly. */
    public const SCALE = 4;

    public const CAUSE_INVALID_FORMAT = 'invalid_format';
    public const CAUSE_CURRENCY_MISMATCH = 'currency_mismatch';
    public const CAUSE_CAPTURE_VS_REQUESTED = 'capture_vs_requested';
    public const CAUSE_REQUESTED_VS_ORDER_TOTAL = 'requested_vs_order_total';

    private const PATTERN = '/^(\d{1,14})(?:\.(\d{1,4}))?$/';
    private const MIN_PRECISION = 0;
    private const MAX_PRECISION = 3;
    private const FALLBACK_PRECISION = 2;

    /** @var array<string,int> per-request memo, keyed by upper-cased currency code */
    private array $precisionCache = [];

    public function __construct(
        private readonly Format $priceFormat
    ) {
    }

    /**
     * Minor-unit digits for a currency (0..3).
     *
     * A blank or unknown code falls back to 2: guessing a precision only ever
     * makes the segment-1 guard stricter than reality, never looser, and an empty
     * currency is already rejected downstream by isSameCurrency().
     */
    public function currencyPrecision(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));
        if ($code === '') {
            return self::FALLBACK_PRECISION;
        }

        if (!isset($this->precisionCache[$code])) {
            $precision = self::FALLBACK_PRECISION;
            try {
                $format = $this->priceFormat->getPriceFormat(null, $code);
                if (is_array($format) && isset($format['precision'])) {
                    $precision = (int)$format['precision'];
                }
            } catch (\Throwable $e) {
                // Unknown currency: keep the conservative default rather than fail
                // a checkout over a formatting lookup.
                $precision = self::FALLBACK_PRECISION;
            }
            $this->precisionCache[$code] = max(self::MIN_PRECISION, min(self::MAX_PRECISION, $precision));
        }

        return $this->precisionCache[$code];
    }

    /**
     * Segment 1: normalise an order amount into a legal amount for its currency.
     *
     * @return array{value:string, scaled:int, delta_scaled:int}
     * @throws LocalizedException when the input is not a decimal, or when rounding
     *         would move the amount by one minor unit or more (corrupt grand_total
     *         or a precision bug - never take that to PayPal).
     */
    public function normalize(string $orderAmount, string $currencyCode): array
    {
        $precision = $this->currencyPrecision($currencyCode);
        $scaled = $this->toScaledInt($orderAmount);
        if ($scaled === null) {
            throw new LocalizedException(__(
                'The order amount "%1" is not a valid amount and cannot be sent to PayPal.',
                mb_substr(trim($orderAmount), 0, 32)
            ));
        }

        $factor = 10 ** (self::SCALE - $precision);
        $normalizedScaled = $this->roundToFactor($scaled, $factor);
        $delta = $normalizedScaled - $scaled;

        if (abs($delta) >= $factor) {
            throw new LocalizedException(__(
                'The order amount %1 %2 cannot be represented in this currency without changing it by %3 minor units.',
                trim($orderAmount),
                strtoupper(trim($currencyCode)),
                (string)(int)(abs($delta) / $factor)
            ));
        }

        return [
            'value' => $this->formatScaledInt($normalizedScaled, $precision),
            'scaled' => $normalizedScaled,
            'delta_scaled' => $delta,
        ];
    }

    /**
     * Decimal string to 1e-4 integer. Rejects sign, exponent, >4 decimals, blanks.
     */
    public function toScaledInt(string $decimal): ?int
    {
        $value = trim($decimal);
        if ($value === '' || !preg_match(self::PATTERN, $value, $matches)) {
            return null;
        }

        return (int)($matches[1] . str_pad($matches[2] ?? '', self::SCALE, '0'));
    }

    public function isSameCurrency(string $left, string $right): bool
    {
        $left = strtoupper(trim($left));

        return $left !== '' && $left === strtoupper(trim($right));
    }

    /**
     * Segments 2 + 3. Pure function: no IO, no ObjectManager, unit-testable.
     *
     * Judgment order is fixed (ARCH §10.1.4):
     *   invalid_format -> currency_mismatch -> capture_vs_requested -> requested_vs_order_total
     *
     * @return array{ok:bool, cause:?string, diff_scaled:?int}
     */
    public function validateCapture(
        string $requestedValue,
        string $requestedCurrency,
        string $captureValue,
        string $captureCurrency,
        string $orderGrandTotal
    ): array {
        $requestedScaled = $this->toScaledInt($requestedValue);
        $captureScaled = $this->toScaledInt($captureValue);
        $orderScaled = $this->toScaledInt($orderGrandTotal);

        if ($requestedScaled === null || $captureScaled === null || $orderScaled === null) {
            return ['ok' => false, 'cause' => self::CAUSE_INVALID_FORMAT, 'diff_scaled' => null];
        }

        if (!$this->isSameCurrency($requestedCurrency, $captureCurrency)) {
            return ['ok' => false, 'cause' => self::CAUSE_CURRENCY_MISMATCH, 'diff_scaled' => null];
        }

        $diff = $captureScaled - $requestedScaled;
        if ($diff !== 0) {
            return ['ok' => false, 'cause' => self::CAUSE_CAPTURE_VS_REQUESTED, 'diff_scaled' => $diff];
        }

        $diff = $requestedScaled - $orderScaled;
        if ($diff !== 0) {
            return ['ok' => false, 'cause' => self::CAUSE_REQUESTED_VS_ORDER_TOTAL, 'diff_scaled' => $diff];
        }

        return ['ok' => true, 'cause' => null, 'diff_scaled' => 0];
    }

    /**
     * Formats a 1e-4 integer as a currency-precision string.
     *
     * Additive helper (not in §10.1.4's list): line-item aggregates such as
     * item_total are computed as integers and still have to be rendered at the
     * currency precision. Rounding here is idempotent for already-rounded input.
     */
    public function formatScaled(int $scaled, string $currencyCode): string
    {
        $precision = $this->currencyPrecision($currencyCode);
        $factor = 10 ** (self::SCALE - $precision);

        return $this->formatScaledInt($this->roundToFactor($scaled, $factor), $precision);
    }

    /**
     * Rounds a 1e-4 integer to the nearest multiple of $factor, half away from zero.
     * Integer-only on purpose: no float can sneak into the money path.
     */
    public function roundToFactor(int $scaled, int $factor): int
    {
        if ($factor <= 1) {
            return $scaled;
        }

        $half = intdiv($factor, 2);

        return $scaled >= 0
            ? intdiv($scaled + $half, $factor) * $factor
            : -intdiv(-$scaled + $half, $factor) * $factor;
    }

    /**
     * Compact, log-safe description of an amount. Only digits and a 3-letter code.
     */
    public function describe(string $value, string $currency): string
    {
        $value = trim($value);
        $currency = strtoupper(trim($currency));

        return mb_substr(
            sprintf('%s %s', $value === '' ? 'n/a' : $value, $currency === '' ? 'n/a' : $currency),
            0,
            40
        );
    }

    private function formatScaledInt(int $scaled, int $precision): string
    {
        $whole = intdiv($scaled, 10000);
        $fraction = $scaled % 10000;
        if ($precision === 0) {
            return (string)$whole;
        }

        return $whole . '.' . substr(str_pad((string)$fraction, self::SCALE, '0', STR_PAD_LEFT), 0, $precision);
    }
}
