<?php

use App\Actions\Orders\MarkOrderAsPaid;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Invoicing;
use Tests\Support\Orders\Shortcut;

// Story 0084 (D-3) reworked by story 0106a (FD-2 step 3, FD-4): the status-aware compare-and-set is replaced by the
// `orders` row lock plus the state guards re-run on the locked row, and the winner's evidence is its invoice (issued and
// collected), not an order_payments row. Deterministic -- no real parallelism (the two-session lock tests live in
// MarkOrderAsPaidShortcutConcurrencyTest). A one-shot Gate::after hook plays "the other writer" between authorization
// and the action's lock: the caller's instance is stale (it still says pending payment / not cancelled), so only the
// guards on the LOCKED row can notice. LogRefusedPrivilegedAttempt checks the gate twice (denies() then authorize()),
// hence the hook guards itself to fire exactly once; every test asserts it fired, so a refactor that stops consulting
// the Gate cannot turn these into no-ops.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Shortcut::prepare();
    Carbon::setTestNow(Carbon::parse('2026-07-15 10:30:45', 'Europe/Madrid'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function markPaidConcurrencyMethod(): PaymentMethod
{
    return PaymentMethod::query()->first() ?? PaymentMethod::factory()->create();
}

function markPaidConcurrencyRun(Order $order): Order
{
    return app(MarkOrderAsPaid::class)($order, markPaidConcurrencyMethod(), OrderPaymentType::Transfer);
}

function markPaidConcurrencyActor(bool $superAdmin = false): User
{
    if (! $superAdmin) {
        return Shortcut::actor('orders.edit', 'invoices.collect', 'invoices.create');
    }

    $actor = User::factory()->create();
    $actor->assignRole('Super Admin');
    test()->actingAs($actor);

    return $actor;
}

/**
 * @return array<string, mixed>
 */
function markPaidConcurrencyRow(Order $order): array
{
    return (array) DB::table('orders')->where('id', $order->id)->first();
}

function markPaidConcurrencyOrder(): Order
{
    return Invoicing::order()->fresh();
}

test('C-1: two stale instances of one order -- the second call is refused; one set of invoices remains with the first call\'s collection and updated_at stays the first call\'s', function () {
    markPaidConcurrencyActor();
    $stored = markPaidConcurrencyOrder();
    $first = Order::query()->findOrFail($stored->id);
    $second = Order::query()->findOrFail($stored->id);

    markPaidConcurrencyRun($first);
    $afterFirst = markPaidConcurrencyRow($stored);
    $invoicesAfterFirst = Shortcut::invoiceRows($stored);
    Carbon::setTestNow(Carbon::now()->addHour());

    try {
        markPaidConcurrencyRun($second);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.already_paid')]);
    }

    expect(markPaidConcurrencyRow($stored))->toBe($afterFirst)
        ->and($afterFirst['updated_at'])->toBe('2026-07-15 10:30:45')
        ->and(Shortcut::invoiceRows($stored))->toBe($invoicesAfterFirst)
        ->and($invoicesAfterFirst)->toHaveCount(1)
        ->and($invoicesAfterFirst[0]['collection_payment_method_id'])->toBe(markPaidConcurrencyMethod()->id)
        ->and($invoicesAfterFirst[0]['collection_type'])->toBe('transfer')
        ->and($invoicesAfterFirst[0]['collected_at'])->toBe('2026-07-15 10:30:45')
        ->and($second->payment_status)->toBe(PaymentStatus::PendingPayment);
});

test('C-2: another writer settles the order between authorization and the lock -- already-paid refusal, the winner\'s invoice and collection are kept and no second invoice is issued', function () {
    markPaidConcurrencyActor();
    $order = markPaidConcurrencyOrder();
    $hook = Shortcut::interleave(fn () => markPaidConcurrencyRun(Order::query()->findOrFail($order->id)));

    try {
        markPaidConcurrencyRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.already_paid')]);
    }

    $invoices = Shortcut::invoiceRows($order);
    expect($hook['fired'])->toBe(1)
        ->and(markPaidConcurrencyRow($order)['payment_status'])->toBe('paid')
        ->and($invoices)->toHaveCount(1)
        ->and($invoices[0]['collected_at'])->not->toBeNull()
        ->and($order->payment_status)->toBe(PaymentStatus::PendingPayment);
});

test('C-3: the row turns cancelled between the pre-check and the lock -- cancelled refusal, never paid + cancelled, no invoice', function () {
    markPaidConcurrencyActor();
    $order = markPaidConcurrencyOrder();
    $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['status' => OrderStatus::Cancelled->value]));

    try {
        markPaidConcurrencyRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.cancelled_blocked')]);
    }

    $row = markPaidConcurrencyRow($order);
    expect($hook['fired'])->toBe(1)
        ->and($row['status'])->toBe('cancelled')
        ->and($row['payment_status'])->toBe('pending_payment')
        ->and(Shortcut::invoiceRows($order))->toBe([]);
});

test('C-4: the interleaved writer leaves the order refunded or partially refunded -- refunded-blocked refusal, row untouched', function (PaymentStatus $interleaved) {
    markPaidConcurrencyActor();
    $order = markPaidConcurrencyOrder();
    $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update(['payment_status' => $interleaved->value, 'refunded_amount' => '5.00']));

    try {
        markPaidConcurrencyRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__('orders.payment.refunded_blocked')]);
    }

    $row = markPaidConcurrencyRow($order);
    expect($hook['fired'])->toBe(1)
        ->and($row['payment_status'])->toBe($interleaved->value)
        ->and($row['refunded_amount'])->toBe('5.00')
        ->and(Shortcut::invoiceRows($order))->toBe([]);
})->with([
    'refunded' => [PaymentStatus::Refunded],
    'partially refunded' => [PaymentStatus::PartiallyRefunded],
]);

test('C-5: the same interleaving binds a Super Admin -- the state refusals of the locked row, never a double write', function (array $columns, string $messageKey) {
    markPaidConcurrencyActor(superAdmin: true);
    $order = markPaidConcurrencyOrder();
    $hook = Shortcut::interleave(fn () => DB::table('orders')->where('id', $order->id)->update($columns));

    try {
        markPaidConcurrencyRun($order);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->errors()['payment_status'])->toBe([__($messageKey)]);
    }

    expect($hook['fired'])->toBe(1)
        ->and(Shortcut::invoiceRows($order))->toBe([]);
})->with([
    'paid in between (collected elsewhere)' => [['payment_status' => 'paid', 'collected_amount' => '24.20'], 'orders.payment.already_paid'],
    'refunded in between' => [['payment_status' => 'refunded'], 'orders.payment.refunded_blocked'],
    'cancelled in between' => [['status' => 'cancelled'], 'orders.payment.cancelled_blocked'],
]);
