<?php

// Story 0110a (T-24, T-27) -- the collect dialog of App\Livewire\Invoices\Index: opening, the method list,
// the default type, a valid collection and the forged inputs. Phase 3 red step: openCollectModal,
// collectInvoice and their state do not exist yet.

use App\Enums\OrderPaymentType;
use App\Enums\PaymentMethodCode;
use App\Enums\PaymentStatus;
use App\Livewire\Invoices\Index;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Invoices\BillingList;
use Tests\Support\Invoices\InvoicesPanel;

beforeEach(function () {
    BillingList::prepare();
});

test('opening the collect dialog locks the invoice, lists the methods and preselects the first method and its default type (T-24)', function () {
    $invoice = BillingList::uncollected();
    $method = BillingList::method();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id);

    $component->assertSet('collectInvoiceId', $invoice->id)
        ->assertSet('showCollectModal', true)
        ->assertSet('collectPaymentMethodId', $method->id)
        ->assertSet('collectType', OrderPaymentType::Transfer->value)
        ->assertSet('collectError', null);

    $html = $component->html();

    expect(array_column($component->instance()->collectPaymentMethods, 'id'))->toBe([$method->id]);

    foreach (['collect-invoice-modal', 'collect-method', 'collect-type', 'collect-submit', 'collect-dismiss'] as $hook) {
        expect(BillingList::has($html, $hook))->toBeTrue();
    }

    expect($html)->toContain(e(__('invoices.collect.title', ['number' => $invoice->number])))
        ->and($html)->toContain(e(PaymentMethodCode::BankTransfer->label()));
});

test('choosing a method selects its default type and an unknown id leaves the type alone (T-24)', function () {
    $invoice = BillingList::uncollected();
    $method = BillingList::method();
    BillingList::collector();

    Livewire::test(Index::class)->call('openCollectModal', $invoice->id)
        ->set('collectType', OrderPaymentType::Card->value)
        ->set('collectPaymentMethodId', (string) Str::uuid())
        ->assertSet('collectType', OrderPaymentType::Card->value)
        ->set('collectPaymentMethodId', $method->id)
        ->assertSet('collectType', OrderPaymentType::Transfer->value);
});

test('a valid method and type collect the invoice, toast the new debt and status, close the dialog and refresh the row (T-24)', function () {
    $invoice = BillingList::uncollected();
    $method = BillingList::method();
    BillingList::collector();

    $component = Livewire::test(Index::class);
    expect(BillingList::row($component->html(), $invoice->id))->toContain(e(__('invoices.badges.not_collected')));

    $component->call('openCollectModal', $invoice->id)
        ->set('collectType', OrderPaymentType::Card->value)
        ->call('collectInvoice');

    $order = $invoice->order->fresh();
    $toast = InvoicesPanel::toast($component, 'success');

    expect($invoice->fresh()->isCollected())->toBeTrue()
        ->and($invoice->fresh()->collection_type)->toBe(OrderPaymentType::Card->value)
        ->and($invoice->fresh()->collection_payment_method_id)->toBe($method->id)
        ->and($order->debt())->toBe('400.00')
        ->and($order->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and($toast)->toBe(__('invoices.collect.done', [
            'debt' => '400.00',
            'status' => __('orders.payment_statuses.'.PaymentStatus::PartiallyPaid->value),
        ]))
        ->and(BillingList::row($component->html(), $invoice->id))->not->toContain(e(__('invoices.badges.not_collected')))
        ->and(BillingList::row($component->html(), $invoice->id))->toContain(e(__('invoices.badges.collected')));

    $component->assertSet('showCollectModal', false)->assertSet('collectInvoiceId', null)->assertSet('collectError', null);
});

test('dismissing the collect dialog clears the locked id and the error without writing (T-24)', function () {
    $invoice = BillingList::uncollected();
    BillingList::collector();

    Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->call('closeCollectModal')
        ->assertSet('showCollectModal', false)
        ->assertSet('collectInvoiceId', null)
        ->assertSet('collectError', null);

    expect($invoice->fresh()->isCollected())->toBeFalse();
});

test('calling collectInvoice twice after one confirm collects once and the second call is a silent no-op (T-24)', function () {
    $invoice = BillingList::uncollected();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->call('collectInvoice')->call('collectInvoice');

    $component->assertSet('collectError', null);
    expect($invoice->order->fresh()->collected_amount)->toBe('600.00');
});

test('a forged collect type is refused on the property and nothing is written (T-27)', function (string $forged) {
    $invoice = BillingList::uncollected();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->set('collectType', $forged)->call('collectInvoice');

    $component->assertHasErrors('collectType')->assertSet('showCollectModal', true);
    expect($invoice->fresh()->isCollected())->toBeFalse();
})->with(['x', '', 'TRANSFER', 'cash']);

test('an unknown or empty payment method id is refused on the property and nothing is written (T-27)', function (string $forged) {
    $invoice = BillingList::uncollected();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id)->set('collectPaymentMethodId', $forged)->call('collectInvoice');

    $component->assertHasErrors('collectPaymentMethodId')->assertSet('showCollectModal', true);
    expect($invoice->fresh()->isCollected())->toBeFalse();
})->with([
    'unknown uuid' => [(string) Str::uuid()],
    'garbage' => ['not-an-id'],
    'empty' => [''],
]);

test('a listed method deleted before confirming is refused with payment_method_missing inside the dialog and nothing is written (T-27)', function () {
    $invoice = BillingList::uncollected();
    $method = BillingList::method();
    BillingList::collector();

    $component = Livewire::test(Index::class)->call('openCollectModal', $invoice->id);

    $deleted = 0;
    DB::listen(function ($query) use ($method, &$deleted): void {
        if ($deleted === 0 && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'payment_methods')) {
            $deleted++;
            Schema::disableForeignKeyConstraints();
            DB::table('payment_methods')->where('id', $method->id)->delete();
            Schema::enableForeignKeyConstraints();
        }
    });

    $component->call('collectInvoice');

    expect($deleted)->toBe(1)
        ->and($invoice->fresh()->isCollected())->toBeFalse();
    $component->assertSet('collectError', __('invoices.errors.payment_method_missing'))->assertSet('showCollectModal', true);
    expect(BillingList::has($component->html(), 'collect-error'))->toBeTrue()
        ->and($component->html())->toContain(e(__('invoices.errors.payment_method_missing')));
});
