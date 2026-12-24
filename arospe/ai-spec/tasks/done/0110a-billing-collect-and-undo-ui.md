# [0110a] Billing: collect and undo a collection from the invoice list (frontend)

> **Status: Done (closed 2026-12-24; Phases 2–7 approved, see Phase records).** Epic 6 —
> Invoicing (ad-hoc; requested by the owner on 2026-11-14, not yet in docs/PRD). Split out of
> [0110](0110-billing-section-ui.md) on INVEST "Small". Blocked on
> [0110](0110-billing-section-ui.md) (the list and its row-actions slot),
> [0106](0106-invoice-collection-order-debt-partially-paid-backend.md) (`CollectInvoice`,
> `UndoInvoiceCollection`) and [0109b](0109b-order-detail-invoices-panel-ui.md) (the collect dialog,
> `ListCollectionPaymentMethods`, `PaymentMethodCode::defaultPaymentType()`). No dependents.

## Description
From each Billing row, a holder of `invoices.collect` marks a live uncollected invoice as collected
(choosing the payment method and type) or undoes a collection recorded by mistake. The dialogs and
their rules are the same as in the order-detail invoices panel: a collect refusal is shown inside the
open dialog; an undo refusal closes the dialog and is shown as a danger toast; the row updates after
every outcome, and a successful collection names the order's new debt.

Request item served (owner, 2026-11-14, translated):
> 5. A sidebar entry "Facturación" (Billing) opens a screen listing invoices. ... The manager can
> keep issuing invoices until the order's debt is 0.

Binding decisions:
- U-2 (owner decision, 2026-11-14): "every invoice can be marked as collected (paid). Debt = order
  total minus collected invoices." U-10 (owner decision, 2026-11-15): collection is a whole-invoice
  fact (no partial amount).
- Accepted default (owner, 2026-11-15; Q-0106-2 (a), overturnable): a collection can be undone with
  `invoices.collect` after a confirmation, within 0106's limits.
- Owner decision (2026-12-24): undo refusals behave exactly as in the order detail — the undo dialog
  warns; a refusal closes it and is shown as a danger toast; the row refreshes. The shared
  `<x-invoice.undo-collection-dialog>` is not changed.

## Type
frontend | includes database-expert: no

## Verified facts that shaped the story
- `payment_methods` has no active flag; `PaymentMethodCode` has the single case `BankTransfer`;
  `OrderPaymentType` has `Transfer`, `Card`, `Paypal`.
- 0110 ships `Invoices\Index` with an empty per-row slot
  (`<span class="contents" data-test="invoice-row-actions-slot-{id}">`, in
  `resources/views/livewire/invoices.blade.php`, passed into `<x-invoice-row-actions>`), pins its
  public methods and its locked `pendingInvoiceId` (send dialog) in `IndexMutationSurfaceTest`, and
  computes `rowStates` with `DescribeOrderInvoicing::forInvoices`.
- `ListInvoices` rows carry `state` (`'live'|'voided'|'corrective'`) and `collected` (bool; for a
  corrective, the corrected invoice's).
- The order panel (`Orders\Show`, view lines 623-662) renders Collect and Undo on every row, disabled
  with the describer's reason when blocked; its undo refusal closes the dialog and toasts `danger`.

## Backend contracts used
- `CollectInvoice::__invoke(Invoice $invoice, PaymentMethod $method, OrderPaymentType $type):
  Invoice` (0106): returns the invoice refreshed with its `order` loaded (new debt and payment
  status); state refusals are `ValidationException`s keyed `invoice` (voided, corrective, already
  collected, cancelled order, out-of-date order), plus key `payment_method`
  (`invoices.errors.payment_method_missing`) when the method was deleted meanwhile; permission
  refusal on ability `collect`, logged.
- `UndoInvoiceCollection::__invoke(Invoice $invoice): Invoice` (0106): authorizes ability
  `uncollect` (policy: `invoices.collect`), logged; refusals keyed `invoice` (not collected, voided,
  has a corrective, order has a refund, cancelled order, out-of-date order).
- `ListCollectionPaymentMethods::__invoke(): list<array{id: string, name: string, code: string,
  defaultType: ?OrderPaymentType}>` (owned by 0109b), logged `authorize('collect', Invoice::class)`;
  lists every method (no active flag), ordered by `code`; `name = $method->code->label()`;
  `defaultType = $method->code->defaultPaymentType()` (exhaustive match, never null in practice;
  `BankTransfer` -> `Transfer`).
- `DescribeOrderInvoicing::forInvoices` (0109a): `canCollect`, `collectReasonKey`, `canUndo`,
  `undoReasonKey` per row.

## Component changes: `App\Livewire\Invoices\Index` (from 0110)
- Computed: `canCollectInvoices` (`allowsSafely('collect', Invoice::class)`), `canUndoCollections`
  (`allowsSafely('uncollect', Invoice::class)`), `collectPaymentMethods`
  (`ListCollectionPaymentMethods` rows; the view reads it only while the collect dialog is open, so
  the action does not run on every render).
- State: `#[Locked] ?string $collectInvoiceId`, `bool $showCollectModal`, `string
  $collectPaymentMethodId`, `string $collectType` (client-writable strings), `#[Locked] ?string
  $undoInvoiceId`, `bool $showUndoDialog`, `?string $collectError`. Separate locked ids from the send
  dialog's `pendingInvoiceId` are deliberate: each writer reads only its own id, so a pending send
  can never be redirected into a collect or undo (no action discriminator needed, unlike `Orders\Show`).
- `openCollectModal(string $invoiceId)`: mirrors 0110's `confirmSendInvoice` — a silent no-op unless
  `canCollectInvoices`, the id is in the current page's ids and `rowStates[id]['canCollect']` is true;
  then locks the id, clears `collectError`, preselects the first method and its `defaultType`.
- `updatedCollectPaymentMethodId()`: while the dialog is open and the actor can collect, selects the
  new method's `defaultType`.
- `collectInvoice(CollectInvoice $collectInvoice)`: mirrors `Orders\Show::collectInvoice` — returns
  when no id is locked; re-loads the invoice (gone -> dialog closed, no-op); `validate()` with
  `collectPaymentMethodId` `['required', 'string', Rule::in(<listed method ids>)]` and `collectType`
  `['required', 'string', Rule::enum(OrderPaymentType::class)]`; `PaymentMethod::find()` (missing ->
  `collectError = __('invoices.errors.payment_method_missing')`, dialog open); then the action
  unconditionally. A `ValidationException` (key `invoice` or `payment_method`) sets `collectError` to
  its first message and keeps the dialog open; success closes it and toasts.
- `confirmUndoCollection(string $invoiceId)`: same silent no-op guard with `canUndoCollections` and
  `rowStates[id]['canUndo']`; locks `undoInvoiceId`, opens the dialog.
- `undoCollection(UndoInvoiceCollection $undo)`: mirrors `Orders\Show::undoCollection` — returns
  when no id is locked; re-loads the invoice; closes the dialog; calls the action unconditionally; a
  `ValidationException` toasts `danger` with its first message.
- Dismissers `closeCollectModal()`, `cancelUndo()`. Every outcome (success or refusal) forgets the
  memoised rows and row states, so the row refreshes.
- `IndexMutationSurfaceTest`: the allow-list gains `openCollectModal`, `collectInvoice`,
  `confirmUndoCollection`, `undoCollection`, `closeCollectModal`, `cancelUndo`; the locked-property
  assertion covers `collectInvoiceId` and `undoInvoiceId` too.

## View and `data-test` hooks
| Hook | Element |
| --- | --- |
| `collect-invoice-{id}`, `undo-invoice-{id}` | buttons inside 0110's `invoice-row-actions-slot-{id}` span in `livewire/invoices.blade.php` |
| `collect-invoice-modal` | `<x-invoice.collect-dialog>` content |
| `collect-method`, `collect-type` | method and type selects |
| `collect-submit`, `collect-dismiss` | confirm and dismiss |
| `collect-error` | the inline refusal callout inside the collect dialog |
| `confirm-dialog-undo-collection`, `confirm-dialog-undo-collection-confirm`, `confirm-dialog-undo-collection-dismiss` | `<x-invoice.undo-collection-dialog>` (hooks generated by `<x-confirm-dialog>`, `test-prefix="undo-collection"`) |

Both dialogs are 0109b's shared components (its FD-10), rendered once on the page, unchanged:
`<x-invoice.collect-dialog :show="$showCollectModal" :invoice-number :methods :types :error />`
(methods = `$showCollectModal && $this->canCollectInvoices ? $this->collectPaymentMethods : []`,
as `orders/show.blade.php`; types = `OrderPaymentType::cases()`; error = `$collectError`) and
`<x-invoice.undo-collection-dialog :show="$showUndoDialog" :invoice-number />`. They bind fixed host
names, which `Invoices\Index` provides exactly: `showCollectModal`, `collectPaymentMethodId`,
`collectType`, `collectError`, `collectInvoice`, `closeCollectModal`, `showUndoDialog`,
`undoCollection`, `cancelUndo`. The host keeps its own locked ids and authorization.

Buttons (inside the slot, so `<x-invoice-row-actions>` needs no new props): on a row whose `state` is
`'live'`, Collect when `collected` is false (with `canCollectInvoices`) and Undo when `collected` is
true (with `canUndoCollections`); each enabled when the describer allows it, else disabled with
`__($collectReasonKey)` / `__($undoReasonKey)` as tooltip (for example out of date); never on
corrective or voided rows; absent from the DOM without the ability.

## Lang keys
None added. Button labels reuse `invoices.panel.collect` / `invoices.panel.undo` (as the row already
reuses `panel.download` / `panel.send` / `panel.resend`); the dialogs reuse 0109b's `invoices.collect.*`
and `invoices.undo.*`; refusals are 0106's `invoices.errors.*`. Toasts reuse `invoices.collect.done`
(`:debt`, `:status`) and `invoices.undo.done`: the confirmed dialog's title already named the invoice
and its row changes in place, so a `:number` adds nothing, and both screens confirm identically.

## Decisions
- **FD-1 Same dialog as the order panel.** The collect dialog, its method list and the default
  type come from 0109b, so the two screens record collections identically.
- **FD-2 Every method listed.** No active flag exists; when one is introduced, inactive methods are
  refused by 0106 and dropped from the list by 0109b's read action.
- **FD-3 Collect refusals inside the dialog.** A refusal (key `invoice` or `payment_method`) is shown
  in `collect-error` and the dialog stays open; nothing is written; the row refreshes (for example
  "already collected" by another manager).
- **FD-4 Confirmation names the new debt.** The success toast is `invoices.collect.done` with the
  order's new debt and payment status, read from the returned invoice's `order`.
- **FD-5 Undo warns; refusals as in the order detail.** The undo dialog says it reverses a recorded
  payment and changes the order's debt. A refusal closes the dialog and is shown as a danger toast
  with the action's message; nothing changes; the row refreshes (owner decision 2026-12-24).
- **FD-6 Rules never in Blade.** Availability and reasons come from the describer; every action
  re-authorizes and re-validates.
- **FD-7 Billing shows only the applicable button.** Unlike the order panel (both buttons on every
  row), a Billing row hides Collect and Undo on corrective and voided rows, shows Collect only when
  not collected and Undo only when collected — a deliberate presentation choice for a dense list,
  driven by the `ListInvoices` row's `state` and `collected` facts. Whether a shown button is enabled,
  and its reason, still comes from the describer (FD-6).

## Gherkin
```gherkin
Feature: Collect and undo from Billing

  Scenario: A store manager marks an invoice as collected from Billing
    Given a store manager with permission to collect invoices, and an uncollected invoice
    When she records its collection by bank transfer
    Then the row shows it as collected
    And she is told the order's new debt

  Scenario: The payment type follows the chosen method
    Given a store manager with permission to collect invoices, opening the collect dialog
    When she chooses the bank transfer method
    Then the payment type "Transfer" is preselected

  Scenario: A store manager undoes a collection
    Given a store manager with permission to collect invoices, and a collected invoice whose order has no refund
    When she confirms undoing the collection
    Then the row shows it as not collected

  Scenario Outline: A refused collection is explained in the dialog
    Given a store manager with permission to collect invoices, and an invoice that <situation>
    When she confirms the collection
    Then the dialog shows the refusal and nothing changes

    Examples:
      | situation                                                               |
      | belongs to an order that became out of date after she opened the dialog |
      | was collected by another manager meanwhile                              |

  Scenario: A refused undo is explained and the collection stays recorded
    Given a store manager with permission to collect invoices, and a collected invoice whose order was refunded after she opened the undo dialog
    When she confirms undoing the collection
    Then she is told why and the collection stays recorded

  Scenario: A user without permission to collect has no collect or undo buttons
    Given a sales assistant with permission to view but not collect invoices
    When she opens Billing
    Then no row offers collect or undo
```

## Files to create/modify
- `app/Livewire/Invoices/Index.php` — computed abilities and method list, state, methods.
- `resources/views/livewire/invoices.blade.php` — Collect and Undo inside the
  `invoice-row-actions-slot-{id}` span; the two shared dialogs rendered once.
- `tests/Feature/Invoices/IndexCollectionTest.php`; `IndexMutationSurfaceTest.php` (allow-list
  extended with the six methods; locked-property assertion extended to `collectInvoiceId` and
  `undoInvoiceId`); `tests/Browser/Invoices/CollectInvoiceTest.php`.
- Not modified: `resources/views/components/invoice-row-actions.blade.php`, the two
  `components/invoice/*-dialog.blade.php`, `lang/{en,es}/invoices.php`.

## Tests to perform
Component level
- [x] T-24 `openCollectModal` on an eligible invoice: methods from `ListCollectionPaymentMethods`,
  type preselected from the method; collect with a valid pair: invoice collected, `invoices.collect.done`
  toast with the order's new debt and status, row refreshed.
- [x] T-25 Collect refusal dataset, each arranged after the dialog opened (voided, already collected,
  cancelled order, out of date, method deleted): message in `collect-error`, dialog open, nothing
  written. A corrective cannot be opened (opener no-op, T-29), so the action's corrective refusal is
  not reachable from this screen.
- [x] T-26 Undo refusal dataset, each arranged after the dialog opened (not collected, voided, has a
  corrective, order has a refund, cancelled, out of date): danger toast with the action's message,
  dialog closed and `undoInvoiceId` null, collection columns unchanged, row refreshed.
- [x] T-27 Forged `collectType` (`'x'`, array) and `collectPaymentMethodId` (unknown id, empty,
  array): validation error under the property, nothing written; a listed method deleted before
  confirming: `invoices.errors.payment_method_missing` in `collect-error`, nothing written.
- [x] T-28 Without `invoices.collect`: buttons absent, openers are no-ops. Forged write, as 0109b T-9
  and 0110 T-21: a holder opens the dialog (locking the id), then `invoices.collect` is revoked and
  the permission cache forgotten, then the test calls `collectInvoice` / `undoCollection`:
  `AuthorizationException` (403), one logged refusal, no change. For collect the refusal comes from
  `ListCollectionPaymentMethods` (the `Rule::in` list re-authorizes `collect` on `Invoice::class`),
  so assert the ability, not a target id; undo reaches `UndoInvoiceCollection`'s `uncollect` check.
- [x] T-29 Locked ids: a client write to `collectInvoiceId` / `undoInvoiceId` is refused; an opener
  with an unknown id, an off-page id or a row the describer blocks is a silent no-op; a writer with no
  locked id is a no-op.
- [x] T-30 Two managers: the invoice is already collected when the second confirms: "already
  collected" in the dialog; the row shows it collected.
- [x] T-31 Buttons never on corrective or voided rows; Collect only on uncollected live rows, Undo only
  on collected live rows (FD-7); disabled with the describer's reason when blocked (out of date).
- [x] T-32 Mutation surface equals 0110's list plus this story's six methods; `pendingInvoiceId`,
  `collectInvoiceId` and `undoInvoiceId` are `#[Locked]`.
- [x] T-33 No new lang keys: the reused keys (`invoices.panel.collect`, `invoices.panel.undo`,
  `invoices.collect.done`, `invoices.undo.done`) resolve in both en and es.

Browser level
- [x] B-7 Collect dialog: choose method and type, confirm, the badge turns collected; when the order
  became out of date after she opened the dialog, the refusal appears inside the open dialog; the undo
  dialog warns and then reverses; an undo refused because the order was refunded after she opened
  the dialog closes it and shows a danger toast; `assertNoJavaScriptErrors`.

## Expected outcome
From Billing, holders of `invoices.collect` record and correct collections without opening each
order, with exactly the rules and dialogs of the order panel.

## Acceptance criteria
- [x] Collect and Undo appear only with the matching ability and only on applicable rows (FD-7).
- [x] The dialog reuses 0109b's methods, default type and markup (FD-1, FD-2).
- [x] Collect refusals stay in the dialog (FD-3); success names the new debt (FD-4); undo warns and
  its refusals close the dialog with a danger toast (FD-5).
- [x] The listed hooks exist; the mutation surface and locked ids are pinned; no new lang keys.

## Definition of Done
- [x] Tests written and green (component and browser)
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): the invoices API doc (Billing collect and undo)
- [x] Acceptance criteria met
- [x] `npm run build` passes; Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open questions
- Upstream: [0110](0110-billing-section-ui.md),
  [0106](0106-invoice-collection-order-debt-partially-paid-backend.md),
  [0109b](0109b-order-detail-invoices-panel-ui.md) (the two dialog components, reused, never
  copied or changed).
- Tampering: ids locked and re-resolved; method and type validated by `Rule::in` / `Rule::enum`,
  the method re-read with `find()`, and the action; availability is a hint, the action decides.
- A holder of `invoices.collect` can reverse a money fact; the action logs undo at warning level.
- Open questions recorded for the owner (proceeding on the recommended option; none blocks
  Phase 3):
  - Q-0106-2 Undo a collection: (a) allowed with `invoices.collect` and a confirmation, within
    0106's limits (recommended, accepted default); (b) never.

## Technical tasks
- [x] Collect and undo state, methods and dialogs in `Invoices\Index`, reusing the 0109b dialogs.
- [x] Row buttons inside the 0110 slot span in the Billing view.
- [x] Component and browser tests; mutation-surface allow-list and locked-id assertion.
- [x] `npm run build`; Pint, Larastan, targeted then full suite; hand docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 — participants: product-owner (facilitator),
  frontend-expert, frontend-qa.
- Phase 2 (INVEST) on 2026-12-24 by code-reviewer — **FAIL** — reasons: undo refusals were specified
  inside the dialog, but the shared undo dialog has no error slot (only `show`, `invoice-number`) and
  the order detail closes it and toasts; the undo hooks were wrong (they are `<x-confirm-dialog>`'s
  `confirm-dialog-undo-collection*`); the dialog signatures lacked `:show`. Resolution (owner
  decision, 2026-12-24): undo refusals mirror the order detail (dialog closes, danger toast).
  Reviewer corrections applied the same day: `ListCollectionPaymentMethods` contract (non-null
  `defaultType`, `label()`, ordered by code); `payment_method` refusal and `Rule::in` / `Rule::enum`
  / `find()` validation as `Orders\Show`; openers as silent no-ops like `confirmSendInvoice`; forged
  403 reached by revoking after opening; `canUndoCollections` on `uncollect`; no new lang keys
  (reused `panel.*`, `collect.done`, `undo.done`); separate locked ids pinned in
  `IndexMutationSurfaceTest`; buttons inside the slot span in the livewire view; FD-7 Billing
  visibility; `:methods` read only while the dialog is open.
  Phase 2 re-review on 2026-12-24 by code-reviewer — **PASS**: the three blocking points and every
  correction verified against the code; T-28 reworded on the reviewer's note (the collect 403 is
  raised by `ListCollectionPaymentMethods`, so the test asserts the ability, not a target id).
- Phase 3 (TDD) on 2026-12-24 — red: backend-qa wrote T-24..T-33 (40 cases in
  `IndexCollectionTest`, `IndexCollectionRefusalsTest`, `IndexCollectionAuthorizationTest`,
  `IndexCollectionButtonsTest`; `IndexMutationSurfaceTest` extended; helpers added to
  `tests/Support/Invoices/BillingList.php`), frontend-qa wrote B-7 (4 tests in
  `tests/Browser/Invoices/CollectInvoiceTest.php`); every failure named a missing production piece.
  Deviation: forged array values for the two `string` properties are not tested (Livewire refuses
  them on hydration before validation). Green: frontend-expert built the state, the six methods and
  the buttons/dialogs in `Invoices\Index` and its view (no shared component, action or lang file
  changed). Verification run (orchestrator): `tests/Feature/Invoices`, `tests/Feature/Navigation`
  and `tests/Unit/ArchitectureTest.php` 1748 passed, 2 skipped (pre-existing opt-in PDF);
  `tests/Browser/Invoices` 12/12 passed. **Approved.**
- Phase 4 (security audit) on 2026-12-24 by appsec-auditor — **PASS**, no blocking finding (locked
  ids set only by gated openers; `Rule::in` / `Rule::enum` on the client-writable selections; every
  writer re-resolves and the actions re-authorize and log; no raw output). Hardening note 1 (low)
  applied: opening one collection dialog now clears the other's id and flag, so the undo dialog can
  never name a stale collect invoice (regression test in `IndexCollectionAuthorizationTest`, red
  before the fix); note 3 applied (the `collectInvoice` docblock). Note 2 (info) accepted as is: a
  forged array for a `string` property or argument fails Livewire's hydration exactly as in
  `Orders\Show` (the same class of input as story 0113); it exposes nothing and needs a signed-in user.
- Phase 5 (final code review) on 2026-12-24 by code-reviewer — **REJECTED** once: T-26's undo
  refusal dataset lacked the out-of-date case (blocking); non-blocking: the disabled-button tooltip
  fell back to a send message, and the class docblock missed `dialogInvoiceNumber`. All three fixed
  (`out of date` row added; fallback now `orders.detail.action_not_allowed`; `@property-read`
  added). Re-review on 2026-12-24 — **APPROVED**. Full-suite evidence at the final code HEAD
  `b761374a` (unscoped, directory chunks on four databases, then Browser alone): Orders 1639; Blog
  1194; Invoices+Unit 2042 (2 skipped, pre-existing opt-in PDF); every other Feature directory 4051
  (5 skipped, pre-existing); Browser 374 (3 skipped, pre-existing `GalleryTest`); 0 failures. Pint
  unscoped passed; Larastan level 7 (full project) 0 errors; `npm run build` passed (no asset changed).
- Phase 6 (documentation) on 2026-12-24 by docs-keeper — `docs/api/invoices.md` (the Billing list
  section gains collect and undo: state, openers, refusal handling, buttons; the collect and shared-UI
  sections point at it) and the `docs/README.md` Invoices row. **Done.**
- Phase 7 (closure) on 2026-12-24 — moved to `done/`; link-integrity check in both directions;
  task map and claim registry regenerated; PR against `main`.
