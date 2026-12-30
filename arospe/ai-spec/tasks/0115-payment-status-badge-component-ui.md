# [0115] Shared payment-status badge component (frontend)

> **Status: New (drafted 2026-12-30 from an owner decision; Phase 1 debate and Phase 2 INVEST
> pending).** Epic 3 — Customers and orders (follow-up refactor, not in docs/PRD). It comes from open
> question Q-0112-3 of [0112](done/0112-customer-report-screen-ui.md), answered (b) by the owner.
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

## Decisions (proposed, to confirm in Phase 1)
- **FD-1** `<x-payment-status-badge :status="...">` takes the status string and forwards its
  attributes, so the existing `data-test` hooks stay on the badge element.
- **FD-2** The component resolves its own label from `orders.payment_statuses.*`. An unknown value
  does not throw: it renders a zinc badge with the escaped raw string.
- **FD-3** `PaymentStatus` stays without `label()`.
- **FD-4** `paymentStatusLabel` leaves the `Orders\Index` row only if nothing else reads it.
- **FD-5** Out of scope: the inline **order** status badge in `orders/show.blade.php` and the
  invoice badges.

## Gherkin
```gherkin
Feature: The payment status looks the same on every screen

  Scenario Outline: An order's payment status keeps its colour and label
    Given an order whose payment status is <status>
    When a manager sees it in the orders list, the order detail, the dashboard and the customer report
    Then every screen shows the label <label> in <colour>

    Examples:
      | status             | label              | colour |
      | pending payment    | Pending payment    | amber  |
      | partially paid     | Partially paid     | orange |
      | paid               | Paid               | lime   |
      | partially refunded | Partially refunded | blue   |
      | refunded           | Refunded           | zinc   |

  Scenario: The label follows the manager's language
    Given a manager who uses the panel in Spanish
    When they see a partially paid order on any of the four screens
    Then the label reads "Parcialmente pagado"
```

## Files to create/modify
- `resources/views/components/payment-status-badge.blade.php` — new.
- The four views listed above — use the component.
- `app/Livewire/Orders/Index.php` — only for FD-4.
- `tests/Feature/Components/StatusBadgeComponentsTest.php` — the component's cases.
- `tests/Feature/Orders/OrdersListStatusBadgeTest.php` — header comment only; assertions unchanged.
- `tests/Feature/Orders/PaymentStatusConsumersTest.php` — the characterization cases below.

## Tests to perform
- [ ] First, green **before** the move: colour and label of all five statuses on the order detail,
  the dashboard widget and the customer report (the list already has them).
- [ ] Component: five colours and labels, Spanish label, forwarded attributes, unknown value escaped.
- [ ] Regression, assertions unchanged: `OrdersListStatusBadgeTest`, `PaymentStatusConsumersTest`,
  `OverviewRenderingTest`, `OverviewLocaleTest`, `ShowRenderingTest`, `ShowInvoicesPanelTest`,
  `ScreenChartAndTableTest`.
- [ ] No view under `resources/views/livewire` still maps payment statuses to colours.

## Expected outcome
A new payment status or a colour change is made in one file and reaches the four screens.

## Acceptance criteria
- [ ] The four screens use `<x-payment-status-badge>` and no copy of the map remains.
- [ ] Colours, labels, hooks and position are unchanged on the four screens, in both languages.
- [ ] An unknown value degrades to a zinc badge and never to a 500.

## Definition of Done
- [ ] Tests written and green (full suite, unscoped)
- [ ] Code reviewed (code-reviewer)
- [ ] No security findings (appsec-auditor)
- [ ] Documentation updated (docs-keeper): `docs/api/dashboard.md` (shell and badges),
  `docs/architecture/overview.md`, `docs/security/blade-livewire-output-encoding.md` and
  `docs/conventions/directory-structure/config-database-resources-tests.md` (component lists)
- [ ] Acceptance criteria met

## Dependencies, risks, open questions
- **Depends on:** nothing pending ([0112](done/0112-customer-report-screen-ui.md) is done).
  **Blocks:** nothing.
- Risk: a colour lost in the move without a failing test; hence the characterization cases first.
- Open questions: none.
