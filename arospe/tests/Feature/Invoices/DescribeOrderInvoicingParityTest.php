<?php

// Story 0109a D-2 (FD-2) -- the describer allows an invoice action if and only if the action does not
// refuse it, and its reason key is the lang key of the message the action throws. The states and the
// refusal each action gives in them are pinned in Describing::EXPECTED; every test first proves that
// table against the REAL action (run in a transaction that is rolled back, by an all-permissions actor),
// then compares the describer with it, in the `__invoke` form and in the batch form.
//
// Out of scope by design (story): invoices.errors.number_collision, the numbering refusals and the
// in-transaction `already_paid` re-check of MarkOrderAsPaid.

use App\Actions\Invoices\CollectInvoice;
use App\Actions\Invoices\DescribeOrderInvoicing;
use App\Actions\Invoices\RegenerateOrderInvoices;
use App\Actions\Invoices\SendInvoice;
use App\Actions\Invoices\SendOrderInvoices;
use App\Actions\Invoices\UndoInvoiceCollection;
use App\Actions\Orders\CancelOrder;
use App\Actions\Orders\MarkOrderAsPaid;
use App\Actions\Orders\RecordRefund;
use App\Enums\OrderPaymentType;
use Illuminate\Support\Facades\DB;
use Tests\Support\Invoices\Collecting;
use Tests\Support\Invoices\Correcting;
use Tests\Support\Invoices\Describing;

beforeEach(function () {
    Describing::prepare();
});

it('describes the order send exactly as SendOrderInvoices refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $expected = Describing::expected($state, 'sendOrder');

    $message = Describing::refusalMessage(fn () => app(SendOrderInvoices::class)($order));
    Describing::restoreHits($state, $order);
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    $describer = app(DescribeOrderInvoicing::class);
    $single = $describer($order)['send'];
    $batch = $describer->forOrders(collect([$order]))[$order->id]['send'];

    expect($single['reasonKey'])->toBe($expected)
        ->and($batch['reasonKey'])->toBe($expected)
        ->and($batch['mode'])->toBe($single['mode']);
})->with(fn () => Describing::statesFor('sendOrder'));

it('counts the attachments of the order send exactly as SendOrderInvoices sends them', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];

    $described = app(DescribeOrderInvoicing::class)($order->fresh())['send']['attachmentCount'];

    DB::beginTransaction();

    try {
        $sent = count(app(SendOrderInvoices::class)($order->fresh()));
    } finally {
        DB::rollBack();
    }

    Describing::restoreHits($state, $order);

    expect($described)->toBe($sent);
})->with(fn () => array_filter(
    Describing::statesFor('sendOrder'),
    fn (array $row): bool => Describing::expected($row[0], 'sendOrder') === null,
));

it('describes the invoice send exactly as SendInvoice refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $target = $built['target'];
    $expected = Describing::expected($state, 'sendInvoice');

    $message = Describing::refusalMessage(fn () => app(SendInvoice::class)($target));
    Describing::restoreHits($state, $order);
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    $describer = app(DescribeOrderInvoicing::class);
    $fromModels = $describer->forInvoices(collect([$target]))[$target->id];
    $fromIds = $describer->forInvoices([$target->id])[$target->id];
    $inOrder = collect($describer($order)['invoices'])->firstWhere('id', $target->id);

    foreach ([$fromModels, $fromIds, $inOrder] as $row) {
        expect($row['sendReasonKey'])->toBe($expected)
            ->and($row['canSend'])->toBe($expected === null);
    }
})->with(fn () => Describing::statesFor('sendInvoice'));

it('describes the collection exactly as CollectInvoice refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $target = $built['target'];
    $expected = Describing::expected($state, 'collect');
    $method = Collecting::method();

    $message = Describing::refusalMessage(fn () => app(CollectInvoice::class)($target, $method, OrderPaymentType::Transfer));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    $describer = app(DescribeOrderInvoicing::class);
    $fromModels = $describer->forInvoices(collect([$target]))[$target->id];
    $inOrder = collect($describer($built['order'])['invoices'])->firstWhere('id', $target->id);

    foreach ([$fromModels, $inOrder] as $row) {
        expect($row['collectReasonKey'])->toBe($expected)
            ->and($row['canCollect'])->toBe($expected === null);
    }
})->with(fn () => Describing::statesFor('collect'));

it('describes the undo exactly as UndoInvoiceCollection refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $target = $built['target'];
    $expected = Describing::expected($state, 'undo');

    $message = Describing::refusalMessage(fn () => app(UndoInvoiceCollection::class)($target));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    $describer = app(DescribeOrderInvoicing::class);
    $fromModels = $describer->forInvoices(collect([$target]))[$target->id];
    $inOrder = collect($describer($built['order'])['invoices'])->firstWhere('id', $target->id);

    foreach ([$fromModels, $inOrder] as $row) {
        expect($row['undoReasonKey'])->toBe($expected)
            ->and($row['canUndo'])->toBe($expected === null);
    }
})->with(fn () => Describing::statesFor('undo'));

it('describes the mark-as-paid shortcut exactly as MarkOrderAsPaid refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $expected = Describing::expected($state, 'markPaid');
    $method = Collecting::method();

    // A fresh copy: the action refreshes the model it is given, and the rollback does not undo that.
    $message = Describing::refusalMessage(fn () => app(MarkOrderAsPaid::class)($order->fresh(), $method, OrderPaymentType::Transfer));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    $describer = app(DescribeOrderInvoicing::class);
    $single = $describer($order)['markPaid'];
    $batch = $describer->forOrders(collect([$order]))[$order->id]['markPaid'];

    expect($single)->toBe(['available' => $expected === null, 'reasonKey' => $expected])
        ->and($batch)->toBe(['available' => $expected === null, 'reasonKey' => $expected]);
})->with(fn () => Describing::statesFor('markPaid'));

it('describes the refund state exactly as RecordRefund refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $expected = Describing::expected($state, 'refund');
    $itemId = Correcting::line($order)->id;

    $message = Describing::refusalMessage(fn () => app(RecordRefund::class)($order->fresh(), [$itemId => 1]));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    expect(app(DescribeOrderInvoicing::class)($order)['refund'])->toBe(['stateAllowed' => $expected === null, 'reasonKey' => $expected]);
})->with(fn () => Describing::statesFor('refund'));

it('describes the cancellation block exactly as CancelOrder refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $expected = Describing::expected($state, 'cancel');

    $message = Describing::refusalMessage(fn () => app(CancelOrder::class)($order));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    expect(app(DescribeOrderInvoicing::class)($order)['cancel'])->toBe(['blockedReasonKey' => $expected]);
})->with(fn () => Describing::statesFor('cancel'));

it('describes the regeneration exactly as RegenerateOrderInvoices refuses it', function (string $state) {
    $built = Describing::scenario($state);
    $order = $built['order'];
    $expected = Describing::expected($state, 'regenerate');

    $message = Describing::refusalMessage(fn () => app(RegenerateOrderInvoices::class)($order));
    expect($message)->toBe($expected === null ? null : Describing::message($expected));

    expect(app(DescribeOrderInvoicing::class)($order)['regenerate'])->toBe(['available' => $expected === null, 'reasonKey' => $expected]);
})->with(fn () => Describing::statesFor('regenerate'));
