# [0110] Billing section: invoice list, filters, download and send (frontend)

> **Status: Done 2026-12-23 (Phase 1 complete 2026-11-15; rewritten and split 2026-12-23 after Phase 2 review;
> Phase 2 passed on re-review 2026-12-23).** Epic 6 — Invoicing (ad-hoc; requested by the owner on 2026-11-14,
> not yet in docs/PRD). Blocked on
> [0101b](0101b-issue-standard-invoice-backend.md) (`invoices` table, `InvoicePolicy`),
> [0102](0102-invoice-pdf-rendering-and-templates-backend.md) (`invoices.download`),
> [0104](0104-send-invoice-by-email-backend.md) (`SendInvoice`),
> [0106](0106-invoice-collection-order-debt-partially-paid-backend.md) (collected state),
> [0107](0107-corrective-invoice-on-refund-and-cancellation-backend.md) (corrective invoices
> and their remainder), [0108](0108-regenerate-invoices-after-order-edit-backend.md) (the
> out-of-date block on sending), [0109a](0109a-orders-list-invoice-send-ui.md)
> (`DescribeOrderInvoicing`, send dialog copy and hooks) and
> [0109b](0109b-order-detail-invoices-panel-ui.md) (shared invoice badges). All are done.
> Dependents: [0110a](../in-progress/0110a-billing-collect-and-undo-ui.md) (collect and undo from the same list)
> and [0114](../0114-billing-create-invoice-dialog-ui.md) (the "Create invoice" dialog).

## Description
A "Billing" screen in the sidebar lists every invoice and corrective invoice, newest first, with
filters that survive a reload, pagination, a download link and a send action per row. Issuing an
invoice from this screen is [0114](../0114-billing-create-invoice-dialog-ui.md); collecting and
undoing a collection is [0110a](../in-progress/0110a-billing-collect-and-undo-ui.md). This story renders no
"Create invoice" button anywhere (header or empty state): 0114 adds both.

Request item served (owner, 2026-11-14, translated):
> 5. A sidebar entry "Facturación" (Billing) opens a screen listing invoices. The manager can also
> create invoices for an order: a 1000 EUR order may have five 200 EUR invoices. The manager can
> keep issuing invoices until the order's debt is 0.

This story serves the first sentence (the screen and the list); 0114 serves the rest.

## Type
frontend | includes database-expert: no

## Verified facts that shaped the story
- `config/modules.php` items: `orders` is a bare top-level item (`group` null, `cluster` null,
  `permissions` `['orders.view']`, equal to the route's `can:`, `current_when` `orders.*`);
  declaration order is render order.
- `<x-money>` prints the decimal string as given (no cast, no sign handling).
- List screens reset to page 1 by hand on every filter change (`Livewire\BlogPosts\Index`); the
  dashboard `SalesOverview` is the `#[Url]` pattern; Livewire 4 swallows validation exceptions
  thrown in `updating*`, so filters are sanitised in `updated*`.
- `routes/invoices.php` holds one group, `auth` + `verified` + `throttle:invoice-downloads`, with
  `invoices.download` and `invoice-settings.preview` (0102, 0103). No other `invoices.*` route
  exists.
- `invoices` carries snapshot columns `order_number` and `recipient_name`, so the list needs no
  join to `orders` or `customers`.
- `Invoice::remainingAmount()` (`app/Models/Invoice.php:304`) runs one query per invoice
  (`correctives()->pluck('total')`); `ComputeInvoiceRemainder` is pure over the rows it is given
  and is what `DescribeOrderInvoicing::__invoke` uses for a standard row's `remaining`; a
  corrective's `remaining` is `'0.00'` (0109a decision).
- `DescribeOrderInvoicing::forInvoices()` returns, per invoice, `canSend`, `sendReasonKey`,
  `canCollect`, `collectReasonKey`, `canUndo`, `undoReasonKey` and `lastDelivery{status, isCopy,
  recipientEmail, at, failureReason}` in four statements plus one cache read. Its class comment
  says recipient e-mails are for `invoices.send` holders only and a screen shown to anyone else
  must drop them.
- `<x-invoice.delivery-badge>` takes `status`, `isCopy`, `failureReason`, `at` and never the
  recipient e-mail; the four badge components render their own labels from `invoices.badges.*`.
- On both order screens the send dialog has `send-invoice-dialog`, `send-invoice-confirm` and
  `send-invoice-dismiss` (label `orders.invoice_send.dialog_dismiss`); on the order detail the
  recipient comes from `DescribeOrderInvoicing::__invoke($order)['send']['recipientEmail']` and is
  shown only to `invoices.send` holders; the orders list (the computed `Orders\Index::confirmingSendRow()`) reads it the
  same way, only while its dialog is open.
- `App\Concerns\InvoiceValidationRules` holds the protected `invoiceAmountRules()`,
  `invoiceRecipientEmailRules()` and `invoiceAmountMessages()`.

## Backend contracts used
- `SendInvoice::__invoke(Invoice $invoice): InvoiceDelivery` (0104), refusals keyed `invoice`;
  `ThrottleInvoiceSend` applies (0109a).
- `invoices.download` route (0102): authorizes `view` itself and logs refusals.
- `DescribeOrderInvoicing::forInvoices(Collection|array $invoices)` and `::__invoke(Order)` (0109a).
- Permissions: `invoices.view` (screen and list), `invoices.send` (send), `orders.view` (the order
  link).

## Backend classes owned by this story (pure reads)
- `App\Actions\Invoices\ListInvoices::__invoke(array $filters = [], int $perPage = 25):
  Illuminate\Contracts\Pagination\LengthAwarePaginator` of rows `array{id: string, number: string,
  type: InvoiceType, issuedAt: CarbonImmutable, orderId: string, orderNumber: string,
  recipientName: string, total: string, remaining: string, state: 'live'|'voided'|'corrective',
  collected: bool}`; logged `authorize('viewAny', Invoice::class)`. No delivery data: the delivery
  badge reads `rowStates` (FD-13).
  - Filters `type`, `state`, `collected`, `issued_from`, `issued_to` (inclusive for the user;
    half-open internally in the app timezone, same year bounds as the dashboard), `search` (max 100;
    matches the invoice number prefix, the order number and the recipient name, with `%`, `_`, `\`
    escaped). `state` lists standard invoices only; `collected` matches a corrective by the
    collected state of the invoice it corrects (FD-4). Order `issued_at desc, id desc`.
  - Field sources: `orderNumber` and `recipientName` from the invoice's own snapshot columns;
    `state` is `corrective` for a corrective, else `voided` when `voided_at` is set, else `live`;
    `collected` of a standard invoice is its own collected state, of a corrective the collected state
    of the invoice it corrects, read by a left self-join on `corrects_invoice_id` in the page
    statement; `remaining` of a standard invoice is `ComputeInvoiceRemainder($invoice,
    $invoice->correctives)['total']`, of a corrective `'0.00'`. `Invoice::remainingAmount()` is
    never called (N+1).
  - Query budget: for any non-empty page, exactly three statements over
    `DomainQueryLog::INVOICING_TABLES` — the paginator count, the page select (with the self-join),
    and one eager `correctives` batch (`with('correctives')` on the page query) — whatever the page
    size and row mix; an empty result runs the count only.
- `App\Concerns\InvoiceValidationRules::invoiceFilterRules(): array` — a new **protected** method
  on the existing trait (one trait per noun, `docs/conventions/naming-validation-traits.md`), used
  by `ListInvoices` and the component.

## Component: `App\Livewire\Invoices\Index` (`#[Title('Billing')]`)
- Route, in `routes/invoices.php`, in **its own** group declared before the existing one:
  `Route::middleware(['auth', 'verified'])->group(...)` with `Route::livewire('invoices',
  InvoicesIndex::class)->middleware(['can:invoices.view'])->name('invoices.index')`. It must not
  join the `throttle:invoice-downloads` group (FD-11).
- Sidebar item `invoices` (bare, right after `orders`): icon `receipt-percent`, route
  `invoices.index`, `current_when` `invoices.index` (exact, FD-12), `permissions`
  `['invoices.view']`; label `navigation.items.invoices` = "Billing" / "Facturación".
- `mount()`: `Gate::authorize('viewAny', Invoice::class)`, then `sanitizeFilters()`.
- `#[Url]` state, plain strings with defaults omitted: `type` (`type`), `state` (`state`),
  `collected` (`collected`: '' | yes | no), `issuedFrom` (`from`), `issuedTo` (`to`), `search` (`q`);
  page through `WithPagination`; page size constant 25. `sanitizeFilters()` validates with
  `invoiceFilterRules()` and resets any failing filter to its default (a bad link never throws);
  every `updated*()` sanitises and resets to page 1. A `to` before `from` shows a field error under
  the date and leaves the list unchanged. `clearFilters()` restores every default and page 1.
- Computed (memoised): `invoices` (`ListInvoices`), `rowStates`
  (`DescribeOrderInvoicing::forInvoices` with the page's ids), `canSendInvoices`, `canViewOrders`
  (both `allowsSafely`).
- Send: `confirmSendInvoice(string $invoiceId)` is a no-op without `invoices.send`, for an id not
  on the current page, or when that row's `canSend` is false; otherwise it stores `#[Locked]
  ?string $pendingInvoiceId` after `Invoice::findOrFail`. The dialog's recipient comes from a
  computed `sendDialog`, evaluated only while `pendingInvoiceId` is set and `canSendInvoices` is
  true: `DescribeOrderInvoicing::__invoke($invoice->order)['send']['recipientEmail']`, as
  the computed `Orders\Index::confirmingSendRow()` does; it is never taken from `rowStates`. `sendInvoice(SendInvoice
  $sendInvoice)` re-resolves the invoice from the locked id, clears it and calls the action
  unconditionally (an `AuthorizationException` is never caught); a `ValidationException` becomes a
  danger toast with the first message; success toasts `index.send.sent_original` or
  `index.send.sent_copy` (from the returned delivery's `is_copy`) and clears the memoised rows and
  row states. Dismisser `cancelSend()`.
- Public methods pinned by `IndexMutationSurfaceTest`: `confirmSendInvoice`, `sendInvoice`,
  `cancelSend`, `clearFilters` (Livewire lifecycle hooks, `updated*` and computed properties
  excluded). 0110a and 0114 each extend the allow-list.

## View and `data-test` hooks
| Hook | Element |
| --- | --- |
| `filter-search`, `filter-type`, `filter-state`, `filter-collected`, `filter-from`, `filter-to`, `clear-filters` | filter bar |
| `invoice-row-{id}`, `invoice-number-{id}` | a row (table and mobile card) and its number |
| `download-invoice-{id}`, `send-invoice-{id}` | row actions (`{id}` is the **invoice** id, as on the order detail) |
| `invoice-row-actions-slot-{id}` | empty slot 0110a fills with collect and undo |
| `send-invoice-dialog`, `send-invoice-confirm`, `send-invoice-dismiss` | send confirmation (hooks on the inner content inside `@if`, never on `<flux:modal>`) |
| `invoices-empty`, `invoices-no-results` | empty states |

The page header has no "Create invoice" button in this story; 0114 adds `create-invoice` to the
header and to `invoices-empty`.

Columns: number (mono), type (`<x-invoice.type-badge :type />`), issue date (`d/m/Y`), order (link
to `orders.show` with `orders.view`, plain text otherwise; the snapshot `orderNumber`), customer
(snapshot `recipientName`), total and remaining (`<x-money>`; a corrective prints its negative total
unchanged with `text-red-600 dark:text-red-400`), state (`<x-invoice.state-badge :state />`, nothing
for correctives), collected (`<x-invoice.collection-badge :collected :derived />`, `derived` true for
a corrective, shown muted), last delivery (`<x-invoice.delivery-badge>` fed from
`rowStates[id].lastDelivery`: `:status`, `:is-copy`, `:failure-reason`, `:at`, or `:status="null"`
when there is none; `recipientEmail` from that array is never rendered), actions.
`flux:table` from `md`, stacked cards below with the same hooks; filter bar `grid grid-cols-1
gap-3 sm:grid-cols-2 lg:grid-cols-6`; Flux colours and dark variants as the orders screen; no
custom CSS.

Row actions: Download always (`route('invoices.download', $id)`, `target="_blank"`, no Livewire
request; label `invoices.panel.download`); Send absent without `invoices.send`, disabled with
`__($sendReasonKey)` as tooltip when blocked, labelled `invoices.panel.resend` when the row's
`lastDelivery` exists and is not failed, else `invoices.panel.send`; voided and corrective rows
offer Download and, for correctives, Send when `canSend`.

Send dialog (same copy as the order detail): heading the invoice number; body
`orders.invoice_send.dialog_copy` or `dialog_original` with `:email` from `sendDialog`; confirm
`invoices.panel.resend` / `invoices.panel.send`; dismiss `orders.invoice_send.dialog_dismiss`.
Rendered only while `canSendInvoices`.

## Lang keys (`lang/en` and `lang/es`, key for key)
Reused, not duplicated: `invoices.badges.*` (rendered by the badge components, also the option
labels of the type and collected filters: `standard`, `corrective`, `collected`, `not_collected`,
and `voided` for the state filter), `invoices.panel.columns.issued|total|remaining`,
`invoices.panel.download|send|resend`, `invoices.panel.empty` ("No invoices yet"),
`orders.invoice_send.dialog_original|dialog_copy|dialog_dismiss`.

New:
- `navigation.php`: `items.invoices` ("Billing" / "Facturación").
- `invoices.php` group `index`: `title`, `summary` (`trans_choice` ":count invoice|:count
  invoices"), `columns.number|type|order|customer|state|collected|delivery|actions`,
  `filters.search_placeholder|type|state|collected|from|to|all|live|clear`, `no_results`,
  `send.sent_original|sent_copy` (`:number`).

## Decisions
Decision numbers are shared with [0114](../0114-billing-create-invoice-dialog-ui.md): FD-3, FD-5,
FD-6 and FD-9 moved there with the split and keep their numbers.
- **FD-1 Sidebar placement.** "Billing" is a bare top-level item right after Orders: billing is
  daily work, the owner asked for a sidebar entry, and the settings page stays in the store-settings
  cluster as "Invoice settings", so the labels never collide.
- **FD-2 Filters in the URL, sanitised, never refused.** A stale or pasted link opens the list with
  invalid filters reset; one search box covers number, order and customer.
- **FD-4 Correctives in the filters (QA G-3).** The state filter lists standard invoices only (a
  corrective has no live/voided state); the collected filter matches a corrective by the collected
  state of the invoice it corrects; type and dates apply to both.
- **FD-7 Snapshot customer name.** The customer column shows the invoice's frozen recipient name,
  never the live customer.
- **FD-8 Rules never in Blade.** Row availability comes from `DescribeOrderInvoicing`; every action
  re-authorizes and re-validates server-side.
- **FD-10 0110a slot.** Rows render an empty actions slot; with 0110a not merged nothing for
  collect or undo appears.
- **FD-11 The list is outside the download throttle.** `invoices.index` has its own `auth` +
  `verified` group: opening and filtering Billing must not consume the 30/min
  `throttle:invoice-downloads` budget that downloads and the settings preview share.
- **FD-12 Exact `current_when`.** Sidebar siblings use wildcards (`orders.*`), but `invoices.*` also
  matches `invoices.download`, which is a file response, not a page; `invoices.index` is the only
  Billing page, so the match is exact on purpose.
- **FD-13 Delivery data from the describer.** The last-delivery badge reads
  `rowStates[id].lastDelivery`, so `ListInvoices` carries no delivery columns and the screen has one
  source for delivery state; the recipient e-mail in that array is never rendered, and the send
  dialog reads the recipient separately for `invoices.send` holders (0109a F-2 follow-up).

## Gherkin
```gherkin
Feature: Billing section

  Scenario: A store manager reads the invoice list
    Given a store manager with permission to view invoices, and invoices of two customers
    When she opens Billing
    Then she sees each invoice with number, type, date, order, customer, total, state, collection and last delivery, newest first

  Scenario: A user without permission cannot open Billing
    Given a sales assistant without permission to view invoices
    When she opens the Billing address
    Then access is denied and the sidebar has no Billing entry

  Scenario Outline: A store manager narrows the list
    Given a store manager with permission to view invoices, and invoices of every kind
    When she filters by <filter>
    Then only the matching invoices are listed

    Examples:
      | filter                          |
      | type "Corrective"               |
      | state "Voided"                  |
      | collected "No"                  |
      | issue dates from 1 to 31 March  |
      | the text of an order number     |
      | part of a customer name         |

  Scenario: Correctives follow the invoice they correct in the collected filter
    Given a store manager with permission to view invoices, and a corrective of a collected invoice
    When she filters by collected "Yes"
    Then the corrective is listed

  Scenario: Filters survive a reload
    Given a store manager who filtered Billing by state "Voided" and went to page 2
    When she reloads the page
    Then the same filters and page are still applied

  Scenario: A filter with no match says so
    Given a store manager with permission to view invoices
    When she searches for text no invoice contains
    Then Billing says no invoice matches and offers to clear the filters

  Scenario: An empty Billing says so
    Given a store manager with permission to view invoices, and no invoice issued yet
    When she opens Billing
    Then she sees "No invoices yet"

  Scenario: A viewer sees no send action
    Given a sales assistant with permission to view but not send invoices
    When she opens Billing
    Then every row offers download and no row offers send

  Scenario: A store manager sends an invoice from Billing
    Given a store manager with permission to send invoices, and an invoice never sent
    When she confirms sending it from its row
    Then she is told it was sent as the original and the row shows the delivery
```

## Files to create/modify
- `app/Livewire/Invoices/Index.php`, `resources/views/livewire/invoices.blade.php`,
  `resources/views/components/invoice-row-actions.blade.php` (Download, Send, empty slot).
- `routes/invoices.php` — `invoices.index` in its own `auth` + `verified` group.
- `config/modules.php` — item `invoices`; `lang/{en,es}/navigation.php`.
- `app/Actions/Invoices/ListInvoices.php`.
- `app/Concerns/InvoiceValidationRules.php` — protected `invoiceFilterRules()`.
- `lang/{en,es}/invoices.php` — `index` group.
- Tests below (`tests/Feature/Invoices/`, `tests/Browser/Invoices/`).

## Tests to perform
Amounts are strings in every assertion. Browser waits are polled conditions; each browser test
ends with `assertNoJavaScriptErrors`. Test ids R-3, T-11..T-20, B-3 and B-4 moved to
[0114](../0114-billing-create-invoice-dialog-ui.md) and keep their numbers there.

Read side (`tests/Feature/Invoices/`)
- [x] R-1 `ListInvoicesTest`: row shape (no delivery keys); newest first; `orderNumber` and
  `recipientName` from the snapshot; corrective `collected` derived from the corrected invoice;
  corrective `remaining` `'0.00'`; standard `remaining` after correctives; `state` excludes
  correctives; `issued_to` inclusive; search escapes `%`, `_`, `\`; exactly three statements over
  `DomainQueryLog::INVOICING_TABLES` with 25 and with 100 rows of mixed kinds.
- [x] R-2 `ListInvoicesAuthorizationTest`: without `invoices.view` refused and logged.
- [x] R-4 `InvoiceFilterValidationTest`: every filter's valid and invalid values through
  `invoiceFilterRules()`.

Component level
- [x] T-1 Standard, corrective, voided rows: columns, newest first, negative corrective in red, the
  snapshot name after a customer rename, 25 per page.
- [x] T-2 Without `invoices.view`: route and `Livewire::test` 403; sidebar item absent (parity test
  with the route gate); `invoices.index` carries no `throttle:invoice-downloads` middleware.
- [x] T-3 Filter dataset (type, state, collected, date range inclusive, number prefix, order
  number, customer name, combinations, `%` and `_` literal).
- [x] T-3b A corrective of a collected invoice matches collected "yes"; the state filter never
  lists correctives (FD-4).
- [x] T-4 Every filter change resets to page 1; `clearFilters` restores defaults.
- [x] T-5 Bad URL state (`type=x`, `from=zzz`, `to` before `from`, `q` of 101 characters,
  `page=-3`): reset to defaults, no exception; `to` before `from` shows the date error, list
  unchanged.
- [x] T-6 `withQueryParams` with valid filters: applied, `assertSet` and rows agree.
- [x] T-7 26 invoices: 25 rows and a second page; filters keep the paginator on the filtered set.
- [x] T-8 Rendering 25 rows runs at most seven statements over `DomainQueryLog::INVOICING_TABLES`
  (three from `ListInvoices`, four from `forInvoices`) whatever the mix of kinds and deliveries.
- [x] T-9 Permissions dataset (view; view + send; view + send without `orders.view`): download
  always; send absent without `invoices.send`, disabled with the reason when blocked; order number
  a link only with `orders.view`; no `create-invoice` element in any case.
- [x] T-10 Empty store: `invoices-empty` without a create button; filtered to zero:
  `invoices-no-results` with `clear-filters`.
- [x] T-21 `confirmSendInvoice` with an unknown id, an id off the page or a blocked row: no-op;
  forged `sendInvoice` without `invoices.send`: 403 logged; refusals (out of date, deleted customer,
  throttled) as a toast; original vs copy in the toast; the recipient e-mail appears only in the
  open dialog and never for a viewer without `invoices.send`; a failed delivery's badge never
  prints its recipient.
- [x] T-22 `IndexMutationSurfaceTest`: the public methods are exactly those listed above.
- [x] T-23 Invoice number and customer name with `<b>` print escaped.
- [x] T-24 en/es parity of the new keys.

Browser level (`tests/Browser/Invoices/`)
- [x] B-1 `BillingListTest`: filter by state and search (debounced), page 2, reload: controls,
  rows and URL (`state`, `q`, `page`) agree; clear filters restores all.
- [x] B-2 Phone viewport: filter bar single column, rows as cards, no horizontal page scroll; dark
  mode badges readable.
- [x] B-5 Send journey from a row, dismissed once with `send-invoice-dismiss`, then confirmed; a
  double click on confirm yields one original.
- [x] B-6 The download link opens in a new tab and sends no Livewire request.

## Expected outcome
Managers with `invoices.view` find any invoice quickly and download it; holders of `invoices.send`
send it from its row with the same dialog as the order screens.

## Acceptance criteria
- [x] Sidebar item and route gated by `invoices.view`, outside the download throttle (FD-1, FD-11,
  FD-12).
- [x] List, columns, filters (including FD-4), pagination and URL state as specified.
- [x] Download and send per row follow permissions and row states; the delivery badge reads the
  describer (FD-13).
- [x] `ListInvoices` meets its row shape and three-statement budget; `invoiceFilterRules()` lives
  in `InvoiceValidationRules`.
- [x] No "Create invoice" button is rendered.
- [x] The listed hooks exist; the mutation surface is pinned; en/es parity.

## Definition of Done
- [x] Tests written and green (read side, component and browser)
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): `docs/api/routes.md` (`invoices.index`), the invoices API
  doc (`ListInvoices`, `invoiceFilterRules()`), the sidebar modules doc
- [x] Acceptance criteria met
- [x] `npm run build` passes; Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open questions
- Upstream (all done): [0101b](0101b-issue-standard-invoice-backend.md),
  [0102](0102-invoice-pdf-rendering-and-templates-backend.md),
  [0104](0104-send-invoice-by-email-backend.md),
  [0106](0106-invoice-collection-order-debt-partially-paid-backend.md),
  [0107](0107-corrective-invoice-on-refund-and-cancellation-backend.md),
  [0108](0108-regenerate-invoices-after-order-edit-backend.md),
  [0109a](0109a-orders-list-invoice-send-ui.md), [0109b](0109b-order-detail-invoices-panel-ui.md).
  Downstream: [0110a](../in-progress/0110a-billing-collect-and-undo-ui.md),
  [0114](../0114-billing-create-invoice-dialog-ui.md). Both extend `Invoices\Index`, its view,
  `lang/*/invoices.php` and `IndexMutationSurfaceTest`.
- Tampering: filters sanitised every request; page size constant; the locked id is re-resolved;
  every action re-authorizes; names and numbers print with `{{ }}`.
- Disclosure: the order link only with `orders.view`; the customer e-mail appears only in the send
  dialog and only for `invoices.send` holders (FD-13).
- Open question recorded for the owner (proceeding on the recommended option; does not block
  Phase 3):
  - Q-0110-4 Negative corrective amounts shown as `€ -200.00` (recommended, unchanged `<x-money>`)
    or `-€ 200.00` (a formatter change). Q-0110-1..3 concern issuing and live in 0114.

## Technical tasks
- [x] `invoiceFilterRules()`, `ListInvoices` with their tests.
- [x] Route group, sidebar item, lang.
- [x] `Invoices\Index` list, filters, URL state, pagination, row actions, send dialog.
- [x] Component and browser tests; mutation-surface test.
- [x] `npm run build`; Pint, Larastan, targeted then full suite; hand docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 — participants: product-owner (facilitator),
  frontend-expert, frontend-qa.
- Phase 2 (INVEST) on 2026-12-23 by code-reviewer — **FAIL** — reasons: issuing also needs
  `orders.view` (`IssueInvoice` refuses and logs without it); the delivery badge's data source did
  not match the component contract; the `ListInvoices` query budget was not achievable as written;
  not Small. Resolution (owner decision, 2026-12-23): split — this story keeps the list, filters,
  download and send; the "Create invoice" dialog moved to
  [0114](../0114-billing-create-invoice-dialog-ui.md). Reviewer corrections applied the same day:
  separate route group (FD-11), exact `current_when` (FD-12), delivery badge from `rowStates`
  (FD-13), a three-statement `ListInvoices` budget, `send-invoice-dismiss`, reused lang keys,
  `invoiceFilterRules()` on `InvoiceValidationRules`, 0107 and 0108 in the blocked-on list.
  Phase 2 re-review on 2026-12-23 by code-reviewer — **PASS**: all 13 corrections verified against
  the code; 0110 and 0114 consistent. Note for Phase 3: the `ListInvoices` page select self-joins
  `invoices`, so it selects `invoices.*` plus an aliased `corrected.collected_at` (a bare `select *`
  lets the joined row overwrite the model attributes, `id` included).
- Phase 3 (TDD) on 2026-12-23 — red: backend-qa wrote R-1, R-2, R-4, T-1..T-10, T-21..T-24 (171
  tests in nine files under `tests/Feature/Invoices/`, helper `tests/Support/Invoices/BillingList.php`),
  frontend-qa wrote B-1, B-2, B-5, B-6 (8 tests under `tests/Browser/Invoices/`); every failure named
  a missing production piece. Green: backend-expert built `ListInvoices` and `invoiceFilterRules()`,
  frontend-expert the component, views, route, sidebar item and lang. Verification run (orchestrator):
  `tests/Feature/Invoices`, `tests/Feature/Navigation` and `tests/Unit/ArchitectureTest.php` 1705
  passed, 2 skipped, 1 failed — `DescribeOrderInvoicingReachabilityTest` caught the describer's name
  in a Blade comment of `invoice-row-actions`; code issue (comment reworded), test unchanged, rerun
  green; `tests/Browser/Invoices` 8/8 passed. **Approved.**
- Phase 4 (security audit) on 2026-12-23 by appsec-auditor — **NO FINDINGS** (authorization on
  every request, locked pending id, forged calls, LIKE escaping, URL filters, XSS, disclosure, rate
  limiting checked). Non-blocking hardening notes, out of this story's scope: a `?page=` near
  `PHP_INT_MAX` overflows the offset on every paginated screen (pre-existing, shared); a leading-`%`
  search scans `order_number`/`recipient_name` (fine at admin scale); `sendDialog()` could also hide
  when the row is no longer sendable (`SendInvoice` refuses anyway). **Approved.**
- Phase 5 (final code review) on 2026-12-23 by code-reviewer — **PASS**: every acceptance
  criterion and DoD item confirmed in the code; each test id covered by real assertions; the six
  reported deviations accepted (one DOM for table and cards via `max-md:` utilities; extra key
  `invoices.index.filters.range_error`; "to" before "from" keeps the typed value, errors on
  `issuedTo` and ignores "to" in the query; unlocked `showSendConfirm` opens nothing without the
  locked id; the Resend label is wording, not availability; concrete `LengthAwarePaginator` return
  type). Optional items applied: lang comment moved, T-5 pinned to `issuedTo`. Left as follow-ups:
  the range check in `mount()`, a stronger B-2 card/column assertion, narrowing `state` in the
  PHPDoc, one shared resend value. Gates: Pint unscoped and Larastan (whole project) passed;
  `npm run build` passed. Full suite, unscoped, in chunks on separate databases: Orders 1639 passed;
  Blog + Products + Media 2017 passed; Invoices + InvoiceSettings + Unit + Customers + Dashboard
  3201 passed, 7 skipped; every other Feature folder 2021 passed, 1 failed — `TopbarTest` (a new
  screen must join its dataset and carry a topbar subtitle; the story did not list it), fixed with
  the `billing` dataset row and `invoices.index.subtitle`, then `TopbarTest` 81/81; the edits
  overlapped the Invoices chunk, so `tests/Feature/Invoices` + `InvoiceSettings` were rerun on the
  final code: 1935 passed, 2 skipped; `tests/Browser` alone: 370 passed, 3 skipped (existing
  `skipOnCi`). **Approved.**
- Phase 6 (documentation) on 2026-12-23 by docs-keeper: `docs/api/routes.md`, `docs/api/invoices.md`
  (Billing list section), `docs/conventions/directory-structure/config-registry.md` (sidebar item),
  `docs/README.md`, and an errors-log entry (topbar dataset and subtitle for new screens).
  **Approved.**
- Phase 7 (closure) on 2026-12-23: moved to `done/`, link check both directions, PR against `main`.
