<?php

// Story 0110 (T-22) -- the public surface of App\Livewire\Invoices\Index is exactly the allow-list below
// (Livewire lifecycle hooks, updated*/updating* hooks and computed properties excluded). Every public
// method is callable from the browser, so a new one must be a deliberate decision: stories 0110a and
// 0114 each extend this list.

use App\Livewire\Invoices\Index;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

test('the public methods of the Billing component are exactly the documented ones (T-22)', function () {
    $class = new ReflectionClass(Index::class);
    $hooks = ['mount', 'boot', 'booted', 'hydrate', 'dehydrate', 'render', 'rendered', 'placeholder'];

    $publicMethods = collect($class->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $method): bool => $method->getFileName() !== $class->getFileName())
        ->reject(fn (ReflectionMethod $method): bool => in_array($method->getName(), $hooks, true))
        ->reject(fn (ReflectionMethod $method): bool => preg_match('/^(updated|updating|hydrate|dehydrate)[A-Z]/', $method->getName()) === 1)
        ->reject(fn (ReflectionMethod $method): bool => $method->getAttributes(Computed::class) !== [])
        ->map(fn (ReflectionMethod $method): string => $method->getName())
        ->values()
        ->all();

    expect($publicMethods)->toEqualCanonicalizing([
        'confirmSendInvoice', 'sendInvoice', 'cancelSend', 'clearFilters',
        'openCollectModal', 'collectInvoice', 'confirmUndoCollection', 'undoCollection', 'closeCollectModal', 'cancelUndo',
    ]);
});

test('the pending, collect and undo invoice ids are locked properties (T-22, T-32)', function (string $name) {
    $property = new ReflectionProperty(Index::class, $name);

    expect($property->getAttributes(Locked::class))->toHaveCount(1);
})->with(['pendingInvoiceId', 'collectInvoiceId', 'undoInvoiceId']);
