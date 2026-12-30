# [0115] Shared payment-status badge component (frontend)

> **Status: Done (2026-12-30).** Epic 3 — Customers and orders (follow-up refactor, not in docs/PRD). It comes from open
> question Q-0112-3 of [0112](0112-customer-report-screen-ui.md), answered (b) by the owner.
> Depends on 0112, which is in `done/` (PR #117). No dependents.

## Description
Four screens draw an order's payment status with their own copy of the same colour map. This story
moves the map into one `<x-payment-status-badge>` component, next to `<x-order-status-badge>`, and
uses it in the four screens. A user sees no difference: same colours, labels and position.

Owner decision served (2026-12-30): Q-0112-3 (b), one badge component used by all four screens, as a
separate task.

## Type
frontend | includes database-expert: no

## Verified facts that shaped the story
- The four copies: `resources/views/livewire/orders.blade.php` (~line 84),
  `resources/views/livewire/orders/show.blade.php` (~line 88, hook `order-payment-badge`),
  `resources/views/livewire/dashboard/latest-orders-widget.blade.php` (~line 25, hook
  `dashboard-order-payment-{id}`) and `resources/views/livewire/customers/report.blade.php`
  (~line 150, no hook).
- All four agree: `pending_payment` amber, `partially_paid` orange, `paid` lime,
  `partially_refunded` blue, `refunded` zinc. The dashboard reaches zinc through `default`.
- The label is `__('orders.payment_statuses.'.$value)`. `PaymentStatus` has no `label()` on purpose
  (its docblock), and `Orders\Index` sends a ready-made `paymentStatusLabel` in each row.
- `<x-order-status-badge>` (story 0083 D-5) is the pattern: string `status` prop, forwarded
  attributes, and a zinc badge with the escaped raw string for an unknown value.
- Tests that already fix today's output: `OrdersListStatusBadgeTest` (list: every status, both
  locales; its header comment says the payment cell stays inline) and `PaymentStatusConsumersTest`
  (detail and dashboard: partially paid; dashboard: pending). No test fixes the colour in the report.

## Decisions
- **FD-1** `<x-payment-status-badge :status="...">` takes the status **string**, like the order badge
  (the list has a string; the other three screens pass `->value`), and forwards its attributes, so
  the existing `data-test` hooks stay on the badge element.
- **FD-2** The component resolves the case with `PaymentStatus::tryFrom()` and its label from
  `orders.payment_statuses.*`. An unknown value does not throw and does not print a lang key: it
  renders a zinc badge whose label is the escaped raw string.
- **FD-3** `PaymentStatus` stays without `label()`.
- **FD-4** `paymentStatusLabel` leaves the `Orders\Index` rows, their PHPDoc shapes and the docblock
  sentence about it: `orders.blade.php` is its only reader and no test names the key.
- **FD-5** Out of scope: the inline **order** status maps in `orders/show.blade.php` and
  `customers/show.blade.php`, and the invoice badges.

## Gherkin
```gherkin
Feature: The payment status looks the same on every screen

  Scenario Outline: An order's payment status keeps its colour and label
    Given an order manager who may also view customers
    And an order whose payment status is <status>
    When they see it in the orders list, the order detail, the dashboard and the customer report
    Then every screen shows the label <label> in <colour>

    Examples:
      | status             | label              | colour |
      | pending payment    | Pending payment    | amber  |
      | partially paid     | Partially paid     | orange |
      | paid               | Paid               | lime   |
      | partially refunded | Partially refunded | blue   |
      | refunded           | Refunded           | zinc   |

  Scenario: The label follows the manager's language
    Given an order manager who may also view customers and uses the panel in Spanish
    When they see a partially paid order on any of the four screens
    Then the label reads "Parcialmente pagado"
```

## Files to create/modify
- `resources/views/components/payment-status-badge.blade.php` — new.
- The four views listed above — use the component.
- `app/Livewire/Orders/Index.php` — FD-4.
- `tests/Feature/Components/StatusBadgeComponentsTest.php` — the component's cases and its header comment.
- `tests/Feature/Orders/OrdersListStatusBadgeTest.php` — header comment only; assertions unchanged.
- `tests/Feature/Orders/PaymentStatusConsumersTest.php` and
  `tests/Feature/Customers/Report/ScreenChartAndTableTest.php` — the characterization cases below.
- `tests/Support/Customers/CustomerReportUi.php` — `rowBadges()`, the report's badge probe.

## Tests to perform
Every status case uses literal expected values: colour, English label and Spanish label.

Characterization, green **before** the move and unchanged after it (the list already has them):
- [x] T-1 Order detail: the five statuses on `order-payment-badge` (`PaymentStatusConsumersTest`).
- [x] T-2 Dashboard: the five statuses on `dashboard-order-payment-{id}` (same file).
- [x] T-3 Customer report: the five statuses (`ScreenChartAndTableTest`). The cell has no hook, so the
  test reads the row `report-orders-row-{id}`, requires exactly two badges and takes the second.

Red first (`StatusBadgeComponentsTest`):
- [x] T-4 The component renders colour and label for the five statuses, in both languages.
- [x] T-5 `data-test` and `class` reach the badge element and the colour survives.
- [x] T-6 An unknown value renders zinc, its label **equals** the raw string, and no markup is live.

Regression: `OrdersListStatusBadgeTest` and the existing cases of the files above, assertions
unchanged. No browser test: the output is server-rendered with no new interaction.

## Expected outcome
A colour change is made in one file and reaches the four screens. (A new status still needs its enum
case and its label in both languages.)

## Acceptance criteria
- [x] The four screens use `<x-payment-status-badge>` and no copy of the map remains: `grep -rn
  partially_paid resources/views` finds none (checked in review, not by a test).
- [x] Colours, labels, hooks and position are unchanged on the four screens, in both languages.
- [x] Given an unknown value, the component renders a zinc badge instead of throwing.

## Definition of Done
- [x] Tests written and green (full suite, unscoped)
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor)
- [x] Documentation updated (docs-keeper): `docs/api/dashboard.md` (shell and badges),
  `docs/architecture/overview.md`, `docs/security/blade-livewire-output-encoding.md` and
  `docs/conventions/directory-structure/config-database-resources-tests.md` (component lists),
  `docs/testing/backend/feature-integration-tests.md` (the payment cell no longer stays inline) and
  `docs/api/orders.md` (the "Partially paid" badge text: one component, four screens)
- [x] Acceptance criteria met

## Dependencies, risks, open questions
- **Depends on:** nothing pending ([0112](0112-customer-report-screen-ui.md) is done).
  **Blocks:** nothing.
- Risk: a colour lost in the move without a failing test; hence the characterization cases first.
- Open questions: none.

## INVEST note
Independent: nothing pending. Negotiable: prop type and label source. Valuable: one place to change a
colour, no drift between screens. Estimable/Small: one Blade component and four call sites. Testable:
render tests only.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-12-30 — participants: product-owner seat held by the
  orchestrator, frontend-expert, frontend-qa. Both confirmed the draft's facts. Changes: FD-4 decided,
  a second inline order-status map named out of scope, all five statuses in both languages, the
  report's badge located by row, the source scan moved from a test to a review check.
- Phase 2 (INVEST), 2026-12-30, code-reviewer: **rejected** once, text fix only (B-1: two docs missing
  from the DoD list). Applied exactly as written, with the actor name and helper notes; all six INVEST
  criteria pass and the reviewer asked for no further debate.
- Phase 3 (TDD), 2026-12-30: before the move, the 68 existing and characterization cases passed and the 7
  component cases failed (missing component); after it, all 75 pass with no assertion changed.
- Phase 4 (security audit), 2026-12-30, appsec-auditor: **APPROVED**, no findings.
- Phase 5 (final code review), 2026-12-30, code-reviewer: **APPROVED** subject to the full suite, with four
  non-blocking notes, all applied. Full suite, unscoped, blocks on separate databases: Unit + Feature
  9211 tests, 9204 passed, 7 skipped; Browser 389 tests, 386 passed, 3 skipped. Pint unscoped, Larastan
  level 7 (0 errors) and `npm run build` pass.
- Phase 6 (documentation), 2026-12-30: the six docs of the DoD and the epic digest. **Done.**
- Phase 7 (closure), 2026-12-30: moved to `done/`; link check in both directions; task map and claim
  registry regenerated; PR against `main`.
