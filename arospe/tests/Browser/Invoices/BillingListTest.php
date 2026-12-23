<?php

// Story 0110 (B-1): the Billing list's filters, search, pagination and URL state in a real browser.
// What only a browser proves: the `wire:model.live` selects and the debounced search box deliver
// their values, the `#[Url]` state (state, q, page) is written to the address bar and survives a
// reload, and "clear filters" restores every control. SELECTOR STRATEGY: data-test hooks from the
// story's table only. No usleep and no networkidle: waits are polled conditions, and the
// select + wire:model race recorded in waiting-rules.md is mitigated with retry(3, ..., 250).

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolePermissionSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(['invoices.view', 'orders.view']);
    $this->actingAs($actor);
});

/**
 * Clear the previous attempt's invoices and orders (invoices restrict deleting their order).
 */
function billingListBrowserReset(): void
{
    foreach (['invoice_deliveries', 'invoice_lines', 'invoices'] as $table) {
        DB::table($table)->delete();
    }

    Order::query()->delete();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function billingListBrowserInvoice(string $number, array $attributes = []): Invoice
{
    return Invoice::factory()->create(['number' => $number] + $attributes);
}

test('filtering by state and searching narrow the rows, the URL follows, and clearing restores everything (B-1)', function () {
    retry(3, function () {
        billingListBrowserReset();
        $live = billingListBrowserInvoice('FT-LIVE-0001', ['recipient_name' => 'Alice Alpha', 'issued_at' => now()->subDay()]);
        $voided = billingListBrowserInvoice('FT-VOID-0001', ['recipient_name' => 'Bob Beta', 'voided_at' => now(), 'issued_at' => now()->subDays(2)]);
        $other = billingListBrowserInvoice('FT-LIVE-0002', ['recipient_name' => 'Carla Gamma', 'issued_at' => now()->subDays(3)]);

        visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->assertPresent('@invoice-row-'.$live->id)
            ->assertPresent('@invoice-row-'.$voided->id)
            ->assertPresent('@invoice-row-'.$other->id)
            ->select('@filter-state', 'voided')
            ->assertPresent('@invoice-row-'.$voided->id)
            ->assertMissing('@invoice-row-'.$live->id)
            ->assertMissing('@invoice-row-'.$other->id)
            ->assertQueryStringHas('state', 'voided')
            ->click('@clear-filters')
            ->assertPresent('@invoice-row-'.$live->id)
            ->assertPresent('@invoice-row-'.$voided->id)
            ->assertQueryStringMissing('state')
            ->type('@filter-search', 'Carla')
            ->assertPresent('@invoice-row-'.$other->id)
            ->assertMissing('@invoice-row-'.$live->id)
            ->assertMissing('@invoice-row-'.$voided->id)
            ->assertQueryStringHas('q', 'Carla')
            ->assertNoJavaScriptErrors();
    }, 250);
});

test('a filtered second page keeps its controls, rows and URL after a reload (B-1)', function () {
    retry(3, function () {
        billingListBrowserReset();

        // 26 voided invoices, newest first: the oldest one alone lands on page 2.
        $oldest = null;
        foreach (range(1, 26) as $index) {
            $oldest = billingListBrowserInvoice(sprintf('FT-VOID-%04d', $index), [
                'voided_at' => now(),
                'issued_at' => now()->subDays($index),
            ]);
        }
        $live = billingListBrowserInvoice('FT-LIVE-9999', ['issued_at' => now()->subDays(60)]);

        visit('/invoices?state=voided&page=2')
            ->assertNoJavaScriptErrors()
            ->assertPresent('@invoice-row-'.$oldest->id)
            ->assertMissing('@invoice-row-'.$live->id)
            ->assertQueryStringHas('state', 'voided')
            ->assertQueryStringHas('page', '2')
            ->assertValue('@filter-state', 'voided')
            ->script('location.reload()');

        visit('/invoices?state=voided&page=2')
            ->assertPresent('@invoice-row-'.$oldest->id)
            ->assertValue('@filter-state', 'voided')
            ->assertQueryStringHas('page', '2')
            ->assertNoJavaScriptErrors();
    }, 250);
});

test('a search with no match says so and clearing the filters brings the list back (B-1)', function () {
    retry(3, function () {
        billingListBrowserReset();
        $invoice = billingListBrowserInvoice('FT-LIVE-0001');

        visit('/invoices')
            ->assertNoJavaScriptErrors()
            ->assertPresent('@invoice-row-'.$invoice->id)
            ->type('@filter-search', 'zzz-nothing-matches')
            ->assertPresent('@invoices-no-results')
            ->assertMissing('@invoice-row-'.$invoice->id)
            ->click('@clear-filters')
            ->assertPresent('@invoice-row-'.$invoice->id)
            ->assertMissing('@invoices-no-results')
            ->assertNoJavaScriptErrors();
    }, 250);
});
