<?php

// Story 0109b (T-14) -- the `panel`, `badges`, `collect` and `undo` groups of lang/{en,es}/invoices.php and
// `orders.debt` in lang/{en,es}/orders.php: key parity, the story's wording, placeholder parity and no raw
// key on the rendered order page. Phase 3 red step: none of those keys exists yet.

use Illuminate\Support\Facades\Lang;
use Tests\Support\Invoices\Delivering;
use Tests\Support\Invoices\InvoicesPanel;

/**
 * The story's lang table: dotted key => [English, Spanish].
 *
 * @return array<string, array{0: string, 1: string, 2: string}>
 */
function invoicePanelLangTable(): array
{
    $rows = [
        'invoices.panel.heading' => ['Invoices', 'Facturas'],
        'invoices.panel.figures.total' => ['Order total', 'Total del pedido'],
        'invoices.panel.figures.billable' => ['Billable', 'Facturable'],
        'invoices.panel.figures.net_invoiced' => ['Invoiced', 'Facturado'],
        'invoices.panel.figures.uninvoiced' => ['Not yet invoiced', 'Pendiente de facturar'],
        'invoices.panel.figures.collected' => ['Collected', 'Cobrado'],
        'invoices.panel.figures.debt' => ['Debt', 'Deuda'],
        'invoices.panel.empty' => ['No invoices yet', 'Todavía no hay facturas'],
        'invoices.panel.legacy' => ['Paid before invoicing existed', 'Pagado antes de existir la facturación'],
        'invoices.panel.download' => ['Download', 'Descargar'],
        'invoices.panel.send' => ['Send', 'Enviar'],
        'invoices.panel.resend' => ['Resend (copy)', 'Reenviar (copia)'],
        'invoices.panel.collect' => ['Mark collected', 'Marcar como cobrada'],
        'invoices.panel.undo' => ['Undo collection', 'Deshacer cobro'],
        'invoices.panel.follows_corrected' => ['Follows the corrected invoice', 'Sigue a la factura rectificada'],
        'invoices.badges.standard' => ['Invoice', 'Factura'],
        'invoices.badges.corrective' => ['Corrective', 'Rectificativa'],
        'invoices.badges.collected' => ['Collected', 'Cobrada'],
        'invoices.badges.not_collected' => ['Not collected', 'No cobrada'],
        'invoices.badges.voided' => ['Voided', 'Anulada'],
        'invoices.badges.queued' => ['Queued :age', 'En cola :age'],
        'invoices.badges.sent' => ['Sent', 'Enviada'],
        'invoices.badges.failed' => ['Failed', 'Fallida'],
        'invoices.badges.copy' => ['Copy', 'Copia'],
        'invoices.collect.title' => ['Mark invoice :number as collected', 'Marcar la factura :number como cobrada'],
        'invoices.collect.method' => ['Payment method', 'Método de pago'],
        'invoices.collect.type' => ['Payment type', 'Tipo de pago'],
        'invoices.collect.confirm' => ['Mark collected', 'Marcar como cobrada'],
        'invoices.collect.dismiss' => ['Cancel', 'Cancelar'],
        'invoices.collect.done' => ['Invoice collected. Order debt: :debt (:status).', 'Factura cobrada. Deuda del pedido: :debt (:status).'],
        'invoices.undo.title' => ['Undo the collection of :number?', '¿Deshacer el cobro de :number?'],
        'invoices.undo.warning' => ["The invoice becomes uncollected and the order's payment status is recalculated.", 'La factura pasa a no cobrada y se recalcula el estado de pago del pedido.'],
        'invoices.undo.confirm' => ['Undo collection', 'Deshacer cobro'],
        'invoices.undo.dismiss' => ['Keep it', 'Mantener'],
        'invoices.undo.done' => ['Collection undone.', 'Cobro deshecho.'],
        'orders.debt' => ['Debt', 'Deuda'],
    ];

    return array_combine(array_keys($rows), array_map(fn (array $pair, string $key): array => [$key, $pair[0], $pair[1]], $rows, array_keys($rows)));
}

test('every key of the story exists in English and Spanish with the story wording (T-14)', function (string $key, string $english, string $spanish) {
    expect(Lang::has($key, 'en', false))->toBeTrue()
        ->and(Lang::has($key, 'es', false))->toBeTrue()
        ->and(Lang::get($key, [], 'en'))->toBe($english)
        ->and(Lang::get($key, [], 'es'))->toBe($spanish);
})->with(invoicePanelLangTable());

test('the four invoice groups hold the same keys in English and Spanish, and no key is empty (T-14)', function (string $group) {
    $flatten = function (array $array, string $prefix = '') use (&$flatten): array {
        $keys = [];

        foreach ($array as $key => $value) {
            is_array($value) ? $keys += $flatten($value, $prefix.$key.'.') : $keys[$prefix.$key] = $value;
        }

        return $keys;
    };

    expect(Lang::get('invoices.'.$group, [], 'en'))->toBeArray()
        ->and(Lang::get('invoices.'.$group, [], 'es'))->toBeArray();

    $english = $flatten(Lang::get('invoices.'.$group, [], 'en'));
    $spanish = $flatten(Lang::get('invoices.'.$group, [], 'es'));

    expect($english)->not->toBeEmpty()
        ->and(array_keys($english))->toEqualCanonicalizing(array_keys($spanish))
        ->and(array_filter($english, fn ($value): bool => trim((string) $value) === ''))->toBe([])
        ->and(array_filter($spanish, fn ($value): bool => trim((string) $value) === ''))->toBe([]);

    foreach ($english as $key => $value) {
        preg_match_all('/:[a-z_]+/', (string) $value, $en);
        preg_match_all('/:[a-z_]+/', (string) $spanish[$key], $es);

        expect($es[0])->toEqualCanonicalizing($en[0]);
    }
})->with(['panel', 'badges', 'collect', 'undo']);

test('the order page renders the invoices panel with every dialog open and no raw lang key, in both languages (T-14)', function (string $locale) {
    Delivering::prepare();
    app()->setLocale($locale);
    [$order, $collected, $open] = InvoicesPanel::partlyCollected();
    Delivering::deliver($collected, 'sent');
    Delivering::deliver($open, 'failed');
    InvoicesPanel::actor(['invoices.view', 'invoices.send', 'invoices.create', 'invoices.collect'], $locale);

    $component = InvoicesPanel::open($order);
    $panel = $component->html();
    $collect = $component->call('openCollectModal', $open->id)->html();
    $undo = $component->call('closeCollectModal')->call('confirmUndoCollection', $collected->id)->html();
    $send = $component->call('cancelUndo')->call('confirmSendInvoice', $collected->id)->html();
    $orderSend = $component->call('dismissInvoiceDialog')->call('confirmSendOrderInvoices')->html();

    expect($panel)->toContain(e(__('invoices.panel.heading', [], $locale)));

    foreach ([$panel, $collect, $undo, $send, $orderSend] as $html) {
        expect($html)->not->toContain('invoices.panel.')
            ->and($html)->not->toContain('invoices.badges.')
            ->and($html)->not->toContain('invoices.collect.')
            ->and($html)->not->toContain('invoices.undo.')
            ->and($html)->not->toContain('orders.debt');
    }

    expect($collect)->toContain(e(__('invoices.collect.title', ['number' => $open->number], $locale)))
        ->and($undo)->toContain(e(__('invoices.undo.title', ['number' => $collected->number], $locale)));
})->with(['en', 'es']);
