# [0107] Corrective invoice on refund and on cancellation (backend)

> **Status: New — Phase 2 approved; ready for Phase 3 (2026-11-30; Q-0107-7 and Q-0107-8
> decided by the owner on 2026-11-30).** Epic 6 — Invoicing (ad-hoc; requested by the
> owner on 2026-11-14, not yet in docs/PRD). Blocked on
> [0101b](0101b-issue-standard-invoice-backend.md) (invoices, lines, `voided_at`, `reason`,
> `corrects_invoice_id`), [0101a](0101a-invoice-numbering-sequences-backend.md) (corrective
> series), [0106](0106-invoice-collection-order-debt-partially-paid-backend.md)
> (`collected_amount`, `SyncOrderCollection`, `PartiallyPaid`) and
> [0106a](0106a-mark-as-paid-invoice-shortcut-and-real-income-backend.md) ("Mark as paid"
> through invoices, Real income = `SUM(collected_amount)`, plain-read-then-lock pattern), all in
> `done/`. Dependents:
> [0108](0108-regenerate-invoices-after-order-edit-backend.md) (reuses `CreateCorrectiveInvoice`
> and `VoidLiveInvoices`), [0109a](../in-progress/0109a-orders-list-invoice-send-ui.md) (the describer reads the
> refund and cancel rules), [0109c](../0109c-order-detail-regenerate-and-refund-limit-ui.md) (refund
> limit). Related: [0109b](../0109b-order-detail-invoices-panel-ui.md) shows the cancel rules through
> 0109a's describer (not a direct dependency).

## Description
Refunds and cancellations now produce corrective invoices in their own numbering series, each
naming the invoice it corrects. A refund issues correctives against the order's collected
invoices, never more than what was collected; a refund that leaves the order fully refunded also
voids its uncollected invoices. Cancelling an order voids every live invoice with a corrective
and is refused while any invoice is collected. This story also opens refunds to "Partially paid"
orders and cancellation to "Partially refunded" orders with nothing collected.

Request item served (owner, 2026-11-14, translated):
> 3. A return or refund produces a corrective invoice ("factura rectificativa") with its own
> numbering, different from the invoice numbering, which states the invoice it belongs to.

Binding owner decisions:
- U-9 (owner decision, 2026-11-15): "Cancelling an order with live invoices issues one corrective
  invoice per live invoice. The cancellation is refused when any live invoice is collected: the
  manager records the refund first."
- U-11 (owner decision, 2026-11-15): "A 'Partially paid' order CAN be refunded, capped at its net
  collected amount."
- U-12 (owner decision, 2026-11-15): "A 'Partially refunded' order CAN be cancelled once nothing
  collected remains; that cancellation corrects its uncollected live invoices. A bounded exception
  to the existing 'never cancel while Partially refunded' rule." The PRD 3.2 criterion is amended
  by the docs sync.
- Accepted defaults (owner, 2026-11-15; overturnable, recorded below): correctives are allocated
  newest collected invoice first (Q-0107-1 (a)); a refund on an order without invoices gets no
  corrective (Q-0107-2 (a)); refund correctives are tax-exclusive (Q-0107-5 (a)).

## Type
backend | includes database-expert: yes

## Verified facts that shaped the story
- `RecordRefund` (`orders.refund`) refunds units: each `refunds` row has `quantity` and `amount` =
  quantity x `unit_price` (tax-exclusive, merchandise only). Today's sequence (re-checked
  2026-11-30 at `80623ee8`): one `DB::transaction` -> `orders` row `FOR UPDATE` -> **plain**
  (non-locking) read of the order items -> state, ownership and per-line unit guards on that
  plain read -> `assertStockReturnsAllowed` -> optional `AdjustOrderStock` (locks products, then
  variants) -> `order_items` `FOR UPDATE` (`orderBy('id')`) and the step-7b re-verification
  against the plain read (`LogicException` on a mismatch) -> refund rows, line counters,
  `refunded_amount` increment, derived `Refunded` / `PartiallyRefunded` -> commit -> after commit
  `OrderFullyRefunded` when every line is fully refunded; the listener runs
  `AutoCancelFullyRefundedOrder`, which bypasses `CancelOrder`. Its refusals are validation errors
  on `items` (`orders.refunds.*`). It does not call `SyncOrderCollection` today.
- `invoices` stores `subtotal` (the base), `shipping_amount`, `tax_amount` and `total`; a partial
  invoice splits its amount **proportionally** into base, tax and shipping (`SplitInvoiceAmount`),
  so every partial invoice of a taxed or shipped order carries a share of the goods' base.
- `AllocateInvoiceNumber::lock(list<InvoiceType> $series, CarbonInterface $at)` takes settings
  `FOR SHARE` and the sequence rows `FOR UPDATE`; `__invoke()` refuses on `invoice` (clock skew,
  `invoice-settings.numbering.clock_skew`) and `number` (overflow,
  `invoice-settings.numbering.overflow`). A number collision is a `QueryException` that only
  `IssueInvoiceForOrder` translates (to `number`, `invoices.errors.number_collision`), by catching
  it **outside** its `DB::transaction`.
- `CollectInvoice` and `UndoInvoiceCollection` refuse a voided invoice
  (`invoices.errors.collect_voided`).
- `CancelOrder(Order, bool $adjustStock = false)` authorizes `cancel` (`orders.edit` and
  `orders.refund`), locks the order, refuses `Cancelled` and blocked states (Shipped, Delivered,
  PartiallyRefunded), optionally returns stock through `AdjustOrderStock` before locking the
  lines, then writes `Cancelled`.
- `Order::isRefundable()` = `Paid` or `PartiallyRefunded`; `isManuallyCancellable()` blocks
  Shipped, Delivered and PartiallyRefunded.
- 0101b: `invoices` with `voided_at`, `reason` (`InvoiceCorrectionReason`), `corrects_invoice_id`,
  look and identity snapshots, signed money, only `UNIQUE(number)`; `invoice_lines` with `kind`,
  `order_item_id`. 0106: correctives are collected exactly when the invoice they correct is;
  `SyncOrderCollection` recomputes `collected_amount` and the payment status (refund states win).

## Column added
`invoice_lines.refund_id` char(36) null, FK `refunds.id` `restrictOnDelete()`, after
`order_item_id`, non-unique FK index (one refund row can be settled on two invoices). Null on
voiding lines. `down()`: drop the FK, then the column. Nothing else in the schema changes
(`reason` and `voided_at` exist since 0101b).

## Decisions
- **FD-1 Collaborators.** `CreateCorrectiveInvoice` (one corrective against one locked live
  standard invoice, amount <= its remaining), `IssueRefundCorrectives` (refund allocation),
  `VoidLiveInvoices` (one full-remaining corrective per live invoice), `AllocateRefundToInvoices`
  (pure). All transaction-bound and ungated; 0108 reuses `VoidLiveInvoices` unchanged.
  **Transaction and numbering contract (C-1, 0101a note I1):** the three writers throw a
  `LogicException` outside a transaction and **never open their own `DB::transaction`**. Their
  precondition is that the caller, in the **same transaction closure**, has locked the order and
  then called `AllocateInvoiceNumber::lock([InvoiceType::Corrective], $at)` once; the writers then
  take the locking read of the order's invoices (`orderBy('id')->lockForUpdate()`) and
  `CreateCorrectiveInvoice` calls `AllocateInvoiceNumber::__invoke(InvoiceType::Corrective, $at)`
  at that same nesting level. `$at = now()` is taken once, right after the order lock, and passed
  down (used for allocation and `issued_at`).
- **FD-2 Identity and look copied (QA G-3).** A corrective copies the issuer and recipient
  snapshots and the look (template, colours, logo) of the invoice it corrects; only its number
  comes from the current corrective format (0101a). Signed negative money, `corrects_invoice_id`,
  `reason`. It never checks issuer completeness, so a refund or cancellation is never blocked by
  settings.
- **FD-3 Voiding.** `voided_at` is set on the corrected invoice whenever its remaining **total**
  (base + tax + shipping, net of its correctives) reaches 0.00, by any corrective. Because refund
  correctives are base-only (FD-4) and capped by the remaining base (FD-6), a refund voids an
  invoice only when that invoice has no tax and no shipping left; `VoidLiveInvoices` always voids.
- **FD-3b A collected invoice voided by a refund keeps its collection (C-4; Q-0107-7 (a), owner
  decision 2026-11-30).** When a refund corrective brings a **collected**
  invoice to 0.00 remaining, `voided_at` is set and its five collection columns are **kept**; the
  corrective is collected by derivation, so the chain nets to 0.00 collected and
  `SyncOrderCollection` is unaffected by the choice. Afterwards `UndoInvoiceCollection` and
  `CollectInvoice` refuse it (`invoices.errors.collect_voided`), which is correct: the money was
  collected and then refunded, and undoing that collection would erase a real receipt. This is an
  explicit, bounded exception to the 0106 forward note in the epic-6 digest ("a voided invoice must
  not stay collected ... clear its collection (or refuse)"): it applies only to an invoice voided
  by a **refund** corrective. Every other voiding path in this story touches only uncollected
  invoices (cancellation is refused while any invoice is collected, U-9; the full-refund voiding
  is `onlyUncollected`), so the note still holds for them and for 0108.
- **FD-4 Refund correctives are tax-exclusive (C-15, QA G-1).** A refund corrective has base =
  minus the refund, tax 0.00, shipping 0.00, matching today's merchandise-only `refunds.amount` and
  `billable = total - refunded_amount`. **Consequence, stated plainly: a refund corrective carries
  no tax amount today**; on a taxed order the tax of refunded goods stays invoiced and collected.
  Making refunds tax-inclusive would redefine `refunds.amount`, `refunded_amount`, billable, the
  dashboard and the refund screen: a separate story (Q-0107-5).
- **FD-5 Refund lines.** If the corrected invoice is itemised and one corrective takes the whole
  refund, its lines are the refunded items with negative quantity, positive unit price and
  `refund_id`. Otherwise (concept-line invoice, or a spill over two invoices) one `adjustment`
  line per refund-row slice: quantity -1, unit price = slice, `refund_id`, description "Refund on
  order N".
- **FD-6 Allocation (U-11, C-3).** Candidates are the order's **collected** live standard
  invoices, newest first (`issued_at desc, id desc`); each corrective takes at most the invoice's
  **remaining base** (its `subtotal` plus the signed `subtotal` of its correctives) and spills to
  the next older one; one corrective per corrected invoice; the sum equals the refund exactly; no
  0.00 corrective. Because FD-7 caps the refund by the same remaining bases, the allocation never
  runs short. **Rule (C-3, Q-0107-8 (a), owner decision 2026-11-30): a refund
  corrective never takes an invoice's net base below 0.00**, so every chain keeps base, tax and
  shipping each >= 0.00 and a later `VoidLiveInvoices` corrective is never positive in any
  component. Uncollected live invoices are never touched by a partial refund (they keep their
  amounts, debt and uninvoiced). Refund correctives are collected by derivation, so collected
  falls by the refund and billable by the same amount: debt is unchanged.
- **FD-7 Refund cap from one place (C-3).** `Order::maxRefundableAmount(): string` =
  - for an order **with any invoice, live or voided**: the lower of the money value of its still-refundable units
    (sum over lines of outstanding units x unit price) and the sum of the **remaining base** of its
    collected live standard invoices;
    so an order whose only invoices were voided by a refund has a maximum of 0.00 (it never falls
    back to the legacy branch);
  - for an order **without** any invoice (legacy): the lower of its `collected_amount` and that units
    value (legacy collected equals billable, as today).

  For an invoiced order the remaining base of its collected invoices is never above its net
  collected amount, so this is U-11's "capped at its net collected amount" applied to the goods
  share of what was collected: on an untaxed order without shipping both are equal; on a taxed or
  shipped order the maximum is lower than `collected_amount` (example: an order of 1000.00 + 21 %
  tax = 1210.00 with one collected 605.00 invoice, split 500.00 base + 105.00 tax, can refund at
  most 500.00 of goods). `RecordRefund` computes it through the same method on the plain read
  (FD-9) and refuses a refund total above it with a validation error on the key **`items`**,
  message `orders.refunds.exceeds_collected` (proposed text: "Refunds are limited to the value of
  the goods collected so far (maximum :max)", `:max` formatted from the string per locale; final
  wording follows Q-0107-8 (a)). A screen that shows the maximum calls the same method, so what it
  shows is exactly what the action enforces. The existing per-line unit refusal keeps its message
  and runs first. On a partly paid order not every unit may be refundable until more is collected;
  that is intended. **Consequence:** while any goods sit on an uncollected invoice (or are still
  uninvoiced), every unit of the order cannot be refunded, so the full-refund voiding (FD-9) runs
  only when the uncollected invoices hold no base (for example an invoice issued later for extra
  shipping); see FD-13.
- **FD-8 Predicates (moved from 0106).** `isRefundable()` = `Paid`, `PartiallyRefunded` or
  `PartiallyPaid` (U-11). `isManuallyCancellable()` keeps the Shipped/Delivered block and lifts
  the `PartiallyRefunded` block when `collected_amount` is 0.00 (U-12); still false for
  `Refunded` and `Cancelled`.
- **FD-9 Refund sequence (C-1, C-2, C-5).** Built on today's sequence (Verified facts) and the
  documented "Invoicing lock order" (docs/api/orders.md); every new decision is taken on the
  **plain** read under the order lock (safe because every writer of an order's items, refunds and
  invoices locks the `orders` row first, and the read view starts after that lock is granted —
  the 0106a FD-2 pattern), so a refusal never moves stock. Authorization and payload validation
  unchanged -> `try` { `DB::transaction`:
  1. `orders` row `FOR UPDATE`; `$at = now()`.
  2. Plain read of the order items (as today) **and plain read of the order's invoices**.
  3. Existing guards on the plain read, in today's order and with today's messages (state guard
     now admitting `PartiallyPaid`, ownership, per-line unit cap), then `assertStockReturnsAllowed`
     (unchanged).
  4. New refusals, still on the plain read and before any stock moves: out-of-date refusal
     (`AssertInvoicesAreCurrent($lockedOrder, 'items')`, so the refund modal shows it), then the
     money cap (FD-7, through `Order::maxRefundableAmount()`).
  5. Optional `AdjustOrderStock` (products, then variants) as today.
  6. `order_items` `FOR UPDATE` and the step-7b re-verification, unchanged.
  7. Refund rows, line counters, `refunded_amount`, derived status write, as today.
  8. If the plain read (step 2) found **any live invoice**: `AllocateInvoiceNumber::lock(
     [InvoiceType::Corrective, InvoiceType::Standard], $at)` (settings `FOR SHARE` + both sequence rows
     `FOR UPDATE` in one `ORDER BY series` read, audit S-1) ->
     `IssueRefundCorrectives` (its locking read of the order's invoices comes here, after the
     sequence lock; it does not compare the plain-read candidates with the locked rows: the refund
     cap is re-enforced on the **locked** rows by `AllocateRefundToInvoices` and
     `CreateCorrectiveInvoice`, which throw a `LogicException` when the rows changed meanwhile —
     impossible under the order lock, audit S-2) -> if the order is now `Refunded`: `VoidLiveInvoices(order_cancelled,
     onlyUncollected: true)` in the same closure. Nothing else is locked after the invoices read.
     No live invoice on the plain read: no numbering lock, no invoice locking read **before the
     sync**, no corrective (Q-0107-2 (a)).
  9. `SyncOrderCollection` (unconditional; its own locking read of the order's invoices is the
     last locking statement, after the sequence lock when one was taken; with no sequence lock
     taken it cannot form the F-1 cycle).
  } -> commit -> `OrderFullyRefunded` after commit as today.

  **Errors (C-5, 0106a pattern):** inside the closure, a `ValidationException` raised by a
  collaborator (`AllocateInvoiceNumber`'s `invoice` clock-skew and `number` overflow refusals,
  `AssertInvoicesAreCurrent`) is re-thrown keyed **`items`** with the **original message**.
  Around the `DB::transaction` (outside it, after the rollback, as `IssueInvoiceForOrder` does), a
  `QueryException` that is a number collision on `invoices.number` is re-thrown as a
  `ValidationException` on `items` with `invoices.errors.number_collision`; any other
  `QueryException` is re-thrown unchanged. Reusing `IssueInvoiceForOrder`'s collision detection
  (moved to a shared place) is the implementer's choice. A failure anywhere rolls the whole refund
  back (stock included) and dispatches no event.

  `AutoCancelFullyRefundedOrder` and its listener are unchanged and issue nothing. The refund log
  line now includes the corrective numbers. **Consequence of the unconditional sync (C-6):** a
  refund of a legacy order (no invoices) now re-syncs its `collected_amount` to its billable
  (`total - refunded_amount`); today it stays stale at the pre-refund value, so the dashboard's
  Real income (0106a, `SUM(collected_amount)`) drops by the refund for those orders. Intended: it
  corrects an over-count.
- **FD-10 Cancel sequence (U-9, U-12, C-1, C-5).** Authorization unchanged -> `try` {
  `DB::transaction`:
  1. `orders` row `FOR UPDATE`; `$at = now()`.
  2. Existing guards (with the FD-8 predicate), unchanged order and messages.
  3. **Plain** read of the order's invoices; if any live standard invoice is collected: validation
     error on `status` with `orders.cancellation.collected_invoices` = "This order has collected
     invoices. Record a refund of the collected amount, or undo the collection if it was recorded
     by mistake." — before any stock movement, nothing changes.
  4. Stock return when opted in (existing `AdjustOrderStock`: products, then variants).
  5. `order_items` lock and re-verification (existing).
  6. If the plain read found **any live invoice**: `AllocateInvoiceNumber::lock(
     [InvoiceType::Corrective, InvoiceType::Standard], $at)` -> `VoidLiveInvoices(order_cancelled, onlyUncollected:
     false)` (its locking read of the invoices comes here; it re-verifies that none is collected
     and throws a `LogicException` otherwise — impossible under the order lock; all uncollected,
     so correctives are born uncollected; each corrective takes the invoice's remaining base, tax
     and shipping exactly, all >= 0.00 by FD-6; itemised invoices mirrored line by line,
     concept-line invoices one line) -> clear `invoice_out_of_date_at` -> `SyncOrderCollection`.
     No live invoice on the plain read (legacy, or every invoice already voided): steps 6's
     numbering lock, voiding and sync are skipped, so the order behaves **exactly as today**
     (including never writing `payment_status`); a set `invoice_out_of_date_at` is still cleared.
  7. Status `Cancelled` (existing write).
  } -> commit. Errors re-keyed to **`status`** with the original message, and the number collision
  caught outside the transaction, exactly as in FD-9 (C-5). Afterwards, for an invoiced order,
  billable, net invoiced, collected, debt and uninvoiced are 0.00; `SyncOrderCollection` runs before
  the status write, so it resolves the payment status from the live rows: `PendingPayment` stays
  `PendingPayment`, a U-12 order stays `PartiallyRefunded` (the value is rewritten unchanged).
- **FD-11 Cancelling an out-of-date order is allowed (QA G-2).** Voiding every live invoice does
  not depend on the edited content, so `CancelOrder` does not require current invoices and clears
  the mark in the same transaction; regeneration first is not needed. This amends the 0108 list of
  actions blocked while out of date (cancellation removed).
- **FD-12 Actor (QA G-7).** `issued_by` of every corrective issued inside `RecordRefund` or
  `CancelOrder`, including the full-refund voiding, is the acting user.
- **FD-13 Consequences stated.** A `Paid` order with invoices can no longer be cancelled manually
  (refund first); a legacy `Paid` order without invoices still can. A fully refunded order keeps
  the shipping/tax share of its collected invoices billed and collected and is auto-cancelled with
  debt 0.00. With tax-exclusive refunds, the U-12 exception (collected 0.00) is reachable mainly on
  orders without tax or shipping; nobody should expect the Cancel button on a taxed order whose
  merchandise was refunded.
  - With the FD-7 base cap, an order whose goods are partly on an **uncollected** invoice (or
    still uninvoiced) cannot have every unit refunded until that invoice is collected; the
    "full refund voids the uncollected invoices" path is reached only when the uncollected
    invoices hold no base. Settling returned-but-unpaid goods against an uncollected invoice would
    need U-11 reopened and is not proposed here.
  - (C-8) After a refund on a `PartiallyPaid` order (T-2) the order is `PartiallyRefunded`
    (refund states win in `ResolveOrderPaymentStatus`), so "Mark as paid" refuses it
    (`orders.payment.refunded_blocked`, 0106a FD-4) and the remaining debt is settled invoice by
    invoice through `CollectInvoice`.
  - (C-4) A collected invoice voided by a refund cannot have its collection undone (FD-3b).
- **FD-14 No new permission.** The refund's and the cancellation's own gates cover the
  correctives (`orders.refund` without any `invoices.*` permission still refunds).
- **FD-15 Error keys (screen contract).** `RecordRefund` raises the out-of-date refusal, the
  money cap (`orders.refunds.exceeds_collected` with `:max`) and every re-keyed numbering refusal
  (clock skew, overflow, number collision; original messages) on `items`; `CancelOrder` raises the
  collected-invoice refusal and its re-keyed numbering refusals on `status` and does not call
  `AssertInvoicesAreCurrent` (FD-11). The
  order screens describe these states through `DescribeOrderInvoicing` (owned by
  [0109a](../in-progress/0109a-orders-list-invoice-send-ui.md)), whose parity test checks it against these actions.

## Class contracts
Signatures are indicative; Phase 3 may add the issuing instant `CarbonInterface $at` (FD-1) where
the caller must pass it.
- `App\Actions\Invoices\CreateCorrectiveInvoice::__invoke(Invoice $lockedCorrected, string
  $amount, InvoiceCorrectionReason $reason, ?User $actor, ?array $lines = null): Invoice`
  (a refund corrective's `$amount` is base only and <= the remaining base; a voiding corrective
  takes the remaining base, tax and shipping).
- `App\Actions\Invoices\IssueRefundCorrectives::__invoke(Order $lockedOrder, list<Refund>
  $refunds, ?User $actor): list<Invoice>`.
- `App\Actions\Invoices\VoidLiveInvoices::__invoke(Order $lockedOrder, InvoiceCorrectionReason
  $reason, bool $onlyUncollected, ?User $actor): list<Invoice>`.
- `App\Actions\Invoices\AllocateRefundToInvoices::__invoke(list<array{invoice_id: string,
  remaining_base: string}> $collectedNewestFirst, list<array{refund_id: string, amount: string}>
  $rows): list<array{invoice_id: string, refund_id: string, amount: string}>` (pure).
- `App\Models\Order`: `maxRefundableAmount(): string`, `isRefundable()`, `isManuallyCancellable()`.
- `App\Models\InvoiceLine::refund(): BelongsTo`.

## Gherkin
```gherkin
Feature: Corrective invoices on refund and cancellation

  Scenario: A refund corrects the newest collected invoice
    Given a store manager with permission to refund, and an untaxed order of 1000.00 EUR without
      shipping, with invoices of 600.00 and 400.00 EUR both collected
    When she refunds 200.00 EUR of items
    Then a corrective invoice of -200.00 EUR in the corrective series names the 400.00 EUR invoice
    And the order's debt stays 0.00 EUR

  Scenario: A refund of a partially paid order corrects only collected invoices
    Given a store manager with permission to refund, and an untaxed order of 1000.00 EUR without
      shipping, with a collected 600.00 EUR invoice and an uncollected 400.00 EUR invoice
    When she refunds 200.00 EUR of items
    Then a corrective invoice of -200.00 EUR names the 600.00 EUR invoice
    And the 400.00 EUR invoice is untouched
    And the order still owes 400.00 EUR

  Scenario: A refund above what was collected is refused
    Given a store manager with permission to refund, and an untaxed, partially paid order without
      shipping with 600.00 EUR collected
    When she tries to refund 700.00 EUR of items
    Then it is refused naming 600.00 EUR as the maximum
    And nothing is recorded, stock included

  Scenario: On a taxed order the refund is limited to the goods value collected
    Given a store manager with permission to refund, and an order of 1000.00 EUR of goods taxed at
      21 % whose only collected invoice is 605.00 EUR (500.00 EUR of goods and 105.00 EUR of tax)
    When she tries to refund 600.00 EUR of items
    Then it is refused naming 500.00 EUR as the maximum
    And nothing is recorded

  Scenario: A refund corrective carries no tax
    Given a store manager with permission to refund, and an invoiced and collected order taxed at 21 %
    When she refunds 100.00 EUR of items
    Then the corrective invoice shows a base of -100.00 EUR and no tax

  Scenario: A full refund voids the uncollected invoices
    Given a store manager with permission to refund, and an order whose goods are all on a
      collected invoice, with a later uncollected invoice for extra shipping only
    When she refunds every line of the order
    Then the uncollected invoice is voided by a corrective in the same operation
    And the collected invoice keeps its shipping
    And the order is cancelled automatically

  Scenario: A full refund is refused while goods are on an uncollected invoice
    Given a store manager with permission to refund, and an order of 800.00 EUR of goods plus
      200.00 EUR of shipping with a collected 800.00 EUR invoice and an uncollected 200.00 EUR invoice
    When she tries to refund every line of the order
    Then it is refused naming 640.00 EUR as the maximum
    And nothing is recorded

  Scenario: A collected invoice fully refunded keeps its collection
    Given a store manager with permission to refund, and an untaxed order without shipping with one
      collected invoice
    When she refunds every line of the order
    Then the invoice is voided by the refund's corrective and still shows when and how it was collected
    And its collection can no longer be undone

  Scenario: Cancelling voids every live invoice
    Given a store manager with permission to cancel orders, and a pending order with two uncollected invoices
    When she cancels it
    Then each invoice is voided by its own corrective invoice
    And the order owes nothing

  Scenario: An order with a collected invoice cannot be cancelled
    Given a store manager with permission to cancel orders, and an order with a collected invoice
    When she tries to cancel it
    Then she is told to record a refund of the collected amount or undo the collection
    And the order, its stock and its invoices stay as they were

  Scenario: A partially refunded order with nothing collected can be cancelled
    Given a store manager with permission to cancel orders, and a "Partially refunded" order whose
      collected amount was fully refunded and that has an uncollected invoice
    When she cancels it
    Then the uncollected invoice is voided by a corrective invoice
    And the order is cancelled

  Scenario: An out-of-date order can be cancelled
    Given a store manager with permission to cancel orders, and an invoiced order edited afterwards and marked out of date
    When she cancels it
    Then its live invoices are voided and the out-of-date mark is cleared
```

## Files to create/modify
- `database/migrations/<ts>_add_refund_id_to_invoice_lines_table.php`.
- `app/Actions/Invoices/{CreateCorrectiveInvoice, IssueRefundCorrectives, VoidLiveInvoices,
  AllocateRefundToInvoices}.php`.
- `app/Actions/Orders/RecordRefund.php`, `CancelOrder.php` — FD-9, FD-10 (plain-read decisions,
  numbering lock, re-keyed refusals, collision caught outside the transaction).
- `app/Actions/Invoices/IssueInvoiceForOrder.php` — only if its number-collision detection is
  moved to a shared place for reuse (FD-9); behaviour unchanged.
- `app/Models/Order.php` — predicates and `maxRefundableAmount()` (FD-7, both branches);
  `app/Models/InvoiceLine.php` — `refund()`.
- `database/factories/{InvoiceLineFactory, InvoiceFactory}.php` — corrective state completed.
- `lang/{en,es}/orders.php` — `refunds.exceeds_collected` (`:max`),
  `cancellation.collected_invoices`; `lang/{en,es}/invoices.php` — corrective line descriptions.
- `AutoCancelFullyRefundedOrder` and its listener: unchanged (pinned).
- New tests below. No permission, route, seeder or config change.

## Tests to perform
Real `RecordRefund`, `CancelOrder`, `AutoCancelFullyRefundedOrder` and `OrderFullyRefunded` end
to end (no event fake on the full-refund path). Orders built with tax rate null and 21, shipping,
invoices through `IssueInvoice`, collections through `ApplyInvoiceCollection`. Money as strings.

Happy path
- [ ] T-1 Untaxed, no shipping: 1000 = 600 + 400 both collected, refund 200: one -200 corrective on the newer invoice,
  corrective series, reason `refund`, `issued_by` the actor, collected by derivation; billable
  800, collected 800, debt 0.00, `PartiallyRefunded`.
- [ ] T-2 Worked example 600 collected + 400 uncollected, refund 200: corrective on the 600 only;
  billable 800, collected 400, debt 400, uninvoiced 0.00, `PartiallyRefunded`.
- [ ] T-3 Allocation dataset (invoices 300/300/400; refunds 100, 300, 350, 700, 1000, a row split
  across two invoices, 0.01, prior correctives; plus a taxed/shipped row where remaining base <
  remaining total): each slice <= the invoice's **remaining base**, newest first, exact sum, no
  0.00 corrective, no chain with a negative net base (C-3). Unit and end-to-end.
- [ ] T-4 Itemised invoice taking the whole refund: refunded items with negative quantity and
  `refund_id`; concept-line invoice or spill: one adjustment line per slice.
- [ ] T-5 Tax 21 and null (dataset): refund 100 -> base -100.00, tax 0.00, shipping 0.00; the
  corrected remaining falls by 100.00 only; a test named after C-15 pins it.
- [ ] T-6 Consecutive correctives numbered `R2026-00001`, `-00002`; standard counter unaffected.
- [ ] T-7 Legacy order refund: as today, no corrective, no number, no numbering lock and no
  invoice locking read before the sync (the sync's locking read comes last); the cap applies (`collected_amount` branch); **`collected_amount` is
  re-synced to `total - refunded_amount`** (C-6) and Real income for that order drops by the refund.
- [ ] T-8 Cancellation per state (pending with two uncollected invoices; pending without invoice;
  legacy paid without invoice; U-12 order): cancelled; one full-remaining corrective per live
  invoice (base, tax and shipping exact; itemised mirrored), reason `order_cancelled`, uncollected,
  `voided_at` set; all figures 0.00; payment status unchanged; no-invoice cases as today.
- [ ] T-9 (C-3, concrete figures, tax null) Full refund voiding: order of two lines 400.00 x 1
  each (goods 800.00), shipping 0.00; invoice A 800.00 (base 800.00) issued and collected; the
  order's shipping is then raised to 100.00 and invoice B 100.00 (base 0.00, shipping 100.00, the
  last invoice settles the remainders) issued and left uncollected. If no shipping-edit path
  exists, B is arranged with the `InvoiceFactory` corrective-aware state to those exact figures
  (the only factory-built invoice in this suite; say so in the test). Refund both lines (800.00):
  cap = min(800.00 units, 800.00 collected base) passes; one -800.00 base corrective on A (A
  remaining 0.00: **voided**, collection kept per FD-3b); B voided by a -100.00 shipping corrective
  (`order_cancelled`, uncollected) inside the refund transaction; `OrderFullyRefunded` once; the
  real listener cancels without issuing anything; final figures as FD-13. Variant with A carrying
  shipping (goods 800.00 + shipping 100.00 on A, B 50.00 extra shipping): A keeps its 100.00
  shipping remainder, stays live and collected, B voided.
- [ ] T-9a (C-3) Full refund refused while goods are on an uncollected invoice: goods 800.00 +
  shipping 200.00, tax null; A 800.00 collected (base 640.00, shipping 160.00), B 200.00 uncollected
  (base 160.00, shipping 40.00); refunding both lines (800.00) is refused on `items` naming 640.00;
  nothing written, no stock moved; refunding one 400.00 line passes (one corrective, base -400.00
  on A, A remaining base 240.00 and shipping 160.00).
- [ ] T-10 U-12: allowed only with collected 0.00 and not Shipped/Delivered; collected > 0.00
  refused with today's message.
- [ ] T-11 Refund log line includes the corrective numbers.

Edge
- [ ] T-12 Cap dataset over each refundable status (paid, partially refunded, partially paid,
  legacy paid, legacy partially refunded; each with tax null and 21 % and with/without shipping):
  accepted at the maximum, refused 0.01 above with the error on `items` and the maximum formatted
  per locale; nothing written, **no stock moved even with a restock requested**; a second refund is
  capped by the remaining collected base. Includes the 1210.00 / 605.00 example (max 500.00).
- [ ] T-12c `Order::maxRefundableAmount()` is 0.00 for an order whose only invoices were all voided
  by a refund (refundable units may remain), and a further refund is refused on `items`; the legacy
  `collected_amount` branch is used only by orders that never had an invoice.
- [ ] T-12b `Order::maxRefundableAmount()` equals the cap the action enforces for every dataset
  row (the same method, on the plain read under the order lock).
- [ ] T-13 Refusal precedence (pinned): existing state guard -> ownership -> per-line unit cap ->
  stock-return guards -> out-of-date -> money cap; e.g. unit cap and money cap both violated: the
  unit message wins, one exception.
- [ ] T-14 Forced failures, refund and cancel (number collision, counter overflow, clock skew,
  failure after the first of two correctives, in `VoidLiveInvoices`, in `SyncOrderCollection`):
  the whole operation rolls back (stock included), no event dispatched, corrective counter
  unchanged; the numbering refusals arrive on `items` (refund) / `status` (cancel) with their
  **original** messages (`invoice-settings.numbering.overflow`, `.clock_skew`,
  `invoices.errors.number_collision`); the collision is translated outside the transaction (C-5).
  Highest risk.
- [ ] T-15 Cleared legal name, changed fiscal address, changed look after issue: refund and cancel
  not blocked; the corrective copies identity and look from the corrected invoice.
- [ ] T-16 `voided_at` (untaxed, no shipping): refund of the full remaining voids; 0.01 left does
  not; two correctives summing to the total void on the second; a voided invoice is never a target
  again. Taxed or shipped invoice: a refund of its full remaining base does **not** void it (tax or
  shipping remains), and no later refund can target it (remaining base 0.00).
- [ ] T-16b (C-4, FD-3b) Collected invoice voided by a refund: `voided_at` set, the five collection
  columns unchanged, the corrective collected by derivation, `collected_amount` = net collected;
  `UndoInvoiceCollection` and `CollectInvoice` then refuse it with `invoices.errors.collect_voided`.
- [ ] T-17 Mixed collected flags and voided invoices: only collected live invoices are candidates.
- [ ] T-18 Refund above the newest invoice's remaining: two correctives, two numbers.
- [ ] T-19 Two uncollected and one voided invoice cancelled: two correctives in invoice order;
  all voided -> nothing issued.
- [ ] T-20 Cancel with stock return when a corrective fails: stock, status and invoices roll back.
  Lock order (C-1), captured statement by statement: `orders` `FOR UPDATE` -> plain invoices read
  (no lock) -> products, variants (restock) -> `order_items` `FOR UPDATE` -> `invoice_settings`
  `FOR SHARE` + `invoice_sequences` `FOR UPDATE` (one `lock()` call) -> locking read of
  `invoices` -> inserts; no locking read of `invoices` before the sequence lock. The collected
  refusal is raised before any products/variants lock.
- [ ] T-21 Refund lock order (C-1, C-2), with and without a restock: `orders` `FOR UPDATE` ->
  plain items and invoices reads -> **products, variants (only when a restock is requested)** ->
  `order_items` `FOR UPDATE` -> `invoice_settings` `FOR SHARE` + `invoice_sequences` `FOR UPDATE`
  -> locking read of `invoices` -> inserts -> the sync's locking read of `invoices`; nothing else
  locked after the invoices read; no locking read of `invoices` before the sequence lock; an order
  without live invoices takes no numbering lock and no invoice locking read before the sync (the
  sync's locking read comes last).
- [ ] T-21b (I1) `AllocateInvoiceNumber::lock()` and `__invoke()` run at the same transaction
  nesting level; the new invoice actions open no `DB::transaction` (architecture or spy test) and
  throw a `LogicException` outside one.
- [ ] T-22 Refund racing collect, undo, a second refund, cancel, line edit, regenerate (second
  connection): serialised; never over-refunds, never two correctives for one slice.
- [ ] T-23 Auto-cancel with a collected remainder is not blocked by U-9; the listener's behaviour is
  unchanged.
- [ ] T-24 (C-9) Invariant loop over 30 seeded orders, after every refund or cancel: a
  non-`Cancelled` order keeps 0 <= collected <= net invoiced <= billable and uninvoiced <= debt; a
  `Cancelled` order has debt 0.00 and 0 <= collected <= net invoiced (billable left out), the
  auto-cancelled order whose collected invoice keeps its tax/shipping remainder being the FD-13
  case.
- [ ] T-25 U-12 cancel: `Cancelled`, payment status `PartiallyRefunded`, uncollected invoices
  voided, Shipped/Delivered still blocked.
- [ ] T-25b Out-of-date order cancelled: invoices voided and the mark cleared (FD-11).

Negative
- [ ] T-26 Any collected live invoice (paid; partially paid; only a carried-over legacy invoice
  collected): refused on `status` with exactly the owner's text in en and es, decided on the plain
  read before any stock movement; nothing moved, stock included.
- [ ] T-27 Without the cancel permission: existing refusal first; with `orders.refund` but no
  `invoices.*` a refund issues its correctives.
- [ ] T-28 Without `orders.refund`: refused first, logged as today.
- [ ] T-29 Client-supplied amount, invoice id, reason or actor in the payload: ignored; foreign
  items still refused.
- [ ] T-30 Out-of-date order refunded: refused on `items`; nothing written.
- [ ] T-31 Legacy refund then a first invoice: a later refund corrects that invoice (concept line);
  the old refund gets no corrective.
- [ ] T-32 Predicate matrices over all payment and order statuses with collected 0 and > 0
  (FD-8).
- [ ] T-33 Correctives are immutable, never corrected, never refund targets, never collected.
- [ ] T-34 `refund_id`: restrict delete, non-unique, null on voiding lines; `down()` order.

### Existing tests to change (owner approval required in Phase 3)
Project rule: no test is deleted or weakened without the owner's approval. U-9, U-11 and U-12
intentionally change these behaviours; each file is edited in place, none is deleted, and the
implementer must obtain the owner's explicit approval before applying the changes in Phase 3:
- `tests/Feature/Orders/CancelOrderTest.php` — "cancelling is blocked by PartiallyRefunded even
  from Pending and from Processing" now holds only when `collected_amount > 0` (U-12); cancelling
  a Paid invoiced order is now refused (U-9).
- `tests/Feature/Orders/ShowCancellationTest.php`, `tests/Browser/Orders/OrderCancellationTest.php`
  — cancel visibility for a `PartiallyRefunded` order with nothing collected and the new refusal
  message.
- `tests/Feature/Orders/ShowRefundTest.php`, `tests/Browser/Orders/OrderRefundVisibilityTest.php`,
  `tests/Feature/Policies/OrderPolicyTest.php`, `tests/Unit/Models/OrderTest.php` —
  `isRefundable()` admits `PartiallyPaid`.
- `tests/Feature/Orders/{RecordRefundTest, RecordRefundStockTest, RecordRefundLockOrderTest,
  AutoCancelFullyRefundedOrderTest, OrderStockCountersTest, CancelOrderStockTest,
  RemoveOrderItemStockTest, ShowRefundStockTest}.php` — lock
  order now includes invoices, settings and the sequence; money cap with factory orders' collected
  amounts; the auto-cancel test verified unchanged.
- `tests/Feature/Orders/{MarkOrderAsPaidRefundInteractionTest, Datasets, TransitionOrderStatusTest,
  OrdersListStatusBadgeTest}.php` — only where datasets list refundable or `PartiallyRefunded`
  states.
- `tests/Unit/Enums/PaymentStatusTest.php` and dashboard tests found by searching
  `PartiallyRefunded` — verify; change only if they arrange refunds or cancellations under the new
  rules.
- `tests/Feature/Orders/PartiallyPaidMatrixTest.php` — pins "predicates unchanged by 0106: they
  ship in 0107"; fails by design under FD-8 and is updated to the FD-8 matrix.
- `tests/Feature/Invoices/Collection/OrderCollectionModelTest.php` and
  `tests/Feature/Orders/UpdateOrderItemQuantityStockTest.php` — call the real `RecordRefund` on
  `paid()` orders whose `collected_amount` comes from the factory total; the FD-7 cap may now
  refuse, and a legacy refund now re-syncs `collected_amount` (FD-9 consequence). Switch to
  `OrderFactory::paidViaInvoice()` (0106a) only where the invoice world is what the test means.
- `tests/Feature/Dashboard/GetSalesSeriesRealIncomeTest.php` — the stale "0107's correctives will
  lower" comment is rewritten to the actual behaviour; assertions change only where a legacy refund
  now lowers `collected_amount`.
- **Search instruction (C-6):** before editing, grep `tests/` and `app/` for every caller of
  `RecordRefund`, `CancelOrder`, `isRefundable`, `isManuallyCancellable` (and `maxRefundableAmount`
  once it exists) and for `collected_amount` assertions on refunded orders; add every affected file
  to this list in the task file before asking the owner for approval. The list above is the
  minimum known on 2026-11-30, not the complete set.

## Expected outcome
Every refund and every cancellation of an invoiced order leaves a correct chain of corrective
invoices, numbered in their own series and naming the corrected invoice; refunds never exceed
what was collected, uncollected invoices are voided when an order is fully refunded or cancelled,
and the order's figures stay consistent.

## Acceptance criteria
- [x] `invoice_lines.refund_id` exists as specified.
- [x] Refunds issue correctives per FD-4..FD-7, capped by `maxRefundableAmount()` with the error on
  `items`; each refund corrective is capped by the corrected invoice's remaining goods base and
  the refund by the collected invoices' remaining bases, so no chain ever has a negative net base
  (Q-0107-8 (a)).
- [x] Refund and cancellation follow the documented invoicing lock order, decide on the plain read
  before any stock moves, and re-key numbering refusals with the original message (FD-9, FD-10).
- [x] A collected invoice voided by a refund keeps its collection data, and undoing or recording
  its collection is refused with `invoices.errors.collect_voided` (FD-3b, Q-0107-7 (a)).
- [x] A full refund voids uncollected invoices in its own transaction; the auto-cancel listener is
  unchanged.
- [x] Cancellation follows FD-10/FD-11, including the owner's refusal text and U-12.
- [x] Correctives copy identity and look, use the corrective series, set `voided_at` and carry the
  acting user (FD-2, FD-3, FD-12).
- [x] Predicates follow FD-8.
- [x] The existing-test changes are applied only with the owner's recorded approval.

## Definition of Done
- [x] Tests written and green
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): ER (`invoice_lines.refund_id`), the orders API doc
  (`RecordRefund`, `CancelOrder` contracts, including the invoicing lock order extended to
  correctives), PRD 3.2 cancellation criterion (U-12), authorization note, the invoices API doc,
  the tax-exclusive refund limitation and the base cap (FD-7), and (C-7):
  - `docs/database/schema-other/invoices.md`: `CreateStandardInvoice` is no longer the one writer
    of `invoices` (`CreateCorrectiveInvoice` too); `invoice_out_of_date_at` is also cleared by
    `CancelOrder` (not only 0108); a collected invoice voided by a refund keeps its collection
    (FD-3b);
  - the `CancelOrder` contract "never writes `payment_status`" now reads "writes it only through
    `SyncOrderCollection` when the order has live invoices (value unchanged in practice)";
  - the legacy-refund `collected_amount` re-sync and its effect on Real income (FD-9);
  - the epic-6 decision digest (`ai-spec/tasks/_digests/epic-6.md`) gains a 0107 section, including
    the FD-3b exception to the 0106 forward note;
  - [0108](0108-regenerate-invoices-after-order-edit-backend.md)'s task file amended per FD-11
    (cancellation removed from the actions blocked while out of date)
- [x] Acceptance criteria met
- [x] Owner approval for the existing-test changes recorded in this file
- [x] Owner answers to Q-0107-7 and Q-0107-8 recorded in this file before Phase 3 starts
  (both (a), 2026-11-30)
- [x] Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open technical questions
- Story 0101a note (I1): call `AllocateInvoiceNumber::lock()` and `__invoke()` at the **same `DB::transaction` nesting level**; lock both series in one `lock()` call. See [0101a](0101a-invoice-numbering-sequences-backend.md). Here only the corrective series is locked (FD-1, FD-9, FD-10); 0108, which issues both kinds, locks both in one call.
- Upstream: [0101a](0101a-invoice-numbering-sequences-backend.md),
  [0101b](0101b-issue-standard-invoice-backend.md),
  [0106](0106-invoice-collection-order-debt-partially-paid-backend.md),
  [0106a](0106a-mark-as-paid-invoice-shortcut-and-real-income-backend.md) (the verified facts
  above still hold after it; its plain-read-then-lock pattern, re-keying pattern, Real income and
  `paidViaInvoice()` factory state are reused). Downstream:
  [0108](0108-regenerate-invoices-after-order-edit-backend.md),
  [0109c](../0109c-order-detail-regenerate-and-refund-limit-ui.md) (shows `maxRefundableAmount()`), [0109b](../0109b-order-detail-invoices-panel-ui.md) (cancel rules).
- Security: entry gates unchanged and first; amounts come from locked rows; a holder of
  `orders.refund` now writes fiscal documents (accepted, no `invoices.*` check). Fail-closed on a
  number collision is intended.
- Concurrency: every writer locks the order first; the refund transaction grows by the invoice and
  sequence locks (short waits on the single corrective sequence row).
- Open technical: closed by Phase 2 — `refunds.id` is `uuid` = CHAR(36); the `refund_id` index is
  non-unique by design (one refund row can be settled on two invoices).
- **Questions raised by the Phase 2 review — decided by the owner on 2026-11-30, both option (a)**
  (answer given in the session and relayed by the coordinator; options kept for the record):
  - Q-0107-8 (C-3) **Decided: (a).** How a base-only refund corrective is bounded on a taxed or shipped invoice:
    (a) **(recommended)** cap each corrective by the invoice's remaining **base** and the refund by
    the sum of the collected invoices' remaining bases (FD-6, FD-7): no invoice chain ever shows a
    negative base with positive tax, cancellation voiding is never positive, and the fiscal
    documents stay coherent; cost: on a taxed or shipped order the refund maximum is the goods share
    of what was collected (1210.00 order, 605.00 collected -> max 500.00, not 605.00), and a full
    refund is refused while goods sit on an uncollected invoice (T-9a) — the uncollected invoice must
    be collected first; the cap message says "value of the goods collected". (b) cap by the
    invoice's remaining **total** and the refund by `collected_amount` (U-11 read literally): more
    can be refunded on partly paid taxed orders, but a slice above the remaining base leaves the
    chain with a negative net base and positive tax/shipping, and a later cancellation would issue a
    positive-base "voiding" corrective; this must then be accepted and pinned in tests.
  - Q-0107-7 (C-4) **Decided: (a).** A collected invoice that a refund brings to 0.00: (a) **(recommended)** voided
    and keeps its collection; undo is refused (FD-3b): the money was really received and then
    refunded, the chain already nets to 0.00 collected, and undoing would erase a real receipt; it
    is a bounded exception to the 0106 digest note, documented. (b) clear its collection while
    voiding: matches the note literally, but the invoice would claim it was never paid and its
    collected corrective would then derive as uncollected, so the refund of real money would
    disappear from collected figures. (c) refuse a refund that would void a collected invoice: it
    would block every full refund of an untaxed order without shipping.
- Open questions recorded for the owner (proceeding on the recommended option; none blocks
  Phase 3; the existing-test approval above is required during Phase 3):
  - Q-0107-5 (C-15) Tax on refund correctives: (a) tax-exclusive, base only, so **a refund
    corrective carries no tax amount today** and the tax of refunded goods stays invoiced and
    collected (recommended: consistent with today's refunds, no change to refund amounts);
    (b) tax-inclusive refunds, a separate larger story redefining refund amounts, billable, the
    dashboard and the refund screen.
  - Q-0107-1 Which invoice a refund corrects: (a) newest collected first, spilling to older ones
    (recommended, accepted default); (b) always the first invoice; (c) the manager chooses.
  - Q-0107-2 Refund of an order without invoices: (a) no corrective, recorded as today
    (recommended, accepted default); (b) refused until an invoice exists.
  - Q-0107-6 Cancelling an out-of-date order: (a) allowed, voids the live invoices and clears the
    mark (recommended); (b) refused until the invoices are regenerated.

## Technical tasks
- [ ] Migration and `InvoiceLine::refund()`; factory states.
- [ ] `AllocateRefundToInvoices` with unit tests.
- [ ] `CreateCorrectiveInvoice` (copy of identity and look, sign, `voided_at`, own series,
  rollback).
- [ ] `IssueRefundCorrectives`, `VoidLiveInvoices`.
- [ ] `RecordRefund`: out-of-date refusal, money cap, correctives, full-refund voiding, sync,
  concurrency.
- [ ] `CancelOrder`: collected-invoice refusal, voiding, mark clearing, U-12; stock-atomicity
  regression.
- [ ] `Order` predicates and `maxRefundableAmount()`.
- [ ] Obtain the owner's approval, then amend the listed existing tests.
- [ ] Lang en/es; Pint, Larastan, targeted then full suite; hand docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 — participants: product-owner (facilitator),
  backend-expert, database-expert, backend-qa. Phase 2 (INVEST) pending.
- Phase 2 (INVEST + documentation check) on 2026-11-30 — code-reviewer: **REJECTED, returned to
  product-owner** for the corrections below (none reopens U-9/U-11/U-12; C-3 and C-4 need a stated
  decision, the rest are spec fixes). Checked on branch `worktree-0107-...` at `80623ee8` (0106a
  merged).
  - INVEST: Independent pass (0101a, 0101b, 0106, 0106a all in `done/`); Negotiable pass;
    Valuable pass; Estimable **fail** until C-1..C-5 are settled; Small borderline (accepted:
    cohesive, 0108 already split off); Testable pass except T-9 (C-3).
  - Verified facts that hold: `refunds.id` is `uuid` = CHAR(36) (closes the open technical
    question); `isRefundable()` = Paid/PartiallyRefunded; `isManuallyCancellable()` blocks
    Shipped/Delivered/PartiallyRefunded; `CancelOrder` as described (gate outside, `status`
    errors, `OrderCancellationBlockedException`, plain line read, stock before line lock, never
    writes `payment_status`, no `AssertInvoicesAreCurrent`); `AutoCancelFullyRefundedOrder`
    bypasses `CancelOrder`; `InvoiceCorrectionReason` has `refund`/`order_cancelled`;
    `RecordRefund` does not call `SyncOrderCollection` today (FD-9 adds it). Gherkin conforms
    (named actor "a store manager", one `When` per scenario). Story links resolve.
  - C-1 (blocking, contradicts docs/api/orders.md "Invoicing lock order", 0101b F-1): FD-9,
    FD-10, T-20 and T-21 put "live invoices `FOR UPDATE`" **before** settings `FOR SHARE` +
    sequence `FOR UPDATE`. The documented order is `orders` -> (stock, `order_items`) -> settings
    `FOR SHARE` + `invoice_sequences` `FOR UPDATE` via `AllocateInvoiceNumber::lock([Corrective])`
    -> **locking read** of the order's invoices -> inserts. Decide "has live invoices?" and FD-10's
    collected-invoice refusal on a **plain** read (safe under the order lock, as 0106a FD-2), then
    re-read under lock after the sequence. Also state I1: `lock()` and `__invoke()` in the same
    transaction closure; the new actions must not open a nested `DB::transaction` between them.
  - C-2 (FD-9 and the first verified fact misdescribe today's `RecordRefund`): the code is
    `orders FOR UPDATE` -> **plain** item read -> state/ownership/unit guards on the plain read ->
    `assertStockReturnsAllowed` -> optional `AdjustOrderStock` (products, variants) -> `order_items
    FOR UPDATE` + re-verify (7b) -> writes. Rewrite FD-9 on that base and say where the
    out-of-date refusal and the FD-7 money cap run (recommended: on the plain read, before
    `AdjustOrderStock`, so a refusal never moves stock; 7b's re-verify makes the locked values
    equal). T-21's lock order must include products/variants when a restock is requested.
  - C-3 (spec gap, FD-4/FD-6/FD-10, T-9): invoices split base/tax/shipping proportionally
    (`SplitInvoiceAmount`), but refund correctives are base-only and allocated against the
    invoice's **total** remaining. A slice larger than the invoice's remaining **base** leaves its
    chain with a negative net base and positive tax, and `VoidLiveInvoices` would later issue a
    positive-base voiding corrective. State the rule explicitly (accept and pin with a test, or cap
    slices by remaining base, which would also change FD-7) and give T-9 concrete figures that pass
    the FD-7 cap (merchandise <= the 800.00 collected) and make "keeps its shipping/tax remainder"
    true.
  - C-4 (conflict with the 0106 forward note in the epic-6 digest: "a voided invoice must not
    stay collected ... clear its collection (or refuse)"): FD-3/T-16 void a **collected** invoice
    through a refund corrective. State whether its collection stays (an explicit, justified
    exception: undo is then refused, which is correct for refunded money) or is cleared, and pin
    it in a test.
  - C-5 (FD-9/FD-15/T-14 error keys): numbering refusals arrive on `invoice` (clock skew) and
    `number` (overflow), and a number collision is a `QueryException` that only
    `IssueInvoiceForOrder` translates, by catching outside its transaction. Specify that
    `RecordRefund` re-keys collaborator refusals to `items` and `CancelOrder` to `status` with the
    original message (0106a pattern), and catches the collision around its own transaction.
  - C-6 (existing-tests list incomplete): add `tests/Feature/Orders/PartiallyPaidMatrixTest.php`
    (pins "predicates unchanged by 0106: they ship in 0107"; fails by design under FD-8),
    `tests/Feature/Invoices/Collection/OrderCollectionModelTest.php` and
    `tests/Feature/Orders/UpdateOrderItemQuantityStockTest.php` (real `RecordRefund` on
    `paid()` orders whose `collected_amount` comes from the factory total, so the money cap may
    refuse), and the stale "0107's correctives will lower" comment in
    `tests/Feature/Dashboard/GetSalesSeriesRealIncomeTest.php`. Tell the implementer to grep every
    caller of `RecordRefund`, `CancelOrder`, `isRefundable`, `isManuallyCancellable`. Note: the
    unconditional `SyncOrderCollection` re-syncs a legacy order's `collected_amount` on refund
    (today it stays stale), which moves Real income; state it.
  - C-7 (docs DoD additions): `docs/database/schema-other/invoices.md` says only 0108 sets/clears
    `invoice_out_of_date_at` and that `CreateStandardInvoice` is the one writer of `invoices`
    (both change); the `CancelOrder` "payment_status never written" contract changes through
    `SyncOrderCollection`; 0108's task file needs FD-11's amendment (cancellation no longer blocked
    while out of date).
  - C-8 (minor): add 0106a to Upstream (facts above still hold after it), and state in FD-13
    that after a refund on a `PartiallyPaid` order (T-2) the order is `PartiallyRefunded`, so
    "Mark as paid" refuses (`refunded_blocked`) and the remaining debt is settled per invoice.
- Phase 1 revision on 2026-11-30 — product-owner, folding in C-1..C-8 (U-9, U-11, U-12 and the
  accepted defaults Q-0107-1/2/5 not reopened):
  - C-1: FD-1 states the transaction/numbering contract (caller locks the order, then
    `AllocateInvoiceNumber::lock([Corrective], $at)`; writers do the locking read of invoices and
    `__invoke()` at the same nesting level; no nested `DB::transaction`). FD-9/FD-10 follow the
    documented invoicing lock order; "has live invoices" and the collected-invoice refusal are
    decided on a plain read (0106a FD-2 pattern), re-verified under lock. T-20, T-21 rewritten;
    T-21b added (I1).
  - C-2: Verified facts and FD-9 describe today's `RecordRefund` sequence (plain item read, guards,
    `assertStockReturnsAllowed`, `AdjustOrderStock`, `order_items` lock + 7b); the out-of-date
    refusal and the money cap run on the plain read before any stock moves; T-21 includes
    products/variants on restock; T-12/T-13 pin "no stock moved" and the refusal precedence.
  - C-3: FD-6/FD-7 cap each refund corrective and the refund by the collected invoices' remaining
    base (no negative net base); FD-3 and FD-13 state the consequences; T-3, T-9 (concrete figures),
    T-9a, T-12, T-16 and two Gherkin scenarios added/updated. Recorded as **Q-0107-8, owner
    confirmation required** (recommended (a)).
  - C-4: FD-3b keeps the collection of a collected invoice voided by a refund (bounded exception
    to the 0106 digest note); T-16b and a Gherkin scenario pin it. Recorded as **Q-0107-7, owner
    confirmation required** (recommended (a)).
  - C-5: FD-9/FD-10/FD-15 re-key collaborator refusals to `items` / `status` with the original
    message and catch the number-collision `QueryException` outside the transaction; T-14 updated.
  - C-6: existing-tests list extended (`PartiallyPaidMatrixTest`, `OrderCollectionModelTest`,
    `UpdateOrderItemQuantityStockTest`, `GetSalesSeriesRealIncomeTest`) plus a mandatory caller
    search; FD-9 and T-7 state that a legacy refund now re-syncs `collected_amount` (Real income
    drops by the refund).
  - C-7: DoD docs items added (schema-other/invoices.md writers and out-of-date clearing, the
    `CancelOrder` `payment_status` contract, Real income note, epic-6 digest, 0108 amendment).
  - C-8: 0106a added upstream; FD-13 states the `PartiallyPaid` -> `PartiallyRefunded` -> "Mark as
    paid" refused consequence.
  - **Phase 2 (INVEST) re-review: pending** (code-reviewer).
- Phase 1 record on 2026-11-30 — product-owner: the owner decided Q-0107-8 = (a) (cap each refund
  corrective by the invoice's remaining goods base) and Q-0107-7 = (a) (a collected invoice voided
  by a refund keeps its collection data; undoing it is refused), relayed by the coordinator; FD-3b,
  FD-6, FD-7, acceptance criteria and DoD updated to the decided rules. Phase 2 re-review pending.
- Phase 2 re-review (INVEST + documentation check) on 2026-11-30 — code-reviewer: **APPROVED
  conditionally**. C-1..C-8 resolved; two new test-spec contradictions (C-9, C-10) are mechanical
  text fixes with no owner decision, to be folded in by product-owner **before Phase 3 starts**
  (no further re-review needed if applied as written). Checked on branch `worktree-0107-...` at
  `80623ee8` against `RecordRefund`, `CancelOrder`, `AllocateInvoiceNumber`,
  `IssueInvoiceForOrder`, `SyncOrderCollection`, `ComputeOrderInvoiceBalance`,
  `AssertInvoicesAreCurrent`, `Order` and docs/api/orders.md "Invoicing lock order".
  - INVEST: Independent, Negotiable, Valuable pass; Estimable now pass (C-1..C-5 settled, Q-0107-7/8
    decided); Small borderline (accepted); Testable pass once C-9/C-10 are applied.
  - Resolved: C-1 (FD-1 contract, FD-9 step 8 / FD-10 step 6, T-20, T-21 and T-21b all follow
    `orders` -> plain reads -> products/variants -> `order_items` -> settings `FOR SHARE` +
    sequence `FOR UPDATE` -> locking invoices read -> inserts, matching the doc; I1 stated);
    C-2 (Verified facts match `RecordRefund` lines 130-190: plain item read, guards,
    `assertStockReturnsAllowed`, `AdjustOrderStock`, locked re-read + 7b; new refusals before stock);
    C-3 (FD-6/FD-7 base cap; arithmetic checked: 1210/605 -> 500.00; T-9a 800+200 split 640/160 and
    160/40 -> max 640.00, one 400.00 line leaves base 240.00; T-9 A 800.00 voided, B 100.00
    shipping voided, debt 0.00 because `billableAmount()` is 0.00 once Cancelled); C-4 (FD-3b,
    T-16b, Gherkin; U-12 path consistent: the voided collected invoice is not live, so FD-10 step 3
    lets the cancel through); C-5 (re-key to `items`/`status`, original messages from `invoice` /
    `number` keys, collision caught outside the transaction as `IssueInvoiceForOrder` does);
    C-6 (files added, every listed path exists, search instruction present); C-7 (DoD docs items);
    C-8 (0106a upstream; `orders.payment.refunded_blocked` exists). Gherkin: named actor, one
    `When` per scenario, figures match the T-items. Story links resolve.
  - C-9 (T-24 contradicts FD-4/FD-13): the invariant "collected <= net invoiced <= billable after
    every refund" fails on every fully refunded taxed or shipped order: it is auto-cancelled, so
    `billableAmount()` is 0.00, while the collected invoice keeps its tax/shipping remainder (net
    invoiced and collected > 0.00; T-9's variant leaves 100.00). Restate T-24: for non-`Cancelled`
    orders the full chain holds; for `Cancelled` orders debt = 0.00 and 0 <= collected <= net
    invoiced (billable excluded), with the auto-cancelled remainder named as the FD-13 case.
  - C-10 (FD-9 step 8 and T-7 contradict FD-9 step 9): "no invoice read under lock" for an order
    without live invoices is false, since the unconditional `SyncOrderCollection` does a
    `lockForUpdate()` read of `invoices` (`ComputeOrderInvoiceBalance($order, true)` and the
    `$hasInvoices` probe). It is safe (no sequence lock follows, so no F-1 cycle), but the text must
    read "no numbering lock and no invoice locking read **before the sync**; the sync's own locking
    read is the last statement", and T-7/T-21 must assert that instead.
  - Non-blocking notes for Phase 3: `tests/Feature/Orders/RemoveOrderItemStockTest.php` and
    `tests/Feature/Orders/ShowRefundStockTest.php` also call `RecordRefund` and are not in the
    existing-tests list (the mandatory search will find them; add them before asking the owner);
    FD-15 sits before FD-14 (order only); FD-7's "order **with** invoices" should say "with any
    invoice, live or voided" (an order whose only invoices were voided by a refund gets max 0.00,
    not the legacy branch).
- Phase 2 (INVEST) on 2026-11-30 — **APPROVED** (approval by code-reviewer, conditional on
  C-9/C-10 and the non-blocking notes); the conditional fixes were applied by product-owner the
  same day: T-24 restated (C-9); FD-9 step 8/9, T-7 and T-21 say "no numbering lock and no invoice
  locking read before the sync; the sync's locking read comes last" (C-10); `RemoveOrderItemStockTest`
  and `ShowRefundStockTest` added to the existing-tests list; FD-14 moved before FD-15; FD-7 reads
  "with any invoice, live or voided" and T-12c pins the 0.00 maximum. Ready for Phase 3.
- Phase 4 (security audit) on 2026-11-30 — appsec-auditor: **RETURNED to backend-expert** (one
  finding, S-1; everything else clean). Scope: `git diff main` + untracked files (the six new
  `app/Actions/Invoices/*` classes, `IssueInvoiceForOrder`, `RecordRefund`, `CancelOrder`, `Order`,
  `InvoiceLine`, `AppServiceProvider`, the `refund_id` migration, lang files) and the Livewire entry
  points `Orders\Show::cancelOrder()` / `recordRefund()` (unchanged).
  - **S-1 (Low, CWE-833 deadlock / availability; fails closed).** The documented F-1 guarantee
    ("the invoices locking read comes after the sequence lock, so two issuers cannot both hold an
    `invoices.order_id` gap lock") relies on every issuer serialising on the **same** sequence row.
    `RecordRefund.php:498` and `CancelOrder.php:202` lock only `[Corrective]`, while
    `CreateStandardInvoice.php:88` locks only `[Standard]`, so a refund/cancellation on order A and a
    standard issue (manual or story 0105 auto-invoicing) on a different order B now run their
    locking reads in parallel: A's `IssueRefundCorrectives.php:49` / `VoidLiveInvoices.php:44` and
    B's `ComputeOrderInvoiceBalance($order, true)` can gap-lock the same `order_id` gap (A the newest
    invoiced order, B a newer order with no invoice yet), then each insert waits on the other's gap
    lock -> MySQL 1213. Not caught by the collision translator, so a 500 on the order screen or a
    failed auto-invoice; everything rolls back (no gap, no partial write). **Fix:** in both callers
    lock both series, `$this->allocateInvoiceNumber->lock([InvoiceType::Corrective,
    InvoiceType::Standard], $at)` (one `ORDER BY series` query, corrective first, as the doc already
    allows), so every issuer meets on the standard row; add an assertion to T-21 (or the lock-order
    tests) that both rows are `FOR UPDATE` before the invoices read, and note it in
    docs/api/orders.md "Invoicing lock order". Alternative if the owner prefers: accept as a named
    risk next to N-1.
  - S-2 (Informational). FD-9 step 8 says `IssueRefundCorrectives` re-verifies candidates/remaining
    bases against the plain read; the code does not compare them, but the cap is re-enforced on the
    locked rows (`AllocateRefundToInvoices.php:51` and `CreateCorrectiveInvoice.php:67` throw
    `LogicException` -> rendered as "changed meanwhile"), so it fails closed. No change required;
    align the FD text or add the check.
  - S-3 (Informational). The `AllocateInvoiceNumber` singleton keeps a reference to the last
    `DatabaseTransactionRecord` and locked models after commit (long-lived workers/Octane). State is
    discarded by object identity (`AllocateInvoiceNumber.php:177-184`), which is correct because the
    held reference prevents id reuse; nothing leaks between requests. No change required.
  - No findings: authorization (`Gate::authorize('orders.refund')` / `('cancel', $order)` first in
    both actions and both Livewire methods; `$order` is `#[Locked]`; FD-14 accepted); IDOR (refund
    keys checked against the order's plain items; invoices read by `order_id`; refund rows are this
    transaction's own); money integrity (amounts from locked `unit_price` x validated quantity,
    `bc*` scale 2, FD-7 cap before any stock moves, refund corrective `> 0` and `<=` remaining base,
    voiding corrective exactly the remaining total, no request-supplied amount); concurrency within
    one order (order row lock first; plain reads start their read view after it; one transaction so
    no double corrective; rollback returns the number; collision translated after rollback; clock
    skew/overflow re-keyed); mass assignment (`#[Fillable([])]`, `forceCreate` of server-built
    arrays only, `refund_id` not fillable); Q-0107-7 (collection columns never touched, collected
    invoices never voided by cancellation, `restrictOnDelete` on `refund_id` keeps the trail);
    logging (`Log::info` holds ids, amount and invoice numbers only, no PII); error messages
    (translated, `:max` is a server number, Blade-escaped; `LogicException` texts never shown).
- Phase 4 re-audit (S-1) on 2026-11-30 — appsec-auditor: **APPROVED, move to Phase 5.** S-1 is
  closed. `RecordRefund.php:291` and `CancelOrder.php:185` now call
  `lock([InvoiceType::Corrective, InvoiceType::Standard], $at)` (one `whereIn ... ORDER BY series
  FOR UPDATE` on the `series` unique index, so `corrective` then `standard`) inside the outer
  `DB::transaction` closure, before `IssueRefundCorrectives` / `VoidLiveInvoices` take the invoices
  locking read; the invoice writers open no transaction of their own (T-21b), so
  `CreateCorrectiveInvoice`'s `__invoke(Corrective)` reuses the cached state. Every issuer now holds
  the `standard` row before any invoices locking read, so the cross-order gap-lock cycle with
  `CreateStandardInvoice` (`lock([Standard])`) is gone. No new inversion: the only other
  `invoice_sequences` lockers are `CreateStandardInvoice` and `SetInvoiceSequenceStart` (single row,
  never request a second sequence row) and the `AllocateInvoiceNumber::__invoke` fallback (single
  series); `IssueInvoiceForOrder` only moved to the shared `IsInvoiceNumberCollision`;
  `SaveInvoiceSettings` takes only the settings row (`FOR UPDATE`), and every sequence locker takes
  settings `FOR SHARE` first, so it waits without a cycle. `CorrectiveAtomicityAndLockOrderTest`
  T-20/T-21 pin exactly one sequence lock statement with `in (?, ?)` (two distinct series, since
  `lock()` de-duplicates) and `order by \`series\``, ordered after `settings` and before the first
  `invoices-lock`; the legacy refund test pins no sequence lock. S-2 and S-3 stay informational.
  No new finding. Phase 6 must still add the both-series note to docs/api/orders.md "Invoicing lock
  order" (the existing text already states corrective-before-standard).
- Phase 5 (final code review) on 2026-11-30 — code-reviewer: **CHANGES NEEDED, returned to
  frontend-qa (R-1), backend-expert (R-2, R-3) and the coordinator (R-4).** The production code
  matches FD-1..FD-15, U-9/U-11/U-12 and Q-0107-7/Q-0107-8 (a); the new tests cover T-1..T-34; S-1 is
  closed. The gate fails on the full suite, Larastan, and the missing owner approval record.
  - Full suite unscoped, run in directory chunks (`vendor/bin/pest`, DB `testing_0107_...`): Unit
    398/398; Feature/Actions 14, Auth 45, Authorization 26, Blog 1194, Components 99, Console 26,
    Customers 241, Dashboard 615 + 5 skipped, DashboardTest.php 3, Database 2, Http 7,
    InvoiceSettings 344, Invoices 1015 + 2 skipped, Layout 78, Localization 60, Media 67, Models 194,
    Navigation 61, Notifications 8, Orders 1438, PaymentMethods 41, Policies 167, ProductCategories
    163, Products 756, Providers 10, Roles 98, SalesRegions 82, Seeders 141, Settings 47, Shipping 99,
    ShippingRates 82, ShippingZones 63, StoreLanguages 132, Translations 15, Users 262 — all green;
    **Browser 337 passed, 4 failed, 3 skipped**. The 4 failures came back the same when those 3 files
    were re-run on their own, so they are real regressions from this story, not CI timeouts.
  - **R-1 (blocking, tests not amended; frontend-qa).** These browser tests were named in "Existing
    tests to change" or call the real `RecordRefund` on `Order::factory()->paid()`, but they were not
    updated:
    `tests/Browser/Orders/OrderCancellationTest.php::the cancel control is not clickable on a
    partially refunded processing order`: the order has `collected_amount` 0.00, so U-12 now enables
    cancel. Give it `'collected_amount' => '50.00'` (the same change made in the Feature tests), and
    add a test that cancel is enabled when nothing is collected.
    `tests/Browser/Orders/OrderRefundStockReturnTest.php` ("Some units", "All refunded units") and
    `tests/Browser/Orders/OrderRefundVisibilityTest.php::a full refund through the modal re-renders
    the order as cancelled`: the `paid()` factory total does not match the items, so the FD-7 cap
    refuses the refund. Apply `Correcting::settleLegacyGoods($order)` after the items are created, as
    in the Feature tests. Also add `PartiallyPaid` to the "present" set in
    `OrderRefundVisibilityTest` (story list).
  - **R-2 (blocking, Larastan level 7; backend-expert).** `database/factories/InvoiceFactory.php:149`
    `withAmounts()` passes plain `string` to `bcadd` (3 `argument.type` errors). Type the parameters
    as `numeric-string` in the PHPDoc. Separate from this: `SanitizeProductDescription.php:98`
    reports `missingType.iterableValue` only from inside this worktree's path. The file, config and
    PHPStan version are identical to the main checkout, where it passes, so it is an environment
    artefact and not a story finding. Also note `composer types:check` crashes at PHPStan's default
    128M limit here; run it with `--memory-limit=2G`.
  - **R-3 (should fix; backend-expert).** `RecordRefund.php:352` builds the `:max` money string by
    hand (`str_replace('.', ',', …).' €'`). That has no thousands grouping and differs from
    `App\Actions\Invoices\FormatInvoiceMoney` (`1.234,56 €` / `€1,234.56`), the formatter that
    already exists for this job. Inject `FormatInvoiceMoney` and call it with `app()->getLocale()`.
    Minor, optional: `IsInvoiceNumberCollision` has two entry points (static `matches()` and
    `__invoke`); inject it into `IssueInvoiceForOrder` too and drop the static one. In
    `IssueRefundCorrectives`, `VoidLiveInvoices`, `CancelOrder` and `Order::maxRefundableAmount()`,
    use `Invoice::isCollected()` instead of checking `collected_at !== null` inline. Step 5 of
    `RecordRefund`'s docblock and the opening paragraph of `CancelOrder`'s docblock still state the
    pre-0107 rules.
  - **R-4 (blocking DoD; coordinator).** No Phase 3 record exists, and the owner's approval of the
    existing-test changes is not recorded in this file (DoD item, acceptance criterion "applied only
    with the owner's recorded approval"). The amendments are in 19 test files, including the new
    `settleLegacyGoods` fixture added to the refund tests. Record the approval with its date, or get
    it from the owner, before closing.
  - Test quality: the Feature amendments are confined to behaviour U-9/U-11/U-12/FD-7 changes. Names
    were made narrower, not deleted. The new positive cases (PartiallyRefunded with nothing collected
    can be cancelled; PartiallyPaid can be refunded) were added. The one changed assertion mechanic
    (`RecordRefundStockTest` deletes on the 2nd retrieval) is explained by the added
    `maxRefundableAmount` read. No assertion was weakened.
  - Conventions: `ComputeInvoiceRemainder` and `IsInvoiceNumberCollision` in `app/Actions/Invoices`
    are invokable, typed, documented actions (precedent: `EveryLineFullyRefunded`). The
    `AllocateInvoiceNumber` singleton is justified (S-3). The migration follows the spec, with
    `down()` dropping the FK first. Pint unscoped (`--test`) passed.
  - Docs for Phase 6 (docs-keeper): ER `invoice_lines.refund_id`; docs/api/orders.md "Invoicing lock
    order" locking both series (S-1), plus the `RecordRefund` / `CancelOrder` contracts (`items` /
    `status` error keys, cap, U-12); the `AllocateInvoiceNumber` singleton binding; PRD 3.2
    cancellation criterion (U-12); schema-other/invoices.md (two writers, `CancelOrder` clears
    `invoice_out_of_date_at`, FD-3b); the `CancelOrder` "never writes `payment_status`" rule, which
    changes to "only through `SyncOrderCollection`"; the legacy-refund `collected_amount` re-sync and
    its effect on Real income; the tax-exclusive refund limitation and the base cap; the epic-6 digest
    0107 section (FD-3b exception); the 0108 FD-11 amendment; and FD-9 step 8's re-verification text
    against the code (S-2: the code re-enforces the cap on locked rows but does not compare with the
    plain read).
- Phase 3 (TDD) complete on 2026-11-30 — `backend-qa` wrote the new tests red (114 cases, 103 failing),
  `backend-expert` implemented the code, `backend-qa` amended the existing tests and wrote T-22.
  **Owner approval of the existing-test amendments (docs/contracts and the story's DoD): granted by the
  owner in the session on 2026-11-30 for the whole list** — `tests/Feature/Orders/{AutoCancelFullyRefundedOrder,
  CancelOrder,CancelOrderStock,PartiallyPaidMatrix,RecordRefundStock,ShowCancellation,ShowRefund,
  ShowRefundStock,Show}Test.php`, `tests/Feature/Invoices/Collection/OrderCollectionModelTest.php`,
  `tests/Feature/Invoices/InvoiceSchemaTest.php`, `tests/Unit/ArchitectureTest.php`,
  `tests/Unit/Models/OrderTest.php`, `tests/Feature/Policies/OrderPolicyTest.php`, plus the stale comment
  in `GetSalesSeriesRealIncomeTest.php` and the fixture changes (`Correcting::settleLegacyGoods`) in the
  `RecordRefund*`/`OrderStockCounters`/`UpdateOrderItemQuantityStock` tests. After the Phase 5 full-suite
  run the owner approved, the same day, amending three further files that the story's list had missed:
  `tests/Browser/Orders/{OrderCancellationTest,OrderRefundStockReturnTest,OrderRefundVisibilityTest}.php`
  (same causes: the U-12 cancel rule and legacy `paid()` fixtures against the new refund cap).
- Phase 5 re-review on 2026-12-01 — code-reviewer: **APPROVED, Phase 6 (docs-keeper) next.**
  - R-1 resolved: `OrderCancellationTest` pins the disabled control with `collected_amount` 50.00 and
    adds the enabled case with 0.00; `OrderRefundStockReturnTest` and `OrderRefundVisibilityTest` apply
    `Correcting::settleLegacyGoods($order)` after the items; the visibility loop now includes
    `PartiallyPaid` as present. No assertion weakened.
  - R-2 resolved: `InvoiceFactory::withAmounts()` types `$base`/`$shipping`/`$tax` as `numeric-string`.
    Larastan level 7 on the whole project (`--memory-limit=2G`): one error only, the known
    worktree-path artefact `SanitizeProductDescription.php:98`; nothing from this story.
  - R-3 resolved: `RecordRefund` injects `FormatInvoiceMoney` and formats `:max` with
    `app()->getLocale()`; `RefundCapTest` asserts the formatter's en/es output. `isCollected()` is used in
    `IssueRefundCorrectives`, `VoidLiveInvoices`, `CancelOrder` and `Order::maxRefundableAmount()`; the
    `RecordRefund` step 5 and `CancelOrder` docblocks state the 0107 rules. Optional, not blocking:
    `IssueInvoiceForOrder` still calls the static `IsInvoiceNumberCollision::matches()` (two entry
    points remain).
  - R-4 resolved: the Phase 3 record holds the owner's dated approval (2026-11-30) for the listed
    files and the three Browser files.
  - Regression skim: the extra constructor dependency resolves through the container (no manual
    `new RecordRefund`); the `AllocateInvoiceNumber` singleton is commented and was covered by the
    full run. Full suite unscoped after the fixes (37 directory chunks, one process at a time, per the
    coordinator's logs): 8445 tests, 8435 passed, 10 pre-existing skips, 0 failed. Pint unscoped
    (`--test`): passed.
- Phase 6 (documentation) on 2026-12-01 — docs-keeper: **DONE, Phase 7 (closure) next.** Docs DoD item ticked.
  - `docs/database/schema.md` (ER: `invoice_lines.refund_id` and the `REFUNDS` relationship),
    `docs/database/schema-other/invoices.md` (`refund_id` row, two invoice writers, `reason` values,
    FD-3b collection kept on a refund-voided invoice, `CancelOrder` clears `invoice_out_of_date_at`, migration list),
    `docs/database/schema-other/invoice-sequences.md` (singleton binding and why; both-series lock),
    `docs/database/schema-orders/orders.md` (legacy refund re-syncs `collected_amount`, Real income).
  - `docs/api/orders.md`: invoicing lock order locks both series (S-1); new "Corrective invoices, the refund cap and
    the error keys (story 0107)" section (`items` / `status` keys, goods-base cap, U-9/U-11/U-12, tax-exclusive
    limitation, full-refund voiding, legacy re-sync); `CancelOrder` "never written" now "only through `SyncOrderCollection`".
  - `docs/PRD/sections/epic-3-customers-orders.md` (cancellation and refund criteria, U-12 / U-11).
  - `docs/conventions/directory-structure/config-database-resources-tests.md` (`Correcting.php`, `Feature/Invoices/Corrective/`).
  - `docs/errors-log.md` + `docs/errors-log/2026-09-25-to-2026-09-26.md` (S-1 lesson).
  - `ai-spec/tasks/_digests/epic-6.md` (0107 section), `ai-spec/tasks/0108-...md` (FD-11 amendment note).
  - FD-9 step 8 above corrected to match the code (S-2). No `docs/api/invoices.md` change: its action table lists the
    0101b-0106a actions only; the 0107 actions are documented in `docs/api/orders.md`.
- Phase 7 (closure) on 2026-12-01 — docs-keeper: **DONE.** The file moved from `ai-spec/tasks/in-progress/` to `ai-spec/tasks/done/` (`git mv`) and every acceptance-criteria and Definition of Done item is ticked.
  - Gate evidence: full suite unscoped, one process at a time in 37 directory chunks: 8445 tests, 8435 passed, 10 skipped (Dashboard 5, Invoices 2 opt-in PDF, Browser 3 `Gallery`; all pre-existing), 0 failed. Pint unscoped clean. Larastan level 7 reports only the known worktree-path error at `SanitizeProductDescription.php:98`. Phase 4 finding S-1 (and its re-audit) and Phase 5 R-1..R-4 are fixed.
  - Link integrity, both directions, verified with an existence check: the file's pending-sibling links (`0108`, `0109a`, `0109b`, `0109c`) keep `../` and its `../done/…` links became bare; inbound links in `0108`, `0109a`, `0109c` now point to `done/0107-…` and those in `done/0101a`, `done/0101b`, `done/0106`, `done/0106a` to bare `0107-…`. `ai-spec/tasks/in-progress/` is removed (empty).
  - `ai-spec/tasks-map.md` and `ai-spec/tasks-status.json` regenerated: `0107` dropped; `0108` is now `ready`, `0109a` stays `blocked` on `0108`; `done/` holds 137 files. The epic digest already has the 0107 section.
