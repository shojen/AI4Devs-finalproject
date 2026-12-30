# [0113] Order detail: no 500 on out-of-range typed quantities (backend)

> **Status: Done (2026-12-30).** Epic 6 — Invoicing follow-up
> (ad-hoc; requested by the owner on 2026-12-18 after story 0109c's Phase 4 finding F-1, not in
> docs/PRD). Decision digest: [epic-6](../_digests/epic-6.md). Builds on
> [0109c](0109c-order-detail-regenerate-and-refund-limit-ui.md) (done; its `refundQuantity()`
> guard). No dependent story.

## Description
The order detail screen (`App\Livewire\Orders\Show`) casts three client-typed quantities with a bare
`(int)`. On PHP 8.5 that cast warns on a float or float-string that no `int` can hold
(`'99999999999999999999'`, `'1e999'`, `'-1e999'`, `'9223372036854775808'`, `1e20`), Laravel turns the
warning into an `ErrorException`, and the order manager gets a 500. After this story every such value
is either refused by the action's existing validation message or deliberately clamped to the refunded
units, and every ordinary value keeps today's result.

Request item served (owner, 2026-12-18, translated):
> Create the task to avoid those 500 errors.

## Type
backend | includes database-expert: no

## Verified facts that shaped the story
- PHP 8.5: `(int)` of a non-representable float or float-string warns; `(int) '2.9'` = 2,
  `(int) '-5'` = -5, `(int) '1e3'` = 1000, `(int) '5abc'` = 5, `(int) ''` = 0, all without warning.
  `(float)` of any string never warns. `is_numeric('1e999')` is `true`.
- The three unguarded sites in `app/Livewire/Orders/Show.php` (line numbers before this story):
  1. `addLineItem(AddOrderItem)` line 712: `(int) $this->newQuantity` (`public string $newQuantity = '1'`).
  2. `requestQuantityChange(string $itemId, UpdateOrderItemQuantity)` line 780:
     `(int) ($this->editingQuantities[$itemId] ?? 0)` (`public array $editingQuantities`); a line with a
     stock target then stores the value in `#[Locked] public int $pendingQuantity` and opens the story
     0094 `line-stock` dialog; a line without one calls `saveQuantity(..., false, ...)` directly.
  3. The refund stock-returns builder line 1318:
     `is_numeric($typed) ? min(max(0, (int) $typed), $refunded) : 0` over `refundStockQuantities`.
- Both actions validate the quantity with `OrderValidationRules::orderItemQuantityRules()`
  (`required|integer|min:1|max:` + `OrderValidationRules::MAX_ITEM_QUANTITY`, today 10000) on key
  `quantity`; `saveQuantity()` already renders a `ValidationException` into the error bag; the view's
  error loop (`show.blade.php` line 296) already prints key `quantity`.
- Story 0109c fixed the same defect for refund quantities with a private `refundQuantity(mixed): int`
  (errors-log entry "A PHP 8.5 `(int)` cast on an out-of-range numeric string turned a typed refund
  quantity into a 500", `docs/errors-log/2026-09-25-to-2026-09-26.md`).
- Other `(int)` casts in `app/Livewire` were reviewed: `InvoiceSettings/Index.php:213` and
  `Products/VariantBuilder.php:285,294` are guarded by an `integer` rule; the rest cast database or
  server values. Not verified (out of scope, see open questions): `Users/Index.php:606`,
  `SalesOverview.php:154,348`.

## Decisions
- **FD-1** *(amended in Phase 5)* One helper, a protected method of the new trait
  `App\Concerns\ConvertsTypedIntegers` used by `Show.php` (not a private method there, because
  `ShowRenderingTest` forbids any float cast in that file),
  `clientInteger(mixed $value): int`: an `int` is returned
  as is; a finite `float` with `|f| < 1e9` is cast with `(int)`; a `string` is converted with
  `$f = (float) $value` (never warns), and a non-finite `$f` or `|f| >= 1e9` saturates to
  `±1_000_000_000` (sign of `$f`), otherwise `(int) $f`; any other type gives 0. A non-finite or
  out-of-range `float` saturates the same way. *Reason:* it keeps today's result for every
  ordinary typed value (`'2.9'`→2, `'-5'`→-5, `''`→0, `'5abc'`→5, `'1e3'`→1000) and turns an
  unrepresentable one into a value the action already refuses. *Rejected:* a regex or `is_numeric`
  gate (changes `'5abc'` at sites 1 and 2); validating in the component (duplicates the rule the action
  owns).
- **FD-2** Site 1 passes `clientInteger($this->newQuantity)`. An out-of-range quantity reaches
  `AddOrderItem`, which refuses it on key `quantity` with its existing `min`/`max` message. No new lang
  key, no new message, no row written, stock unchanged. *Reason:* the action already owns the rule.
- **FD-3** Site 2 uses `clientInteger()`. A value above `OrderValidationRules::MAX_ITEM_QUANTITY`
  skips the stock dialog and goes straight to `saveQuantity()` so the action's `max` message appears on
  key `quantity`; no pending prop is set (a saturated value is never stored in `pendingQuantity`).
  Values such as `'0'` and `'-5'` keep today's flow. Code references the constant, never the literal.
  *Reason:* never open a dialog for a quantity the action will refuse.
- **FD-4** Site 3 keeps the `is_numeric` guard and becomes
  `min(max(0, $this->clientInteger($typed)), $refunded)`: a huge typed stock return clamps to the
  refunded units (a deliberate clamp); negatives, empty and non-numeric values still give 0, and a
  partial return with no unit in total stays refused with `orders.refunds.stock_partial_empty`.
  `refundQuantity()` from 0109c is **not** changed and its pinned tests stay as they are.
- **FD-5** No browser test. *Reason:* the defect is a server-side cast fully reproducible with
  `Livewire::test()` setting public properties, and a `type=number` input normalises `'1e999'` before
  sending, so a browser test would not even carry the payload.
- **FD-6** Scope is `Show.php` only. The `regenerateInvoices()` catch of
  `ModelNotFoundException|LogicException` stays out of scope.

## Gherkin
```gherkin
Feature: Order detail never fails on an out-of-range typed quantity

  Background:
    Given an order manager allowed to update orders
    And an editable order with a line item whose product tracks stock

  Scenario: Adding a line with an unrepresentable quantity is refused, not a 500
    Given an order manager who has picked an offered product and typed "1e999" as its quantity
    When the order manager adds the line item
    Then the quantity error from the add-item validation is shown
    And no line item is added to the order
    And the product's stock is unchanged

  Scenario Outline: Adding a line keeps today's result for ordinary typed quantities
    Given an order manager who has picked an offered product and typed "<typed>" as its quantity
    When the order manager adds the line item
    Then a line item with quantity <added> is added to the order

    Examples:
      | typed | added |
      | 2.9   | 2     |
      | 1e3   | 1000  |
      | 3     | 3     |
      | 10000 | 10000 |

  Scenario: Adding a line one unit above the maximum shows the maximum error
    Given an order manager who has picked an offered product and typed "10001" as its quantity
    When the order manager adds the line item
    Then the quantity error from the add-item validation is shown
    And no line item is added to the order

  Scenario: Changing a stock-tracked line to an unrepresentable quantity skips the stock dialog
    Given an order manager who has typed "99999999999999999999" as the new quantity of the stock-tracked line
    When the order manager saves the quantity
    Then the quantity error from the quantity validation is shown
    And the stock dialog is not opened
    And the line's quantity, the order totals and the stock are unchanged

  Scenario: Changing a line without a stock target to an unrepresentable quantity is refused
    Given an order manager whose order has a line whose catalog product was deleted
    And the order manager has typed "1e999" as that line's new quantity
    When the order manager saves the quantity
    Then the quantity error from the quantity validation is shown
    And the line's quantity and the order totals are unchanged

  Scenario: Changing a stock-tracked line to a valid quantity still asks about stock
    Given an order manager who has typed "4" as the new quantity of the stock-tracked line
    When the order manager saves the quantity
    Then the stock dialog opens for a change to 4 units

  Scenario: A huge typed stock return is clamped to the refunded units
    Given an order manager recording a refund of 2 units of the stock-tracked line
    And the order manager chose to return a partial stock quantity and typed "1e999" for that line
    When the order manager confirms the refund
    Then the refund is recorded
    And exactly 2 units are returned to stock

  Scenario Outline: A typed stock return keeps today's result for ordinary values
    Given an order manager recording a refund of 2 units of the stock-tracked line
    And the order manager chose to return a partial stock quantity and typed "<typed>" for that line
    When the order manager confirms the refund
    Then <returned> units are returned to stock

    Examples:
      | typed | returned |
      | 2.9   | 2        |
      | 1     | 1        |
      | 7     | 2        |

  Scenario Outline: A partial stock return with no unit in total is refused
    Given an order manager recording a refund of 2 units of the stock-tracked line
    And the order manager chose to return a partial stock quantity and typed "<typed>" for that line
    When the order manager confirms the refund
    Then the "choose at least one unit" error is shown for the refund
    And no refund is recorded
    And the product's stock is unchanged

    Examples:
      | typed  |
      | -5     |
      |        |
      | abc    |
      | -1e999 |

  Scenario: Unrepresentable values in both refund fields at once do not fail
    Given an order manager recording a refund who typed "1e999" as the refund quantity and as the stock return of the stock-tracked line
    When the order manager confirms the refund
    Then the "enter at least one unit" error is shown for the refund
    And no refund is recorded
    And the product's stock is unchanged
```

## Files to create/modify
- `app/Concerns/ConvertsTypedIntegers.php` — new trait with `clientInteger(mixed $value): int` (FD-1), and
  `tests/Unit/Concerns/ConvertsTypedIntegersTest.php` for its edges.
- `app/Livewire/Orders/Show.php` — use `clientInteger()` at the three sites (FD-2, FD-3, FD-4); in
  `requestQuantityChange()` route a quantity above `OrderValidationRules::MAX_ITEM_QUANTITY` to
  `saveQuantity()` before the stock-target branch. `refundQuantity()` untouched.
- `tests/Feature/Orders/ShowQuantityCastGuardTest.php` — new (backend-qa), see below.
- Existing `tests/Feature/Orders/ShowLineItems*`, `ShowLineItemStock*`, `ShowRefundStock*` — extend only
  where a listed regression is not already covered.
- The current errors-log entry file (the `docs/errors-log.md` hub names it) — an addendum to the 0109c
  entry: the same cast existed at three more sites, fixed by `clientInteger()`.
- `docs/api/orders.md` — the "Quantity change asks about stock (story 0094)" bullet (line 65, which says
  it "casts `editingQuantities[$itemId]` to `int`"): state the guarded conversion and the FD-3 dialog
  skip; the refund stock-return bullet (line 68, "typed values cast to int"); and the 0109c note that
  three older `(int)` casts are unchanged (line 95).
- No migration, no lang keys, no view change.

Sketch (the contract, not the final code):
```php
private function clientInteger(mixed $value): int
{
    if (is_int($value)) {
        return $value;
    }

    if (is_string($value)) {
        $value = (float) $value;
    }

    if (! is_float($value) || is_nan($value)) {
        return 0; // NAN -> 0, Q-0113-3 (a)
    }

    if (! is_finite($value) || abs($value) >= 1e9) {
        return $value < 0 ? -1_000_000_000 : 1_000_000_000;
    }

    return (int) $value;
}
```

## Tests to perform
New file `tests/Feature/Orders/ShowQuantityCastGuardTest.php`, `Livewire::test(Show::class)`, setup
like `ShowLineItemStockTest.php` (sites 1-2) and `refundStockOrder()` in
`ShowRefundStockTest.php` (site 3). Datasets:
- unsafe: `'99999999999999999999'`, `'1e999'`, `'-1e999'`, `'1e20'`, `1e20` (float),
  `'9223372036854775808'`;
- ordinary: `''`, `'abc'`, `'-5'`, `'0'`, `'2.9'`, `'1e3'`, `'5abc'`;
- boundary: `'10000'` (accepted; the product has a low price so the line fits the `decimal(10,2)` total) and `'10001'` (`max` error).

Every case asserts no exception and, on a refusal, the database unchanged (item quantity, order totals,
stock counters, item count, refund count).

- [x] Site 1 (`newQuantity`): unsafe → `assertHasErrors(['quantity'])`, no new `order_items` row, stock
  unchanged; `'2.9'` adds 2 (pinned); `'1e3'` adds 1000 (pinned); `'10000'` adds, `'10001'` errors;
  regression `'3'` and int `3` add 3.
- [x] Site 2 (`editingQuantities[$itemId]`), two variants: line without a stock target (direct save)
  and line with one (dialog). Positive unsafe values and `'10001'` → error on `quantity`, quantity
  unchanged, `showStockConfirm` false, pending props empty (`pendingStockAction`, `pendingItemId`,
  `pendingQuantity` 0). `'-1e999'` → no 500; expected flow per Q-0113-1. Missing key (the `?? 0`
  branch) → no 500, today's flow. Regressions: a valid change without a stock target saves and
  recalculates; with a stock target the dialog opens and confirming adjusts stock; dismissing leaves
  everything untouched.
- [x] Site 3 (stock-return mode not `'all'`): positive unsafe values → no exception, the line's stock
  return equals the refunded units (asserted on the stock counter after the refund); `'-1e999'`, `'-5'`,
  `''`, `'abc'` → `refund` error, no refund row, stock unchanged;
  `'2.9'` → 2; typed above refunded → refunded. Regressions: mode `'all'` ignores typed garbage; valid
  typed values pass through exactly; an unsafe value in both the refund quantity and the stock-return
  field at once → `refund` error, nothing written (this one stops before site 3).
- [x] Mutation check ([docs/testing/philosophy.md](../../../docs/testing/philosophy.md)): reverting each
  site alone to the bare `(int)` turns its own unsafe case red.
- [x] No browser test (FD-5).

## Expected outcome
No typed quantity on the order detail screen can produce a 500. Out-of-range add/change quantities
show the action's existing `quantity` message and write nothing; a huge typed stock return is clamped
to the refunded units; every ordinary input behaves exactly as today.

## Acceptance criteria
- [x] Each unsafe value at each of the three sites ends without an exception (all Gherkin scenarios
  above pass as feature tests).
- [x] Site 1-2 refusals render on key `quantity` and site 3 refusals on `refund`, using the existing messages; no new lang key.
- [x] A quantity above `MAX_ITEM_QUANTITY` never opens the stock dialog nor sets a pending prop.
- [x] Every ordinary value in the dataset gives the same result as before the change (pinned).
- [x] `refundQuantity()` and its 0109c tests are unchanged.
- [x] The mutation check holds for each site independently.

## Definition of Done
- [x] Tests written and green
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): errors-log addendum; `docs/api/orders.md` lines 65, 68 and 95
- [x] Acceptance criteria met
- [x] Full suite green (in directory chunks on separate databases), Larastan level 7 with 0 errors,
  Pint unscoped clean
- [x] Phase records 2–7 written in this file

## Dependencies, risks, open questions
- Upstream: [0109c](0109c-order-detail-regenerate-and-refund-limit-ui.md) (done).
- Risks: the inputs are live-bound with debounce, so tests set properties directly rather than
  simulating typing; `pendingQuantity` is a `#[Locked] int`, so a saturated value must never reach it
  (FD-3); `refundQuantity()` must stay untouched (FD-4); Larastan level 7 on a `mixed` parameter
  (narrow with `is_int`/`is_string`/`is_float`).
- Open technical questions (Q-0113-1 and Q-0113-3 resolved by the facilitator on 2026-12-18 on
  option (a): `tests/Feature/Orders/ShowRefusedWriteRenderTest.php` already pins today's
  dialog-then-refuse flow for a quantity of 0, so changing it is out of scope):
  - **Q-0113-1 — resolved: (a).** `'-1e999'` at site 2 on a stock-tracked line saturates to `-1_000_000_000`, which is
    not above `MAX_ITEM_QUANTITY`, so FD-3 lets it open the stock dialog (as `'-5'` does today) with
    `pendingQuantity = -1_000_000_000`, while the QA brief lists every unsafe value as "dialog not
    opened". Options: (a) follow FD-3 as written: the dialog opens like for `'-5'`, the stock preview
    is computed from the negative target, and confirming is refused by the action's `min` rule
    (recommended: keeps the settled "only above the maximum skips" rule and today's flow for
    negatives; the test asserts no 500 and nothing written after confirm); (b) also skip the dialog
    below `min:1`, which changes today's flow for `'0'`/`'-5'` (out of the settled scope). Phase 2
    verified that `stockPreview` handles that negative target (units resolve to the returnable ones).
  - **Q-0113-2 — informational.** `newQuantity` is a typed `string` property, so the float `1e20` dataset case at site 1
    reaches the component as the string Livewire/PHP produces (e.g. `'1.0E+20'`); it is still covered
    by the string branch. The float variant is meaningful only at sites 2 and 3 (array-typed props).
  - **Q-0113-3 — resolved: (a).** `(float) $string` never yields `NAN`, but a `NAN` float could reach sites 2 and 3
    through an array prop only if the payload can carry one (JSON cannot). FD-1 must still return a
    defined value: (a) treat `NAN` as 0 (recommended: the action then refuses it at sites 1-2 and
    site 3 returns nothing to stock); (b) saturate it.
  - Out of scope, not verified: `Users/Index.php:606` `(int) $this->roleId` and
    `SalesOverview.php:154,348`; a follow-up story if a review confirms the same defect there.

## Technical tasks
- [x] backend-qa: write `ShowQuantityCastGuardTest.php` (red on the three sites).
- [x] backend-expert: `clientInteger()`, the three call sites, the FD-3 skip; Pint, Larastan.
- [x] Targeted tests, mutation check per site, then the full suite in chunks.
- [x] Hand the errors-log addendum and the `docs/api/orders.md` bullet to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-12-18 — participants: product-owner (facilitator),
  backend-expert, backend-qa.
- Phase 2 (INVEST), 2026-12-30, code-reviewer: **rejected** once, text fixes only: the zero-return, `-1e999`
  and combined refund examples contradicted the pinned `stock_partial_empty` / `nothing_selected` refusals,
  two more `docs/api/orders.md` lines were missing, and AC 2 named only the `quantity` key. Applied as
  written together with the non-blocking notes; all six INVEST criteria pass and FD-1..FD-6 stand.
- Phase 3 (TDD), 2026-12-30: red with 24 of 55 cases failing (the cast exception at each site, and `10001`
  opening the dialog) and the 31 cases that pin today's behaviour passing; green after the change. Mutation
  check: restoring the bare `(int)` at each site alone, and removing the dialog skip, each fails its own cases.
- Phase 4 (security audit), 2026-12-30, appsec-auditor: **APPROVED**, no findings. Two pre-existing notes left
  as they are: a forged `null` for a typed property fails at hydration, and a forged request for a second line
  leaves the first line's pending dialog state (rechecked on apply).
- Phase 5 (final code review), 2026-12-30, code-reviewer: **APPROVED** with three test notes, all applied. The
  first full run then failed `ShowRenderingTest` (no float cast in `Orders/Show.php`), so `clientInteger()`
  moved to the `ConvertsTypedIntegers` trait with its own unit test; the reviewer **APPROVED** the change.
  Full suite on the final code, in parallel blocks on separate databases: Unit + Feature 9278 tests, 7 skipped,
  one failure caused by the blocks sharing the `Storage::fake('public')` folder; all 17 files that use it
  passed again with isolated disks (220 tests). Browser 389 tests, 386 passed, 3 skipped. Pint
  unscoped and Larastan level 7 (0 errors) pass.
- Phase 6 (documentation), 2026-12-30: `docs/api/orders.md`, the errors-log addendum, the directory-structure
  list and the epic digest. **Done.**
- Phase 7 (closure), 2026-12-31: moved to `done/`; link check in both directions; task map and claim registry
  regenerated; PR against `main`.
