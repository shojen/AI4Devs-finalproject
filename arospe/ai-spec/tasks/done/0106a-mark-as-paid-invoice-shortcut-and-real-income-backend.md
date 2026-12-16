# [0106a] "Mark as paid" as the invoice shortcut, and the dashboard Real income (backend)

> **Status: New (Phase 1 complete 2026-11-15; rewritten 2026-11-22 after the Phase 2 rejection
> and again after the Phase 2 re-review rejection; Phase 2 approved 2026-11-22 on the second
> re-review; ready for Phase 3).** Epic 6 — Invoicing (ad-hoc; requested by the owner on 2026-11-14,
> not yet in docs/PRD). Blocked on
> [0106](0106-invoice-collection-order-debt-partially-paid-backend.md) (`ApplyInvoiceCollection`,
> `SyncOrderCollection`, `collected_amount`, `PartiallyPaid`) and
> [0101b](0101b-issue-standard-invoice-backend.md) (`IssueInvoiceForOrder`). Ships in the same
> release as 0106. Dependent: [0109a](../in-progress/0109a-orders-list-invoice-send-ui.md). Related:
> [0109b](../0109b-order-detail-invoices-panel-ui.md) builds the invoices panel next to the payment line
> this story changes (not a dependency).

## Description
Rework the existing "Mark as paid" action so it settles an order through invoices: it issues an
invoice for whatever is not yet invoiced and marks every live uncollected invoice as collected,
in one transaction, ending with the order "Paid" (or, for a pending order that already has
refunds recorded, in the refund state the derivation gives). It stops writing the legacy payment
record.
The dashboard's Real income measure becomes the sum of what was actually collected. The two
existing buttons (orders list and order detail) keep working with the new rule and are shown
only to a user who holds every permission the action will need; the order detail's payment line
reads the latest collection, and both confirm dialogs (list and detail) show the amount still
owed and say when an invoice will be issued.

Request item served (owner, 2026-11-14, translated):
> 5. ... The manager can keep issuing invoices until the order's debt is 0.

Binding owner decisions:
- U-6 (owner decision, 2026-11-14): "'Mark as paid' on the order stays as a shortcut: it invoices
  the outstanding amount if needed and marks every live invoice of the order as collected. The
  order's payment status becomes derived from its collected invoices."
- U-8 (owner decision, 2026-11-15): the new "Partially paid" status; this story's part is the
  dashboard Real income measure.
- Accepted default (owner, 2026-11-15; Q-0106-3 (a), overturnable): the shortcut needs the
  current `orders.edit` gate plus `invoices.collect`, plus `invoices.create` when it must issue.
- Q-P2-1 (a) (owner decision, 2026-11-22): the order detail's confirm dialog shows `debt()` (not
  the order total) as the amount and mentions invoice issuing when it is needed; part of this
  story (FD-13).
- Q-P2-2 (b) (owner decision, 2026-11-22): the button is hidden for a user lacking
  `invoices.create` when the order needs an invoice issued; visibility mirrors exactly what the
  action requires, in both the list and the detail (FD-8).
- Q-P2-3 (a) (owner decision, 2026-11-22): kept as one story (Real income is not split out).
- Q-P2-4 (a) (owner decision, 2026-11-22): the orders **list** confirm dialog gets the same change
  as the detail one (`debt()` as "Amount due", issue notice when needed), in this story (FD-13).
- Q-P2-5 (b) (owner decision, 2026-11-22): a pending order with refunds recorded (situation 10)
  is allowed: it is invoiced and collected and ends in the refund state `SyncOrderCollection`
  derives (`Refunded` / `PartiallyRefunded`); the success message does not say "Paid" (FD-3,
  FD-15).

## Type
backend | includes database-expert: no

## Verified facts that shaped the story
- `MarkOrderAsPaid::__invoke(Order, PaymentMethod, OrderPaymentType): Order` (story 0084): one
  transaction with a status-aware compare-and-set `UPDATE orders`, then an `order_payments`
  insert; refusals are `ValidationException`s on `payment_status`.
- Callers: `Orders\Index::markAsPaid()` (the list's only mutating method, pinned by a reflection
  test) and `Orders\Show::markAsPaid()`; both pass the server-resolved bank-transfer method and
  `OrderPaymentType::Transfer`, and show `errors()->first()`. Button visibility today:
  `isAwaitingPayment() && Gate::allows('markPaid', $order)` per row (Index) and in the
  `canMarkPaid` computed (Show).
- The order detail shows "payment recorded by ... on ..." from `$order->payment`
  (`order_payments`). Its confirm dialog (`resources/views/livewire/orders/show.blade.php`) shows
  `orders.payment.dialog_amount` ("Amount received") with `$order->total` and the body
  `orders.payment.dialog_body` ("This records that order :number was paid by bank transfer...").
  The list's dialog (`resources/views/livewire/orders.blade.php`) uses the same two keys with the
  row's `total`.
- `GetSalesSeries` Real income today = `SUM(total - refunded_amount)` over orders `paid` or
  `partially_refunded`, not cancelled; bucketed by `orders.created_at`; one aggregate query
  (pinned by `DashboardActionsQueryCountTest`).
- After 0106: `orders.collected_amount` (backfilled so legacy paid orders equal
  `total - refunded_amount`), `ApplyInvoiceCollection(Order $lockedOrder, list<Invoice>
  $lockedInvoices, PaymentMethod, OrderPaymentType, User)` (expects the order and the invoices
  already locked; ends with `SyncOrderCollection`), `Order::latestCollectedInvoice()`,
  `Order::debt()` (stored columns, no query), `isAwaitingPayment()` = `PendingPayment` or
  `PartiallyPaid`.
- `IssueInvoiceForOrder::__invoke(Order, ?string, ?User): Invoice` opens its own
  `DB::transaction` (a savepoint when nested) and re-locks the order `FOR UPDATE` (reentrant in the
  same transaction); `CreateStandardInvoice` refuses outside a transaction
  (`transactionLevel() >= 1`) and takes settings `FOR SHARE` + sequence `FOR UPDATE` before its own
  locking read of the order's invoices. Documented lock order (epic-6 digest, 0101a FD-3 / 0101b
  F-1, `CreateStandardInvoice` docblock): `orders` FOR UPDATE -> settings FOR SHARE + sequence FOR
  UPDATE -> locking read of the order's invoices -> inserts; reading the invoices before the
  sequence lock gap-lock-deadlocks two issuers.
- `ResolveOrderPaymentStatus` (used by `SyncOrderCollection`): a non-cancelled order with
  invoices and `refunded_amount > 0` derives `Refunded` (every line fully refunded) or
  `PartiallyRefunded`, before the `Paid` rule.
- Today `MarkOrderAsPaid` checks `already_paid` before `cancelled_blocked`;
  `tests/Feature/Orders/Datasets.php` (`mark_as_paid_state_grid`, its `markable` / `cancelled`
  slices) pins that precedence. Both callers toast `orders.payment.marked` ("Order :number marked
  as paid.") on success; payment-status labels live in `orders.payment_statuses.*`.
- The invoice collaborators refuse with `ValidationException`s keyed `issuer`, `number`,
  `invoice` or `amount` (messages in `invoices.errors.*` / `invoices.numbering.*`).

## Decisions
- **FD-1 Same signature.** `MarkOrderAsPaid::__invoke(Order, PaymentMethod, OrderPaymentType):
  Order` is kept, so both callers compile unchanged; new collaborators are injected
  (`IssueInvoiceForOrder`, `ApplyInvoiceCollection`, `ComputeOrderInvoiceBalance`).
- **FD-2 Order of checks and locks.**
  1. Logged `authorize('markPaid', $order)` — policy now `orders.edit` AND `invoices.collect`.
  2. The action loads the invoice-total aggregate on the order it received
     (`loadSum('invoices', 'total')`, N-5), then a plain pre-read of state (advisory, outside the
     transaction), first match wins: cancelled -> `cancelled_blocked`; out of date ->
     `out_of_date`; stored refund state (`PartiallyRefunded` / `Refunded`) -> `refunded_blocked`
     (FD-5); not `PendingPayment` / `PartiallyPaid` or `debt()` 0.00 -> `already_paid`. If an
     invoice must be issued (`Order::needsInvoiceToMarkAsPaid()`, FD-8), logged
     `authorize('create', Invoice::class)` **before** the transaction, so an actor lacking it
     learns nothing more.

     **Intended change of 0084's precedence (B-4).** Story 0084 checked `already_paid` before
     `cancelled_blocked`. This story checks cancelled first and adds `out_of_date` and
     `refunded_blocked` ahead of `already_paid`, so each refusal names the most specific reason.
     Cells of `mark_as_paid_state_grid` whose expected message moves (owner approval, see the
     existing-test list): `paid / cancelled`, `partially refunded / cancelled`,
     `refunded / cancelled` (`already_paid` -> `cancelled_blocked`); `partially refunded /
     {pending, processing, shipped, delivered}` and `refunded / {pending, processing, shipped,
     delivered}` (`already_paid` -> `refunded_blocked`). The other nine cells keep their outcome.
  3. Transaction, in exactly this order (B-1):
     1. `orders` row `lockForUpdate()` — the transaction's first statement — and re-run every
        state guard of step 2 on the locked row.
     2. Decide "must issue" with a **plain** (non-locking) `ComputeOrderInvoiceBalance($order)`
        read (`uninvoiced > 0`). It is safe under the order lock because every invoice writer
        takes the order lock first, and it is the transaction's first consistent read, so its
        snapshot is taken after the lock was granted. No locking read of the invoices happens
        before step iii.
     3. If it must issue: re-authorize `create` (logged) when the pre-read did not need it (a race
        made issuing necessary; refusal rolls back), then call `IssueInvoiceForOrder($order, null,
        $actor)` inside this transaction. It runs as a savepoint, re-locks the order (reentrant)
        and takes settings `FOR SHARE` + sequence `FOR UPDATE` **before** its own locking read of
        the invoices, which keeps the documented lock order.
     4. Only then the locking read of the order's live uncollected standard invoices
        (`orderBy('id')->lockForUpdate()`), and `ApplyInvoiceCollection` over them with the
        passed method and type and the actor (it ends with `SyncOrderCollection`, which derives
        `Paid`, or the refund state in situation 10).
  4. Return the caller's order refreshed.

  All refusals are validation errors on `payment_status`; the action's own messages live in
  `orders.payment.*`, and collaborator refusals are re-keyed as FD-4 says, so the callers need no
  change.
- **FD-3 Starting situations.**

  | Situation | Result |
  | --- | --- |
  | No invoice, `PendingPayment`, no refunds | issue one itemised invoice for the uninvoiced amount, collect it, `Paid` |
  | `PendingPayment` with refunds recorded (situation 10, legacy anomaly; Q-P2-5 (b)) | issue one concept-line invoice for the uninvoiced (billable) amount, collect every live uncollected invoice; ends `PartiallyRefunded`, or `Refunded` when every line is fully refunded, as `SyncOrderCollection` derives; refunds untouched; state-aware success message (FD-15) |
  | Partly invoiced | issue one concept-line invoice for the uninvoiced amount, collect every live uncollected invoice, `Paid` |
  | Fully invoiced, nothing or part collected | issue nothing, collect every live uncollected invoice, `Paid` |
  | Legacy paid order without invoice (debt 0.00) | not offered; refused `already_paid` |
  | stored `PartiallyRefunded` / `Refunded` (with or without debt) | refused `refunded_blocked` (FD-5) |
  | Cancelled, out of date, fully collected | refused |

  Invoices collected earlier keep their own collection data; only uncollected ones get the
  passed method and type.
- **FD-4 Atomic; collaborator refusals re-keyed (N-1).** Issue and collect are one transaction;
  any failure (issuer data incomplete, number collision, column ceiling, a failure inside the
  sync) rolls back everything, consumes no number and leaves the order unpaid with a message. A
  `ValidationException` thrown by a collaborator (`IssueInvoiceForOrder`, `CreateStandardInvoice`,
  the numbering allocator, `ApplyInvoiceCollection`) under any key (`issuer`, `number`,
  `invoice`, `amount`, ...) is caught **inside** the transaction closure and rethrown as a
  `ValidationException` on `payment_status` carrying the collaborator's first message unchanged
  (its `invoices.*` translation), so the closure still exits by exception and everything rolls
  back. Any other exception propagates unchanged (and rolls back). The row lock replaces the old
  compare-and-set; a double click or two admins serialise and the loser gets `already_paid`.
- **FD-5 Stored refund states refused (QA G-2; coherent with Q-P2-5 (b)).** The guard reads the
  **stored** `payment_status`, not `refunded_amount`: an order whose stored status is
  `PartiallyRefunded` or `Refunded` is never settled by the shortcut, with or without debt (edited
  up and regenerated); `refunded_blocked` tells the manager to collect its invoices one by one if
  anything is still owed (accepted default, Q-0106a-2 (a)). A `PendingPayment` order with refunds
  recorded (situation 10) is **not** in a refund state yet and is allowed (Q-P2-5 (b)); once the
  shortcut has run it is, so a later debt on it follows this refusal.
- **FD-6 Never sends mail.** No notification, mail, job or delivery row; the manager sends from
  the invoices screens.
- **FD-7 No `order_payments` writes.** The legacy table stays and is read for old orders only.
- **FD-8 Visibility mirrors the action (N-3, Q-P2-2 (b)).**
  - `Order::canMarkAsPaid()` = `isAwaitingPayment()` and `debt()` > 0 and not out of date
    (stored columns only, no query) — the state part. It does **not** require
    `refunded_amount = 0.00` (situation 10 is offered, Q-P2-5 (b)).
  - `Order::needsInvoiceToMarkAsPaid()` = the order's uninvoiced amount (`billableAmount()` minus
    the signed sum of all its invoices' `total`, the same definition as
    `ComputeOrderInvoiceBalance`'s `uninvoiced`) is > 0. It reads a pre-loaded aggregate of the
    order's invoice totals; callers load it with the query they already run (Index: on the page
    query; Show: with the order), never one query per row. A null sum (no invoices) counts as
    0.00. When the aggregate attribute was not loaded at all the predicate throws a
    `LogicException` (no silent default, N-5). `Index::markAsPaid()` passes `Order::query()->find()`
    without it, and the refreshed instance the action returns carries none, so the action loads
    it itself (FD-2 step 2) and the callers reload it wherever they evaluate the predicate after a
    write. The action uses the same predicate in
    its pre-read (FD-2 step 2) and `ComputeOrderInvoiceBalance` under the lock (FD-2 step 3.ii);
    a test pins that both agree over the situations dataset.
  - Both callers' `canMarkPaid` become exactly:
    `canMarkAsPaid() && Gate::allows('markPaid', $order) && (! needsInvoiceToMarkAsPaid() ||
    Gate::allows('create', Invoice::class))`. The `markPaid` gate check stays; `Gate::allows` is
    not logged (only the action's `authorize` calls are).
  - The list's per-page query budget and the detail's order-read budget pinned today hold (the
    aggregate is a subselect of the existing query); a needed change to a pinned budget goes
    through the existing-test approval below.
  - The reflection test pinning `markAsPaid()` as the list's only mutating method is untouched
    (0109a changes it).
- **FD-9 Lost button for narrow roles (QA G-3).** A role that held only `orders.edit` loses the
  button until granted `invoices.collect` (and, for orders that need issuing, `invoices.create`);
  the seeder re-run grants Administrator everything it needs; custom roles are not changed
  automatically and the release note says so (Q-0106a-3 (a)).
- **FD-10 Payment line (QA G-6, N-7).** The order detail's payment line reads
  `latestCollectedInvoice()` (collection date, type, collector), falling back to the legacy
  `order_payments` row, so it never goes blank once the shortcut stops writing that table. It
  shows whenever one of the two exists, whatever the payment status:
  - `Paid`, `PartiallyRefunded`, `Refunded`: the existing `orders.payment.info` / `info_by`
    ("Paid on :date (:type)[, recorded by :user]").
  - `PartiallyPaid` (or `PendingPayment` with a collected invoice after an undo elsewhere): new
    keys `orders.payment.info_partial` / `info_partial_by` ("Last collection on :date (:type)" /
    "Last collection on :date (:type), recorded by :user"; es: "Último cobro el :date (:type)" /
    "Último cobro el :date (:type), registrado por :user"). English copy is a proposal for the
    owner to adjust in review.
  This view change ships here, not in 0109b.
- **FD-11 Real income.** `GetSalesSeries` income per bucket = sum of `collected_amount` over
  non-cancelled orders in the selected order statuses (one aggregate, no join). Only Real income
  and what derives from it (total income, collected percentage, income hint) change; Sales, the
  orders series, bucketing by `orders.created_at`, the statuses filter and the cancelled exclusion
  (Q-0106a-1 (a)) are unchanged. For every legacy-shaped order the new value equals the old
  `total - refunded_amount`, so past reports do not move. Income stays attributed to the
  creation day (documented limitation); after 0107, refund correctives lower `collected_amount`
  and therefore income.
  **Intended differences from the old formula (N-8).** The old expression counted only `paid` and
  `partially_refunded`; the new one also counts what was collected on `PendingPayment` /
  `PartiallyPaid` orders (the point of U-8) and on a **non-cancelled `Refunded`** order. In
  production a fully refunded order is auto-cancelled (so it stays excluded), but a situation-10
  order can now end non-cancelled `Refunded` with the shipping share collected, and factories can
  build that shape; its `collected_amount` is counted, because that money was collected. "Past
  reports do not move" holds for every production-shaped legacy order.
- **FD-12 Copy.** `dashboard.php` `income_hint` reads "Income is counted once invoices are
  collected" (and its Spanish equivalent); `income_definition` stays true.
- **FD-13 Confirm dialogs, list and detail (Q-P2-1 (a), Q-P2-4 (a)).** Both "Mark as paid" dialogs
  (`resources/views/livewire/orders/show.blade.php` and `resources/views/livewire/orders.blade.php`)
  change the same way:
  - The amount shown is the order's `debt()` under the new label `orders.payment.dialog_amount_due`
    ("Amount due" / "Importe pendiente"), never `total` under "Amount received".
  - The body is the new key `orders.payment.dialog_body_collect` ("This marks every uncollected
    invoice of order :number as collected by bank transfer. It cannot be undone from here." /
    "Esto marca como cobradas por transferencia bancaria todas las facturas pendientes de cobro del
    pedido :number. No se puede deshacer desde aquí.").
  - When `needsInvoiceToMarkAsPaid()` is true it adds the line `orders.payment.dialog_issue_notice`
    ("An invoice for the amount not yet invoiced will be issued first." / "Primero se emitirá una
    factura por el importe aún no facturado.").
  - Detail: read from the order. List: the server-built row (`orders` computed) gains `debt`
    (two-decimal string) and `needsInvoice` (bool), computed from the same page query and the FD-8
    aggregate (no per-row or per-dialog query; the dialog keeps reading `confirmingPaidRow`). The
    row shape's PHPDoc (`$orders`, `$confirmingPaidRow`) is updated.
  - Amount and notice are server-rendered, never from client input. The English copy is a
    proposal for the owner to adjust in review; the Spanish follows it.
- **FD-14 `orders.payment.*` keys (N-2).** Added, in `lang/en` and `lang/es`: `out_of_date`,
  `refunded_blocked` ("This order has refunds; collect its invoices one by one from the invoices
  screen if anything is still owed." / "Este pedido tiene reembolsos; si queda algo pendiente,
  cobra sus facturas una a una desde la pantalla de facturas."), `dialog_amount_due`,
  `dialog_body_collect`, `dialog_issue_notice`, `settled` (FD-15), `info_partial`,
  `info_partial_by` (FD-10).
  `payment.nothing_outstanding` is not added: debt 0.00 is refused with `already_paid` (FD-2) and
  no other situation needs it. Removed: `payment.dialog_body` and `payment.dialog_amount`, which no
  view references once both dialogs use the new keys (verified: their only other references are
  `IndexMarkAsPaidTest`, `ShowMarkAsPaidTest` and `OrdersLangParityTest`, all in the approval list
  below). Removing them, rather than leaving dead keys, keeps the parity test meaningful; it is
  part of the existing-test approval.

- **FD-15 State-aware success message (Q-P2-5 (b)).** The callers' success toast depends on the
  returned order's `payment_status`: `Paid` -> the existing `orders.payment.marked` ("Order
  :number marked as paid."); any other status (situation 10 ends `PartiallyRefunded` /
  `Refunded`) -> new `orders.payment.settled` ("Order :number: every invoice is collected. Payment
  status: :status." / "Pedido :number: todas sus facturas están cobradas. Estado de pago:
  :status."), with `:status` from `orders.payment_statuses.<value>`. Never says "paid" for a
  refund state. This is a one-line change in each caller's `markAsPaid()` (the toast); the
  signature and the list's reflection test are unaffected. The dialog heading and button label
  ("Mark as paid") stay for every situation. English copy is a proposal for the owner.

## Class contracts
- `App\Actions\Orders\MarkOrderAsPaid::__invoke(Order $order, PaymentMethod $method,
  OrderPaymentType $type): Order` (reworked).
- `App\Policies\OrderPolicy::markPaid(User, Order): bool` = `orders.edit` and `invoices.collect`.
- `App\Models\Order::canMarkAsPaid(): bool`.
- `App\Models\Order::needsInvoiceToMarkAsPaid(): bool` (reads the pre-loaded invoice-total
  aggregate, FD-8).
- `App\Actions\Dashboard\GetSalesSeries` — income aggregate.
- `Database\Factories\OrderFactory::paidViaInvoice()`.

## Gherkin
```gherkin
Feature: Mark as paid through invoices

  Scenario: Marking an uninvoiced order as paid
    Given a store manager with permission to edit orders, collect invoices and create invoices,
      and an order of 1000.00 EUR with no invoice
    When she marks the order as paid
    Then one invoice for 1000.00 EUR is issued and collected
    And the order shows "Paid"
    And no e-mail is sent

  Scenario: Marking a partly collected order as paid
    Given a store manager with permission to edit orders and collect invoices, and an order of
      1000.00 EUR with a collected 600.00 EUR invoice and an uncollected 400.00 EUR invoice
    When she marks the order as paid
    Then only the 400.00 EUR invoice is collected
    And the 600.00 EUR invoice keeps its original collection data
    And the order shows "Paid"

  Scenario: Settling a pending order that already has refunds recorded
    Given a store manager with permission to edit orders, collect invoices and create invoices,
      and a pending-payment order of 1000.00 EUR with 100.00 EUR refunded and no invoice
    When she marks the order as paid
    Then one invoice for 900.00 EUR is issued and collected
    And the order shows "Partially refunded"
    And the confirmation message does not say the order was paid

  Scenario Outline: The button is offered only with every permission the action needs
    Given a store manager with permission to edit orders and collect invoices but not to create
      invoices, and an order that <invoicing state>
    When she opens the <screen>
    Then the "Mark as paid" button is <visibility> for that order

    Examples:
      | invoicing state                        | screen       | visibility |
      | has no invoice                         | orders list  | not shown  |
      | has no invoice                         | order detail | not shown  |
      | is fully invoiced and not yet collected | orders list  | shown      |
      | is fully invoiced and not yet collected | order detail | shown      |

  Scenario: A forged request without the create permission is refused
    Given a store manager with permission to edit orders and collect invoices but not to create
      invoices, and an order with no invoice
    When a request to mark that order as paid reaches the server
    Then it is refused and no invoice is created
    And the attempt is logged

  Scenario: The confirm dialog shows what is still owed
    Given a store manager with the needed permissions, and an order of 1000.00 EUR with a collected
      600.00 EUR invoice and 400.00 EUR not yet invoiced
    When she asks to mark the order as paid from the order detail
    Then the dialog shows 400.00 EUR as the amount due
    And it says an invoice will be issued first

  Scenario: The confirm dialog does not announce an invoice when none is needed
    Given a store manager with the needed permissions, and a fully invoiced order with 250.00 EUR
      still uncollected
    When she asks to mark the order as paid from the order detail
    Then the dialog shows 250.00 EUR as the amount due
    And it does not mention issuing an invoice

  Scenario: The orders list dialog shows what is still owed
    Given a store manager with the needed permissions, and an order of 1000.00 EUR with a collected
      600.00 EUR invoice and 400.00 EUR not yet invoiced
    When she asks to mark that order as paid from the orders list
    Then the dialog shows 400.00 EUR as the amount due
    And it says an invoice will be issued first

  Scenario: An out-of-date order cannot be marked as paid
    Given a store manager with the needed permissions, and an invoiced order edited afterwards and marked out of date
    When she marks it as paid
    Then it is refused until its invoices are regenerated

  Scenario: A refunded order with debt is not marked as paid
    Given a store manager with the needed permissions, and a "Partially refunded" order that carries debt
    When she marks it as paid
    Then it is refused with a message to collect its invoices one by one

  Scenario: The payment line shows the collection
    Given a store manager with the needed permissions, who has just marked an order as paid
    When she opens the order detail
    Then the payment line shows who collected it and when

  Scenario: Real income counts what was collected
    Given a store manager viewing the dashboard, and an order of 1000.00 EUR with 600.00 EUR collected
    When she reads the Real income figure for that day
    Then it counts 600.00 EUR for that order
    And Sales counts 1000.00 EUR
```

## Files to create/modify
- `app/Actions/Orders/MarkOrderAsPaid.php` — rework (FD-1..FD-7).
- `app/Policies/OrderPolicy.php` — `markPaid()`.
- `app/Models/Order.php` — `canMarkAsPaid()`, `needsInvoiceToMarkAsPaid()`.
- `app/Livewire/Orders/Index.php`, `app/Livewire/Orders/Show.php` — `canMarkPaid` per FD-8 and
  the invoice-total aggregate on their existing query; Index rows gain `debt` and `needsInvoice`,
  Show exposes what its dialog needs (FD-13); `markAsPaid()` keeps its signature and only picks
  the success toast key (FD-15).
- `resources/views/livewire/orders/show.blade.php` — the payment line and its partial-collection
  copy (FD-10) and the confirm dialog (FD-13).
- `resources/views/livewire/orders.blade.php` — the list's confirm dialog (FD-13).
- `app/Actions/Dashboard/GetSalesSeries.php` — income aggregate and docblock.
- `lang/{en,es}/orders.php` — add and remove the FD-14 keys; `lang/{en,es}/dashboard.php` — `income_hint`.
- `database/factories/OrderFactory.php` — `paidViaInvoice()`.
- New tests: `tests/Feature/Orders/MarkOrderAsPaidInvoiceShortcutTest.php`,
  `MarkOrderAsPaidShortcutConcurrencyTest.php`, `OrderCanMarkAsPaidTest.php`,
  `MarkOrderAsPaidGateTest.php`, `ShowMarkAsPaidDialogTest.php`, `IndexMarkAsPaidDialogTest.php`;
  `tests/Feature/Dashboard/GetSalesSeriesRealIncomeTest.php`. The existing
  `MarkOrderAsPaidAuthorizationTest.php`, `MarkOrderAsPaidRefusalLoggingTest.php`,
  `MarkOrderAsPaidConcurrencyTest.php` and `MarkOrderAsPaidRefundInteractionTest.php` already
  exist and are **amended**, never recreated (see below).

## Tests to perform
One dataset of starting situations is shared by the shortcut, predicate, gate and dashboard
files: (1) no invoice, pending; (2) partly invoiced; (3) fully invoiced, nothing collected;
(4) fully invoiced, partly collected; (5) fully collected; (6) legacy paid without invoice;
(7) cancelled; (8) partially refunded with debt; (9) out of date; (10) pending with refunds
(existing anomaly case). Fakes only to assert silence.

Happy path
- [ ] T-1 Situation 1: one itemised invoice for 1000.00 issued by the actor and collected
  (actor, passed method and type, not carried over); `collected_amount 1000.00`; `Paid`; order
  status unchanged; no `order_payments` row; nothing sent.
- [ ] T-2 Situation 2: one concept-line invoice for the remainder; all live invoices collected;
  `Paid`.
- [ ] T-3 Situation 3: no invoice issued (count and sequence unchanged); all collected; `Paid`.
- [ ] T-4 Situation 4: only the uncollected invoice collected; the earlier one keeps its data.
- [ ] T-5 Situation 10 (Q-P2-5 (b)): one concept-line invoice for the billable amount, collected;
  refunds and `refunded_amount` untouched; ends `PartiallyRefunded` (some refunded) and, in a
  second case with every line fully refunded and shipping left billable, `Refunded`; never
  `Paid`; both callers toast `orders.payment.settled` with the derived status label, not
  `orders.payment.marked` (FD-15); the T-1 assertions otherwise hold.
- [ ] T-6 Architecture test (N-6): no code under `app/` writes `PaymentStatus::Paid` (only
  `ResolveOrderPaymentStatus` returns it, through `SyncOrderCollection`) and none creates
  `order_payments` rows — the existing test's patterns with `MarkOrderAsPaid` removed from the
  allow-list.
- [ ] T-7 The returned instance is the caller's order refreshed.
- [ ] T-8 Gate: edit + collect + create succeeds in situation 1; edit + collect succeeds in 3 and
  4; Super Admin succeeds.
- [ ] T-9 `canMarkAsPaid()` true for 1-4 and 10, false for 5-9 and for `PartiallyPaid` with debt
  0.00;
  `needsInvoiceToMarkAsPaid()` true for 1, 2 and 10, false for 3 and 4, and equal to
  `ComputeOrderInvoiceBalance`'s `uninvoiced > 0` over the whole dataset.
- [ ] T-9a Both callers' `canMarkPaid` equal the FD-8 expression for every situation crossed with
  the permission sets (edit + collect + create; edit + collect; edit only; collect only; Super
  Admin): in situations 1, 2 and 10 the button is absent for edit + collect without create and
  present with create; in 3 and 4 it is present for edit + collect; in 5-9 it is absent for every
  set. Index and Show agree row for row.
- [ ] T-9e `needsInvoiceToMarkAsPaid()` (N-5): an order with no invoices and a loaded aggregate
  reads 0.00 invoiced (true when billable > 0); an order without the aggregate loaded throws
  `LogicException`; the action called with a bare `Order::query()->find()` in situations 3 and 4
  succeeds for edit + collect (it loads the aggregate itself); Show re-renders after a successful
  mark without throwing.
- [ ] T-9b The order detail payment line (FD-10): after a shortcut it shows the latest collection
  with `info` / `info_by`; on a `PartiallyPaid` order it shows `info_partial` / `info_partial_by`;
  on a situation-10 order after the shortcut (refund state) it shows `info_by`; an old paid order
  shows the legacy record; an order with neither shows no line.
- [ ] T-9c Order detail dialog (FD-13): situation 2 with 600.00 collected of 1000.00 shows 400.00
  under `dialog_amount_due` and the `dialog_issue_notice`; situation 3/4 shows `debt()` and no
  notice; the body is `dialog_body_collect`; the shown amount is `debt()`, never `total`, with
  en/es rendering.
- [ ] T-9d Orders list dialog (FD-13): the same cases as T-9c through `confirmMarkAsPaid()` on
  the list — situation 2 shows 400.00 and the notice, situations 3/4 show `debt()` and no notice,
  the body is `dialog_body_collect`; the row's `debt` / `needsInvoice` equal the model's
  `debt()` / `needsInvoiceToMarkAsPaid()`; opening the dialog adds no query beyond the pinned
  per-page budget; en/es rendering.

Edge
- [ ] T-10 Forced failures (issuer incomplete, number collision, exception between issue and
  collect, exception in the sync, ceiling) in situations 1 and 2: nothing persists, counter
  unchanged, validation error on `payment_status` carrying the collaborator's own message
  (FD-4 re-keying: no `issuer` / `number` / `invoice` / `amount` key reaches the caller); a
  non-validation exception propagates and also rolls back; in situation 3 a failure on the second
  collect leaves the first uncollected. Highest risk.
- [ ] T-11 Two clicks (second connection holds `orders FOR UPDATE`): 1205 while held, then
  `already_paid`; one set of invoices and numbers.
- [ ] T-11a Lock order (B-1): the shortcut in situation 1 runs on one connection while a second
  connection issues an invoice (`IssueInvoiceForOrder`) for a **different** uninvoiced order,
  interleaved so both hold their order lock before either takes the sequence lock: both finish,
  no 1213 deadlock, two consecutive numbers, each order with its own invoice. A query-log
  assertion on the shortcut pins the statement order: `orders` FOR UPDATE, then settings FOR
  SHARE + sequence FOR UPDATE, then the first locking read of `invoices`; and in situation 3 (no
  issue) no settings or sequence lock at all.
- [ ] T-12 Shortcut racing collect, undo, refund or a line edit: serialised; invariant holds; a
  line edit landing first makes the shortcut refuse `out_of_date`.
- [ ] T-13 State changed between pre-read and lock (status, cancellation, debt 0.00): refused, no
  write.
- [ ] T-14 Without `invoices.create` in situations 1 and 2: refused before the transaction, logged,
  nothing written; the same actor succeeds in 3 and 4; a race that makes issuing necessary
  (situation 3 turned uninvoiced under the lock) is refused inside, logged and rolls back.
- [ ] T-15 `collected_at` is the server clock; cent boundaries (999.99, 0.01) end `Paid` exactly.
- [ ] T-16 Issue across a year turn follows 0101a numbering; no extra invoice.
- [ ] T-17 Dashboard dataset in one day (pending uncollected 0; pending with a collected 600 of
  1000; partially paid 600; paid via shortcut 1000; legacy paid 1000; legacy partially refunded
  900; legacy fully refunded order **cancelled** (production shape, auto-cancel) with 600
  backfilled, contributes 0; non-cancelled `Refunded` situation-10 order with 50.00 shipping
  collected, contributes 50.00 (FD-11 intended difference); cancelled with 100 collected
  excluded): income equals the sum of `collected_amount` over non-cancelled orders; Sales and
  orders unchanged.
- [ ] T-18 Seeded random set of 50 production-shaped legacy orders (the generator never builds a
  non-cancelled `Refunded` order, N-8): new income equals the old expression.
- [ ] T-19 Order created day 1, collected day 3: income in day 1's bucket; timezone and
  granularity tests still pass.
- [ ] T-20 Status filter: excluded statuses contribute nothing; a partially paid order
  contributes exactly what was collected.
- [ ] T-21 Refund after collection: income equals the stored `collected_amount` (lowered by 0107's
  correctives once they exist; pinned now).
- [ ] T-22 `SalesOverview` percent and hint derive from the new total; `income_hint` en/es parity;
  the series is still one aggregate query.

Negative
- [ ] T-23 Refusal dataset (5, 6, 7, 8, 9): validation error on `payment_status` with the matching
  message; no write, no invoice, no number; Super Admin bound by state refusals. Precedence
  (B-4): cancelled beats every other reason (cancelled + paid / partially refunded / refunded ->
  `cancelled_blocked`); a stored refund state with or without debt -> `refunded_blocked`, never
  `already_paid`.
- [ ] T-24 Without `orders.edit` or without `invoices.collect` (edit only, collect only, view only,
  none): refused before any state read; one warning with `ability = markPaid`, `target_type =
  order`; unauthenticated refused and logged.
- [ ] T-25 Edit + collect without create in situations 1 and 2: the button is absent (T-9a); a
  direct/forged call to `markAsPaid()` (Index with a crafted `confirmingPaidOrderId`, Show) and a
  direct action call are refused (`ability = create`, `target_type = invoice`), logged, nothing
  written; a custom role with only `orders.edit` sees no button and is refused.
- [ ] T-26 Livewire callers: refusal messages toast via `errors()->first()`; visibility follows
  FD-8; a tampered id is refused server-side; the list's reflection test still passes; the list's
  per-page query count and the detail's order-read budget are unchanged.
- [ ] T-27 Signature unchanged (reflection); no client value for amount, method or type.
- [ ] T-28 Nothing sent on success or refusal; no delivery row.
- [ ] T-29 Pending order with an existing `order_payments` row: marked paid without touching that
  row (the old unique-violation rollback no longer applies).
- [ ] T-30 Legacy paid order: still refused `already_paid`, no invoice.
- [ ] T-31 Re-seed leaves Administrator with `invoices.collect` and `invoices.create`; a hand-made
  `orders.edit`-only role shows no button.
- [ ] T-32 A `PartiallyPaid` order with debt (situation 4 shape) is marked paid by the shortcut
  (replaces the 0106 pin that it is refused).
- [ ] T-33 `OrdersLangParityTest`: the FD-14 added keys exist in en and es with matching
  placeholders (`dialog_body_collect` keeps `:number`; `settled` has `:number` and `:status`;
  `info_partial` has `:date`, `:type`; `info_partial_by` adds `:user`); `payment.nothing_outstanding`,
  `payment.dialog_body` and `payment.dialog_amount` do not exist, and no view references them.

### Existing tests to change (owner approval required in Phase 3)
Project rule: no test is deleted or weakened without the owner's approval. U-6 intentionally
removes the `order_payments` write, so the assertions below must be rewritten; each file is
edited in place, none is deleted, and the implementer must obtain the owner's explicit approval
for these changes before applying them in Phase 3.
- `tests/Feature/Orders/MarkOrderAsPaidTest.php` (about 39 `order_payments` references): the
  "neither orders nor order_payments change" refusals keep the refusal assertion and drop the
  payment one; "exactly one order_payments row", "type/method stored verbatim", "returned
  instance exposes the new payment", "second attempt leaves the single payment row" move to the
  invoice collection columns; `paid_at` summer/winter becomes `collected_at`; `recorded_by`
  becomes `collected_by`; the refunds-on-a-pending-order anomaly now yields the issued concept
  invoice (T-5); the pending-order-with-a-payment-row unique-violation rollback test becomes T-29;
  "no write against orders or order_payments" on refusal keeps its intent; the architecture test
  "only MarkOrderAsPaid writes `Paid` or creates payment rows" becomes T-6.
- `tests/Feature/Orders/MarkOrderAsPaidAuthorizationTest.php` (`orders.edit` alone is now
  refused), `MarkOrderAsPaidRefusalLoggingTest.php` (new refusal abilities `markPaid` / `create`),
  `MarkOrderAsPaidConcurrencyTest.php` (row lock instead of compare-and-set; winner assertions
  move to the invoice), `MarkOrderAsPaidRefundInteractionTest.php` (refund states refused, FD-5).
- `tests/Feature/Orders/PartiallyPaidMatrixTest.php` (B-2): the pin "MarkOrderAsPaid still refuses
  a partially paid order; story 0106a changes this (T-32)" is rewritten in place to assert the
  shortcut now marks a partially paid order with debt as paid (this story's T-32); the rest of
  the matrix is unchanged.
- `tests/Feature/Orders/Datasets.php` (B-4): in `mark_as_paid_state_grid` the eleven cells named
  in FD-2 change their expected outcome (`paid / cancelled`, `partially refunded / cancelled`,
  `refunded / cancelled` -> `cancelled`; the eight non-cancelled `partially refunded` /
  `refunded` cells -> a new `refunded_blocked` outcome), the header comment's "already-paid is
  checked BEFORE cancelled" is rewritten to the new precedence, and a `refunded_blocked` slice is
  added next to the `markable` / `cancelled` slices. Consumed by `MarkOrderAsPaidTest` (around
  lines 117 and 172, the markable and cancelled-cell tests) and by the "already-settled order is
  refused" test, whose cell list follows the grid. `mark_as_paid_button_visibility_grid` keeps
  its cells; the tests using it give their actor the FD-8 permissions.
- `tests/Feature/Orders/OrdersLangParityTest.php` (B-2): extended with the FD-14 added keys
  (T-33); its `payment.dialog_body` / `payment.dialog_amount` entries (placeholder map and key
  list) are replaced by `payment.dialog_body_collect` / `payment.dialog_amount_due` (FD-14
  removal).
- `tests/Feature/Orders/IndexMarkAsPaidTest.php` (about 24 references) and `ShowMarkAsPaidTest.php`
  (about 20): payment-row assertions become collection assertions; `canMarkPaid` follows FD-8
  (including the hidden-without-`invoices.create` case); both files' dialog assertions move from
  `total` / `dialog_amount` / `dialog_body` to `debt()` / `dialog_amount_due` /
  `dialog_body_collect` (FD-13); success-toast assertions stay on `orders.payment.marked` for
  `Paid` and gain the `settled` case (FD-15); Index's per-page query-count pins are kept (verify; change only
  with approval).
- `tests/Feature/Orders/ShowRenderingTest.php`: the order-read budget pin is kept (verify; change
  only with approval if the FD-8 aggregate adds an order read).
- `tests/Browser/Orders/MarkAsPaidTest.php` (about 9 references, frontend-qa): the payment line
  now shows the collection (FD-10); the detail and list dialogs show the amount due (FD-13).
  `tests/Browser/Orders/OrdersListTest.php`: verify; change only where it asserts the list
  dialog's amount or copy.
- `tests/Feature/Orders/OrderModelTest.php` (two `payment()` references) and
  `OrderPaymentModelTest.php` / `OrderPaymentsTableTest.php` (legacy pins; verify, no change
  expected).
- `tests/Feature/Dashboard/{GetSalesSeriesTest, SalesOverviewFiltersTest,
  SalesOverviewRenderingTest, SalesOverviewLocaleTest, DashboardLangParityTest}.php`,
  `tests/Browser/Dashboard/SalesChart*Test.php`, `tests/Support/Dashboard/{SalesOverviewUi,
  SalesChartBrowser}.php`: only where paid orders are arranged without `collected_amount` or the
  `income_hint` copy is asserted.

## Expected outcome
"Mark as paid" settles any payable order through invoices in one step and leaves the order
"Paid" (or in its derived refund state for a pending order with refunds) with correct invoices
and collections, offered only to users who hold every permission
it needs and confirming the amount actually still owed; the dashboard's Real income reflects
collected money, including partial collections, without moving past figures.

## Acceptance criteria
- [ ] The shortcut follows FD-2/FD-3 for every starting situation, atomically (FD-4), issuing
  before any locking read of the invoices (FD-2 step 3), with no deadlock against a concurrent
  issuer (T-11a).
- [ ] Collaborator refusals reach the callers on `payment_status` with their original message
  (FD-4).
- [ ] Stored refund states, cancelled, out-of-date, fully collected and legacy orders are refused
  with the FD-2 precedence (FD-3, FD-5); a pending order with refunds is settled and ends in its
  derived refund state with the FD-15 message.
- [ ] Gate is `orders.edit` + `invoices.collect`, plus `invoices.create` before issuing; refusals
  logged.
- [ ] No mail and no `order_payments` write (FD-6, FD-7).
- [ ] Both buttons follow the FD-8 expression (hidden without `invoices.create` when the order
  needs issuing); the payment line shows the latest collection (FD-10).
- [ ] Both confirm dialogs (list and detail) show `debt()` and announce issuing only when needed
  (FD-13); the unused `dialog_body` / `dialog_amount` keys are removed (FD-14).
- [ ] Real income follows FD-11 and equals the old value for legacy-shaped orders.
- [ ] The listed existing tests are changed only with the owner's recorded approval.

## Definition of Done
- [x] Tests written and green
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): dashboard definitions table (Real income), the orders
  API doc (`MarkOrderAsPaid` contract, lock order, re-keyed refusals), authorization (`markPaid`
  needs two permissions; button visibility also needs `invoices.create` when issuing), the
  `order_payments` legacy note, release note for custom roles
- [x] Acceptance criteria met
- [x] Owner approval for the existing-test changes recorded in this file (approved by the owner on 2026-11-30, scope: the "Existing tests to change" list; tests rewritten in place, none deleted)
- [x] Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open technical questions
- Upstream: [0106](0106-invoice-collection-order-debt-partially-paid-backend.md) (same release),
  [0101b](0101b-issue-standard-invoice-backend.md). Downstream:
  [0109a](../in-progress/0109a-orders-list-invoice-send-ui.md) changes the list's reflection test and [0109b](../0109b-order-detail-invoices-panel-ui.md) builds the invoices panel; it does not redo the payment line (FD-10).
  [0107](0107-corrective-invoice-on-refund-and-cancellation-backend.md)'s correctives lower
  `collected_amount` and so Real income after a refund.
- Security: the action now creates and collects fiscal documents behind an existing button; the
  gate widens and is logged; only the order id reaches it from the client; the dialog amount is
  server-rendered.
- Risk: custom roles silently lose the button (FD-9); release note.
- Risk: Real income stays attributed to the order's creation day, which a manager may misread
  as cash flow; the hint copy says income is counted once collected.
- Risk: lock order (B-1) — a locking read of the invoices before the issue would deadlock against
  concurrent issuers; pinned by T-11a.
- Resolved technical question (N-4): `IssueInvoiceForOrder` opens a nested `DB::transaction`
  (a savepoint inside the shortcut's transaction) and re-locks the order in the same transaction
  (reentrant, no wait); `CreateStandardInvoice` requires `transactionLevel() >= 1`, which the
  outer transaction satisfies. No autocommit statement is involved.
- Open questions recorded for the owner (proceeding on the recommended option; none blocks
  Phase 3; the existing-test approval above is required during Phase 3):
  - Q-0106a-1 Real income for cancelled orders: (a) excluded, as today (recommended); (b) include
    the shipping share kept after a full-refund auto-cancel.
  - Q-0106a-2 A refunded order that carries debt: (a) refused, collect invoices one by one
    (recommended); (b) allowed, ending in its refund state with debt 0.00.
  - Q-0106a-3 Roles holding only `orders.edit`: (a) lose the button until granted
    `invoices.collect`; Administrator is re-seeded; release note (recommended); (b) a one-off
    migration grants `invoices.collect` to every role holding `orders.edit`.
  - Q-0106-3 Gate: (a) `orders.edit` + `invoices.collect`, plus `invoices.create` when issuing
    (recommended, accepted default: no privilege bypass); (b) `orders.edit` only.
  - Q-P2-4 List confirm dialog: decided (a) by the owner on 2026-11-22 — same change as the
    detail dialog, in this story (FD-13).

## Technical tasks
- [ ] Red tests for the situations dataset, the lock order, the visibility matrix, the dialog and
  the new income measure.
- [ ] Rework `MarkOrderAsPaid` (checks, lock order, atomic issue and collect, refusal re-keying).
- [ ] `OrderPolicy::markPaid`, `Order::canMarkAsPaid()`, `Order::needsInvoiceToMarkAsPaid()`,
  caller predicates, payment line, list and detail dialogs, lang key removal.
- [ ] `GetSalesSeries` income, lang copy and parity; `OrderFactory::paidViaInvoice()`.
- [ ] Obtain the owner's approval, then amend the listed existing tests.
- [ ] Pint, Larastan, targeted then full suite; hand docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 — participants: product-owner (facilitator),
  backend-expert, backend-qa.
- Phase 2 (INVEST) rejected on 2026-11-22 (code-reviewer, below).
- Rewrite by product-owner on 2026-11-22 addressing B-1, B-2, N-1..N-4 and the owner's Q-P2-1 (a),
  Q-P2-2 (b), Q-P2-3 (a) decisions; then Q-P2-4 (a) (list dialog) folded in the same day;
  Phase 2 re-review pending.
- Phase 2 re-review (INVEST) rejected on 2026-11-22 (code-reviewer, "Phase 2 re-review" below):
  B-1, B-2, N-1..N-4 resolved; two new blocking findings (B-3, B-4).
- Second rewrite by product-owner on 2026-11-22 addressing B-3 (owner decision Q-P2-5 (b)), B-4,
  N-5..N-8; Phase 2 re-review pending.
- Phase 2 second re-review (INVEST) **approved** on 2026-11-22 (code-reviewer, "Phase 2 second
  re-review" below): B-3, B-4, N-5..N-8 resolved; no blocking finding; N-9..N-12 are
  non-blocking and may be folded in at the start of Phase 3. Ready for Phase 3.
- Phase 4 (security audit) **rejected** on 2026-11-30 (appsec-auditor, "Phase 4 security audit"
  below): one blocking finding (S-1, Medium); S-2..S-4 non-blocking.
- Phase 4 re-audit **approved** on 2026-11-30 (appsec-auditor, "Phase 4 re-audit" below): S-1 and
  S-3 fixed with regression tests (`aca7f791`, `c7ef7cf0`); S-2 closed by the documented invariant;
  S-4 informational, no action. Ready for Phase 5.
- Phase 5 (final code review) **rejected** on 2026-11-30 (code-reviewer, "Phase 5 final code
  review" below): full suite has one genuine failure (R-1); owner approval of the existing-test
  changes is not recorded (R-2). Return to Phase 3.
- Phase 5 re-review **approved** on 2026-11-30 (code-reviewer, "Phase 5 re-review" below): R-1
  fixed (`102dccf6`, `2a7b3a7f`), R-2 and N-13 decided by the owner, N-14 fixed; full suite green
  unscoped at `9a5e7410`. Ready for Phase 6.
- Phase 6 (documentation) complete on 2026-11-30 (docs-keeper): `docs/api/orders.md` (shortcut contract, list/detail contracts, lang group, test support), `docs/api/dashboard.md` (Real income definition and limitations), `docs/architecture/authorization/policies-customers-orders.md` (`markPaid` = `orders.edit` + `invoices.collect`), `docs/database/schema-orders/{payments,orders}.md` (`order_payments` frozen, payment line), `docs/api/invoices.md`, `docs/errors-log.md` + part (R-1 entry), `docs/README.md` index, and the epic-6 decision digest. No schema change, so no ER diagram change. N-15 items covered.

- Phase 7 (closure) complete on 2026-11-30: task file moved from `ai-spec/tasks/in-progress/` to `ai-spec/tasks/done/`; two-direction link check passed (existence check, no broken link); `ai-spec/tasks-map.md` and `ai-spec/tasks-status.json` regenerated (entry dropped, `0109a` loses its dependency on this task); full suite green unscoped per the Phase 5 re-review; PR against the worktree's base branch follows.

## Owner decisions recorded during Phase 5 (2026-11-30)
- R-2: the owner approved the changes to existing tests listed in "Existing tests to change" (rewritten in place, none deleted).
- N-13: the owner accepted, as a recorded deviation, that T-11a pins the lock statement order and sequential numbering instead of running a real two-session interleave (not reproducible from one PHP process).
- R-1 (order detail 500 after a refused line-item action) was fixed in Phase 3 (Show computed + regression tests in ShowRefusedWriteRenderTest); N-14 stale comment fixed.

## Phase 5 final code review (code-reviewer, 2026-11-30) — REJECTED, return to Phase 3

Scope: `git diff 319e8808..HEAD` (`07774d63`, `01d21b4a`, `aca7f791`, `c7ef7cf0`). Read-only; no
code changed. Pint unscoped (`vendor/bin/pint --format agent`): passed, no file rewritten.
Larastan level 7 (`phpstan analyse --memory-limit=-1`): 0 errors (`composer types:check` as-is
crashes locally at PHP's 128M default before analysing; environment only, not a code finding).

Full suite, unscoped, one pest process at a time on `testing_0106a_mark_as_paid_invoice_shortcut_and_real_inc`:

| Chunk | Scope | Result |
| --- | --- | --- |
| A1 | Unit, Policies, Customers, InvoiceSettings | 1133 passed |
| A2 | ProductCategories, StoreLanguages, Auth, Shipping, Seeders | 580 passed |
| A3 | Media, Localization, ShippingZones, ShippingRates, Roles, PaymentMethods, Components, SalesRegions, Settings, Authorization, Console, Translations, Notifications, Database, Actions, Providers, Navigation, Layout, Http, DashboardTest.php | 889 passed |
| B1 | Dashboard | 615 passed, 5 todo (pre-existing) |
| B2 | Models, Users | 456 passed |
| C1-C3 | Blog (3 file groups) | 420 + 436 + 338 passed |
| D1-D3 | Products (3 file groups) | 255 + 262 + 239 passed |
| E1-E3 | Invoices (3 file groups) | 328 + 311 + 273 passed, 2 skipped (opt-in PDF E2E, pre-existing) |
| F1-F4 | Orders (4 file groups) | 441 + 427 + 270 passed; F4 285 passed, **1 failed** |
| G1-G2 | Browser (2 file groups) | 209 + 132 passed, 3 skipped (GalleryTest, pre-existing) |

### Blocking

- **R-1 — Regression: the order detail returns 500 after a refused line-item action on a payable
  order.** `tests/Feature/Orders/ShowLineItemsTest.php` "a cleared quantity box renders a
  validation error instead of a 500 (typed-int unset trap)" fails deterministically (reproduced in
  isolation): `LogicException` "Load the invoice total aggregate ..." from
  `Order::needsInvoiceToMarkAsPaid()`, rendered by `resources/views/livewire/orders/show.blade.php`
  (dialog notice, `@if ($order->canMarkAsPaid() && $order->needsInvoiceToMarkAsPaid())`).
  Root cause: `AddOrderItem` calls `$order->refresh()` on the instance it receives, which is
  `Show`'s memoised `order` computed; `refresh()` replaces the attributes and drops
  `invoices_sum_total`. The action then throws a `ValidationException`, `Show::addLineItem()` does
  not catch it (so `refreshOrderState()` never runs), and the re-render evaluates the predicate on
  a pending order with debt, so it throws. `UpdateOrderItemQuantity` and `RemoveOrderItem` also
  `refresh()` the caller's instance, so their refusal paths are very likely affected in the same way.
  Fix (Phase 3): make the detail's predicate reads independent of the memoised instance's attribute
  set — e.g. `Show` exposes a computed that loads the aggregate when it is missing
  (`loadSum('invoices', 'total')` only if `invoices_sum_total` is absent) and both `canMarkPaid` and
  the view's issue notice read it, instead of calling `needsInvoiceToMarkAsPaid()` on `$order`
  directly. Keep the `LogicException` in the model (N-5). Add regression tests: on a pending
  order with debt, a refused `addLineItem`, `updateLineItemQuantity` and `removeLineItem` (and a
  refused refund, if reachable) re-render the detail without an exception.
- **R-2 — Owner approval of the existing-test changes is not recorded.** "Existing tests to
  change" requires it and the DoD item "Owner approval for the existing-test changes recorded in
  this file" is open; no approval record exists in this file or in the commit messages. The diff
  rewrites in place, and deletes no file, in exactly the listed files (`MarkOrderAsPaidTest` 21
  tests rewritten, `MarkOrderAsPaidConcurrencyTest` 5, `MarkOrderAsPaidAuthorizationTest` 3,
  `ShowMarkAsPaidTest` 3, `IndexMarkAsPaidTest`, `MarkOrderAsPaidRefusalLoggingTest`,
  `MarkOrderAsPaidRefundInteractionTest`, `OrdersLangParityTest`, `PartiallyPaidMatrixTest` 1
  each, `Datasets.php` 11 cells, the browser test). I found no unlisted test weakened. Record the owner's
  approval (date, scope) here before closing; if the owner never gave it, obtain it.

### Non-blocking

- N-13 T-11a deviation: the test pins the statement order (orders FOR UPDATE -> settings FOR
  SHARE + sequence FOR UPDATE -> invoices locking read; no settings/sequence lock in situation 3)
  and sequential numbering across two orders, but not the two-session interleaving with "no 1213"
  that T-11a describes; the file header explains why. Acceptable in my view (the statement order
  is the invariant that prevents the deadlock); record it as an accepted deviation.
- N-14 `resources/views/livewire/orders/show.blade.php` line 77: the Blade comment above the
  payment line still describes story 0085's `order_payments` line; update it to FD-10 (latest
  collected invoice, legacy fallback, partial copy).
- N-15 Docs layer (Phase 6) pending, as expected: dashboard definitions, orders API contract and
  lock order, authorization (`markPaid` = two permissions; `invoices.create` for the button when
  issuing), `order_payments` legacy note, custom-role release note.

### Verified

- FD-1..FD-15 against the code: signature unchanged; guards cancelled -> out_of_date ->
  refunded_blocked -> already_paid, pre-read and re-run on the locked row; `create` authorized
  before the transaction and re-authorized inside on a race; issue before the invoices locking
  read; collaborator `ValidationException`s rethrown on `payment_status` inside the closure; no
  `order_payments` write, no mail; S-3 empty-list refusal; returns `$order->refresh()`.
- `OrderPolicy::markPaid` = `orders.edit` AND `invoices.collect`; both callers' `canMarkPaid`
  follow FD-8 exactly; Index adds `withSum` to its existing query and rows carry `debt` /
  `needsInvoice`; both dialogs use `dialog_amount_due` + `debt()`, `dialog_body_collect`, and
  the notice only when an invoice is needed; FD-15 toasts in both callers.
- `Order::paymentLine()` (S-1 fix) null-safe; `GetSalesSeries` income = `SUM(collected_amount)`
  over non-cancelled orders, one aggregate; FD-14 keys added in en/es, `dialog_body` /
  `dialog_amount` removed with no remaining reference; `OrderFactory::paidViaInvoice()`.
- Tests: every Gherkin scenario and T-1..T-33 has a matching test (T-11a see N-13). Phase 2
  N-9..N-12 folded in; Phase 4 S-1/S-3 regression tests present and green.
- Conventions: explicit types, PHPDoc array shapes updated, class-based Livewire, no new public
  writable property.

**Verdict: REJECTED** — fix R-1 with regression tests and record R-2, then re-run the full suite.
Re-review is limited to the R-1 diff, the R-2 record and the full-suite counts.

### Phase 5 re-review (code-reviewer, 2026-11-30) — APPROVED, proceed to Phase 6

Scope: `git diff 19878860..9a5e7410` (`102dccf6` fix, `2a7b3a7f` tests, `9a5e7410` owner
decisions). Read-only; no code changed.

- **R-1 — resolved.** `Show::needsInvoiceToMarkAsPaid` (computed) loads the invoice-total
  aggregate only when the memoised order lacks it; `canMarkPaid` and the dialog's issue notice read
  it; `refreshOrderState()` unsets it; the model's `LogicException` (N-5) is kept. The previously
  failing `ShowLineItemsTest` case is green. In `ShowRefusedWriteRenderTest` only the refused-add
  test is a true regression test for R-1 (same arrangement as the failing case: `AddOrderItem`
  `refresh()`es the memoised order, then refuses, and `addLineItem()` does not catch it). The
  quantity, removal and refund tests pass with or without the fix (`saveQuantity()` /
  `removeLine()` already call `refreshOrderState()` on a refusal; `RecordRefund` refuses before
  touching the caller's instance), so they are regression guards only. My earlier "very likely
  affected" note on those two paths was wrong.
- **R-2, N-13 — closed** by the owner decisions recorded above.
- **N-14 — resolved** (the payment-line Blade comment now describes FD-10).
- Pint unscoped: passed, no file rewritten. Larastan level 7 (`--memory-limit=-1`): 0 errors.

Full suite at `9a5e7410`, unscoped, one pest process at a time on
`testing_0106a_mark_as_paid_invoice_shortcut_and_real_inc` (Orders re-split to include the new file):

| Chunk | Scope | Result |
| --- | --- | --- |
| A1 | Unit, Policies, Customers, InvoiceSettings | 1133 passed |
| A2 | ProductCategories, StoreLanguages, Auth, Shipping, Seeders | 580 passed |
| A3 | the 19 remaining small Feature folders + DashboardTest.php | 889 passed |
| B1 | Dashboard | 615 passed, 5 todo (pre-existing) |
| B2 | Models, Users | 456 passed |
| C1-C3 | Blog | 420 + 436 + 338 passed |
| D1-D3 | Products | 255 + 262 + 239 passed |
| E1-E3 | Invoices | 328 + 311 + 273 passed, 2 skipped (opt-in PDF E2E, pre-existing) |
| F1-F4 | Orders | 406 + 405 + 333 + 284 passed |
| G1-G2 | Browser | 209 + 132 passed, 3 skipped (GalleryTest, pre-existing) |

No failure. **Verdict: APPROVED** — proceed to Phase 6 (docs-keeper: the N-15 items).

## Phase 4 security audit (appsec-auditor, 2026-11-30) — REJECTED, return to Phase 3

Scope: `git diff 319e8808 07774d63` (production) and `01d21b4a` (tests). Read-only review; no
code changed.

### Blocking

- **S-1 — Medium — Error handling / availability (CWE-755).** `resources/views/livewire/orders/show.blade.php`
  payment line: `\App\Enums\OrderPaymentType::from((string) $collectedInvoice->collection_type)`.
  `invoices.collection_type` is nullable and is legitimately NULL on carried-over collections: the
  0106 backfill (`2026_11_21_215305_add_collected_amount_to_orders_table.php`, legacy paid order with
  no `order_payments` row) and `CreateStandardInvoice::legacyCollection()` (`$payment?->type->value`)
  both write `collected_at` with a NULL type — `LegacyInvoicingTest` and `CollectedAmountMigrationTest`
  assert exactly that. For such an order `from('')` throws `ValueError`, so the order detail page
  returns 500 for every legacy paid order invoiced without a payment row; the administrator also loses
  every write on that screen (refund, cancel, status, items). No test covers a collected invoice with a
  NULL type (T-9b uses factory `collected()`, which always sets Transfer).
  **Recommendation:** resolve the type null-safely (`OrderPaymentType::tryFrom((string) $collectedInvoice->collection_type)?->label()`),
  and when it is null render a type-less line — new `info*_untyped` keys, or the invoice's
  collection payment method name as the `:type` — copy choice for the product owner
  (recommended: fall back to the payment method name, no new keys). Add a Feature test: a
  carried-over invoice with `collection_type = null` renders the detail page and its payment line.
  Prefer moving the resolution out of `@php` in the view into a Show computed/`Order` helper so it is
  testable and typed.

### Non-blocking

- **S-2 — Low — Concurrency fragility (CWE-367).** `MarkOrderAsPaid` decides "must issue" with a
  plain `ComputeOrderInvoiceBalance($locked)` read. It is correct today only because that SELECT is
  the transaction's first consistent read and runs after the `orders` lock (every invoice writer
  locks the order first), and because `CreateStandardInvoice` re-checks the cap under its own locking
  read. A future non-locking read added before it in the transaction, or a caller wrapping the action
  in an outer transaction, would freeze an older snapshot. Recommendation: pass `locking: true`
  (cheap, already under the order lock and consistent with the documented lock order orders →
  invoices), or document the invariant in the PHPDoc.
- **S-3 — Low — Business logic.** If inside the lock nothing is uninvoiced and no live uncollected
  standard invoice exists (only reachable with a drifted `collected_amount`), the action calls
  `ApplyInvoiceCollection` with an empty list, writes nothing beyond the sync and the callers show a
  success ("settled") toast. Recommendation: refuse with `already_paid` when `$invoices === []` after
  the issuing step, so a success toast always means a collection happened.
- **S-4 — Informational — Scalability.** `Orders\Index::orders()` is unpaginated and now adds a
  `withSum` and per-row `markPaid` Gate checks (pre-existing shape). No action for this story.

### Verified (no issue)

- Authorization order: `markPaid` (now `orders.edit` AND `invoices.collect`) through
  `LogRefusedPrivilegedAttempt` before any read of state; `invoices.create` authorized before any lock
  when the pre-read needs it, and re-authorized inside the transaction when the locked re-check needs
  it but the pre-read did not (TOCTOU closed; refusal rolls everything back, the log is `Log::warning`
  so it survives the rollback). Unauthenticated actor refused. Super Admin via `Gate::before` only.
- State guards re-run on the locked row; state refusals bind every actor and are unlogged by design.
  Collaborator `ValidationException`s are rethrown inside the closure on `payment_status` (full
  rollback, nested `IssueInvoiceForOrder` savepoint included); messages are lang strings only.
- Lock order orders → sequence/settings → invoices matches `CollectInvoice`/`IssueInvoice`; no
  inverted pair found, so no new deadlock path. `ApplyInvoiceCollection` rejects foreign invoices.
- Livewire: `Index::$confirmingPaidOrderId` and `Show::$orderId` are `#[Locked]`; the order is re-loaded
  server-side and the payment method/type are server-resolved; no new public writable property; the
  row arrays expose only fields the viewer already sees (`debt`, `needsInvoice`). No IDOR: the
  permission model is flat and the action authorizes on every call.
- Output: dialog body, payment line (collector name), toasts — all escaped (`{{ }}` / Flux toast
  text); translator replacements are server values (order number, lang labels).
- `GetSalesSeries`: the raw expression interpolates only `OrderStatus::Cancelled->value` and the
  closed-enum date format; no input reaches SQL; authorization unchanged.
- `OrderFactory::paidViaInvoice()` is test-only.

**Verdict: REJECTED** — fix S-1 (with its regression test) in Phase 3; S-2/S-3 recommended in the
same pass. Re-audit is limited to the S-1..S-3 diff.

### Phase 4 re-audit (appsec-auditor, 2026-11-30) — APPROVED, proceed to Phase 5

Scope: `git diff 01d21b4a aca7f791` (production) plus the matching tests in `c7ef7cf0`, and only
the changes for S-1..S-3. Read-only; no tests run.

- **S-1 — resolved.** `Order::paymentLine()` replaces the view's `@php` block. It resolves the type
  with `OrderPaymentType::tryFrom(...)?->label()`, then the collection payment method's enum
  label (`PaymentMethod::code` cast to `PaymentMethodCode`), then `''`. It never throws on a NULL
  or unknown `collection_type`. `collected_at` cannot be null on this path: `latestCollectedInvoice`
  filters `whereNotNull('collected_at')` and casts it to a datetime. `Show::order()` eager-loads
  `latestCollectedInvoice.collectionPaymentMethod`, so there is no N+1. The collector name still
  goes out through the translator into `{{ }}`, so it stays escaped. The regression test
  (`ShowMarkAsPaidDialogTest`, carried-over invoice with `collection_type = null`) asserts the page
  renders and shows the method-label fallback.
- **S-2 — accepted alternative.** I agree with the stated reason. A locking read of `invoices`
  before `CreateStandardInvoice` takes the global sequence lock would take invoice and gap locks
  before the sequence lock, against the documented order (orders, then sequence/settings, then
  invoices). The plain read is safe as long as three things hold, and the docblock now pins all
  three as an invariant:
  - it is the transaction's first consistent read;
  - every invoice writer locks `orders` first;
  - the cap is re-checked under `CreateStandardInvoice`'s own locking read.

  The worst case if the invariant drifts is a refused or rolled-back run, not a wrong write.
  Residual, informational: the invariant is enforced by the docblock only. If a caller ever wraps
  the action in an outer transaction, add a guard such as `DB::transactionLevel() === 0` at entry.
- **S-3 — resolved.** An empty locked list of live uncollected standard invoices, checked after the
  issuing step, now throws `already_paid` inside the `try`. It is rethrown on `payment_status`
  with the same message, and the transaction rolls back. The new test
  (`MarkOrderAsPaidInvoiceShortcutTest`) reaches this exact branch: the helper leaves
  `collected_amount` at 0.00, so the advisory guard passes and the locked check refuses. It also
  asserts the order snapshot does not change.
- No new attack surface: no new public Livewire property or method, no client input, no new SQL.

**Verdict: APPROVED** — no open blocking or Low finding; S-4 stays informational.

## Phase 2 second re-review (code-reviewer, 2026-11-22) — APPROVED, proceed to Phase 3

Verified against the code at `bf65581f` (worktree). Binding owner decisions Q-P2-1 (a),
Q-P2-2 (b), Q-P2-3 (a), Q-P2-4 (a), Q-P2-5 (b) and Q-0106a-2 (a) were not re-opened.

Resolved:
- **B-3** Situation 10 now ends in the derived refund state, which matches the real derivation:
  `CreateStandardInvoice` issues a concept line whenever `refunded_amount > 0`;
  `ApplyInvoiceCollection` ends with `SyncOrderCollection`, and `ResolveOrderPaymentStatus`
  rules 1-2 return `Refunded` (`EveryLineFullyRefunded`) / `PartiallyRefunded` before the `Paid`
  rule once the order has invoices. The Gherkin numbers hold (`billableAmount()` = 1000.00 -
  100.00 = 900.00). FD-8 drops the refunds condition, T-9 lists situation 10 as true, FD-15
  derives the toast from the returned status (`orders.payment_statuses.partially_refunded` /
  `refunded` exist).
- **B-4** The 11-cell list in FD-2 is exact against `mark_as_paid_state_grid`
  (`tests/Feature/Orders/Datasets.php` lines 40-61): 3 cancelled cells (`paid`, `partially
  refunded`, `refunded` x `cancelled`) and 8 non-cancelled refund-state cells move; the remaining
  nine (4 `marked`, `pending payment / cancelled`, 4 `paid` non-cancelled `already_paid`) keep
  their outcome under the new precedence. The header comment and the new slice are listed.
- **FD-5** guards the **stored** status, coherent with Q-P2-5 (b) (situation 10 is
  `PendingPayment` and passes; afterwards it is in a refund state and is refused).
- **N-5** FD-2 step 2 loads the aggregate itself; FD-8 states null = 0.00 and `LogicException`
  when absent, and that the returned refreshed instance carries no aggregate; T-9e pins it.
  `needsInvoiceToMarkAsPaid()` matches `ComputeOrderInvoiceBalance`'s `uninvoiced` (both sum
  every invoice's signed `total`).
- **N-6** T-6 matches the existing test's patterns (`MarkOrderAsPaidTest` line 448); after the
  rework no file under `app/` matches them (`SyncOrderCollection` writes a variable,
  `ResolveOrderPaymentStatus` only returns the case).
- **N-7** FD-10 names `info_partial` / `info_partial_by`; `Invoice::collectedBy()` exists for the
  collector; the extra read is on `invoices`, not `orders`, so `ShowRenderingTest`'s order-read
  budget is unaffected.
- **N-8** FD-11 states the intended differences; T-17 makes the fully refunded legacy row
  cancelled and adds the non-cancelled `Refunded` situation-10 row; T-18 excludes that shape.
- **FD-2 step 3** keeps the documented lock order (plain balance read under the order lock, then
  `IssueInvoiceForOrder` -> settings/sequence -> invoices locking read, then the collection
  lock). Nothing elsewhere in the file contradicts it.

INVEST: Independent, Negotiable, Valuable, Estimable, Small (one story by owner decision
Q-P2-3 (a)) and Testable pass. Gherkin: every scenario opens with a named role and has a single
`When`.

Non-blocking (fold in at the start of Phase 3; none changes a decision):
- N-9 `tests/Feature/Orders/MarkOrderAsPaidRefundInteractionTest.php` line 74 ("mark, then fully
  refund (which auto-cancels), then mark again is refused as already paid") expects
  `already_paid` on a cancelled `Refunded` order; under FD-2's cancelled-first precedence it
  becomes `cancelled_blocked`. The file is listed, but its note says only "refund states refused,
  FD-5"; name this test's message change there so the owner's approval is explicit. Likewise
  `MarkOrderAsPaidTest` line 358 (D-6 anomaly) changes its expected end status from `Paid` to the
  derived refund state (T-5) — say so in its note.
- N-10 FD-14 adds `orders.payment.out_of_date` without proposed copy (en/es); add it with the
  other FD-14 strings.
- N-11 T-17 "pending with a collected 600 of 1000" next to "partially paid 600": say whether
  "pending" is the fulfilment status (payment `PartiallyPaid`) or a factory-built
  `PendingPayment` with a collected invoice, so the row is not read as a duplicate.
- N-12 Implementation note for Phase 3: every success-path test of situations 1, 2 and 10
  (including the `markable` cells of the grid, `IndexMarkAsPaidTest`, `ShowMarkAsPaidTest` and
  the browser test) now issues an invoice, so its arrangement needs complete issuer settings and
  an actor with `invoices.collect` + `invoices.create`; these files are already in the
  existing-test list.

Owner questions: none new.

## Phase 2 re-review (code-reviewer, 2026-11-22) — REJECTED, return to product-owner

> **Addressed 2026-11-22 (product-owner second rewrite; kept as history).** B-3 + Q-P2-5 (b) ->
> owner decisions, FD-3 situation-10 row, FD-5 (stored-state guard), FD-8 (`canMarkAsPaid()`
> without a refunds condition), FD-15 (state-aware toast, `settled` key), T-5, T-9, T-9a, new
> scenario; B-4 -> FD-2 precedence note with the eleven moving cells, `Datasets.php` in the
> existing-test list, T-23; N-5 -> FD-2 step 2, FD-8, T-9e; N-6 -> T-6; N-7 -> FD-10
> (`info_partial` / `info_partial_by`), T-9b; N-8 -> FD-11 intended differences, T-17, T-18.

Verified against the code at `bf65581f` (worktree). Resolved: **B-1** (FD-2 step 3 now issues
before any locking read of `invoices`; `IssueInvoiceForOrder` locks the order then calls
`CreateStandardInvoice`, which takes settings/sequence before its invoices read; the plain
`ComputeOrderInvoiceBalance($order)` read under the order lock is sound; T-11a pins it).
**B-2** (`PartiallyPaidMatrixTest` line 106 and `OrdersLangParityTest` lines 65-66/97 listed).
**N-1** (FD-4 re-keying inside the closure; `IssueInvoiceForOrder` already turns a 1062 into a
`number` error after its savepoint rollback). **N-2** (`nothing_outstanding` dropped). **N-3**
(FD-8 expression keeps `Gate::allows('markPaid')`). **N-4** (confirmed in
`IssueInvoiceForOrder`/`SyncOrderCollection`). FD-14's claim holds: `payment.dialog_body` /
`dialog_amount` are referenced only by the two views, `IndexMarkAsPaidTest`,
`ShowMarkAsPaidTest` and `OrdersLangParityTest`. FD-8's aggregate fits the pinned budgets: a
`withSum` subselect keeps `IndexRenderingTest` (`from orders order by` = 1),
`IndexMarkAsPaidTest` (dialog adds one `from orders` query) and `ShowRenderingTest`
(`from orders where` <= 2) green. Architecture tests already allow `MarkOrderAsPaid` to reference
`IssueInvoiceForOrder`. Gherkin: every scenario opens with a named role and has one `When`.
INVEST passes except where B-3/B-4 make the story not yet Testable as written.

Blocking:
- **B-3 Situation 10 cannot end `Paid`.** FD-3 row 1 ("concept line when the order has refunds")
  and T-5 promise `Paid` for a pending order with `refunded_amount > 0`, and T-9/T-9a show the
  button for it. But the shortcut ends with `SyncOrderCollection`, whose
  `ResolveOrderPaymentStatus` rules 1-2 return `Refunded`/`PartiallyRefunded` whenever
  `refunded_amount > 0`, before the `Paid` rule. T-5 would be red against the real derivation, and
  FD-5's own rationale ("the shortcut's promise is the order ends Paid") applies here too. See
  Q-P2-5. Also make T-9 state `canMarkAsPaid()` for situation 10 (today it is listed in neither
  the true nor the false set).
- **B-4 Refusal precedence change unstated, and the shared dataset is unlisted.** Today
  `MarkOrderAsPaid` checks `already_paid` before `cancelled_blocked`, and
  `tests/Feature/Orders/Datasets.php` (`mark_as_paid_state_grid`, used by `MarkOrderAsPaidTest`
  lines 117 and 172) pins that ("already-paid is checked BEFORE cancelled": `paid / cancelled`,
  `refunded / cancelled` expect `already_paid`; non-cancelled `partially refunded` / `refunded`
  cells expect `already_paid`). FD-2 step 2 checks cancelled first and adds `refunded_blocked`,
  so several cells change message. Either keep today's precedence or state the change as a
  decision; in both cases add `tests/Feature/Orders/Datasets.php` to "Existing tests to change"
  (the owner's approval covers listed files only). Recommended: keep FD-2's order (cancelled ->
  out of date -> refund state -> already paid), state it as an intended change of 0084's
  precedence in FD-2, and list the dataset with the cells that move.

Non-blocking clarifications (fix in the same rewrite):
- N-5 FD-8 aggregate when absent. `Orders\Index::markAsPaid()` passes `Order::query()->find()`,
  which has no invoice-total aggregate, and the action's pre-read (FD-2 step 2) uses
  `needsInvoiceToMarkAsPaid()`. A missing aggregate read as null/0 would make a fully invoiced
  order "need an invoice" and wrongly refuse edit + collect in situations 3/4. State that the
  action loads it itself (`loadSum('invoices', 'total')`) before the pre-read, that a null sum
  (no invoices) is 0.00, and that the predicate throws a `LogicException` when the aggregate was
  not loaded (no silent default).
- N-6 T-6 wording. "Only `SyncOrderCollection` (and `RecordRefund`) writes `payment_status`" is
  false today: `CreateOrder` writes `PendingPayment` on insert, and the action's own
  `ValidationException::withMessages(['payment_status' => ...])` matches the existing pattern.
  Scope it to "no code writes `PaymentStatus::Paid` and none creates `order_payments` rows"
  (the current test's patterns minus `MarkOrderAsPaid`), or to updates of an existing order.
- N-7 Payment line copy for partial collections. FD-10 reads `latestCollectedInvoice()`, which
  also exists on a `PartiallyPaid` order, but `orders.payment.info` / `info_by` say "Paid on
  ...". Say whether the line shows only when the order is `Paid`/refund state, or name new copy
  for a partial collection.
- N-8 FD-11 legacy equivalence. Old income excluded a non-cancelled `Refunded` order; new income
  counts its backfilled `collected_amount` (`GREATEST(total - refunded_amount, 0)`). Production
  auto-cancels fully refunded orders, but factories can build that shape. Say in T-17 whether the
  "legacy refunded 600" row is cancelled and what it contributes, and exclude non-cancelled
  `Refunded` from T-18's generator (or document the delta in FD-11).

Questions for the owner (recommended option first):
- Q-P2-5 Pending order with refunds recorded (situation 10, a legacy anomaly; `RecordRefund`
  refuses pending orders today): (a) refuse it like FD-5 (`refunded_blocked`), and
  `canMarkAsPaid()` also requires `refunded_amount` = 0.00, so no button _(recommended: keeps the
  "ends Paid" promise and one rule for every refund case)_; (b) allow it: issue and collect, and
  the order ends in the derived refund state, with a success message that does not say "Paid".

## Phase 2 review (code-reviewer, 2026-11-22) — REJECTED, return to product-owner

> **Addressed 2026-11-22 (product-owner rewrite; kept as history).** B-1 -> FD-2 step 3 and
> T-11a; B-2 -> existing-test list (`PartiallyPaidMatrixTest`, `OrdersLangParityTest`), T-32,
> T-33; N-1 -> FD-4 and T-10; N-2 -> FD-14 (`payment.nothing_outstanding` dropped); N-3 -> FD-8;
> N-4 -> verified facts and the resolved technical question; Q-P2-1 (a) -> FD-13, T-9c, two
> scenarios; Q-P2-2 (b) -> FD-8, T-9a, T-25, the visibility scenario outline; Q-P2-3 (a) -> one
> story. Follow-up Q-P2-4 (list dialog) decided (a) -> FD-13, FD-14, T-9d, list-dialog scenario.

Verified against the code at `bf65581f`: `MarkOrderAsPaid` signature, compare-and-set and
`order_payments` insert; both callers (bank transfer + `Transfer`, `errors()->first()` /
`firstMessage()`); `canMarkPaid` = `isAwaitingPayment() && Gate::allows('markPaid')`; the payment
line reads `$order->payment`; `GetSalesSeries` income expression, cancelled exclusion and
`created_at` bucketing; 0106's `collected_amount`, `ApplyInvoiceCollection(Order, list<Invoice>,
PaymentMethod, OrderPaymentType, User)`, `SyncOrderCollection`, `latestCollectedInvoice()`,
`debt()`, `isAwaitingPayment()`; `OrderPolicy::markPaid` = `orders.edit` only; the architecture
tests already allow `MarkOrderAsPaid` to reference `IssueInvoiceForOrder` and
`CreateStandardInvoice`. Gherkin: every scenario opens with a named role and has one `When`.
INVEST: Independent (upstreams are done), Negotiable, Valuable, Estimable and Testable pass;
Small is borderline (see Q-P2-3).

Blocking:
- **B-1 Lock order contradicts the documented issuing lock order.** FD-2 step (3) locks the live
  invoices (`orderBy('id')->lockForUpdate()`) and only then calls `IssueInvoiceForOrder`. The
  documented order (epic-6 digest 0101a FD-3 / 0101b F-1, `CreateStandardInvoice` docblock) is
  order `FOR UPDATE` -> settings `FOR SHARE` + sequence `FOR UPDATE` -> locking read of the
  invoices; taking the invoices' next-key/gap lock before the sequence lock is the known
  gap-lock/insert-intention deadlock between two issuers. Rewrite step (3) so that, when issuing
  is needed, the issue (`IssueInvoiceForOrder`, which takes the sequence lock before its own
  invoice read) happens **before** any locking read of the order's invoices, and the
  `orderBy('id')->lockForUpdate()` of the live uncollected invoices for collection comes after it;
  decide "must issue" with a plain `ComputeOrderInvoiceBalance($order)` read under the order lock
  (every invoice writer takes the order lock first). Add a T-11/T-12 style test of the shortcut
  issuing concurrently with an issuer for a different uninvoiced order (no 1213).
- **B-2 Existing-test list incomplete.** `tests/Feature/Orders/PartiallyPaidMatrixTest.php`
  ("MarkOrderAsPaid still refuses a partially paid order; story 0106a changes this (T-32)") must be
  rewritten by this story but is missing from "Existing tests to change"; the owner's approval
  covers only the listed files. Also list `OrdersLangParityTest.php` (new `payment.*` keys).

Non-blocking clarifications (fix in the same rewrite):
- N-1 Collaborator refusals are keyed `issuer`, `number`, `invoice`, `amount` (messages in
  `invoices.errors.*`), but FD-2/T-10 promise `payment_status` with `orders.payment.*`. State that
  `MarkOrderAsPaid` re-keys any inner `ValidationException` to `payment_status`, keeping the
  original message, and rethrows inside the transaction so everything rolls back.
- N-2 FD-2 refuses debt 0.00 with `already_paid`, yet `payment.nothing_outstanding` is added and
  never assigned. Either name the situation that uses it or drop the key.
- N-3 FD-8: say explicitly that callers become `canMarkAsPaid() && Gate::allows('markPaid', ...)`
  (the gate check stays).
- N-4 Open technical question resolved: `IssueInvoiceForOrder` opens a nested
  `DB::transaction` (savepoint) and re-locks the order (same transaction, reentrant);
  `CreateStandardInvoice` needs `transactionLevel() >= 1`, so it runs inside the outer transaction.

Questions for the owner (recommended option first):
- Q-P2-1 The confirm dialog shows `$order->total` as "Amount received", and its body says it only
  "records ... paid by bank transfer". For a partly collected order that is wrong. (a) Show
  `debt()` and mention invoice issuing in this story (copy + one view line) _(recommended)_;
  (b) defer to 0109b with an explicit note.
- Q-P2-2 Button visible for edit + collect without `invoices.create` on an uninvoiced order, then
  refused (T-25). (a) Accept, the refusal is logged _(recommended)_; (b) also hide it.
- Q-P2-3 Small: (a) keep one story, same release _(recommended, since the shortcut is what makes
  `collected_amount` move)_; (b) split the Real income part (FD-11, FD-12, T-17..T-22) into its
  own backend story.
