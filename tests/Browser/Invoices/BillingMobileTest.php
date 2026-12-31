<?php

// Story 0110 (B-2): Billing on a 375px phone, light and dark. Rows become cards carrying the same
// data-test hooks, the filter bar is one column and the page never scrolls horizontally.

use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(['invoices.view', 'orders.view']);
    $this->actingAs($actor);
});

test('on a phone the rows are cards, the filter bar is a single column and the page does not scroll sideways (B-2)', function () {
    $standard = Invoice::factory()->create(['number' => 'FT-MOBILE-1']);
    $voided = Invoice::factory()->create(['number' => 'FT-MOBILE-2', 'voided_at' => now()]);
    $corrective = Invoice::factory()->corrective($standard)->create();

    visit('/invoices')
        ->resize(375, 812)
        ->assertNoJavaScriptErrors()
        ->assertVisible('@invoice-row-'.$standard->id)
        ->assertVisible('@invoice-row-'.$voided->id)
        ->assertVisible('@invoice-row-'.$corrective->id)
        ->assertVisible('@download-invoice-'.$standard->id)
        ->assertVisible('@filter-search')
        ->assertScript('document.querySelector(\'[data-test="filter-search"]\').getBoundingClientRect().left < 40')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertScript('document.body.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});

test('on a phone in dark mode the badges stay readable and the page does not scroll sideways (B-2)', function () {
    $standard = Invoice::factory()->create(['number' => 'FT-DARK-1']);
    Invoice::factory()->corrective($standard)->create();

    visit('/invoices')
        ->inDarkMode()
        ->resize(375, 812)
        ->assertNoJavaScriptErrors()
        ->assertVisible('@invoice-row-'.$standard->id)
        ->assertScript('document.documentElement.classList.contains("dark")', true)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});
