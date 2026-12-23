# [0114] Billing: "Create invoice" dialog for an order (frontend)

> **Status: New (Phase 1 complete 2026-11-15 as part of 0110; split from 0110 on 2026-12-23 after
> Phase 2 review; Phase 2 pending).** Epic 6 — Invoicing (ad-hoc; requested by the owner on
> 2026-11-14, not yet in docs/PRD). Blocked on [0110](in-progress/0110-billing-section-ui.md) (the Billing
> screen, `Invoices\Index`, its view and mutation-surface test; pending). Its other prerequisites
> are done: [0101a](done/0101a-invoice-numbering-sequences-backend.md) (`PeekNextInvoiceNumber`),
> [0101b](done/0101b-issue-standard-invoice-backend.md) (`IssueInvoice`,
> `ComputeOrderInvoiceBalance`, amount rules, `InvoicePolicy`),
> [0106](done/0106-invoice-collection-order-debt-partially-paid-backend.md) (collected figures,
> debt, legacy rule), [0107](done/0107-corrective-invoice-on-refund-and-cancellation-backend.md)
> (correctives in the net invoiced amount),
> [0108](done/0108-regenerate-invoices-after-order-edit-backend.md) (out-of-date orders cannot be
> invoiced) and [0109b](done/0109b-order-detail-invoices-panel-ui.md) (`invoices.panel.figures.*`).
> Sibling: [0110a](0110a-billing-collect-and-undo-ui.md) (same component, view and lang file; no
> dependency either way). No dependents.

## Description
From Billing, a manager who may issue invoices opens "Create invoice", picks an order that still
has something to invoice, sees its figures and issues an invoice for the whole uninvoiced amount
or a part of it, never above what is left. The button sits in the page header and in the empty
state that [0110](in-progress/0110-billing-section-ui.md) renders.

Request item served (owner, 2026-11-14, translated):
> 5. ... The manager can also create invoices for an order: a 1000 EUR order may have five 200 EUR
> invoices. The manager can keep issuing invoices until the order's debt is 0.

Binding decisions:
- U-7 (owner decision, 2026-11-15): an invoice for the whole order copies its lines; a partial
  invoice has one line "Payment on account of order N" (the dialog says so).
- U-2 (owner decision, 2026-11-14) as made precise in 0101b: issuing is capped by the **uninvoiced**
  amount; once nothing is left to invoice, remaining debt is settled by collecting (0110a).
- Accepted default (owner, 2026-11-15; Q-0110-1 (a), overturnable): an order paid before invoicing
  existed can be invoiced only for its whole amount, and that invoice is born collected.

## Type
frontend | includes database-expert: no

## Verified facts that shaped the story
- `IssueInvoice::__invoke()` (`app/Actions/Invoices/IssueInvoice.php:41-47`) refuses and logs
  (`create` on `invoice`) when the actor lacks `orders.view` (`viewAny` on `Order`), then authorizes
  `create` on `Invoice` (logged): issuing needs **both** `orders.view` and `invoices.create`.
- `IssueInvoice` validates a non-null amount with `InvoiceValidationRules::invoiceAmountRules()`
  (`bail`, `required`, `string`, `^\d{1,8}(\.\d{1,2})?$`, at least 0.01) and
  `invoiceAmountMessages()` (`required`, `string`, `regex` -> `invoices.errors.amount_format`; below
  0.01 -> `invoices.errors.amount_minimum`). `null` means "whole uninvoiced amount".
- The cap refusal (`CreateStandardInvoice.php:100`) is `invoices.errors.amount_exceeds_remaining`
  on `amount` with a raw `:remaining` (the scale-2 uninvoiced string, no currency): "The amount is
  more than what is left to invoice: 200.00 remains."
- `PeekNextInvoiceNumber::__invoke(InvoiceType $series, ?array $candidate = null,
  ?CarbonInterface $at = null)` (`PeekNextInvoiceNumber.php:35`) authorizes and logs `viewAny` on
  `InvoiceSetting` (`invoice-settings.view`).
- `ComputeOrderInvoiceBalance::__invoke(Order, bool $locking = false)` returns `billable`,
  `netInvoiced`, `uninvoiced`, `liveCount`, `netCollected`, `debt`, `isLegacy` and components.
- `tests/Unit/ArchitectureTest.php` (around line 398) already pins the callers of
  `IssueInvoiceForOrder` with an allow-list; `Invoices\Index` is not on it.
- Existing lang keys this story reuses: `invoices.panel.figures.total|billable|net_invoiced|
  uninvoiced|collected|debt`, `invoices.panel.legacy`, `invoices.errors.amount_format|
  amount_minimum|amount_exceeds_remaining|legacy_whole_only|issuer_incomplete`.

## Backend contracts used
- `IssueInvoice::__invoke(Order $order, ?string $amount = null): Invoice` (0101b); refusals keyed
  `amount` (format, minimum, cap, legacy whole-amount rule), `issuer`
  (`invoices.errors.issuer_incomplete`), `number` (numbering collision) and `invoice` (cancelled,
  out of date, nothing left, customer problems).
- `ComputeOrderInvoiceBalance` (0101b/0106/0107).
- `PeekNextInvoiceNumber` (0101a), called with `InvoiceType::Standard` only when the actor may view
  the invoice settings.
- Permissions: `invoices.create` **and** `orders.view` (issuing and the picker),
  `invoice-settings.view` (next-number hint and the issuer settings link).

## Backend class owned by this story (pure read)
- `App\Actions\Invoices\FindInvoiceableOrders::__invoke(string $search = '', int $limit = 20):
  list<array{id: string, orderNumber: string, customerName: string, total: string, refunded:
  string, billable: string, netInvoiced: string, uninvoiced: string, collected: string, debt:
  string, isLegacy: bool}>`. Authorization mirrors `IssueInvoice`: without `orders.view` it logs
  `create` on `invoice` and throws; then `authorize('create', Invoice::class)` (logged). Eligible =
  not cancelled, not out of date, uninvoiced > 0 (decided by `ComputeOrderInvoiceBalance`, so the
  rule never forks); search by order-number prefix or customer name; limit capped at 20. Its query
  strategy is open (Q-0114-5).

## Component changes: `App\Livewire\Invoices\Index` (from 0110)
- Computed `canCreateInvoice` = `allowsSafely('create', Invoice::class)` **and**
  `allowsSafely('viewAny', Order::class)`; computed `canViewSettings`
  (`allowsSafely('viewAny', InvoiceSetting::class)`).
- `openCreateModal()` is a no-op unless `canCreateInvoice`; `string $orderSearch` (max 100,
  `.live.debounce.300ms`) feeding computed `orderResults` (`FindInvoiceableOrders`, only while the
  modal is open); `selectOrder(string $orderId)` accepts the id only if it is among the rows the
  server lists now (else no-op) and sets `#[Locked] ?string $selectedOrderId`; computed
  `selectedOrder` re-reads the order and its `ComputeOrderInvoiceBalance` on every render;
  `changeOrder()` clears the selection; `string $amountMode` ('whole' | 'partial'), `string
  $amount`.
- `issueInvoice(IssueInvoice $issueInvoice)` re-resolves the order from the locked id and calls the
  action unconditionally (an `AuthorizationException` is never caught) with `null` in whole mode
  (FD-5) or, in partial mode, the normalised amount (FD-3) — an empty or blank amount is sent as
  `''`, never `null` (FD-15). `amount` errors land under the input; `invoice`, `issuer` and
  `number` errors in the callout. Success closes the dialog, toasts `create.issued` with the
  number and amount, returns the list to page 1, clears the memoised rows and row states, and
  resets search, selection, mode and amount.
- Next-number hint: computed `nextInvoiceNumber`, evaluated only when `canViewSettings` is true:
  `PeekNextInvoiceNumber(InvoiceType::Standard)` (FD-16).
- Dismisser `closeCreateModal()`.
- `IndexMutationSurfaceTest` allow-list gains `openCreateModal`, `selectOrder`, `changeOrder`,
  `issueInvoice` and `closeCreateModal`, added to whatever the list holds when this story lands
  (0110's, plus 0110a's if it merged first).
- `Invoices\Index` must never reference `IssueInvoiceForOrder`; the existing architecture test
  covers it (no new architecture test).

## View and `data-test` hooks
| Hook | Element |
| --- | --- |
| `create-invoice` | "Create invoice" button in the page header and inside 0110's `invoices-empty` (disabled with a tooltip `create.not_allowed` without `invoices.create` or `orders.view`; never absent for an `invoices.view` holder) |
| `create-invoice-modal` | the dialog (inner content inside `@if`, never on `<flux:modal>`) |
| `invoice-order-search`, `invoice-order-option-{id}`, `invoice-order-refine`, `invoice-order-none` | order picker (search, a result button, the "first 20" note, no result) |
| `invoice-selected-order`, `invoice-change-order` | the selected order's figures and "Change order" |
| `invoice-mode-whole`, `invoice-mode-partial` | amount mode radios |
| `invoice-amount`, `invoice-amount-max`, `invoice-amount-error` | partial amount input, its maximum, its error |
| `invoice-next-number` | "Next number" hint (only with `invoice-settings.view`) |
| `invoice-create-error` | callout for `invoice`, `issuer` and `number` errors |
| `issue-invoice-submit`, `issue-invoice-dismiss` | submit and dismiss |

Dialog: step 1 picker (button list, at most 20 rows, "refine your search" note at 20, "No order
can be invoiced" when empty); step 2 figures as `<x-money>` with the `invoices.panel.figures.*`
labels (order total; billable only when refunds make it differ; invoiced so far; uninvoiced;
collected; debt), "Change order", mode radios ("Whole uninvoiced amount" default, "Partial amount"
revealing the input with `inputmode="decimal"` and "Maximum X"), a hint explaining U-7 (whole
order lists its lines, a partial invoice prints one "payment on account" line), a legacy order's
partial radio disabled with `invoices.errors.legacy_whole_only` as the reason and a hint that the
invoice will be recorded as collected, and the next-number hint when allowed. Errors: `amount`
under the input; `invoice`, `issuer` and `number` in the callout; for `issuer` a link to
`invoice-settings.index` only when `canViewSettings`.

## Lang keys (`lang/en` and `lang/es`, `invoices.php`, key for key)
Reused, not duplicated: `invoices.panel.figures.*`, `invoices.panel.legacy`,
`invoices.errors.amount_format|amount_minimum|amount_exceeds_remaining|legacy_whole_only|
issuer_incomplete` (backend messages unchanged).

New, group `create`: `open` ("Create invoice"), `not_allowed`, `title`, `search_placeholder`,
`refine`, `none`, `change_order`, `mode.whole|partial`, `amount_label`, `amount_max` (`:max`),
`amount_too_high` (`:max`, the typing hint "Cannot exceed :max"), `legacy_collected_hint`,
`lines_hint`, `next_number` (`:number`), `issuer_settings_link`, `submit`, `dismiss`, `issued`
(`:number`, `:amount`).

## Decisions
Decision numbers are shared with [0110](in-progress/0110-billing-section-ui.md); FD-3, FD-5, FD-6 and FD-9
were decided in 0110's Phase 1 and keep their numbers; FD-14..FD-16 are new.
- **FD-3 Amount input (QA G-1).** The screen trims the input and, only when it is digits with at
  most one decimal separator (`.` or `,`) and at most two decimals (`200`, `200.5`, `200,50`), turns
  the comma into a dot. Anything else is sent unchanged and refused by the action on `amount`
  (`invoices.errors.amount_format`), never guessed: thousands separators (`1.000,50`, `1,000.50`),
  exponents (`1e3`), signs (`-5`), several separators (`200.50.1`), more than two decimals
  (`200.123`), text. While typing, a `bccomp` comparison against the fresh uninvoiced amount only
  disables submit and shows `create.amount_too_high`; the action decides.
- **FD-5 "Whole" sends null.** The backend then issues the exact uninvoiced amount under its lock,
  so a stale figure never causes a refusal; the success toast names the issued number **and
  amount** (QA G-6), and a stale partial amount is refused with the backend message, which names
  what remains.
- **FD-6 No "Issue and send" here.** Issuing and sending are separate confirmed actions in Billing;
  the orders list owns "Issue and send".
- **FD-9 Picker as a button list.** At most 20 rows from the server; a forged `selectOrder` for an
  order the server does not list now is a no-op.
- **FD-14 Issuing needs `orders.view` too.** The button, `openCreateModal`, `FindInvoiceableOrders`
  and the permissions dataset follow `IssueInvoice`: `invoices.create` and `orders.view`. Without
  either the button is disabled with a reason, not absent, so the manager learns why.
- **FD-15 Empty partial amount is `''`.** In partial mode a blank amount is sent as `''` so the
  `required` rule refuses it on `amount`; `null` is reserved for whole mode.
- **FD-16 Next number only with settings access.** `PeekNextInvoiceNumber` logs a refusal for
  actors without `invoice-settings.view`, so the screen calls it only when `canViewSettings` is
  true and otherwise renders no hint.

## Gherkin
```gherkin
Feature: Create an invoice from Billing

  Scenario: An empty Billing invites the first invoice
    Given a store manager with permission to view orders and to create invoices, and no invoice issued yet
    When she opens Billing
    Then she sees "No invoices yet" with a button to create an invoice

  Scenario: A store manager who cannot view orders cannot issue invoices
    Given a store manager with permission to create invoices but not to view orders
    When she opens Billing
    Then the "Create invoice" button is disabled and says why

  Scenario: A store manager issues an invoice for the whole uninvoiced amount
    Given a store manager with permission to view orders and to create invoices, and a 1000.00 EUR order with nothing invoiced
    When she issues an invoice for the whole uninvoiced amount
    Then an invoice of 1000.00 EUR is listed and the message names its number and amount

  Scenario Outline: The partial amount is held to what is left to invoice
    Given a store manager with permission to view orders and to create invoices, and a 1000.00 EUR order with 800.00 EUR already invoiced
    When she issues a partial invoice of <amount>
    Then <outcome>

    Examples:
      | amount   | outcome                                                                         |
      | 200.00   | the invoice is issued and nothing is left to invoice                            |
      | 200,00   | the invoice is issued for 200.00 EUR                                            |
      | 0        | she is told under the amount that it must be at least 0.01                      |
      | -5       | she is told under the amount to enter it with a dot and at most two decimals    |
      | 1.000,50 | she is told under the amount to enter it with a dot and at most two decimals    |
      | abc      | she is told under the amount to enter it with a dot and at most two decimals    |

  Scenario: An amount above what is left cannot be submitted
    Given a store manager with permission to view orders and to create invoices, and a 1000.00 EUR order with 800.00 EUR already invoiced
    When she types 200.01 as the partial amount
    Then she is told it cannot exceed 200.00 and the submit button is disabled

  Scenario: A partial amount made stale by another manager is refused
    Given a store manager who typed 200.00 for an order with 200.00 EUR left to invoice, and another manager has since invoiced 100.00 EUR of it
    When she submits the partial invoice
    Then she is told under the amount that 100.00 remains and nothing is issued

  Scenario: An order with nothing left to invoice cannot be picked
    Given a store manager with permission to view orders and to create invoices, and an order fully invoiced
    When she searches for that order in the create-invoice dialog
    Then the order is not offered

  Scenario: An order paid before invoicing is invoiced whole and collected
    Given a store manager with permission to view orders and to create invoices, and an order paid before invoicing existed
    When she issues its invoice
    Then only the whole amount is offered and the invoice is listed as collected

  Scenario: Incomplete issuer data is explained in the dialog
    Given a store manager with permission to view orders and to create invoices, and issuer data without a tax ID
    When she issues an invoice
    Then the dialog says the issuer data is incomplete and nothing is issued
```

## Files to create/modify
- `app/Livewire/Invoices/Index.php`, `resources/views/livewire/invoices.blade.php` — the button,
  the dialog, its state and methods.
- `app/Actions/Invoices/FindInvoiceableOrders.php`.
- `lang/{en,es}/invoices.php` — `create` group.
- `tests/Feature/Invoices/FindInvoiceableOrdersTest.php`,
  `tests/Feature/Invoices/IndexCreateInvoiceTest.php`,
  `tests/Feature/Invoices/IndexMutationSurfaceTest.php` (allow-list extended),
  `tests/Browser/Invoices/CreateInvoiceTest.php`.

## Tests to perform
Amounts are strings in every assertion. Browser waits are polled conditions; each browser test
ends with `assertNoJavaScriptErrors`. Ids R-3, T-11..T-20, B-3 and B-4 come from 0110 and keep
their numbers; T-20a and T-20b are new.

Read side (`tests/Feature/Invoices/`)
- [ ] R-3 `FindInvoiceableOrdersTest`: cancelled, out of date, fully invoiced excluded; figures and
  `isLegacy` correct; search by number prefix and customer name; capped at 20; without
  `invoices.create` refused and logged; without `orders.view` refused and logged.

Component level
- [ ] T-11 Picker: ineligible orders absent; figures shown; search by number and customer; 20 cap
  with the refine note.
- [ ] T-12 `selectOrder` with an id the server does not list: no-op; a client write to
  `selectedOrderId` refused.
- [ ] T-13 Amount dataset on 1000.00 with 800.00 invoiced: `200.00`, `200`, `200,00`, `200,5` issue;
  `200.01` refused on `amount` with `invoices.errors.amount_exceeds_remaining` ("200.00 remains");
  `0`, `0.00` refused with `amount_minimum`; `-5`, `''` and `' '` in partial mode refused with
  `amount_format` (sent as `''`, never `null`); `abc`, `1e3`, `200.50.1`, `200.123` refused with
  `amount_format`; no invoice after any refusal.
- [ ] T-14 `1.000,50` and `1,000.50` refused on `amount`, never converted (FD-3).
- [ ] T-15 Whole mode sends `null`: another manager invoices 100.00 meanwhile, the issued invoice is
  the current uninvoiced amount and the toast names it; a stale partial amount is refused with the
  fresh remainder in the `amount_exceeds_remaining` message.
- [ ] T-16 Submit disabled with "Cannot exceed X" above the maximum, enabled at exactly X and at 0.01.
- [ ] T-17 Legacy order: partial disabled with the reason; whole issues a collected invoice.
- [ ] T-18 Issuer incomplete (`issuer`), cancelled, out of date, nothing left (raced), customer
  missing (`invoice`), number collision (`number`): errors in the callout, not under the amount; the
  settings link only with `invoice-settings.view`; nothing issued.
- [ ] T-19 Permissions dataset (view + create + orders.view; view only; view + create without
  `orders.view`; view + orders.view without create): `create-invoice` enabled only in the first
  row, disabled with the reason otherwise (header and empty state); forged `openCreateModal` is a
  no-op and forged `issueInvoice` answers 403, is logged and issues nothing in every other row;
  the next-number hint and `PeekNextInvoiceNumber` call only with `invoice-settings.view` (no
  refusal logged without it). The existing `IssueInvoiceForOrder` architecture test still passes
  with `Invoices\Index` off its allow-list.
- [ ] T-20 Success: dialog closes, toast with number and amount, list on page 1, search, selection,
  mode and amount reset when reopened.
- [ ] T-20a `IndexMutationSurfaceTest`: the allow-list equals the methods on main plus this
  story's five.
- [ ] T-20b en/es parity of the new `create` keys.

Browser level (`tests/Browser/Invoices/`)
- [ ] B-3 `CreateInvoiceTest`: search, pick, partial `200,01` over 200.00 shows "Cannot exceed" and
  disables submit; `200,00` issues, dialog closes, toast, new number in the list.
- [ ] B-4 "Change order" picks another order: figures update; focus returns to the search field.

## Expected outcome
Holders of `invoices.create` and `orders.view` issue whole or partial invoices for an order from
Billing without ever exceeding what is left to invoice; anyone else with `invoices.view` sees why
the button is disabled.

## Acceptance criteria
- [ ] The button appears in the header and the empty state, enabled only with `invoices.create`
  and `orders.view` (FD-14).
- [ ] The dialog follows FD-3, FD-5, FD-15 and the legacy rule; errors land on the right field with
  the existing backend messages.
- [ ] `FindInvoiceableOrders` exists as specified and authorizes both permissions.
- [ ] The next-number hint follows FD-16.
- [ ] The listed hooks exist; the mutation surface is pinned; en/es parity.

## Definition of Done
- [ ] Tests written and green (read side, component and browser)
- [ ] Code reviewed (code-reviewer)
- [ ] No security findings (appsec-auditor)
- [ ] Documentation updated (docs-keeper): the invoices API doc (`FindInvoiceableOrders`, the
  Billing create dialog)
- [ ] Acceptance criteria met
- [ ] `npm run build` passes; Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open questions
- Upstream: [0110](in-progress/0110-billing-section-ui.md) (pending); done:
  [0101a](done/0101a-invoice-numbering-sequences-backend.md),
  [0101b](done/0101b-issue-standard-invoice-backend.md),
  [0106](done/0106-invoice-collection-order-debt-partially-paid-backend.md),
  [0107](done/0107-corrective-invoice-on-refund-and-cancellation-backend.md),
  [0108](done/0108-regenerate-invoices-after-order-edit-backend.md),
  [0109b](done/0109b-order-detail-invoices-panel-ui.md).
  Shared files with [0110a](0110a-billing-collect-and-undo-ui.md): `Invoices\Index`, its view,
  `lang/*/invoices.php`, `IndexMutationSurfaceTest`; whichever lands second rebases onto the other.
- Tampering: the locked order id is re-resolved; the action re-authorizes and validates (the cap
  under the order lock); names and numbers print with `{{ }}`.
- Disclosure: the picker shows customer names to holders of `invoices.create` and `orders.view`
  (data they already see on the orders screens).
- Concurrency: two managers issuing for one order are serialised by the order lock; the second sees
  the fresh remainder after the refusal.
- Open questions recorded for the owner (proceeding on the recommended option; none blocks
  Phase 3):
  - Q-0110-1 Legacy paid orders: (a) whole amount only, born collected (recommended, accepted
    default); (b) any partial amount; (c) not from Billing.
  - Q-0110-2 Thousands separators in the amount: (a) refused, only one decimal separator accepted
    (recommended: no guessing between `1.000,50` and `1,000.50`); (b) parsed per the UI locale.
  - Q-0110-3 "Issue another invoice" after success: (a) no (recommended); (b) yes.
- Open technical question for the Phase 2 re-review:
  - Q-0114-5 `FindInvoiceableOrders` query strategy. "uninvoiced > 0" is not a stored column.
    (a) SQL prefilter (not cancelled, `invoice_out_of_date_at` null, search, newest first), then
    `ComputeOrderInvoiceBalance` per candidate in batches until `limit` eligible rows are found,
    with a pinned statement ceiling for a full page (recommended: one eligibility rule, bounded
    by the 20-row cap); (b) compute uninvoiced in SQL (faster, but a second copy of the balance
    rule that can drift from `ComputeOrderInvoiceBalance`).

## Technical tasks
- [ ] `FindInvoiceableOrders` with its tests.
- [ ] Header and empty-state button, `canCreateInvoice`, `canViewSettings`.
- [ ] Create dialog: picker, figures, modes, amount normalisation, errors, next-number hint.
- [ ] Lang en/es; component and browser tests; mutation-surface allow-list.
- [ ] `npm run build`; Pint, Larastan, targeted then full suite; hand docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 as part of [0110](in-progress/0110-billing-section-ui.md) —
  participants: product-owner (facilitator), frontend-expert, frontend-qa.
- Split from 0110 on 2026-12-23 after its Phase 2 (INVEST) FAIL by code-reviewer (owner decision:
  split). Reviewer corrections applied here: issuing needs `orders.view` and `invoices.create`
  (FD-14), the existing cap message (`amount_exceeds_remaining`, raw `:remaining`) kept and the
  wording aligned, empty partial amount sent as `''` (FD-15), `PeekNextInvoiceNumber` only with
  settings access (FD-16), reuse of the existing architecture test, reused lang keys, 0101a, 0107
  and 0108 in the blocked-on list. Phase 2 pending.
