<?php

// Story 0110 (B-6): the row's download link opens in a new tab and sends no Livewire request.
// A fetch/XHR probe is installed before the click; Livewire v4 posts through fetch.

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Pest\Browser\Execution;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Invoices\Delivering;

beforeEach(function () {
    Delivering::prepare();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(['invoices.view', 'orders.view']);
    $this->actingAs($actor);
});

test('the download link targets a new tab at the invoice file and triggers no Livewire request (B-6)', function () {
    retry(3, function () {
        $invoice = Delivering::invoice();
        $url = route('invoices.download', $invoice->id, absolute: false);

        $page = visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->assertVisible('@download-invoice-'.$invoice->id)
            ->assertScript('document.querySelector(\'[data-test="download-invoice-'.$invoice->id.'"]\').getAttribute("target")', '_blank')
            ->assertScript('document.querySelector(\'[data-test="download-invoice-'.$invoice->id.'"]\').getAttribute("href").endsWith("'.$url.'")', true);

        $page->script('window.__livewireRequests = 0; const original = window.fetch; window.fetch = (...args) => { if (String(args[0]).includes("livewire")) { window.__livewireRequests++; } return original(...args); };');

        $page->click('@download-invoice-'.$invoice->id);

        Execution::instance()->wait(0.5);

        $page->assertScript('window.__livewireRequests', 0)
            ->assertNoJavaScriptErrors();
    }, 250);
});
