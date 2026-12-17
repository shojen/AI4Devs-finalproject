<?php

// Story 0109b (T-13, FD-9, FD-10) -- the four invoice badge components and the two dialog components in
// resources/views/components/invoice/, rendered with Blade::render. Phase 3 red step: none exists yet.
//
// Props take what DescribeOrderInvoicing rows carry: InvoiceType / InvoiceDeliveryStatus enum instances,
// the state string (`live`, `voided`, `corrective`), booleans and a CarbonImmutable `at`.
// The dialogs bind FIXED host names (story 0109b "Component changes"): the Livewire host owns them.

use App\Enums\InvoiceDeliveryStatus;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use Illuminate\Support\Facades\Blade;

/**
 * Text of the rendered html, tags stripped and whitespace normalised.
 */
function invoiceComponentText(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
}

/**
 * @param  array<string, mixed>  $data
 */
function invoiceComponent(string $template, array $data = []): string
{
    return Blade::render($template, $data);
}

// ---------------------------------------------------------------------------------------------
// Badges
// ---------------------------------------------------------------------------------------------

test('the type badge prints the label of every invoice type (T-13)', function (InvoiceType $type, string $key) {
    $html = invoiceComponent('<x-invoice.type-badge :type="$type" />', ['type' => $type]);

    expect(invoiceComponentText($html))->toBe(__($key));
})->with([
    'standard' => [InvoiceType::Standard, 'invoices.badges.standard'],
    'corrective' => [InvoiceType::Corrective, 'invoices.badges.corrective'],
]);

test('the state badge prints Voided for a voided invoice and nothing for a live standard or a corrective (T-13)', function (string $state, ?string $key) {
    $html = invoiceComponent('<x-invoice.state-badge :state="$state" />', ['state' => $state]);

    expect(invoiceComponentText($html))->toBe($key === null ? '' : __($key));
})->with([
    'voided' => ['voided', 'invoices.badges.voided'],
    'live' => ['live', null],
    'corrective' => ['corrective', null],
]);

test('the collection badge prints Collected or Not collected (T-13)', function (bool $collected, string $key) {
    $html = invoiceComponent('<x-invoice.collection-badge :collected="$collected" />', ['collected' => $collected]);

    expect(invoiceComponentText($html))->toContain(__($key))
        ->and($html)->not->toContain(e(__('invoices.panel.follows_corrected')));
})->with([
    'collected' => [true, 'invoices.badges.collected'],
    'not collected' => [false, 'invoices.badges.not_collected'],
]);

test('a derived collection badge (a corrective) keeps its label and adds the follows-the-corrected-invoice tooltip, a plain one has none (T-13)', function () {
    $derived = invoiceComponent('<x-invoice.collection-badge :collected="true" :derived="true" />');
    $plain = invoiceComponent('<x-invoice.collection-badge :collected="true" />');

    expect($derived)->toContain(e(__('invoices.panel.follows_corrected')))
        ->and(invoiceComponentText($derived))->toContain(__('invoices.badges.collected'))
        ->and($plain)->not->toContain(e(__('invoices.panel.follows_corrected')));
});

test('the delivery badge prints a dash when there is no delivery, and nothing else (T-13)', function () {
    $html = invoiceComponent('<x-invoice.delivery-badge :status="null" />');

    expect(invoiceComponentText($html))->toBe('—');
});

test('the delivery badge prints the label of every status and no raw placeholder (T-13)', function (InvoiceDeliveryStatus $status, string $needle) {
    $html = invoiceComponent('<x-invoice.delivery-badge :status="$status" />', ['status' => $status]);

    expect(invoiceComponentText($html))->toContain($needle)
        ->and($html)->not->toContain(':age')
        ->and($html)->not->toContain('invoices.badges.')
        ->and($html)->not->toContain(e(__('invoices.badges.copy')));
})->with([
    'sent' => [InvoiceDeliveryStatus::Sent, 'Sent'],
    'failed' => [InvoiceDeliveryStatus::Failed, 'Failed'],
    'queued' => [InvoiceDeliveryStatus::Queued, 'Queued'],
]);

test('a queued delivery shows its age when the moment is given, in place of the placeholder (T-13)', function () {
    $at = now()->subHours(3)->toImmutable();

    $html = invoiceComponent('<x-invoice.delivery-badge :status="$status" :at="$at" />', ['status' => InvoiceDeliveryStatus::Queued, 'at' => $at]);
    $text = invoiceComponentText($html);

    expect($text)->toStartWith('Queued')
        ->and($text)->not->toBe('Queued')
        ->and($text)->not->toContain(':age')
        ->and($text)->toMatch('/3/');
});

test('a copy delivery carries the Copy marker and an original does not (T-13)', function () {
    $copy = invoiceComponent('<x-invoice.delivery-badge :status="$status" :is-copy="true" />', ['status' => InvoiceDeliveryStatus::Sent]);
    $original = invoiceComponent('<x-invoice.delivery-badge :status="$status" :is-copy="false" />', ['status' => InvoiceDeliveryStatus::Sent]);

    expect(invoiceComponentText($copy))->toContain(__('invoices.badges.copy'))
        ->and(invoiceComponentText($original))->not->toContain(__('invoices.badges.copy'));
});

test('a failed delivery prints its failure reason escaped, and a sent one never prints a reason (T-13)', function () {
    $reason = '<script>alert("x")</script> & smtp refused';

    $failed = invoiceComponent('<x-invoice.delivery-badge :status="$status" :failure-reason="$reason" />', ['status' => InvoiceDeliveryStatus::Failed, 'reason' => $reason]);
    $sent = invoiceComponent('<x-invoice.delivery-badge :status="$status" :failure-reason="$reason" />', ['status' => InvoiceDeliveryStatus::Sent, 'reason' => $reason]);

    expect($failed)->toContain(e($reason))
        ->and($failed)->not->toContain('<script>alert')
        ->and($sent)->not->toContain('smtp refused');
});

test('the badges print Spanish labels in a Spanish locale (T-13)', function () {
    app()->setLocale('es');

    expect(invoiceComponentText(invoiceComponent('<x-invoice.type-badge :type="$t" />', ['t' => InvoiceType::Corrective])))->toBe('Rectificativa')
        ->and(invoiceComponentText(invoiceComponent('<x-invoice.collection-badge :collected="false" />')))->toContain('No cobrada')
        ->and(invoiceComponentText(invoiceComponent('<x-invoice.state-badge state="voided" />')))->toBe('Anulada')
        ->and(invoiceComponentText(invoiceComponent('<x-invoice.delivery-badge :status="$s" />', ['s' => InvoiceDeliveryStatus::Sent])))->toContain('Enviada');
});

// ---------------------------------------------------------------------------------------------
// Dialogs
// ---------------------------------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function collectDialogData(bool $show = true, ?string $error = null): array
{
    return [
        'show' => $show,
        'error' => $error,
        'methods' => [['id' => 'method-1', 'name' => 'Bank transfer', 'code' => 'bank_transfer', 'defaultType' => OrderPaymentType::Transfer]],
        'types' => OrderPaymentType::cases(),
    ];
}

const COLLECT_DIALOG = '<x-invoice.collect-dialog :show="$show" invoice-number="F-0001" :methods="$methods" :types="$types" :error="$error" />';

test('the collect dialog renders every hook and binds the fixed host names (T-13)', function () {
    $html = invoiceComponent(COLLECT_DIALOG, collectDialogData());

    foreach (['collect-invoice-modal', 'collect-method', 'collect-type', 'collect-submit', 'collect-dismiss'] as $hook) {
        expect($html)->toContain('data-test="'.$hook.'"');
    }

    expect($html)->toContain('wire:model.self="showCollectModal"')
        ->and($html)->toContain('closeCollectModal')
        ->and($html)->toContain('wire:model.live="collectPaymentMethodId"')
        ->and($html)->toContain('wire:model="collectType"')
        ->and($html)->toContain('wire:click="collectInvoice"')
        ->and($html)->toContain(e(__('invoices.collect.title', ['number' => 'F-0001'])))
        ->and($html)->toContain(e(__('invoices.collect.method')))
        ->and($html)->toContain(e(__('invoices.collect.type')))
        ->and($html)->toContain(e(__('invoices.collect.confirm')))
        ->and($html)->toContain(e(__('invoices.collect.dismiss')))
        ->and($html)->toContain('Bank transfer')
        ->and($html)->not->toContain('data-test="collect-error"');
});

test('the collect dialog lists every payment type with its label (T-13)', function () {
    $html = invoiceComponent(COLLECT_DIALOG, collectDialogData());

    foreach (OrderPaymentType::cases() as $type) {
        expect($html)->toContain('value="'.$type->value.'"')->toContain(e($type->label()));
    }
});

test('the collect dialog shows its error callout only when an error is given, escaped (T-13)', function () {
    $html = invoiceComponent(COLLECT_DIALOG, collectDialogData(error: '<b>Already</b> collected'));

    expect($html)->toContain('data-test="collect-error"')
        ->and($html)->toContain(e('<b>Already</b> collected'))
        ->and($html)->not->toContain('<b>Already</b>');
});

test('the collect dialog keeps every data-test hook out of the DOM while closed (T-13)', function () {
    $html = invoiceComponent(COLLECT_DIALOG, collectDialogData(show: false));

    foreach (['collect-invoice-modal', 'collect-method', 'collect-type', 'collect-submit', 'collect-dismiss', 'collect-error'] as $hook) {
        expect($html)->not->toContain('data-test="'.$hook.'"');
    }
});

test('the undo dialog wraps the confirm dialog: its three generated hooks, texts and fixed host names (T-13)', function () {
    $html = invoiceComponent('<x-invoice.undo-collection-dialog :show="true" invoice-number="F-0001" />');

    expect($html)->toContain('data-test="confirm-dialog-undo-collection"')
        ->and($html)->toContain('data-test="confirm-dialog-undo-collection-confirm"')
        ->and($html)->toContain('data-test="confirm-dialog-undo-collection-dismiss"')
        ->and($html)->toContain('wire:model.self="showUndoDialog"')
        ->and($html)->toContain('wire:click="undoCollection"')
        ->and($html)->toContain('wire:click="cancelUndo"')
        ->and($html)->toContain(e(__('invoices.undo.title', ['number' => 'F-0001'])))
        ->and($html)->toContain(e(__('invoices.undo.warning')))
        ->and($html)->toContain(e(__('invoices.undo.confirm')))
        ->and($html)->toContain(e(__('invoices.undo.dismiss')));
});

test('the undo dialog keeps every hook out of the DOM while closed (T-13)', function () {
    $html = invoiceComponent('<x-invoice.undo-collection-dialog :show="false" invoice-number="F-0001" />');

    expect($html)->not->toContain('data-test="confirm-dialog-undo-collection')
        ->and($html)->not->toContain(e(__('invoices.undo.warning')));
});
