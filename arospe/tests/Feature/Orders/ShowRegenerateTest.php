<?php

// Story 0109c (T-1..T-5) -- the out-of-date callout, the Regenerate button, its confirmation dialog and the
// write on App\Livewire\Orders\Show. Phase 3 red step: the isInvoiceOutOfDate, regenerationPreview,
// canRegenerate and regenerateBlockedReason computeds, showRegenerateConfirm, confirmRegenerate,
// dismissRegenerate, regenerateInvoices, the callout/button/dialog hooks and the orders.invoicing.* keys
// do not exist yet.
//
// Fixtures are real: Correcting issues and collects the invoices, Regenerating::edit marks the order out of
// date (no tax, no shipping, so the money is plain). Every actor is a non-Super-Admin (a Super Admin would
// make every disabled/absent assertion a false negative). Probes work on RENDERED html by data-test hook.

use App\Actions\Invoices\FormatInvoiceMoney;
use App\Actions\Invoices\PreviewRegeneration;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\Order;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\FakesPdf;
use Tests\Support\Invoices\InvoicesPanel;
use Tests\Support\Invoices\Regenerating;
use Tests\Support\Orders\MarkAsPaidUi;
use Tests\Support\Orders\OrdersUi;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);
    Regenerating::prepare();
    FakesPdf::fake();
});

/**
 * The text of the tooltip that follows a hook (up to the end of its ui-tooltip wrapper), or '' when the hook is not wrapped.
 */
function regenUiTooltip(string $html, string $hook): string
{
    $start = strpos($html, 'data-test="'.$hook.'"');

    if ($start === false) {
        return '';
    }

    $end = strpos($html, '</ui-tooltip>', $start);

    return $end === false ? '' : substr($html, $start, $end - $start);
}

/**
 * An out-of-date order whose invoices are all uncollected (600.00 and 400.00, edited down to 800.00).
 */
function regenUiNothingCollected(): Order
{
    $order = Correcting::order();
    Correcting::invoice($order, '600.00');
    Correcting::invoice($order, '400.00');

    return Regenerating::edit($order, '800.00');
}

/**
 * The owner's worked example (U-10): 600.00 collected and 400.00 not, edited down to 800.00.
 */
function regenUiCollected(): Order
{
    return Regenerating::workedExample()[0];
}

// ---------------------------------------------------------------------------------------------
// T-1 -- callout, button and its disabled reasons
// ---------------------------------------------------------------------------------------------

test('the callout shows to an orders-only viewer, who gets the ask line and no button (T-1, FD-1)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor([]);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::present($html, 'invoice-out-of-date-callout'))->toBeTrue()
        ->and($html)->toContain(e(__('orders.invoicing.out_of_date')))
        ->and($html)->toContain(e(__('orders.invoicing.ask_regenerate')))
        ->and(OrdersUi::present($html, 'regenerate-invoices'))->toBeFalse();
});

test('an order that is not out of date shows no callout and no button (T-1)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '1000.00');
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);

    $html = InvoicesPanel::open($order->fresh())->html();

    expect(OrdersUi::present($html, 'invoice-out-of-date-callout'))->toBeFalse()
        ->and(OrdersUi::present($html, 'regenerate-invoices'))->toBeFalse();
});

test('a holder of invoices.view and create sees the button enabled when nothing is collected (T-1)', function () {
    $order = regenUiNothingCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::present($html, 'invoice-out-of-date-callout'))->toBeTrue()
        ->and(OrdersUi::enabled($html, 'regenerate-invoices'))->toBeTrue()
        ->and(InvoicesPanel::buttonText($html, 'regenerate-invoices'))->toBe(__('orders.invoicing.regenerate'))
        ->and($html)->not->toContain(e(__('orders.invoicing.ask_regenerate')));
});

test('create without collect while 600.00 is collected: the button is disabled and the tooltip asks for the collect permission (T-1, FD-2)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect(OrdersUi::present($html, 'invoice-out-of-date-callout'))->toBeTrue()
        ->and(OrdersUi::disabled($html, 'regenerate-invoices'))->toBeTrue()
        ->and(regenUiTooltip($html, 'regenerate-invoices'))->toContain(e(__('orders.invoicing.needs_collect')))
        ->and(regenUiTooltip($html, 'regenerate-invoices'))->not->toContain(e(__('orders.invoicing.needs_create')));
});

test('a viewer of invoices without create sees the button disabled with the create hint (T-1, FD-2)', function () {
    $order = regenUiNothingCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.collect']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::disabled($html, 'regenerate-invoices'))->toBeTrue()
        ->and(regenUiTooltip($html, 'regenerate-invoices'))->toContain(e(__('orders.invoicing.needs_create')));
});

test('a holder of view, create and collect sees the button enabled while money is collected (T-1)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);

    $html = InvoicesPanel::open($order)->html();

    expect(OrdersUi::enabled($html, 'regenerate-invoices'))->toBeTrue();
});

// ---------------------------------------------------------------------------------------------
// T-2 -- the dialog text is the preview
// ---------------------------------------------------------------------------------------------

test('opening the dialog on the worked example states exactly what PreviewRegeneration returns (T-2, FD-3)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);

    $component = InvoicesPanel::open($order)->call('confirmRegenerate');
    $component->assertSet('showRegenerateConfirm', true);

    $preview = app(PreviewRegeneration::class)($order->fresh());
    $money = app(FormatInvoiceMoney::class);
    $dialog = MarkAsPaidUi::dialog($component->html(), 'regenerate');

    expect($preview['liveInvoiceCount'])->toBe(2)
        ->and($preview['voidedTotal'])->toBe('1000.00')
        ->and($dialog)->not->toBe('')
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_title', ['number' => $order->order_number])))
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_voids', ['count' => 2, 'voided' => $money('1000.00', 'en')])))
        ->and($dialog)->toContain('data-test="regenerate-collected"')
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_collected', ['amount' => $money($preview['newCollectedAmount'], 'en')])))
        ->and($dialog)->toContain('data-test="regenerate-uncollected"')
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_uncollected', ['amount' => $money($preview['newUncollectedAmount'], 'en')])))
        ->and($preview['newCollectedAmount'])->toBe('600.00')
        ->and($preview['newUncollectedAmount'])->toBe('200.00')
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_warning')));
});

test('with nothing collected the dialog has no collected line and announces one uncollected invoice (T-2)', function () {
    $order = regenUiNothingCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create']);

    $component = InvoicesPanel::open($order)->call('confirmRegenerate');
    $component->assertSet('showRegenerateConfirm', true);

    $money = app(FormatInvoiceMoney::class);
    $dialog = MarkAsPaidUi::dialog($component->html(), 'regenerate');

    expect($dialog)->not->toBe('')
        ->and($dialog)->not->toContain('data-test="regenerate-collected"')
        ->and($dialog)->toContain('data-test="regenerate-uncollected"')
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_uncollected', ['amount' => $money('800.00', 'en')])))
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_voids', ['count' => 2, 'voided' => $money('1000.00', 'en')])));
});

test('the dialog amounts follow the actor locale through FormatInvoiceMoney (T-2)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);
    app()->setLocale('es');

    $component = InvoicesPanel::open($order)->call('confirmRegenerate');
    $dialog = MarkAsPaidUi::dialog($component->html(), 'regenerate');

    expect($dialog)->toContain(e(__('orders.invoicing.regenerate_voids', ['count' => 2, 'voided' => app(FormatInvoiceMoney::class)('1000.00', 'es')])))
        ->and($dialog)->toContain(e(__('orders.invoicing.regenerate_collected', ['amount' => app(FormatInvoiceMoney::class)('600.00', 'es')])));
});

test('dismissing the dialog closes it and changes nothing (T-2)', function () {
    $order = regenUiCollected();
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);
    $invoices = Invoice::query()->count();

    $component = InvoicesPanel::open($order)->call('confirmRegenerate')->assertSet('showRegenerateConfirm', true);
    $component->call('dismissRegenerate')->assertSet('showRegenerateConfirm', false);

    expect(Invoice::query()->count())->toBe($invoices)
        ->and($order->fresh()->invoice_out_of_date_at)->not->toBeNull();
});

// ---------------------------------------------------------------------------------------------
// T-3 -- billable below collected (corrupted data)
// ---------------------------------------------------------------------------------------------

test('billable below collected disables the button with the collected_exceeds_billable reason (T-3)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '600.00', true);
    Correcting::invoice($order, '400.00');
    $order = Regenerating::edit($order, '500.00');
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);

    $component = InvoicesPanel::open($order);
    $html = $component->html();

    expect(app(PreviewRegeneration::class)($order->fresh())['blockedReasonKey'])->toBe('invoices.errors.collected_exceeds_billable')
        ->and(OrdersUi::disabled($html, 'regenerate-invoices'))->toBeTrue()
        ->and(regenUiTooltip($html, 'regenerate-invoices'))->toContain(e(__('invoices.errors.collected_exceeds_billable')));

    $component->call('confirmRegenerate')->assertSet('showRegenerateConfirm', false);
});

// ---------------------------------------------------------------------------------------------
// T-4 -- the write
// ---------------------------------------------------------------------------------------------

test('regenerating voids both invoices, issues the carried-over and the open one, clears the callout and refreshes the figures (T-4)', function () {
    [$order, $first, $second] = Regenerating::workedExample();
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);

    $component = InvoicesPanel::open($order);
    expect(OrdersUi::present($component->html(), 'invoice-out-of-date-callout'))->toBeTrue();

    $component->call('confirmRegenerate')->call('regenerateInvoices');

    $html = $component->html();
    $new = Regenerating::issued($order, [$first, $second]);

    $component->assertSet('showRegenerateConfirm', false);
    expect($order->fresh()->isInvoiceOutOfDate())->toBeFalse()
        ->and($first->fresh()->voided_at)->not->toBeNull()
        ->and($second->fresh()->voided_at)->not->toBeNull()
        ->and(Invoice::query()->where('order_id', $order->id)->where('type', InvoiceType::Corrective)->count())->toBe(2)
        ->and($new->pluck('total')->all())->toBe(['600.00', '200.00'])
        ->and(InvoicesPanel::toast($component, 'success'))->toBe(__('orders.invoicing.regenerated'))
        ->and(OrdersUi::present($html, 'invoice-out-of-date-callout'))->toBeFalse()
        ->and(OrdersUi::present($html, 'regenerate-invoices'))->toBeFalse()
        ->and(MarkAsPaidUi::text($html, 'order-debt'))->toContain('200.00')
        ->and($html)->toContain($new[0]->number)
        ->and($html)->toContain($new[1]->number);
});

test('forcing the write on an order that is not out of date is refused with a danger toast and nothing changes (T-4)', function () {
    $order = Correcting::order();
    Correcting::invoice($order, '1000.00');
    InvoicesPanel::actor(['invoices.view', 'invoices.create', 'invoices.collect']);
    $before = Collecting::snapshot($order);

    $component = InvoicesPanel::open($order->fresh())->call('regenerateInvoices');

    expect(InvoicesPanel::toast($component, 'danger'))->toBe(__('invoices.errors.not_out_of_date'))
        ->and(InvoicesPanel::toast($component, 'success'))->toBeNull()
        ->and(Collecting::snapshot($order))->toBe($before);
});

test('forcing the write without invoices.create is a 403, one logged refusal and no change (T-4)', function () {
    $order = regenUiNothingCollected();
    $actor = InvoicesPanel::actor(['invoices.view', 'invoices.collect']);
    $this->withoutExceptionHandling();
    $before = Collecting::snapshot($order);
    $component = InvoicesPanel::open($order);
    Log::spy();

    expect(fn () => $component->call('regenerateInvoices'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'create'
            && ($context['target_type'] ?? null) === 'order'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
    expect(Collecting::snapshot($order))->toBe($before);
});

test('forcing the write with money collected and no invoices.collect is a 403, one logged refusal and no change (T-4)', function () {
    $order = regenUiCollected();
    $actor = InvoicesPanel::actor(['invoices.view', 'invoices.create']);
    $this->withoutExceptionHandling();
    $before = Collecting::snapshot($order);
    $component = InvoicesPanel::open($order);
    Log::spy();

    expect(fn () => $component->call('regenerateInvoices'))->toThrow(AuthorizationException::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Privileged action refused'
            && ($context['actor_id'] ?? null) === $actor->id
            && ($context['ability'] ?? null) === 'collect'
            && ($context['target_id'] ?? null) === $order->id)
        ->once();
    expect(Collecting::snapshot($order))->toBe($before);
});

// ---------------------------------------------------------------------------------------------
// T-5 -- confirmRegenerate forged
// ---------------------------------------------------------------------------------------------

test('a forged confirmRegenerate opens no dialog when the order is current, the actor cannot create or cannot collect (T-5)', function (string $scenario) {
    [$order, $permissions] = match ($scenario) {
        'not out of date' => [(function (): Order {
            $current = Correcting::order();
            Correcting::invoice($current, '1000.00');

            return $current->fresh();
        })(), ['invoices.view', 'invoices.create', 'invoices.collect']],
        'no create' => [regenUiNothingCollected(), ['invoices.view', 'invoices.collect']],
        'no collect while collected' => [regenUiCollected(), ['invoices.view', 'invoices.create']],
        'no view' => [regenUiNothingCollected(), ['invoices.create', 'invoices.collect']],
    };
    InvoicesPanel::actor($permissions);

    $component = InvoicesPanel::open($order)->call('confirmRegenerate');

    $component->assertSet('showRegenerateConfirm', false);
    expect(MarkAsPaidUi::dialog($component->html(), 'regenerate'))->toBe('');
})->with(['not out of date', 'no create', 'no collect while collected', 'no view']);
