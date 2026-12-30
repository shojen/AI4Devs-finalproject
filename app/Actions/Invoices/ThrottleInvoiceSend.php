<?php

namespace App\Actions\Invoices;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The per-order send throttle of the two manual invoice sends (story 0109a FD-9): at most five recorded
 * sends per order in a fixed 3600 s window that starts at the first counted send, whoever sends and
 * through whichever of `SendInvoice` / `SendOrderInvoices`; both share the one counter
 * `invoice-send:order:{orderId}`. The automatic issue-and-send of story 0105 never goes through it.
 *
 * The caller checks the limit right after its `send` authorization and before any state is read
 * (`assertWithinLimit`), and consumes one attempt (`record`) only after the call recorded its
 * deliveries, once per call whatever its attachment count. Check-then-hit is not atomic: a concurrent
 * overshoot is accepted, the limit bounds abuse and is not exact.
 *
 * `throttledOrderIds` is the write-free read side for the invoicing describer: unlike
 * `RateLimiter::tooManyAttempts` it never resets an expired counter.
 */
class ThrottleInvoiceSend
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 3600;

    public function __construct(
        private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt,
    ) {}

    /**
     * The limiter key of an order's sends.
     */
    public static function key(string $orderId): string
    {
        return 'invoice-send:order:'.$orderId;
    }

    /**
     * Refuse the send when the order already has the maximum of counted sends in the window; the refusal
     * is logged once per window, not once per refused call.
     *
     * @throws ValidationException
     */
    public function assertWithinLimit(string $orderId, ?User $actor): void
    {
        $key = self::key($orderId);

        if (! RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return;
        }

        // The log marker lives only as long as the throttle window itself (story 0109a Phase 4, F-3), so the
        // refusal of the next window's burst is logged again instead of hiding behind a marker that started later.
        if (RateLimiter::attempt('invoice-send-log:'.$key, maxAttempts: 1, callback: fn (): bool => true, decaySeconds: max(1, RateLimiter::availableIn($key)))) {
            $this->logRefusedPrivilegedAttempt->log($actor, 'send_rate_limited', 'order', $orderId);
        }

        throw ValidationException::withMessages(['invoice' => [__('invoices.errors.send_throttled')]]);
    }

    /**
     * Count one send against the order.
     */
    public function record(string $orderId): void
    {
        RateLimiter::hit(self::key($orderId), self::DECAY_SECONDS);
    }

    /**
     * The orders whose sends are throttled right now, from one cache read and no write.
     *
     * @param  list<string>  $orderIds
     * @return list<string>
     */
    public function throttledOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $keys = [];

        foreach ($orderIds as $orderId) {
            $key = RateLimiter::cleanRateLimiterKey(self::key($orderId));
            $keys[$orderId] = [$key, $key.':timer'];
        }

        $stored = Cache::store(config('cache.limiter'))->many(array_merge(...array_values($keys)));
        $throttled = [];

        foreach ($keys as $orderId => [$counter, $timer]) {
            if ((int) ($stored[$counter] ?? 0) >= self::MAX_ATTEMPTS && ($stored[$timer] ?? null) !== null) {
                $throttled[] = (string) $orderId;
            }
        }

        return $throttled;
    }
}
