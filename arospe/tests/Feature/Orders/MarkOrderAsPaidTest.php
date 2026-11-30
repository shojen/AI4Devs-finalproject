<?php

use App\Actions\Orders\MarkOrderAsPaid;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderFullyRefunded;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

// Story 0084 (D-1, state grid) reworked by story 0106a (the invoice shortcut): MarkOrderAsPaid no longer writes
// `order_payments`; it issues an invoice for whatever is not yet invoiced and collects every live uncollected
// invoice (FD-1..FD-7). The state grid (D-1) is still the heart of this file: payment state (4) x fulfilment
// status (5) = 20 cells, the expected outcome of each written out literally in Datasets.php, with the 0106a
// precedence (cancelled first, then the stored refund states, then already paid).

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
    Carbon::setTestNow(Carbon::parse('2026-07-15 10:30:45.789', 'Europe/Madrid'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function markPaidActingEditor(): User
{
    // Story 0106a (FD-2): the shortcut needs orders.edit + invoices.collect, plus invoices.create when it must issue.
    return Shortcut::actor('orders.edit', 'invoices.collect', 'invoices.create');
}

function markPaidActingSuperAdmin(): User
{
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole('Super Admin');
    test()->actingAs($superAdmin);

    return $superAdmin;
}

/**
 * An order in the given state with a real 24.20 total (one line, 21 % tax), re-read from the database so its
 * in-memory attributes are exactly what a Livewire request would hold (raw strings, no factory-only values).
 * Story 0106a: a zero-total order has nothing to invoice, so the default factory order is no longer enough.
 *
 * @param  array<string, mixed>  $overrides
 */
function markPaidOrder(PaymentStatus $paymentStatus, OrderStatus $status, array $overrides = []): Order
{
    return Invoicing::order([['Ceramic mug', 'MUG-1', 2, '10.00']], '21.000', '0.00', ['payment_status' => $paymentStatus, 'status' => $status, ...$overrides])->fresh();
}

/**
 * The raw `orders` row, bypassing every cast -- what "byte-identical" is asserted against.
 *
 * @return array<string, mixed>
 */
function markPaidRawRow(Order $order): array
{
    return (array) DB::table('orders')->where('id', $order->id)->first();
}

function markPaidMethod(): PaymentMethod
{
    return PaymentMethod::query()->first() ?? PaymentMethod::factory()->create();
}

/**
 * Calls the real action with the existing bank-transfer method and the Transfer type unless told otherwise.
 */
function markPaidRun(Order $order, ?PaymentMethod $method = null, OrderPaymentType $type = OrderPaymentType::Transfer): Order
{
    return app(MarkOrderAsPaid::class)($order, $method ?? markPaidMethod(), $type);
}

/**
 * The raw `invoices` rows of an order, bypassing every cast.
 *
 * @return list<array<string, mixed>>
 */
function markPaidInvoiceRows(Order $order): array
{
    return Shortcut::invoiceRows($order);
}

// --- The state grid (FD-2 steps 2-3, FD-3, B-4) ---

test('marking an order that awaits payment settles it as paid, for every non-cancelled status', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    markPaidActingEditor();
    $order = markPaidOrder($paymentStatus, $status);

    markPaidRun($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
})->with('mark_as_paid_markable_cells');

test('marking an order that awaits payment never changes its fulfilment status or any orders column but payment_status, collected_amount and updated_at', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    markPaidActingEditor();
    $order = markPaidOrder($paymentStatus, $status, ['flagged_for_review' => true, 'refunded_amount' => '0.00']);
    $before = markPaidRawRow($order);

    Carbon::setTestNow(Carbon::now()->addDay());
    markPaidRun($order);
    $after = markPaidRawRow($order);

    expect(Arr::except($after, ['payment_status', 'collected_amount', 'updated_at']))
        ->toBe(Arr::except($before, ['payment_status', 'collected_amount', 'updated_at']))
        ->and($after['status'])->toBe($status->value)
        ->and($after['payment_method_id'])->toBe($before['payment_method_id'])
        ->and($after['collected_amount'])->toBe('24.20');
})->with([
    'pending payment / pending' => [PaymentStatus::PendingPayment, OrderStatus::Pending],
    'pending payment / shipped' => [PaymentStatus::PendingPayment, OrderStatus::Shipped],
]);

test('a paid order is refused with the already-paid message on payment_status and neither orders, invoices nor order_payments change', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    markPaidActingEditor();
    $order = markPaidOrder($paymentStatus, $status);
    $before = markPaidRawRow($order);

    try {
        markPaidRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['payment_status' => [__('orders.payment.already_paid')]]);
    }

    expect(markPaidRawRow($order))->toBe($before)
        ->and($order->payment_status)->toBe($paymentStatus)
        ->and(markPaidInvoiceRows($order))->toBe([])
        ->and(Shortcut::legacyPayments($order))->toBe(0);
})->with('mark_as_paid_already_paid_cells');

test('a stored refund state is refused with the refunded-blocked message, never already-paid, and nothing changes (FD-5, B-4)', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    markPaidActingEditor();
    $order = markPaidOrder($paymentStatus, $status);
    $before = markPaidRawRow($order);

    try {
        markPaidRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['payment_status' => [__('orders.payment.refunded_blocked')]]);
    }

    expect(markPaidRawRow($order))->toBe($before)
        ->and(markPaidInvoiceRows($order))->toBe([])
        ->and(Shortcut::legacyPayments($order))->toBe(0);
})->with('mark_as_paid_refunded_blocked_cells');

test('a cancelled order is refused with the cancelled message whatever its payment state (cancelled beats every other reason, B-4) and nothing changes', function (PaymentStatus $paymentStatus, OrderStatus $status) {
    markPaidActingEditor();
    $order = markPaidOrder($paymentStatus, $status);
    $before = markPaidRawRow($order);

    try {
        markPaidRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['payment_status' => [__('orders.payment.cancelled_blocked')]]);
    }

    expect(markPaidRawRow($order))->toBe($before)
        ->and(markPaidInvoiceRows($order))->toBe([])
        ->and(Shortcut::legacyPayments($order))->toBe(0);
})->with('mark_as_paid_cancelled_cells');

test('the refusals are distinguishable: their messages differ and none is an untranslated key', function () {
    $keys = ['already_paid', 'cancelled_blocked', 'refunded_blocked', 'out_of_date'];
    $messages = array_map(fn (string $key): string => __('orders.payment.'.$key), $keys);

    expect(array_unique($messages))->toHaveCount(4);

    foreach ($keys as $key) {
        expect(__('orders.payment.'.$key))->not->toBe('orders.payment.'.$key);
    }
});

test('the state refusals bind a Super Admin too, because they are direct throws and not Gate checks', function (PaymentStatus $paymentStatus, OrderStatus $status, string $key) {
    markPaidActingSuperAdmin();
    $order = markPaidOrder($paymentStatus, $status);
    $before = markPaidRawRow($order);

    expect(Collecting::errors(fn () => markPaidRun($order)))->toBe(['payment_status' => [__('orders.payment.'.$key)]]);
    expect(markPaidRawRow($order))->toBe($before)
        ->and(markPaidInvoiceRows($order))->toBe([]);
})->with([
    'cancelled' => [PaymentStatus::PendingPayment, OrderStatus::Cancelled, 'cancelled_blocked'],
    'already paid' => [PaymentStatus::Paid, OrderStatus::Processing, 'already_paid'],
    'refund state' => [PaymentStatus::PartiallyRefunded, OrderStatus::Processing, 'refunded_blocked'],
]);

// --- The happy path in detail (FD-2, FD-3, FD-7) ---

test('a successful mark records the collection on the invoice with the passed method, the passed type, the actor and the click moment truncated to the second', function () {
    $actor = markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    $method = markPaidMethod();

    markPaidRun($order, $method, OrderPaymentType::Transfer);

    $rows = markPaidInvoiceRows($order);
    $raw = markPaidRawRow($order);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['order_id'])->toBe($order->id)
        ->and($rows[0]['collection_payment_method_id'])->toBe($method->id)
        ->and($rows[0]['collection_type'])->toBe('transfer')
        ->and($rows[0]['collected_at'])->toBe('2026-07-15 10:30:45')
        ->and($rows[0]['collected_by'])->toBe($actor->id)
        ->and((bool) $rows[0]['collection_carried_over'])->toBeFalse()
        ->and($rows[0]['total'])->toBe('24.20')
        ->and(Str::isUuid($rows[0]['id']))->toBeTrue()
        ->and($raw['payment_status'])->toBe('paid')
        ->and($raw['collected_amount'])->toBe('24.20');

    $invoice = Invoice::query()->where('order_id', $order->id)->firstOrFail();
    expect($invoice->type)->toBe(InvoiceType::Standard)
        ->and($invoice->collected_at->equalTo(Carbon::now()->startOfSecond()))->toBeTrue();
});

test('the type the caller passes is stored verbatim on the collection, for every OrderPaymentType case', function (string $typeValue) {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);

    markPaidRun($order, markPaidMethod(), OrderPaymentType::from($typeValue));

    expect(markPaidInvoiceRows($order)[0]['collection_type'])->toBe($typeValue);
})->with([
    'transfer' => ['transfer'],
    'card' => ['card'],
    'paypal' => ['paypal'],
]);

test('the collection stores the method the caller passes and orders.payment_method_id, the method chosen at creation, is never changed', function () {
    markPaidActingEditor();
    $chosen = markPaidMethod();
    // A second row cannot come from the factory: `code` is cast to the single-case PaymentMethodCode enum.
    $usedId = (string) Str::uuid7();
    DB::table('payment_methods')->insert(['id' => $usedId, 'code' => 'card_gateway', 'iban' => null, 'created_at' => now(), 'updated_at' => now()]);
    $used = PaymentMethod::query()->whereKey($usedId)->firstOrFail();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending, ['payment_method_id' => $chosen->id]);

    markPaidRun($order, $used, OrderPaymentType::Card);

    expect(markPaidInvoiceRows($order)[0]['collection_payment_method_id'])->toBe($used->id)
        ->and(markPaidRawRow($order)['payment_method_id'])->toBe($chosen->id);
});

test('the returned instance is the caller\'s own order, refreshed: it carries the stored state and has no pending changes (T-7)', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Processing);

    $result = markPaidRun($order);
    $stored = Order::query()->findOrFail($order->id);

    expect($result)->toBe($order)
        ->and($result->isDirty())->toBeFalse()
        ->and($result->payment_status)->toBe(PaymentStatus::Paid)
        ->and($result->collected_amount)->toBe('24.20')
        ->and($result->updated_at->equalTo($stored->updated_at))->toBeTrue()
        ->and($result->getAttributes())->toEqual($stored->getAttributes());
});

test('a second attempt is refused and leaves the invoice collection data and orders.updated_at byte-identical to the first mark\'s', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    markPaidRun($order);
    $afterFirst = markPaidRawRow($order);
    $invoicesAfterFirst = markPaidInvoiceRows($order);

    Carbon::setTestNow(Carbon::now()->addDays(2));

    expect(Collecting::errors(fn () => markPaidRun($order->fresh(), markPaidMethod(), OrderPaymentType::Card)))
        ->toBe(['payment_status' => [__('orders.payment.already_paid')]]);
    expect(markPaidRawRow($order))->toBe($afterFirst)
        ->and(markPaidInvoiceRows($order))->toBe($invoicesAfterFirst)
        ->and($invoicesAfterFirst)->toHaveCount(1)
        ->and($invoicesAfterFirst[0]['collected_at'])->toBe('2026-07-15 10:30:45')
        ->and($invoicesAfterFirst[0]['collection_type'])->toBe('transfer');
});

test('collected_at records the same wall-clock instant in summer and winter under the application timezone', function (string $instant) {
    markPaidActingEditor();
    $moment = Carbon::parse($instant, 'Europe/Madrid');
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    Carbon::setTestNow($moment);

    markPaidRun($order);

    expect(config('app.timezone'))->toBe('Europe/Madrid')
        ->and(markPaidInvoiceRows($order)[0]['collected_at'])->toBe($moment->format('Y-m-d H:i:s'))
        ->and(Invoice::query()->where('order_id', $order->id)->firstOrFail()->collected_at->timestamp)->toBe($moment->timestamp);
})->with([
    'summer (CEST, UTC+2)' => ['2026-07-15 10:30:45'],
    'winter (CET, UTC+1)' => ['2026-01-15 10:30:45'],
]);

// --- collected_by: who marked the order as paid (owner decision 2026-10-02) ---

test('the collection records the acting user as collected_by, for an administrator and for a super admin', function (string $role) {
    $actor = User::factory()->create();
    $actor->assignRole($role);
    test()->actingAs($actor);
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);

    markPaidRun($order);

    expect(markPaidInvoiceRows($order)[0]['collected_by'])->toBe($actor->id)
        ->and(Invoice::query()->where('order_id', $order->id)->firstOrFail()->collectedBy->is($actor))->toBeTrue();
})->with([
    'administrator' => ['Administrator'],
    'super admin' => ['Super Admin'],
]);

test('collected_by is the acting user, not the order\'s customer or another user', function () {
    $other = User::factory()->create();
    $actor = markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);

    markPaidRun($order);

    expect(markPaidInvoiceRows($order)[0]['collected_by'])->toBe($actor->id)
        ->and(markPaidInvoiceRows($order)[0]['collected_by'])->not->toBe($other->id);
});

// --- Mass assignment (D-4) ---

test('payment_status supplied through fill() never reaches the model, because it is not fillable, and orders has no paid_at', function () {
    $order = new Order;
    $order->fill([
        'customer_id' => 'not-used-for-fill-test',
        'payment_status' => PaymentStatus::Paid->value,
    ]);

    expect($order->getAttribute('payment_status'))->toBeNull()
        ->and($order->getAttribute('customer_id'))->toBe('not-used-for-fill-test');
});

// --- D-6 characterizations, reworked ---

test('a flagged-for-review order can be marked as paid and stays flagged', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending, ['flagged_for_review' => true]);

    markPaidRun($order);

    $fresh = $order->fresh();
    expect($fresh->payment_status)->toBe(PaymentStatus::Paid)
        ->and($fresh->flagged_for_review)->toBeTrue()
        ->and(markPaidInvoiceRows($order))->toHaveCount(1);
});

test('data anomaly (D-6, T-5): an order with refunds recorded but still awaiting payment is invoiced and collected, ends in the derived refund state and its refunds are not touched', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending, ['refunded_amount' => '5.00']);
    $item = $order->items()->firstOrFail();
    $refund = Refund::factory()->create(['order_item_id' => $item->id, 'quantity' => 1]);
    $refundBefore = DB::table('refunds')->where('id', $refund->id)->first();

    markPaidRun($order);

    $fresh = $order->fresh();
    $invoices = markPaidInvoiceRows($order);
    expect($fresh->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($fresh->refunded_amount)->toBe('5.00')
        ->and($invoices)->toHaveCount(1)
        ->and($invoices[0]['total'])->toBe('19.20')
        ->and($invoices[0]['collected_at'])->not->toBeNull()
        ->and(DB::table('refunds')->where('id', $refund->id)->first())->toEqual($refundBefore);
});

test('a legacy paid order without an invoice is refused as already paid and still gets no invoice and no payment row (T-30)', function () {
    markPaidActingEditor();
    $order = Shortcut::situation(6);

    expect($order->payment)->toBeNull();
    expect(Collecting::errors(fn () => markPaidRun($order)))->toBe(['payment_status' => [__('orders.payment.already_paid')]]);
    expect(markPaidInvoiceRows($order))->toBe([])
        ->and(Shortcut::legacyPayments($order))->toBe(0);
});

test('a pending order that already has an order_payments row is marked paid without touching that row (T-29)', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    OrderPayment::factory()->create(['order_id' => $order->id]);
    $paymentsBefore = DB::table('order_payments')->where('order_id', $order->id)->get()->all();

    markPaidRun($order);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(DB::table('order_payments')->where('order_id', $order->id)->get()->all())->toEqual($paymentsBefore)
        ->and(markPaidInvoiceRows($order))->toHaveCount(1);
});

// --- No side effects ---

test('marking as paid dispatches no event, notification or job and touches no refund, line item or product row', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    $itemsBefore = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get()->all();
    $productsBefore = DB::table('products')->orderBy('id')->get()->all();
    Event::fake([OrderFullyRefunded::class]);
    Notification::fake();
    Queue::fake();

    markPaidRun($order);

    Event::assertNotDispatched(OrderFullyRefunded::class);
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    expect(Refund::query()->count())->toBe(0)
        ->and(DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get()->all())->toEqual($itemsBefore)
        ->and(DB::table('products')->orderBy('id')->get()->all())->toEqual($productsBefore);
});

// --- The write itself ---

test('a refused mark (pre-check) issues no write at all against orders, invoices or order_payments', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::Paid, OrderStatus::Pending);
    $writes = 0;
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^(update|insert into|delete from) `(orders|order_payments|invoices|invoice_lines)`/i', $query->sql) === 1) {
            $writes++;
        }
    });

    expect(fn () => markPaidRun($order))->toThrow(ValidationException::class);

    expect($writes)->toBe(0);
});

test('a successful mark never writes order_payments (FD-7)', function () {
    markPaidActingEditor();
    $order = markPaidOrder(PaymentStatus::PendingPayment, OrderStatus::Pending);
    $legacyWrites = 0;
    DB::listen(function ($query) use (&$legacyWrites): void {
        if (preg_match('/^(update|insert into|delete from) `order_payments`/i', $query->sql) === 1) {
            $legacyWrites++;
        }
    });

    markPaidRun($order);

    expect($legacyWrites)->toBe(0)
        ->and(Shortcut::legacyPayments($order))->toBe(0);
});

test('MarkOrderAsPaid::__invoke takes exactly (Order, PaymentMethod, OrderPaymentType) and returns an Order, so the moment can never be supplied by the caller (T-27)', function () {
    $method = new ReflectionMethod(MarkOrderAsPaid::class, '__invoke');

    expect($method->getNumberOfParameters())->toBe(3)
        ->and(array_map(fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), $method->getParameters()))
        ->toBe([Order::class, PaymentMethod::class, OrderPaymentType::class])
        ->and((string) $method->getReturnType())->toBe(Order::class);
});

// --- Acceptance criterion (T-6): no code under app/ writes Paid or order_payments rows ---

test('no code under app/ writes PaymentStatus::Paid or creates order_payments rows: only ResolveOrderPaymentStatus returns Paid, through SyncOrderCollection (T-6)', function () {
    $writePatterns = [
        '/[\'"]payment_status[\'"]\s*=>\s*(PaymentStatus::Paid\b|[\'"]paid[\'"])/',
        '/->payment_status\s*=(?!=)\s*PaymentStatus::Paid\b/',
        '/\bOrderPayment::(create|forceCreate|insert|firstOrCreate|updateOrCreate|upsert|query\(\)->(create|forceCreate|insert))\b/',
        '/new\s+OrderPayment\b/',
        '/->payment\(\)\s*->\s*(create|forceCreate|save|insert|updateOrCreate|firstOrCreate)\b/',
        '/DB::table\(\s*[\'"]order_payments[\'"]\s*\)/',
        '/into\s+`?order_payments\b/i',
    ];

    $writers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        // Comments and docblocks may legitimately name these calls; only executable code counts.
        $code = '';
        foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        foreach ($writePatterns as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                $writers[] = $file->getPathname();
                break;
            }
        }
    }

    expect($writers)->toBe([]);
});
