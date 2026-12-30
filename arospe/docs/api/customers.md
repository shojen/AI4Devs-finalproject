# Customers Routes

Part of [Routes](routes.md) — see [routes.md](routes.md#why-this-file-exists) for the full app-owned route table and the shared module-gate pattern. This file covers the Customers area's three permission-gated routes.

## Table of Contents

- [`customers.index` — the ninth permission-gated route](#customersindex--the-ninth-permission-gated-route)
- [`CreateCustomer` / `UpdateCustomer` — the `tax_id` input](#createcustomer--updatecustomer--the-tax_id-input)
- [`customers.show` — the tenth permission-gated route, and the first with a second, section-level ability](#customersshow--the-tenth-permission-gated-route-and-the-first-with-a-second-section-level-ability)
- [`Customers\Index` / `Customers\Show` — the tax ID field, the detail line and the error re-key](#customersindex--customersshow--the-tax-id-field-the-detail-line-and-the-error-re-key)
- [Customer report read actions](#customer-report-read-actions)
- [`customers.report` — the customer report screen](#customersreport--the-customer-report-screen)

### `customers.index` — the ninth permission-gated route

Stories 0041/0042/0043 (backend: `customers` table, `App\Models\Customer`, `App\Concerns\CustomerValidationRules`, `CreateCustomer`/`UpdateCustomer`, soft delete, the "new customer" notification) and story 0044 (the real screen — list, create/edit and delete-confirmation modals, the sidebar entry). Declared in its own [`routes/customers.php`](../../routes/customers.php), the same shape every other area file uses:

```php
// routes/customers.php
use App\Livewire\Customers\Index as CustomersIndex;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    // `can:customers.view`, not Spatie's `permission:` -- Livewire 4's
    // PersistentMiddleware allowlist carries Laravel's `Authorize` (`can:`)
    // but not Spatie's `PermissionMiddleware`, so a `permission:`-gated route
    // would protect the initial GET only, leaving every save()/deleteCustomer()
    // /livewire/update round-trip unauthorized. See
    // docs/architecture/authorization.md.
    Route::livewire('customers', CustomersIndex::class)
        ->middleware(['can:customers.view'])
        ->name('customers.index');
});
```

The `can:`-not-`permission:` rule is identical to every other gated route's, and the inline comment restating it is deliberate duplication — a reader auditing one route file must not have to open another to learn why. See [architecture/authorization.md](../architecture/authorization/how-to-gate.md#gating-a-livewire-route-use-can-never-permission).

Eleven consequences for anyone reading this table as a contract:

- **The middleware column understates what protects this route** (same reason as every other gated route's: `verified` isn't Livewire-persistent either, and `/livewire/update` never replays route middleware). [`App\Livewire\Customers\Index`](../../app/Livewire/Customers/Index.php) re-authorizes through [`App\Policies\CustomerPolicy`](../../app/Policies/CustomerPolicy.php) — never a raw permission string — as the first statement of `mount()` (`viewAny`), both modal openers `openCreateModal()`/`openEditModal()` (`create`/`update`, disclosure gates, not only mutating ones), `save()` (`create` or `update` depending on which form mode is active) and `deleteCustomer()` (`delete`). `CreateCustomer`/`UpdateCustomer` authorize the identical ability again internally, as defence in depth — the component's own check is not a substitute for theirs.
- **`copyShippingToBilling()` is the one method on this component with no `Gate` call, and that is D-1's own decision, not an omission.** It moves six of the client's own form properties into six others, discloses nothing not already on the client and persists nothing; the write it precedes is gated in `save()`.
- **The view behind it renders the whole screen.** [`resources/views/livewire/customers.blade.php`](../../resources/views/livewire/customers.blade.php) — the *flat* path Livewire resolves for `App\Livewire\Customers\Index`, per the [`Index`-in-a-subfolder exception](../conventions/naming/livewire-components-and-views.md#exception-a-component-named-index-resolves-to-its-parent-folders-name); there is no `livewire/customers/index.blade.php` — renders: a header with the live `trans_choice('customers.index.summary', …)` count and a primary "New customer" button (rendered disabled with a tooltip when `Gate::denies('create', Customer::class)`); a **four-column** `flux:table` (D-6) — Customer (name over email, the `users.blade.php` two-line cell), Phone, Shipping location (city + country, or an em dash when neither is set), and an icon-only edit/delete actions column — deliberately **not** the fifteen writable columns, since city + country is the smallest discriminator for looking a customer up and billing address is modal-only; one create/edit modal serving both modes, its inner content wrapped in `@if ($showModal)` so only one "Cancel" control is ever in the DOM, with fields grouped identity → shipping address → billing address (preceded by the "Same as shipping" copy button, D-1); a delete-confirmation modal naming the target, wrapped in `@if ($showDeleteModal)`; and an explicit `customers.index.empty` state rather than a bare table with no rows.
- **The country fields are a plain `flux:input`, `maxlength="2"`, not a `sales_regions`-fed picker (D-2).** `sales_regions.code` is administrator-editable and nullable, so a picker sourced from it would silently make a legal customer country unreachable through the UI — the same reasoning 0041's own D-9 applies to the backend's validation. Revisit only on a product signal, and only against the full ISO catalog if it happens.
- **Per-row `canEdit`/`canDelete` hints are flat `Gate::allows('update'|'delete', $customer)` checks with no self-row or ownership carve-out (D-3)** — the same abilities the two modal openers and `deleteCustomer()` authorize with. Unlike the Users screen's row hints, there is no accepted enabled-then-refused drift here: `CustomerPolicy::update()`/`delete()` ignore their `$target` entirely, so the hint can never disagree with what a click does. It remains a UI hint layered on top of the component's own `Gate::authorize()` calls, never a substitute for them — [architecture/authorization.md#gateallows-in-a-list-query-is-a-ui-hint-not-a-layer](../architecture/authorization/grant-meta-rules-and-ui-hints.md#gateallows-in-a-list-query-is-a-ui-hint-not-a-layer).
- **The delete code path lives in this component by necessity, not by design (D-4).** There is no `DeleteCustomer` action — `deleteCustomer()` authorizes against `CustomerPolicy::delete()` and then calls `$customer->delete()` on the resolved model **instance**, never the query builder, so 0042's `SoftDeletes` trait is always honoured. The method's own docblock records the placement so a later story extracting the action knows to move the guard with it, the identical shape `App\Livewire\Users\Index::deleteUser()` already establishes for the same reason.
- **This screen does not adopt step-up authentication, and that is a stated non-application rather than a gap (D-7).** None of task 0015a's five step-up-gated Users operations has a Customers counterpart: a customer holds no role and no account status, `customers.email` is contact data with no login/reset-token/session/passkey keyed to it, and deleting a customer removes a passive record without revoking anyone's access. See [architecture/authorization.md#what-it-protects-and-what-it-deliberately-does-not](../architecture/authorization/step-up-and-refusal-logging.md#what-it-protects-and-what-it-deliberately-does-not) for the full reasoning and the table this screen was checked against.
- **Its row actions are icon-only, so they are not selectable by visible text.** Each carries an `aria-label` plus `data-test="edit-customer-{id}"` / `data-test="delete-customer-{id}"` on **both** the enabled and the disabled branch, and both `wire:click` arguments pass through `@js(...)` — mandatory, not stylistic, per [security/blade-livewire-output-encoding.md](../security/blade-livewire-output-encoding.md).
- **The disabled-row-action markup reuses two Flux/Blaze rules verbatim from `users.blade.php`.** A disabled action is a separate `@if`/`@else` branch wrapped in an explicit `<flux:tooltip>`, never a conditionally-bound `:tooltip` prop (which `livewire/blaze` renders as present — and so produces an empty tooltip bubble — on every enabled row too); and `cursor-not-allowed!` sits on that `flux:tooltip` wrapper, never on the disabled `<flux:button>` itself, since Flux's own `disabled:pointer-events-none` takes a disabled button out of hit-testing. Both are recorded with their verification method in [errors-log.md](../errors-log.md); do not "simplify" either back into the obvious form.
- **`/customers` is linked from the sidebar only to a holder of `customers.view`.** [`config/modules.php`](../../config/modules.php) gained an `items.customers` entry with `group: null, cluster: null` — the bare top-level shape `items.users` already uses, since Customers is a top-level operational module like Users rather than store configuration or a sub-resource of an existing cluster — `permissions` exactly `['customers.view']`, with matching `lang/{en,es}/navigation.php` leaves. `resources/views/components/sidebar-nav.blade.php` was **not** touched — the registry's "append data, never behavior" claim holding again. See [architecture/authorization.md#the-second-half-of-a-module-gate-the-sidebar-registry](../architecture/authorization/how-to-gate.md#the-second-half-of-a-module-gate-the-sidebar-registry).
- **Copy lives in the `lang/{en,es}/customers.php` files task 0041 deliberately deferred here (its D-14).** `index` (`summary` — a `trans_choice()` key, never a PHP ternary or two separate keys — `empty`, `shipping_location`, `action_not_allowed`), `form` (the shipping/billing headings, the "same as shipping" copy-affordance label, the six field labels and the country hint), and `delete` (`confirm_title`, `confirm_body`) — key-for-key identical across both locales. Generic chrome (`Save`, `Cancel`, `Name`, `Email`, `Phone`) stays as bare `__('…')` literals matching `users.blade.php`; only domain copy goes in this file.

### `customers.show` — the tenth permission-gated route, and the first with a second, section-level ability

Story 0047: a detail screen for one customer, added to the same [`routes/customers.php`](../../routes/customers.php), declared **after** `customers.index` in the same `['auth', 'verified']` group (so a bare `GET /customers` can never risk resolving as `{customer}`):

```php
// routes/customers.php
Route::livewire('customers/{customer}', CustomersShow::class)
    ->middleware(['can:customers.view'])
    ->name('customers.show');
```

**The middleware column understates what protects this route in a new way** — not merely the usual "`/livewire/update` never replays route middleware" caveat every other gated route already carries, but a second ability the route's own `can:` never names at all. [`App\Livewire\Customers\Show`](../../app/Livewire/Customers/Show.php) authorizes `viewAny` against `Customer::class` in `mount()` (the same ability `Index::mount()` uses, so both screens agree on what "may see a customer" means), **and** authorizes `viewAny` against `Order::class` — [`App\Policies\OrderPolicy`](../../app/Policies/OrderPolicy.php)'s own `orders.view`-backed ability, shipped by story 0045 with no caller until this one — before rendering the order-history section. An actor holding `customers.view` but not `orders.view` still gets a **200**: the identity header renders, and the order-history section is **omitted entirely** (no heading, no empty state, no "insufficient permission" notice), never a 403. See [security/livewire-authorization.md](../security/livewire-authorization/entry-point-and-method-gates.md#a-screen-owned-by-one-module-disclosing-another-modules-records) for why a 403 here would itself be a worse disclosure than the one it prevents, and why this is the first cross-module instance of task 0015's disclosure-gate rule.

Six more consequences:

- **No public method mutates anything.** There is no `save()`, no `delete*()`, no modal state, no `wire:model`-bound property — the screen's central claim, pinned by a reflection test asserting the component's only public methods are `mount`, `customer`, `canViewOrderHistory` and `orders` (plus Livewire's own `render`).
- **The order-history guard lives in the method that discloses, not only in the view.** `Show::orders()` returns an empty array before ever building the query when `canViewOrderHistory()` is false — the early return **is** the gate, matching [security/livewire-authorization.md](../security/livewire-authorization/entry-point-and-method-gates.md#gate-at-the-top-of-every-method-that-mutates-or-discloses)'s rule. The Blade view reads the identical `$this->canViewOrderHistory()` predicate for its own `@if`, so the two can never drift.
- **No `CustomerPolicy` or `OrderPolicy` change was needed.** Both abilities already existed (`CustomerPolicy::viewAny()` since story 0041, `OrderPolicy::viewAny()` since story 0045) — this story is simply `OrderPolicy::viewAny()`'s first real caller.
- **`App\Models\Customer::orders()` is new**: `hasMany(Order::class, 'customer_id')`, deliberately carrying **no default ordering** — the ordering (`created_at desc, id desc`, matching 0045's own detail-screen precedent) lives at `Show::orders()`'s own query call site, since the relation is shared infrastructure a future caller (an order count on the list, a lifetime-value summary) must not inherit someone else's view's ordering needs.
- **Four columns, no row action, no row link** (order number, a status badge, the total as its raw `decimal:2` string, and the date) — order management belongs to story 0055's screens ([Orders routes](orders.md)), which now exist; the rows still do not link to `orders.show` (this story's own backlog item 1, not done by 0055), and until that follow-up lands there is no row link.
- **`App\Enums\OrderStatus` gained its `label()` method in this story**, not story 0055 as originally planned when the enum shipped (story 0045's own docblock said as much) — this screen turned out to be the enum's first real rendering consumer, so it is the story that earns `label()` per [naming.md](../conventions/naming/translation-keys-and-booleans.md#translation-keys)'s "add `label()` when a second consumer appears" rule applied to whichever story actually renders first.

The customers list itself gained a third row action alongside edit/delete — an icon-only `:href` link (not a `wire:click`) to `customers.show`, `data-test="view-customer-{id}"`, rendered enabled for every actor who can see the list at all, since the target route gates on the identical `customers.view` ability that rendered the row.

### `CreateCustomer` / `UpdateCustomer` — the `tax_id` input

Story 0100a (backend only; the form field and detail line are 0100b). Both actions accept an optional `tax_id` with the same normalisation and character rule as the issuer tax ID of story 0100 — one shared copy in `App\Concerns\TaxIdValidationRules`, reached through `CustomerValidationRules::customerTaxIdRules()` (see [naming-validation-traits.md](../conventions/naming-validation-traits.md#traits-and-their-methods)).

- **Normalised before validation** (FD-2): all whitespace removed, ASCII upper-cased, `''`/whitespace to `null`; then `string`, max 32, only `A-Z`, `0-9`, `-`, `.`, `/`. `" b-12345678 "` is saved as `B-12345678`; `ES_B1`, `<b>`, `B1;`, `ñ1` are refused on `tax_id`.
- **Non-strings are refused** (FD-4): an int, bool or array reaches the `string` rule untouched, because the normalisation pass guards with `is_string()` (the files have no `strict_types`; without the guard `123` would be coerced and saved).
- **Partial update** (FD-3): `UpdateCustomer` called without the `tax_id` key keeps the stored value; an explicit `''` clears it. This holds for `tax_id` only — `name` and `email` stay required on every update, so the other fields do not share the "absent key means unchanged" behaviour. `CreateCustomer` without the key stores `null`.
- **Localised attribute names** (FD-10): both actions pass `lang/{en,es}/customers.php`'s `attributes` block as the fourth argument of `Validator::make()`, so errors read with the translated field name. The block covers all sixteen customer fields, not only `tax_id`.
- **Never logged** (FD-8): the tax ID is absent from every log line, refusal-log context and the `NotifyCustomerCreated` payload. Authorization is unchanged (`CustomerPolicy::create`/`update`).

### `Customers\Index` / `Customers\Show` — the tax ID field, the detail line and the error re-key

Story 0100b (frontend; the backend contract is the section above). No route, permission or migration changed.

- **Modal field.** [`Customers\Index`](../../app/Livewire/Customers/Index.php) gains `public string $taxId`, the sixteenth entry of `FORM_FIELDS`. The input (`data-test="customer-tax-id-input"`, label `customers.form.tax_id`, description `customers.form.tax_id_hint`) sits after Phone and is not `required`. `openEditModal()` copies `$customer->tax_id ?? ''` only after its `update` authorization, so a view-only actor never receives the value; `openCreateModal()`/`closeModal()` reset it with the other fields.
- **Always sent (FD-2).** `formAttributes()` sends `tax_id` on every create and edit, blank included: `UpdateCustomer` clears only on an explicit `''`, and this modal is the only caller that can clear it. The loaded value round-trips, so editing another field never erases it.
- **No client-side formatting (FD-3).** No `maxlength`, no Alpine upper-casing; the server normaliser is the single source of the format and the stored (normalised) value is what the detail and the next edit show.
- **Detail line.** [`Customers\Show`](../../app/Livewire/Customers/Show.php) (no PHP change, still read-only) renders `data-test="customer-tax-id"` after Phone in the header: the stored value, or `customers.detail.tax_id_not_provided` ("Not provided" / "No indicado"), through `{{ }}` only. It is shown to every `customers.view` holder, exactly like email, phone and addresses (FD-9, owner question Q-0100b-2).
- **Error re-key (FD-1).** The component runs its own `Validator::make()` on snake_case keys, and Livewire keeps an error only when its key is a declared public property, so every multi-word field's message (`billing_country`, `shipping_city`, ...) used to be dropped: the save was refused with nothing shown. `save()` now catches the `ValidationException` and `rekeyErrorsToProperties()` rethrows it with `Str::camel($key)` keys, so all sixteen fields show their own error (`tax_id` becomes `taxId`). Pitfall recorded in [errors-log](../errors-log/2026-09-25-to-2026-09-26.md#a-component-that-calls-validatormake-itself-drops-every-multi-word-fields-error-because-the-keys-are-snake_case--2026-11-18).
- **Same wording as the actions (FD-6).** The validator receives the whole `__('customers.attributes')` array (private `attributeNames()`, duplicated in `CreateCustomer`/`UpdateCustomer`), so the `tax_id` message names the field `tax ID` (en) / `NIF/CIF` (es), next to the "Identificador fiscal" label (Q-0100b-1).

```php
// app/Livewire/Customers/Index.php
try {
    Validator::make($attributes, $this->customerRules($this->editingCustomerId), [], $this->attributeNames())->validate();
} catch (ValidationException $exception) {
    $this->rekeyErrorsToProperties($exception);
}
```

### Customer report read actions

Story 0111, read side; the only callers are the two components of the [report screen](#customersreport--the-customer-report-screen) (story 0112, pinned by a test). Both actions live in `app/Actions/Customers/` and return plain data (money as two-decimal strings, counts as integers, `CarbonImmutable` dates, backed enums), never models.

| Action | Signature | Returns |
| --- | --- | --- |
| [`GetCustomerReportSummary`](../../app/Actions/Customers/GetCustomerReportSummary.php) | `(Customer, ?from, ?to, SalesGranularity = Day)` | `from`, `to`, `orderCount`, `totalSpent`, `averageSpend` (`null` with no orders), `totalCollected`, `debtInRange`, `owedNow`, `orders`, `ordersTruncated` |
| [`GetCustomerReportSeries`](../../app/Actions/Customers/GetCustomerReportSeries.php) | `(Customer, SalesGranularity, ?from, ?to)` | `granularity`, `from`, `to`, `totalSpent`, `totalCollected`, `totalDebt`, zero-filled `points[]` (`bucket`, `label`, `spent`, `collected`, `debt`) |

**Measures.** A counted order is one of the customer's orders that is not `Cancelled`. Billable = `total - refunded_amount`; total spent = sum of billable; collected = sum of `collected_amount` (not clamped); order debt = `max(0, billable - collected)`. Average spend is half-up to two decimals. `owedNow` ignores the range; every other figure covers the range. The bucket sums equal the summary totals for the same range. The SQL fragments are constants in [`CustomerReportQuery`](../../app/Actions/Customers/CustomerReportQuery.php), the one definition both actions share (it authorizes nothing and takes no interpolated input).

**Order of operations.** Authorize `CustomerPolicy::viewReport` (`customers.view` and `orders.view`; refusals logged with `target_type = customer`), then re-read the customer (missing or soft-deleted: `ModelNotFoundException`, so an unauthorized actor gets 403 even for a deleted customer), then resolve the range, then query.

**Range.** Both bounds or none. None means the last 30 days ending today in the app timezone (`CustomerReportQuery::resolveRange()`). One bound raises a `ValidationException` keyed `range` with `customers.report.errors.range_both_bounds`; inverted, out-of-years and over-cap ranges reuse `ResolveSalesBuckets` (`dashboard.errors.range_invalid` / `range_too_long`), with `$granularity` only choosing the bucket cap. `from` is the first day's start and `to` the last included day's start.

**Limits and budget.** The list holds the 200 newest counted orders (`created_at desc, id desc`) with `ordersTruncated`; `orderCount` and the totals always cover every counted order. Summary = customer re-read + one conditional aggregate + one list query; series = customer re-read + one `GROUP BY`; no new index.

### `customers.report` — the customer report screen

Story 0112. `GET /customers/{customer}/report`, `can:customers.view`, declared `->withTrashed()` after `customers.show`. Opened from the list row (`report-customer-{id}`) and the detail header (`customer-report-link`); both are absent, not disabled, without `viewReport`.

**Authorization before existence.** [`Customers\Report`](../../app/Livewire/Customers/Report.php) authorizes `viewReport` (logged) in `mount()`, `updating()`, `applyPreset()`, `applyRange()` and `render()`, and only then answers 404 for a soft-deleted customer. Without `withTrashed()` the route binding would answer 404 first and tell a `customers.view`-only user that the customer was deleted. An id that never existed is 404 for everyone.

**Period state.** URL keys `from`, `to` and `g` (`day` is omitted). Both dates or neither; neither means the last 30 days.

| Entry | Behaviour |
| --- | --- |
| `applyPreset()` | `last_7_days`, `last_30_days` (clears both dates), `this_month`: Day; `this_year`: Month. Unknown: ignored |
| `applyRange()` | applies the drafts `draftFrom` / `draftTo` together; one date alone is refused with `customers.report.errors.range_both_bounds`; none is the default |
| `granularity` | keeps the period; a period over the new bucket cap is refused |
| broken link | an unknown `g` becomes `day`; a refused, malformed or single-date period becomes the default, without an error |
| refused change | translated error on `range` (or `granularity`), previous period, figures and chart kept |
| nested path or non-text value | 422 |

**Figures.** Printed as the summary returns them, with no arithmetic in the component or the view: `<x-money>` in tiles and tables, the same strings prefixed with `€` inside a translated sentence. `report-no-orders` replaces the report only when the customer has no order at all, cancelled ones included (`orders()->exists()`, asked only when `orderCount` is 0). An empty period shows zeros, a dash for the average and what is still owed.

**Chart.** [`Customers\ReportChart`](../../app/Livewire/Customers/ReportChart.php) is a `#[Lazy]`, routeless child whose key contains the grouping, both dates and the report revision (below): an accepted change or a changed order mounts a new one, a refused change does not. The data table stays open across a redraw. All its properties are `#[Locked]`. Its `render()` checks `viewReport` without logging and renders an empty card, with no query, when it fails. The script is [`customer-report-chart.js`](../../resources/js/customer-report-chart.js); its test contract is `data-chart-ready`, `canvas.chartInstance` and `window.__customerReportChartCreations`. The same figures are a table under "Show chart data". Bucket labels come from [`FormatsSalesBucketLabels`](../../app/Concerns/FormatsSalesBucketLabels.php), shared with the dashboard.

**Live refresh.** An open report follows the database without a reload:

1. The `Order` model raises [`OrderSaved`](../../app/Events/OrderSaved.php) on every `save()`, after the outermost transaction commits; a rollback raises nothing. New orders, payments, refunds and cancellations all save the order.
2. [`MarkCustomerReportChanged`](../../app/Listeners/MarkCustomerReportChanged.php) gives that customer a new [`CustomerReportRevision`](../../app/Actions/Customers/CustomerReportRevision.php), one entry in the default cache store. A failing cache is reported and never breaks the order.
3. The page polls `refreshIfChanged()` every 5 seconds. It reads that entry and renders only when it differs from the revision its figures belong to. It logs no refusal, because the actor did nothing.

- A query-builder write (`Order::query()->update()`) raises no event: write orders through the model.
- The web, queue and scheduler processes must share the cache store, as `database` (the default) and `redis` do.
- It is a poll, not a push: the project has no websocket server.

_Last updated: 2026-12-30 — Story 0112: the `customers.report` screen, its period state, its chart child and its live refresh._
