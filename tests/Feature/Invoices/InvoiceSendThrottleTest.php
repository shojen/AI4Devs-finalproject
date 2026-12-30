<?php

/**
 * Story 0109a (FD-9) -- the per-order send throttle of SendInvoice and SendOrderInvoices.
 *
 * The API these tests fix for `App\Actions\Invoices\ThrottleInvoiceSend` (the implementer follows it):
 *
 *   public const MAX_ATTEMPTS = 5;            // recorded sends per order per window
 *   public const DECAY_SECONDS = 3600;        // fixed window, starts at the first counted send
 *   public static function key(string $orderId): string               // 'invoice-send:order:{orderId}'
 *   public function assertWithinLimit(string $orderId, ?User $actor): void
 *       // RateLimiter::tooManyAttempts(key, 5): on true, logs `send_rate_limited` through
 *       // LogRefusedPrivilegedAttempt::log($actor, 'send_rate_limited') at most once per window (a second
 *       // RateLimiter::attempt on 'invoice-send-log:'.key, 1 per 3600 s, as CreateUser does), then throws
 *       // ValidationException::withMessages(['invoice' => [__('invoices.errors.send_throttled')]]).
 *       // Called right after the `send` authorization and before any state read or issue.
 *   public function record(string $orderId): void                     // RateLimiter::hit(key, 3600)
 *       // Called once per successful call (one e-mail, whatever its attachment count), only after the
 *       // deliveries were recorded; a refused or failed send never reaches it.
 *   public function throttledOrderIds(array $orderIds): array         // list<string>
 *       // ONE Cache::store(config('cache.limiter'))->many() read of every counter key and its ':timer'
 *       // key: throttled = counter >= 5 and timer present. Never writes (no put/increment/forget).
 *
 * The tests below exercise the throttle through the two actions and `throttledOrderIds()`; only the
 * key 'invoice-send:order:{orderId}', the log reason, the message key and the numbers are contractual.
 */

use App\Actions\Invoices\IssueAutomaticInvoice;
use App\Actions\Invoices\SendInvoice;
use App\Actions\Invoices\SendOrderInvoices;
use App\Actions\Invoices\ThrottleInvoiceSend;
use App\Models\Invoice;
use App\Models\InvoiceDelivery;
use App\Models\Order;
use App\Notifications\InvoiceSent;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\Dashboard\DomainQueryLog;
use Tests\Support\Invoices\Automating;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\Describing;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Invoices\Numbering;

/**
 * The first validation message of a refused call, keyed by its field, or [] when it did not refuse.
 *
 * @return array<string, list<string>>
 */
function sendRefusal(Closure $callback): array
{
    return Delivering::refusal($callback);
}

/**
 * @return array{0: Order, 1: Invoice}
 */
function orderWithInvoice(): array
{
    $order = Invoicing::thousandOrder();

    return [$order, Delivering::invoice($order)];
}

describe('with a signed-in sender', function () {
    beforeEach(function () {
        Delivering::prepare();
        $this->actor = Delivering::sender('invoices.send', 'invoices.create');
    });

    // S-1
    it('accepts five sends of one order and refuses the sixth, recording nothing', function () {
        [$order, $invoice] = orderWithInvoice();

        for ($i = 0; $i < 5; $i++) {
            app(SendOrderInvoices::class)($order);
        }

        $errors = sendRefusal(fn () => app(SendOrderInvoices::class)($order));

        expect(array_keys($errors))->toBe(['invoice'])
            ->and($errors['invoice'][0])->toBe(__('invoices.errors.send_throttled'))
            ->and(InvoiceDelivery::query()->where('invoice_id', $invoice->id)->count())->toBe(5)
            ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);
        Notification::assertSentOnDemandTimes(InvoiceSent::class, 5);
    });

    it('refuses the sixth send before issuing anything for an order with no invoice', function () {
        $order = Invoicing::thousandOrder();
        Describing::hit($order, 5);
        $before = Numbering::snapshot();

        $errors = sendRefusal(fn () => app(SendOrderInvoices::class)($order));

        expect(array_keys($errors))->toBe(['invoice'])
            ->and($errors['invoice'][0])->toBe(__('invoices.errors.send_throttled'))
            ->and(Invoice::query()->count())->toBe(0)
            ->and(InvoiceDelivery::query()->count())->toBe(0)
            ->and(Numbering::snapshot())->toBe($before);
        Notification::assertNothingSent();
    });

    it('refuses the sixth invoice send with the same message and no delivery', function () {
        [$order, $invoice] = orderWithInvoice();
        Describing::hit($order, 5);

        $errors = sendRefusal(fn () => app(SendInvoice::class)($invoice));

        expect(array_keys($errors))->toBe(['invoice'])
            ->and($errors['invoice'][0])->toBe(__('invoices.errors.send_throttled'))
            ->and(InvoiceDelivery::query()->count())->toBe(0);
        Notification::assertNothingSent();
    });

    it('has the throttle message in both languages', function () {
        expect(__('invoices.errors.send_throttled', [], 'en'))->toBe('Too many sends for this order. Try again later.')
            ->and(__('invoices.errors.send_throttled', [], 'es'))->toBe('Demasiados envíos para este pedido. Inténtalo más tarde.');
    });

    it('lets a send through again once the window of the first counted send has passed', function () {
        [$order] = orderWithInvoice();
        Describing::hit($order, 5);

        expect(sendRefusal(fn () => app(SendOrderInvoices::class)($order)))->not->toBe([]);

        $this->travel(3601)->seconds();

        expect(app(SendOrderInvoices::class)($order))->toHaveCount(1)
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(1);
    });

    // S-2
    it('logs the throttle refusal once per window, not once per refused call', function () {
        [$order] = orderWithInvoice();
        Describing::hit($order, 5);
        Log::spy();

        foreach (range(1, 3) as $ignored) {
            sendRefusal(fn () => app(SendOrderInvoices::class)($order));
        }

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
                && ($context['ability'] ?? null) === 'send_rate_limited'
                && ($context['actor_id'] ?? null) === $this->actor->id)
            ->once();
    });

    it('logs the refusal again for a burst in the next window, the log marker ending with the throttle window', function () {
        [$order] = orderWithInvoice();
        Describing::hit($order, 5);
        $this->travel(1800)->seconds();
        Log::spy();

        sendRefusal(fn () => app(SendOrderInvoices::class)($order));

        $this->travel(1801)->seconds();
        Describing::hit($order, 5);

        sendRefusal(fn () => app(SendOrderInvoices::class)($order));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
                && ($context['ability'] ?? null) === 'send_rate_limited')
            ->twice();
    });

    // S-3
    it('does not count refused sends (a state refusal) against the quota', function () {
        [$order] = orderWithInvoice();
        $order->customer->forceFill(['email' => 'not-an-address'])->save();

        foreach (range(1, 6) as $ignored) {
            $errors = sendRefusal(fn () => app(SendOrderInvoices::class)($order));

            expect($errors['invoice'][0])->toBe(__('invoices.errors.customer_email_unusable'));
        }

        expect(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(0);

        $order->customer->forceFill(['email' => 'customer@example.test'])->save();

        for ($i = 0; $i < 5; $i++) {
            app(SendOrderInvoices::class)($order);
        }

        expect(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(5);
    });

    it('does not count a refused send after four counted ones, so the fifth still goes out', function () {
        [$order, $invoice] = orderWithInvoice();

        for ($i = 0; $i < 4; $i++) {
            app(SendInvoice::class)($invoice);
        }

        $order->forceFill(['invoice_out_of_date_at' => now()])->save();
        $refused = sendRefusal(fn () => app(SendInvoice::class)($invoice));
        $order->forceFill(['invoice_out_of_date_at' => null])->save();

        expect($refused['invoice'][0])->toBe(__('invoices.errors.out_of_date'))
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(4)
            ->and(app(SendInvoice::class)($invoice)->is_copy)->toBeTrue()
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(5);
    });

    it('does not count a send that issued the invoice but could not queue it', function () {
        $order = Invoicing::thousandOrder();
        $armed = true;

        DB::listen(function ($query) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($query->sql), 'insert into `invoice_deliveries`')) {
                throw new RuntimeException('delivery recording failed');
            }
        });

        $errors = sendRefusal(fn () => app(SendOrderInvoices::class)($order));
        $armed = false;

        expect(array_keys($errors))->toBe(['delivery'])
            ->and($errors['delivery'][0])->toBe(__('invoices.errors.issued_but_not_queued'))
            ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(0);
    });

    it('counts one send per call whatever the number of attachments', function () {
        $order = Invoicing::thousandOrder();
        Delivering::invoice($order, ['total' => '300.00']);
        Delivering::invoice($order, ['total' => '300.00']);
        Delivering::invoice($order, ['total' => '400.00']);

        $deliveries = app(SendOrderInvoices::class)($order);

        expect($deliveries)->toHaveCount(3)
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(1);
    });

    // S-4
    it('keeps the count per order: another order of the same customer and actor still sends', function () {
        [$throttled] = orderWithInvoice();
        $other = Invoicing::order(customer: $throttled->customer);
        $otherInvoice = Delivering::invoice($other);
        Describing::hit($throttled, 5);

        expect(sendRefusal(fn () => app(SendOrderInvoices::class)($throttled)))->not->toBe([])
            ->and(app(SendOrderInvoices::class)($other))->toHaveCount(1)
            ->and(app(SendInvoice::class)($otherInvoice)->is_copy)->toBeTrue()
            ->and(RateLimiter::attempts(Describing::throttleKey($other)))->toBe(2)
            ->and(RateLimiter::attempts(Describing::throttleKey($throttled)))->toBe(5);
    });

    // S-5
    it('shares one counter between the two send actions', function (array $first, array $second, string $sixth) {
        [$order, $invoice] = orderWithInvoice();
        $send = [
            'order' => fn () => app(SendOrderInvoices::class)($order),
            'invoice' => fn () => app(SendInvoice::class)($invoice),
        ];

        foreach ($first as $name) {
            $send[$name]();
        }

        foreach ($second as $name) {
            $send[$name]();
        }

        $errors = sendRefusal($send[$sixth]);

        expect($errors['invoice'][0] ?? null)->toBe(__('invoices.errors.send_throttled'))
            ->and(InvoiceDelivery::query()->where('invoice_id', $invoice->id)->count())->toBe(5);
    })->with([
        'three order sends, two invoice sends, then an order send' => [['order', 'order', 'order'], ['invoice', 'invoice'], 'order'],
        'three invoice sends, two order sends, then an invoice send' => [['invoice', 'invoice', 'invoice'], ['order', 'order'], 'invoice'],
        'five order sends, then an invoice send' => [['order', 'order', 'order', 'order', 'order'], [], 'invoice'],
        'five invoice sends, then an order send' => [['invoice', 'invoice', 'invoice', 'invoice', 'invoice'], [], 'order'],
    ]);
});

// S-6
describe('the automatic issue-and-send of story 0105', function () {
    it('is not counted: after it, the order still takes five manual sends', function () {
        Automating::prepare();
        $order = Automating::createOrder();

        expect(InvoiceDelivery::query()->count())->toBe(1)
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(0);

        Delivering::sender('invoices.send');

        for ($i = 0; $i < 5; $i++) {
            app(SendOrderInvoices::class)($order);
        }

        $errors = sendRefusal(fn () => app(SendOrderInvoices::class)($order));

        expect($errors['invoice'][0] ?? null)->toBe(__('invoices.errors.send_throttled'));
    });

    it('is not refused when the order already has five counted sends', function () {
        Automating::prepare();
        $order = Invoicing::thousandOrder();
        Describing::hit($order, 5);

        app(IssueAutomaticInvoice::class)($order->id);

        expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1)
            ->and(InvoiceDelivery::query()->count())->toBe(1)
            ->and(RateLimiter::attempts(Describing::throttleKey($order)))->toBe(5);
    });
});

// S-7
describe('DomainQueryLog scopes', function () {
    it('keeps counting only the dashboard tables when no scope is given', function () {
        $counts = DomainQueryLog::capture(function (): void {
            DB::table('orders')->count();
            DB::table('invoices')->count();
        });

        expect(array_keys($counts))->toBe(DomainQueryLog::TABLES)
            ->and($counts['orders'])->toBe(1)
            ->and(DomainQueryLog::statements(fn () => DB::table('invoices')->count()))->toBe(0)
            ->and(DomainQueryLog::statements(fn () => DB::table('orders')->count()))->toBe(1);
    });

    it('counts the invoicing tables when asked to', function () {
        $counts = DomainQueryLog::capture(function (): void {
            DB::table('invoices')->count();
            DB::table('invoice_deliveries')->count();
            DB::table('invoice_settings')->count();
            DB::table('users')->count();
        }, DomainQueryLog::INVOICING_TABLES);

        expect(DomainQueryLog::INVOICING_TABLES)->toBe(['orders', 'customers', 'invoices', 'invoice_deliveries', 'invoice_settings'])
            ->and(array_keys($counts))->toBe(DomainQueryLog::INVOICING_TABLES)
            ->and($counts)->toBe(['orders' => 0, 'customers' => 0, 'invoices' => 1, 'invoice_deliveries' => 1, 'invoice_settings' => 1])
            ->and(DomainQueryLog::statements(fn () => DB::table('invoices')->count(), DomainQueryLog::INVOICING_TABLES))->toBe(1)
            ->and(DomainQueryLog::statements(fn () => DB::table('users')->count(), DomainQueryLog::INVOICING_TABLES))->toBe(0);
    });

    it('counts a statement once however many scoped tables it joins', function () {
        $statements = DomainQueryLog::statements(fn () => DB::select('select orders.id from orders join customers on customers.id = orders.customer_id'), DomainQueryLog::INVOICING_TABLES);

        expect($statements)->toBe(1);
    });
});

// S-8
describe('throttledOrderIds', function () {
    it('agrees with RateLimiter::tooManyAttempts under, at and over the limit', function (int $hits, bool $throttled) {
        $id = (string) Str::uuid7();
        Describing::hit($id, $hits);

        $ids = app(ThrottleInvoiceSend::class)->throttledOrderIds([$id]);

        expect($ids)->toBe($throttled ? [$id] : [])
            ->and(RateLimiter::tooManyAttempts(Describing::throttleKey($id), 5))->toBe($throttled);
    })->with([
        'no send' => [0, false],
        'four sends' => [4, false],
        'five sends' => [5, true],
        'seven sends' => [7, true],
    ]);

    it('does not report an order whose window has passed', function () {
        $id = (string) Str::uuid7();
        Describing::hit($id, 5);
        $this->travel(3601)->seconds();

        expect(app(ThrottleInvoiceSend::class)->throttledOrderIds([$id]))->toBe([])
            ->and(RateLimiter::tooManyAttempts(Describing::throttleKey($id), 5))->toBeFalse();
    });

    it('does not report a counter that has lost its timer, as tooManyAttempts does not', function () {
        $id = (string) Str::uuid7();
        Cache::put(Describing::throttleKey($id), 5, 3600);

        expect(app(ThrottleInvoiceSend::class)->throttledOrderIds([$id]))->toBe([])
            ->and(RateLimiter::tooManyAttempts(Describing::throttleKey($id), 5))->toBeFalse();
    });

    it('picks the throttled orders out of a mixed list and answers an empty list with an empty list', function () {
        $over = (string) Str::uuid7();
        $at = (string) Str::uuid7();
        $under = (string) Str::uuid7();
        $never = (string) Str::uuid7();
        Describing::hit($over, 6);
        Describing::hit($at, 5);
        Describing::hit($under, 4);
        $throttle = app(ThrottleInvoiceSend::class);

        expect($throttle->throttledOrderIds([$under, $over, $never, $at]))->toEqualCanonicalizing([$over, $at])
            ->and($throttle->throttledOrderIds([]))->toBe([]);
    });

    it('never writes to the application cache, not even for an expired or timer-less counter', function () {
        $expired = (string) Str::uuid7();
        $orphan = (string) Str::uuid7();
        $live = (string) Str::uuid7();
        Describing::hit($expired, 5);
        $this->travel(3601)->seconds();
        Cache::put(Describing::throttleKey($orphan), 5, 3600);
        Describing::hit($live, 5);

        $writes = 0;
        foreach ([KeyWritten::class, KeyForgotten::class, WritingKey::class, ForgettingKey::class, WritingManyKeys::class] as $event) {
            Event::listen($event, function () use (&$writes): void {
                $writes++;
            });
        }

        $result = app(ThrottleInvoiceSend::class)->throttledOrderIds([$expired, $orphan, $live]);

        expect($result)->toBe([$live])
            ->and($writes)->toBe(0);
    });
});
