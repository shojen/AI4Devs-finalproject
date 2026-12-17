# [0109a] Orders list: invoice send button, and the order invoicing read side (frontend)

> **Status: Done (closed 2026-12-17).** Epic 6 — Invoicing (ad-hoc; requested by the
> owner on 2026-11-14, not yet in docs/PRD). First of three stories split from the former 0109
> (INVEST "Small", approved 2026-11-15). Blocked on
> [0104](0104-send-invoice-by-email-backend.md), [0106a](0106a-mark-as-paid-invoice-shortcut-and-real-income-backend.md),
> [0107](0107-corrective-invoice-on-refund-and-cancellation-backend.md) and
> [0108](0108-regenerate-invoices-after-order-edit-backend.md) (their refusals are what the
> read side mirrors). Dependents: [0109b](../in-progress/0109b-order-detail-invoices-panel-ui.md),
> [0109c](../0109c-order-detail-regenerate-and-refund-limit-ui.md),
> [0110](../0110-billing-section-ui.md) and [0110a](../0110a-billing-collect-and-undo-ui.md)
> (through `forInvoices`).

## Description
Every orders-list row gains one button that sends the order's invoice: "Issue and send" when the
order has no live invoice, "Send invoice" when an invoice was never sent, "Resend (copy)" when
everything was already sent; disabled with the reason when the order's state blocks sending. A
confirmation dialog names the recipient. The story also ships `DescribeOrderInvoicing`, the
single read collaborator that tells every invoice screen which invoice action is available and
why not, proven equal to the actions by a parity test.

Request item served (owner, 2026-11-14, translated):
> 2. In the orders list, a button on every row sends the invoice; if it was already sent when the
> order was placed, it is sent as a copy. Inside the order the invoice can also be resent or
> downloaded.

The "inside the order" half is [0109b](../in-progress/0109b-order-detail-invoices-panel-ui.md).

Binding owner decisions and accepted defaults:
- U-3 (owner decision, 2026-11-14): the invoice can be issued and sent automatically on order
  creation; otherwise the manager issues it by hand.
- Orchestrator default (2026-11-14, owner may overturn): "the orders-list row button on an order
  with no invoice issues the invoice for the whole uninvoiced amount and sends it, after a
  confirmation".

## Type
frontend + bounded backend (related_task_id: 0104, 0106a, 0107, 0108) | includes database-expert: no

The story also touches two backend actions (`SendInvoice`, `SendOrderInvoices`) to add the
per-order send throttle (FD-9). It stays one story: 0104 assigned the resend limit to this story
(`docs/api/invoices.md`, epic-6 digest L1), and there is no database change. This is a deliberate
exception to the full-stack split rule (`docs/workflow/task-files-links-and-ordering.md`), recorded
in the Phase records.

## Ownership across the split
- **0109a (this story):** `DescribeOrderInvoicing` (all three forms) and its parity, query-count
  and reachability tests; the list row button, dialog and `sendInvoices()`; the reflection-test
  edit; the per-order send throttle (`ThrottleInvoiceSend`, FD-9) in both send actions; the
  `INVOICING_TABLES` scope of `DomainQueryLog`.
- **[0109b](../in-progress/0109b-order-detail-invoices-panel-ui.md):** the order-detail invoices panel, figures,
  debt line, shared badge component, download, per-invoice send/resend, order-level send in the
  panel, collect/undo, `ListCollectionPaymentMethods`, `PaymentMethodCode::defaultPaymentType()`,
  and the `Show::invoicing` computed.
- **[0109c](../0109c-order-detail-regenerate-and-refund-limit-ui.md):** out-of-date callout,
  regenerate dialog, refund/cancel controls disabled with reasons, refund-cap display.
- **Not here:** the order-detail payment line (0106a FD-10), the `PartiallyPaid` badge arm
  (0106 FD-9), `canMarkAsPaid()` (0106a FD-8).

## Verified facts that shaped the story (2026-11-15)
- `App\Livewire\Orders\Index` (view `resources/views/livewire/orders.blade.php`) loads **every**
  order (no pagination) with `customer` `withTrashed()` and maps rows to arrays (`canMarkPaid`
  etc.). Its only mutating method is `markAsPaid()`; `confirmMarkAsPaid(string $orderId)` stores a
  `#[Locked] ?string $confirmingPaidOrderId` only when the id is a listed row; the
  `confirmingPaidRow` computed re-derives the row; `markAsPaid()` re-loads the order, calls the
  action unconditionally, toasts the first validation message, lets `AuthorizationException` 403.
- A reflection test in `tests/Feature/Orders/IndexTest.php` pins the exact public method list
  (allow-list) of `Orders\Index`; a new public method fails it until edited on purpose.
- The list hides controls the actor may not use (`canMarkPaid` hidden, never disabled). The
  page uses `<x-confirm-dialog>` for mark-as-paid. Hooks `order-row-{id}`, `view-order-{id}`,
  `mark-as-paid-{id}` exist.

## Backend contracts used
- `SendOrderInvoices::__invoke(Order $order): list<InvoiceDelivery>` (0104) — logged
  `authorize('send')` (`invoices.send`); with a live standard invoice: one mail with every live
  standard invoice and every unsent corrective, each original or copy by its own history
  (original = no delivery other than `failed`); with no live standard invoice and uninvoiced >
  0: "Issue and send", which also requires `invoices.create`, pre-checks (customer present and
  not deleted, usable e-mail, not cancelled, not out of date, issuer data complete), issues the
  whole uninvoiced amount in its own transaction, then sends it as the original; nothing to send:
  refused; more than 10 attachments: refused. State refusals: `ValidationException` keyed
  `invoice` (`invoices.errors.*`); issued but delivery failed: `ValidationException` keyed
  `delivery` (`invoices.errors.issued_but_not_queued`); permission: `AuthorizationException`
  only. Each returned delivery reaches its `invoice` and carries `recipient_email`, `is_copy`,
  `status`. A double click yields exactly one original (invoice row lock, 0104 FD-1).
- `SendInvoice::__invoke(Invoice $invoice): InvoiceDelivery` (0104), `CollectInvoice`,
  `UndoInvoiceCollection` (0106), `MarkOrderAsPaid` + `Order::canMarkAsPaid()` (0106a),
  `RecordRefund`, `CancelOrder`, `Order::isRefundable()`, `isManuallyCancellable()`,
  `maxRefundableAmount()` (0107), `RegenerateOrderInvoices` and `PlanRegeneration` (0108),
  `ComputeOrderInvoiceBalance` with `netCollected`, `debt`, `isLegacy` (0101b/0106),
  `Order::isInvoiceOutOfDate()` (0101b), `Invoice::latestDelivery()` (`ofMany` on the UUIDv7
  key), `InvoiceDeliveryStatus` (`Queued`, `Sent`, `Failed`).
- `InvoicePolicy`: `viewAny`/`view` (`invoices.view`), `create` (`invoices.create`), `send`
  (`invoices.send`), `collect`/`uncollect` (`invoices.collect`).
- `MarkOrderAsPaid` refusal chain (0106a, verified 2026-12-16): `assertMarkable` refuses, first
  match wins, with `orders.payment.cancelled_blocked` (status `Cancelled`),
  `orders.payment.out_of_date` (`isInvoiceOutOfDate()`), `orders.payment.refunded_blocked`
  (payment status `PartiallyRefunded`/`Refunded`), `orders.payment.already_paid`
  (`! canMarkAsPaid()`). Then, when `needsInvoiceToMarkAsPaid()` (billable minus the sum of
  `invoices.total` > 0), it issues through `IssueInvoiceForOrder` -> `CreateStandardInvoice`,
  which can also refuse with `invoices.errors.issuer_incomplete` (issuer legal name, tax id or
  address line 1 blank in `invoice_settings`, singleton read with `InvoiceSetting::defaults()`
  fallback) and `invoices.errors.customer_missing` (customer row gone even `withTrashed`). Every
  refusal is rethrown on key `payment_status` with the message unchanged. `invoices.create` is a
  permission check, not state: the ungated describer does not report it.

## Backend class owned by this story: `App\Actions\Invoices\DescribeOrderInvoicing`
Read-only, constructor-free, **ungated by design**: it holds no permission data and reads state
the caller may already see; every caller sits behind `orders.view` or `invoices.view`, and the
view asks the policy for permissions. Reason keys are the exact lang keys of the refusals the
actions throw (`invoices.errors.*`, `orders.*`); the describer never invents its own.

- `__invoke(Order $order): array{figures: array{total: string, billable: string, netInvoiced:
  string, uninvoiced: string, collected: string, debt: string, isLegacy: bool}, send: array{mode:
  'issue_and_send'|'send'|'resend'|'none', reasonKey: ?string, recipientUsable: bool,
  recipientEmail: ?string}, regenerate: array{available: bool, reasonKey: ?string}, markPaid:
  array{available: bool, reasonKey: ?string}, refund: array{stateAllowed: bool, reasonKey:
  ?string}, cancel: array{blockedReasonKey: ?string}, invoices: list<array{id: string, number:
  string, type: InvoiceType, issuedAt: CarbonImmutable, total: string, remaining: string, state:
  'live'|'voided'|'corrective', correctsNumber: ?string, collected: bool, collectedAt:
  ?CarbonImmutable, collectionType: ?OrderPaymentType, collectionMethodName: ?string, canSend:
  bool, sendReasonKey: ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool,
  undoReasonKey: ?string, lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool,
  recipientEmail: string, at: CarbonImmutable, failureReason: ?string}}>}` — `invoices` ordered
  `issued_at desc, id desc`; `figures` from `ComputeOrderInvoiceBalance`; `markPaid.reasonKey` =
  the first of `orders.payment.cancelled_blocked`, `orders.payment.out_of_date`,
  `orders.payment.refunded_blocked`, `orders.payment.already_paid` that applies, in that order;
  else, when an invoice must be issued (`needsInvoiceToMarkAsPaid()`),
  `invoices.errors.issuer_incomplete`, then `invoices.errors.customer_missing`; else null;
  `markPaid.available` = `reasonKey` is null. `invoices.errors.number_collision` (a race at issue
  time) and the numbering refusals `invoice-settings.numbering.clock_skew` / `overflow`
  (`AllocateInvoiceNumber`) are out of the describer's scope and of the parity dataset; the
  in-transaction `already_paid` re-check of `MarkOrderAsPaid` (nothing to issue and no live
  uncollected invoice) is unreachable with consistent data and not mirrored; `refund.stateAllowed` = `isRefundable()` and not out of date;
  `cancel.blockedReasonKey` = `orders.cancellation.collected_invoices` when a live invoice is
  collected (cancel stays allowed while out of date, 0107 FD-10); `regenerate` from
  `PlanRegeneration` (`blockedReasonKey`) and the out-of-date mark.
- `forOrders(Collection $orders): array<string, array{send: array{mode, reasonKey,
  recipientUsable}, markPaid: array{available, reasonKey}}>` — keyed by order id, **at most 4
  queries whatever N**: one `whereIn('order_id')` invoices read (also giving the invoice total sum
  for `needsInvoiceToMarkAsPaid`), one latest-delivery read, one `Customer::withTrashed()` read,
  one `invoice_settings` singleton read; the orders are already loaded. The invoice total sum
  that `needsInvoiceToMarkAsPaid()` needs comes from that single invoices read (set as the
  `invoices_sum_total` attribute or computed in place), never a per-order `loadSum`. The throttle
  state comes from **one** `ThrottleInvoiceSend::throttledOrderIds()` call (one cache `many()`
  read, no write), so with the default `CACHE_STORE=database` the batch adds at most one `cache`
  statement whatever N.
  No `recipientEmail` in the batch form.
- `forInvoices(Collection|array $invoices): array<string, array{canSend: bool, sendReasonKey:
  ?string, canCollect: bool, collectReasonKey: ?string, canUndo: bool, undoReasonKey: ?string,
  lastDelivery: ?array{status: InvoiceDeliveryStatus, isCopy: bool, recipientEmail: string, at:
  CarbonImmutable, failureReason: ?string}}>` — each element an `Invoice` or an invoice id string
  (ids resolved with one `whereKey()` read); same 4-query budget. Used by 0110 and 0110a.

Send-mode rule (mirrors 0104 FD-7): `issue_and_send` = no live standard invoice and uninvoiced >
0; `send` = at least one live standard invoice or unsent corrective never delivered (no delivery
other than `failed`); `resend` = live invoices exist and every one already has a `queued` or
`sent` delivery; `none` = nothing to send. `reasonKey` is set when the mode exists but the action
would refuse (out of date, customer deleted, e-mail unusable, cancelled, issuer incomplete, too
many attachments) or when the mode is `none` (nothing to send). `invoices.errors.send_throttled`
(FD-9) comes **first** among the state reasons, before every other one including nothing to send,
whenever the order is in `ThrottleInvoiceSend::throttledOrderIds()` (the same condition as
`RateLimiter::tooManyAttempts('invoice-send:order:{orderId}', 5)`, read without writing), because
the actions check it before any state read; every describer form, `__invoke` included, uses the
batch read, so the describer never writes; the same applies to `forInvoices`' `sendReasonKey`
(keyed by the invoice's order). `lastDelivery.failureReason` is
0104's sanitised text (max 500 characters, no paths, credentials or e-mail addresses).

## Backend change owned by this story: per-order send throttle (FD-9)
- New `App\Actions\Invoices\ThrottleInvoiceSend`, used by `SendInvoice` and `SendOrderInvoices`
  right after the `send` authorization and before any state read or issue.
- Key per **order**, whoever sends and through whichever action: `invoice-send:order:{orderId}`;
  **5 recorded sends per order in a fixed 3600 s window** that starts at the first counted send
  (`RateLimiter`, decay 3600 s); both actions share the counter. Sends of the 0105 automatic path
  never count.
- Read side for the describer: `throttledOrderIds(list<string> $orderIds): list<string>` reads
  every counter key and its `:timer` key in one `Cache::store(config('cache.limiter'))->many()`
  call (counter >= 5 and timer present = throttled) and never writes (unlike `tooManyAttempts`,
  which may `resetAttempts`).
- Checked with `tooManyAttempts` before any work; consumed (`hit`) only after the call actually
  recorded its deliveries, once per successful call (one e-mail) whatever its attachment count. A
  refused or failed send consumes nothing. Check-then-hit is not atomic; a concurrent overshoot is
  accepted (the limit bounds abuse, it is not exact).
- Over the limit: `ValidationException` keyed `invoice` with the new key
  `invoices.errors.send_throttled`, and a refusal log through
  `LogRefusedPrivilegedAttempt::log($actor, 'send_rate_limited')` gated to once per window
  exactly like `App\Actions\Users\CreateUser` (a second `RateLimiter::attempt` on an
  `invoice-send-log:` key, one attempt per 3600 s). No delivery, no invoice issued.
- The automatic issue-and-send of 0105 (system, calls `RecordInvoiceDeliveries` directly) is
  **not** throttled.
- Lang `lang/{en,es}/invoices.php`, `errors.send_throttled`: en "Too many sends for this order.
  Try again later." / es "Demasiados envíos para este pedido. Inténtalo más tarde."

## Test support change: `DomainQueryLog` invoicing scope
`tests/Support/Dashboard/DomainQueryLog.php` counts only `TABLES` (`users`, `products`,
`product_variants`, `media`, `blog_posts`, `orders`, `customers`), and the dashboard tests assert
exact counts over that list. The story adds an optional `?array $tables = null` parameter to
`capture()` and `statements()` (null = `TABLES`, so dashboard callers are unchanged) and a new
constant `INVOICING_TABLES = ['orders', 'customers', 'invoices', 'invoice_deliveries',
'invoice_settings']`. D-4 and T-12 measure with
`DomainQueryLog::statements($callback, DomainQueryLog::INVOICING_TABLES)`; D-4 also runs once
with `config(['cache.default' => 'database'])` (tests pin `CACHE_STORE=array`) and asserts at most
one `SELECT` on `cache` for 1 and for 30 orders (the database store's own expired-row cleanup
`DELETE` inside `many()` is allowed and bounded) (measured with `['cache']` as the table scope).

## Component changes: `App\Livewire\Orders\Index`
- Row array gains `invoiceSend: array{mode: string, reasonKey: ?string}` from one
  `DescribeOrderInvoicing::forOrders()` call inside `orders()` (docblock shapes updated).
- Computeds: `canSendInvoices` (`Gate::allows('send', Invoice::class)`), `canCreateInvoices`
  (`Gate::allows('create', Invoice::class)`), `confirmingSendRow` (the row of
  `$confirmingSendOrderId` when its `invoiceSend` is usable, plus `recipientEmail` read through
  `DescribeOrderInvoicing::__invoke()` for that one order only after `canSendInvoices`; never
  stored as state).
- State: `public bool $showSendConfirm = false`; `#[Locked] public ?string $confirmingSendOrderId = null`.
- `confirmSendInvoices(string $orderId)`: no-op unless the id is a listed row whose mode is not
  `none`, whose `reasonKey` is null, and (for `issue_and_send`) `canCreateInvoices`; then opens
  the dialog. No authorization (mirrors `confirmMarkAsPaid`: a forged opener opens nothing; a
  forged `sendInvoices()` reaches the action, which refuses and logs).
- `dismissSendInvoices()`: closes and clears.
- `sendInvoices(SendOrderInvoices $sendOrderInvoices)`: re-load the order by the locked id (gone:
  close + danger toast `orders.payment.not_found`); call the action unconditionally; `catch
  ValidationException`: key `delivery` -> warning toast `orders.invoice_send.issued_not_queued`,
  otherwise danger toast with the first message; success toast
  `orders.invoice_send.queued` (`:numbers`, `:email` from the returned deliveries); always close
  the dialog and `unset($this->orders, $this->confirmingSendRow)`. `AuthorizationException` is
  not caught (403, already logged). Clearing the locked id on the first call makes a second call
  a silent no-op.

## View and hooks
- Actions cell (`flex flex-wrap gap-2`), beside View and Mark as paid, rendered only when
  `canSendInvoices`; every branch carries `data-test="send-invoice-{id}"`:
  - `issue_and_send`: "Issue and send" (`document-plus`); without `canCreateInvoices` disabled,
    tooltip `orders.invoice_send.needs_create`;
  - `send`: "Send invoice" (`paper-airplane`);
  - `resend`: "Resend (copy)" (`arrow-path`);
  - a `reasonKey` or mode `none`: disabled, tooltip `__($reasonKey)`.
  A disabled button sits in `<flux:tooltip>` around a `<span>` (tooltips do not fire on disabled
  buttons).
- Dialog `<x-confirm-dialog>` (`data-test="send-invoice-dialog"`): order number, the mode text
  (original / copy / issue then send, with the attachment count), the recipient e-mail; confirm
  `data-test="send-invoice-confirm"` with `wire:loading.attr="disabled"` and
  `wire:target="sendInvoices"`; dismiss `data-test="send-invoice-dismiss"`.

## Lang keys (`lang/{en,es}/orders.php`, group `invoice_send`, key parity)
| Key | en | es |
| --- | --- | --- |
| `issue_and_send` | Issue and send | Emitir y enviar |
| `send` | Send invoice | Enviar factura |
| `resend` | Resend (copy) | Reenviar (copia) |
| `needs_create` | You also need permission to issue invoices | También necesitas permiso para emitir facturas |
| `dialog_title` | Send the invoice of order :number? | ¿Enviar la factura del pedido :number? |
| `dialog_original` | The customer receives the invoice at :email. | El cliente recibe la factura en :email. |
| `dialog_copy` | The customer receives a copy at :email. | El cliente recibe una copia en :email. |
| `dialog_issue` | An invoice for :amount is issued (it takes the next number) and sent to :email. | Se emite una factura de :amount (toma el siguiente número) y se envía a :email. |
| `dialog_count` | :count invoices in one e-mail | :count facturas en un solo correo |
| `queued` | Invoice :numbers queued for sending to :email. | Factura :numbers en cola para enviarse a :email. |
| `issued_not_queued` | The invoice was issued but could not be queued. Send it from the order. | La factura se emitió, pero no se pudo poner en cola. Envíala desde el pedido. |

Refusal reasons reuse the action keys (`invoices.errors.*`, `orders.*`).

## Decisions
- **FD-1 One read collaborator decides modes and reasons.** Otherwise the list, the panel, the
  Billing rows and the dialogs would each re-implement about twelve rules of 0104/0106/0107/0108
  and drift. Enforcement stays in the actions; the describer is a hint.
- **FD-2 Parity by test, not by shared code** (resolves QA gap G-3). Sharing the actions' guard
  code would need patches to composed stories; instead a dataset of order/invoice states x actions
  asserts "the describer allows if and only if the action does not refuse, and the reason key
  equals the thrown message key".
- **FD-3 Button absent without `invoices.send`; disabled with a reason for state blocks**
  (BR-0109-1, BR-0109-5, list convention). "Issue and send" without `invoices.create` is the one
  permission-driven disabled state (BR-0104-7), because the actor can still send other orders.
- **FD-4 "Resend (copy)" is shown on a fully sent order** (Q-2, facilitator decision). Reason:
  request item 2 asks for the copy from the row; 0104 decides copy vs original per invoice.
- **FD-5 Every send is confirmed, "Issue and send" included.** An e-mail cannot be recalled and
  issuing consumes a number.
- **FD-6 The recipient e-mail is read per render after the send check, never kept in state or
  logged.** Its only appearances are the dialog and the success toast.
- **FD-7 The reflection allow-list is edited on purpose** (BR-0109-6): it admits
  `confirmSendInvoices`, `dismissSendInvoices`, `sendInvoices` and the three computeds; the class
  docblock now names `markAsPaid()` and `sendInvoices()` as the list's two writers.
- **FD-8 Batch read with a fixed query budget.** The list loads every order; `forOrders()` must
  stay at four queries whatever N.
- **FD-9 Per-order send throttle in the actions, not the screen** (orchestrator default
  2026-12-16, owner may overturn; Q-0109a-3). 0104 left resend unlimited and assigned the limit to
  the screen stories. Placing it in `SendInvoice`/`SendOrderInvoices` covers this list, 0109b,
  0110/0110a and forged Livewire calls with one rule. Keying it per order protects the recipient
  from mail-bombing whoever sends. 5 recorded sends per order per hour; refused and failed sends
  do not count; the 0105 automatic send is not throttled; the refusal is logged once per window.

## Gherkin
```gherkin
Feature: Send the invoice from the orders list

  Scenario: A store manager sends the invoice from the orders list
    Given a store manager with permission to send invoices, and an order with an invoice never sent
    When she confirms sending the invoice from the order's row
    Then she is told the invoice is queued for the customer's e-mail
    And the invoice's last delivery is the original

  Scenario: Sending again from the list sends a copy
    Given a store manager with permission to send invoices, and an order whose invoice was already sent
    When she confirms resending from the order's row
    Then the customer is sent a copy

  Scenario: Issue and send for an order without an invoice
    Given a store manager with permission to send and create invoices, and an order without an invoice
    When she confirms "Issue and send" from the order's row
    Then an invoice for the whole order is issued and sent as the original

  Scenario Outline: The row button reflects what can be done
    Given a store manager with permission to send invoices, and an order that <situation>
    When she opens the orders list
    Then the row shows <button>

    Examples:
      | situation                                   | button                           |
      | has no invoice                              | "Issue and send"                 |
      | has an invoice never sent                   | "Send invoice"                   |
      | has only invoices already sent              | "Resend (copy)"                  |
      | has an out-of-date invoice                  | a disabled button explaining why |
      | belongs to a customer with no usable e-mail | a disabled button explaining why |

  Scenario: Issue and send needs permission to issue
    Given a store manager who may send but not create invoices, and an order without an invoice
    When she opens the orders list
    Then the row's "Issue and send" button is disabled and says she also needs permission to issue invoices

  Scenario: A user who may not send invoices has no send button
    Given a sales assistant without permission to send invoices
    When she opens the orders list
    Then no order row offers to send an invoice

  Scenario: A double click sends one original
    Given a store manager with permission to send invoices, and an order with an invoice never sent
    When she presses the confirm button twice quickly
    Then exactly one original is sent

  Scenario: Sending is limited per order
    Given a store manager with permission to send invoices, and an order with 5 sends counted in the current window
    When she opens the orders list
    Then the row's send button is disabled and says there were too many sends for this order
    And no further e-mail for that order is accepted until the window ends

  Scenario: An invoice that was issued but not queued is reported
    Given a store manager with permission to send and create invoices, and a queue that refuses jobs
    When she confirms "Issue and send" for an order without an invoice
    Then she is told the invoice was issued but must be sent from the order
    And the row now offers "Send invoice"
```

## Files to create/modify
- `app/Actions/Invoices/DescribeOrderInvoicing.php` (new).
- `app/Actions/Invoices/ThrottleInvoiceSend.php` (new); `app/Actions/Invoices/SendInvoice.php`,
  `app/Actions/Invoices/SendOrderInvoices.php` (throttle call, FD-9).
- `lang/{en,es}/invoices.php` — `errors.send_throttled`.
- `tests/Support/Dashboard/DomainQueryLog.php` — optional `$tables` parameter, `INVOICING_TABLES`.
- `app/Livewire/Orders/Index.php`, `resources/views/livewire/orders.blade.php`.
- `lang/{en,es}/orders.php` — `invoice_send.*`.
- `tests/Feature/Orders/IndexTest.php` (allow-list), new `tests/Feature/Orders/IndexSendInvoiceTest.php`,
  `tests/Feature/Invoices/DescribeOrderInvoicingTest.php`,
  `DescribeOrderInvoicingParityTest.php`, `DescribeOrderInvoicingQueryCountTest.php`,
  `DescribeOrderInvoicingReachabilityTest.php`, `InvoiceSendThrottleTest.php`; browser
  `tests/Browser/Orders/InvoiceSendTest.php`.

## Tests to perform
Real `RolePermissionSeeder`, `Notification::fake()` / `Queue::fake()` as 0104 does, `Pdf::fake()`,
`Log::spy()`, factories for invoices and deliveries.

Read side
- [x] D-1 `__invoke` shape and figures equal `ComputeOrderInvoiceBalance` for: no invoice,
  legacy paid (`isLegacy` true, debt 0.00), one live uncollected, 600 collected + 400 not,
  voided with corrective, cancelled.
- [x] D-2 Parity dataset (FD-2): states x {`SendOrderInvoices`, `SendInvoice`, `CollectInvoice`,
  `UndoInvoiceCollection`, `MarkOrderAsPaid`, `RecordRefund` state check, `CancelOrder` collected
  block, `RegenerateOrderInvoices`}: allowed iff the action succeeds (run in a rolled-back
  transaction with an all-permissions actor), reason key equals the thrown message key. Rows
  include, for `MarkOrderAsPaid`, each of the four `orders.payment.*` refusals, "must issue +
  issuer incomplete" and "must issue + customer missing"; and, for both send actions, "throttled"
  (5 recorded sends in the window, seeded per row with `RateLimiter::hit` on that row's own
  order, since the cache counter is not rolled back with the database transaction).
- [x] D-3 Send-mode dataset: issue_and_send, send (incl. only failed deliveries), resend, none,
  unsent corrective after a voided invoice.
- [x] D-4 `forOrders` and `forInvoices` (models and ids): at most 4 queries for 1 and for 30
  orders, measured with `DomainQueryLog::statements($callback, DomainQueryLog::INVOICING_TABLES)`;
  with the database cache store, at most 1 `cache` `SELECT` (plus the store's bounded expired-row
  cleanup) and no application cache write (no put/increment/forget through the repository) for 1
  and for 30 orders; results equal `__invoke` slice by slice.
- [x] D-5 Reachability: only `Orders\Index`, `Orders\Show` and (when they exist) the 0110/0110a
  components reference the class.
- [x] D-6 `failureReason` never contains an e-mail address or a path.

Throttle (`tests/Feature/Invoices/InvoiceSendThrottleTest.php`, FD-9)
- [x] S-1 5 sends of one order succeed; the 6th is refused on key `invoice` with
  `invoices.errors.send_throttled`, no delivery recorded, no invoice issued.
- [x] S-2 The refusal is logged (`send_rate_limited`) once per window, not once per refused call.
- [x] S-3 Refused sends (any state refusal) and failed sends (`issued_but_not_queued`) do not
  consume the quota.
- [x] S-4 Per-order isolation: another order of the same customer and actor still sends.
- [x] S-5 `SendInvoice` and `SendOrderInvoices` share the counter.
- [x] S-6 The automatic issue-and-send path (0105) is not throttled.
- [x] S-7 Existing `DomainQueryLog` dashboard callers are unchanged (null `$tables` = `TABLES`).
- [x] S-8 `throttledOrderIds()` agrees with `tooManyAttempts` (under, at, over the limit, expired
  timer) and makes no application cache write (asserted on cache events, not on raw `DELETE`
  statements, since the database store prunes expired rows inside `many()`).

Component level
- [x] T-1 Dataset situation x actor (`send` only; `send` + `create`; none): label, disabled
  reason (`out_of_date`, `customer_deleted`, `customer_email_unusable`, `issuer_incomplete`,
  `send_throttled`, nothing to send) or absence; "Issue and send" without `create` disabled with
  `needs_create`.
- [x] T-2 Absence asserted on the DOM: `assertDontSeeHtml('data-test="send-invoice-'.$id.'"')`.
- [x] T-3 Never sent: `confirmSendInvoices` then `sendInvoices`: one original delivery, dialog
  closed, success toast with number and e-mail.
- [x] T-4 Already sent: copy delivery.
- [x] T-5 No invoice, uninvoiced > 0: invoice issued for the whole uninvoiced amount, one original.
- [x] T-6 Unusable e-mail, soft-deleted customer, out of date, throttled, forced past the UI: danger toast
  with the action's message, no delivery, no invoice issued.
- [x] T-7 `sendInvoices` called twice after one confirm: one original only; the second call is a
  silent no-op.
- [x] T-8 `confirmSendInvoices` with an unlisted id or a disabled row: no-op, id stays null.
- [x] T-9 `set('confirmingSendOrderId', $other)` refused (`#[Locked]`).
- [x] T-10 Without `invoices.send`, `sendInvoices` called directly: 403, one logged refusal, no
  delivery; "Issue and send" without `invoices.create`: 403, logged, no invoice.
- [x] T-11 Reflection allow-list equals the edited list (FD-7).
- [x] T-12 The total number of statements the list render runs (every table, `DB::listen`) with
  20 invoiced orders equals that with 2 (bounded; catches an N+1 on any table, `invoice_lines` or
  `payment_methods` included).
- [x] T-13 `delivery` refusal: warning toast, invoice exists, row mode becomes `send` after refresh.
- [x] T-14 The recipient e-mail is not a public property and not in any log line.
- [x] T-15 en/es keys with parity; no raw key rendered.

Browser level (bounded waits, `assertNoJavaScriptErrors`)
- [x] B-1 Click `send-invoice-{id}`, the dialog shows number and recipient, confirm, toast; after
  refresh the label is "Resend (copy)".
- [x] B-2 Two rapid clicks on `send-invoice-confirm`, then (after a bounded wait) one delivery
  row (the race itself is 0104's concurrency test).
- [x] B-3 Disabled branch: hovering the wrapper shows the reason tooltip.
- [x] B-4 Phone viewport: the actions cell wraps, no horizontal page scroll.

## Expected outcome
From the orders list a manager sends, resends as a copy, or issues and sends an order's invoice
after one confirmation, and sees why the button is disabled when it is; every invoice screen can
ask one tested collaborator what is possible.

## Acceptance criteria
- [x] `DescribeOrderInvoicing` exists with the three forms above, parity-tested against the
  actions (the `markPaid` rule mirrors `MarkOrderAsPaid`'s full refusal chain), within the 4-query
  budget measured over `DomainQueryLog::INVOICING_TABLES`, reachable only from the listed
  components.
- [x] Both send actions refuse a 6th recorded send of one order within an hour with
  `invoices.errors.send_throttled`, log it once per window, and do not throttle the automatic
  0105 send; the describer reports the throttled state.
- [x] `DomainQueryLog` gains the optional table scope without changing the dashboard tests.
- [x] The row button follows FD-3/FD-4 and the send-mode rule; disabled states show the action's
  own reason.
- [x] Every send is confirmed; success, refusal and issued-not-queued are reported by toast.
- [x] Forged openers, locked-id writes and unauthorized sends are refused (logged by the action).
- [x] The reflection allow-list is edited deliberately.
- [x] en/es keys with parity.

## Definition of Done
- [x] Tests written and green
- [x] Code reviewed (code-reviewer)
- [x] No security findings (appsec-auditor) — e-mail disclosure, forged sends, send throttle
- [x] Documentation updated (docs-keeper): `docs/api/orders.md` (list writers, row button),
  the invoices API doc (`DescribeOrderInvoicing`; `docs/api/invoices.md` loses the "No rate
  limit on resend" limitation and documents the per-order send throttle)
- [x] Acceptance criteria met
- [x] Pint unscoped, Larastan level 7, full suite green

## Dependencies, risks, open questions
- Upstream (final list): [0104](0104-send-invoice-by-email-backend.md),
  [0106a](0106a-mark-as-paid-invoice-shortcut-and-real-income-backend.md),
  [0107](0107-corrective-invoice-on-refund-and-cancellation-backend.md),
  [0108](0108-regenerate-invoices-after-order-edit-backend.md) (transitively 0101b and 0106). The
  send dialog texts (`orders.invoice_send.dialog_*`) and hooks `send-invoice-dialog` /
  `send-invoice-confirm` are reused by [0110](../0110-billing-section-ui.md).
- Risk: the parity test is the only guard against drift; any later change to an action's refusal
  must update the describer in the same story (stated in the class docblock).
- Risk: the list has no pagination; the 4-query budget bounds queries, not hydration of a very
  large store (pre-existing).
- Open questions recorded for the owner (proceeding on the recommended option; none blocks
  Phase 3):
  - Q-0109a-1 Row button on an order with no invoice: (a) "Issue and send" after a confirmation
    (recommended, orchestrator default); (b) disabled, issuing only from Billing.
  - Q-0109a-2 Fully sent order: (a) "Resend (copy)" offered (recommended, FD-4); (b) hidden.
  - Q-0109a-3 Resend rate limit: (a) per order, 5 recorded sends per hour, enforced in
    `SendInvoice`/`SendOrderInvoices`, refused and failed sends not counted, the 0105 automatic
    send not throttled (recommended, FD-9: one rule covers every screen and forged calls, and it
    protects the recipient whoever sends); (b) per actor, in each screen component; (c) a
    different limit or window chosen by the owner.

## Technical tasks
- [x] Red tests: describer (shape, parity, query count, reachability), throttle, list component,
  browser.
- [x] `DomainQueryLog`: optional `$tables` parameter on `capture()`/`statements()` and
  `INVOICING_TABLES`.
- [x] `ThrottleInvoiceSend` and its call in `SendInvoice`/`SendOrderInvoices`; lang
  `invoices.errors.send_throttled` en/es.
- [x] `DescribeOrderInvoicing` with `__invoke`, `forOrders`, `forInvoices`.
- [x] `Orders\Index` row key, computeds, confirm/dismiss/send; view and dialog; lang en/es.
- [x] Edit the reflection allow-list and the class docblock.
- [x] Pint, Larastan, targeted then full suite; hand the docs items to docs-keeper.

## Phase records
- Phase 1 (Three Amigos) complete on 2026-11-15 — participants: product-owner (facilitator),
  frontend-expert, frontend-qa, backend-expert (contract answers). Phase 2 (INVEST) pending.
- Phase 2 (INVEST) rejected on 2026-12-14 by code-reviewer — INVEST holds apart from a marginal "Small", but three blocking contract gaps against the merged code must be corrected first: `markPaid.available` = `canMarkAsPaid()` contradicts the D-2 parity because `MarkOrderAsPaid` also refuses `invoices.errors.issuer_incomplete` when it must issue; the resend rate limit that 0104 assigned to this story (`docs/api/invoices.md`, epic-6 digest L1) is missing; and `DomainQueryLog` does not count the `invoices`/`invoice_deliveries`/`invoice_settings` tables, so D-4/T-12 cannot prove the 4-query budget.
- Phase 1 rework on 2026-12-16 — product-owner (facilitator), with the orchestrator's verified contract facts: markPaid rule now mirrors MarkOrderAsPaid's full refusal chain (issuer_incomplete, customer_missing when it must issue); per-order send throttle added in the actions (FD-9, Q-0109a-3); DomainQueryLog gains an INVOICING_TABLES scope for D-4/T-12. Phase 2 (INVEST) re-review pending.
- Phase 2 (INVEST) re-review on 2026-12-16 by code-reviewer — rejected — the three earlier gaps are closed against the merged code (markPaid chain matches `MarkOrderAsPaid::assertMarkable` + `CreateStandardInvoice`; FD-9 throttle; `INVOICING_TABLES` scope), but the rework adds one new contradiction: `forOrders`/`forInvoices` call `RateLimiter::tooManyAttempts` once per order and the story calls that "a cache read, not a database query", while `CACHE_STORE` defaults to `database` (`.env.example`, `config/cache.php`) and tests run on `array`, so the unpaginated list does up to 2N `cache`-table queries (plus a possible DELETE from `resetAttempts` in a "read-only" describer) that FD-8 forbids and D-4/T-12 cannot see; batch the throttle read into one `many()` call and prove it with the database cache store.
- Phase 1 amendment on 2026-12-17 by the orchestrator (story text only), closing the 2026-12-16 re-review's blocking issue: the describer reads the throttle through one `ThrottleInvoiceSend::throttledOrderIds()` cache `many()` call (no write, at most one `cache` statement whatever N, proven in D-4 with the database cache store, S-8); non-blocking notes folded in (numbering refusals and the in-transaction `already_paid` out of scope, invoice sum from the single invoices read, per-row throttle seeding in D-2, fixed-window wording, T-12 counts every table); Type is now "frontend + bounded backend", a deliberate exception to the full-stack split rule because 0104 assigned the resend limit to this story. Phase 2 (INVEST) re-review pending.
- Phase 2 (INVEST) re-review on 2026-12-17 by code-reviewer — approved — the 2026-12-16 blocking issue is closed: every describer form reads the throttle through one `ThrottleInvoiceSend::throttledOrderIds()` `many()` call, bounded whatever N and proven with the database cache store (D-4, S-8); the folded-in notes are consistent with `MarkOrderAsPaid`, `AllocateInvoiceNumber` and `RateLimiter`; INVEST holds (Small at its limit, split-rule exception recorded). Non-blocking: `DatabaseStore::many()` itself deletes expired rows (`forgetManyIfExpired`), so with an expired key the bound is one SELECT plus at most one housekeeping DELETE on `cache`; D-4/S-8 should assert "no application write" (no put/increment/forget through the repository), not zero DELETE statements.
- Phase 4 (security) on 2026-12-17 by appsec-auditor — findings — one Low must be fixed: `resources/views/livewire/orders.blade.php:164` hand-quotes the id in `wire:click="confirmSendInvoices('{{ $order['id'] }}')"`, breaking the binding `@js()` rule in `docs/security/blade-livewire-output-encoding.md` (the sibling Mark-as-paid button at :121 already uses `@js`); use `confirmSendInvoices(@js($order['id']))`. Forged sends (locked id, action-level authorize + log, unlisted ids, double submit), e-mail disclosure (dialog/toast only, behind `invoices.send`, never in state, snapshot or logs; toast rendered as a text node) and the per-order throttle (shared key, checked after authorize, only successful sends counted, log once per window) pass. Non-blocking: the describer's `__invoke`/`forInvoices` return recipient e-mails ungated (0109b must gate them on `invoices.send`); the once-per-window log marker is not aligned with the throttle window; concurrent overshoot and a 1-hour insider lockout of one order are accepted under FD-9.
- Phase 4 (security) re-audit on 2026-12-17 by appsec-auditor — approved — F-1 fixed in f9784c7b: `confirmSendInvoices({{ \Illuminate\Support\Js::from($order['id']) }})` compiles to `e(Js::from(...))`, and `Js` is Htmlable so the output is the JSON_HEX encoding `@js()` produces (verified: `x'<y"&` gives `'x\u0027\u003Cy\u0022\u0026'`); this satisfies the encoding rule, and `docs/security/blade-livewire-output-encoding.md` now documents the form for Flux components that Flux does not pre-compile. F-3 fixed: the marker decay is `max(1, RateLimiter::availableIn($key))` (timer always present when throttled), covered by the new next-window test (InvoiceSendThrottleTest 29/29 green). F-2 closed by the describer docblock and the new 0109b acceptance criterion and test. F-4 not applied by contract (T-10, no leak) — accepted as Info.
- Phase 5 (review) on 2026-12-17 by code-reviewer — approved — Gherkin and acceptance criteria met by the code and tests (T-1..T-15, D-1..D-6, S-1..S-8, B-1..B-4); conventions hold (class-based component, method-injected action, `app()` only in computeds, `#[Locked]` id, `Js::from` encoding); Larastan clean on the changed app files; the three edits to existing tests are legitimate (fresh copy for refreshing actions, the new state properties, one pinned page-level `order_id in (...)` read) and not weakened. Non-blocking: `confirmingSendRow` re-derives the attachment count (latest delivery instead of any queued/sent one, and omits the to-be-issued invoice under issue_and_send), so take the count from the describer (`send.attachmentCount`) now or in 0109b; the dismiss label borrows `orders.payment.dialog_dismiss` instead of an `invoice_send` leaf; the dialog amount hardcodes `€ ` (same precedent as sales-overview). Full-suite counts to be appended by the orchestrator.
- Phase 3 (TDD) on 2026-12-17 — backend-qa and frontend-qa wrote the red tests (157 backend, 31 component + 5 browser; DomainQueryLog scope green on Dashboard 615/5 skipped), backend-expert and frontend-expert turned them green. Orchestrator corrections: the parity test hands the action `$order->fresh()` (MarkOrderAsPaid/RecordRefund refresh the model they get and the rollback does not undo it); two pre-existing mark-as-paid tests updated on purpose for the two send-dialog properties and the one page-level `forOrders` invoice read.
- Phase 5 follow-up on 2026-12-17 by the orchestrator (reviewer's non-blocking notes): the send dialog's attachment count now comes from `DescribeOrderInvoicing::__invoke()` (`send.attachmentCount`, parity-tested against what `SendOrderInvoices` sends) instead of being re-derived in the list (FD-1); the dialog has its own `orders.invoice_send.dialog_dismiss` key. Full suite on the final code (unscoped, directory chunks, 2026-12-17): Unit+Orders+Models+Policies 2253 passed; Blog+Dashboard+Users+Customers+ProductCategories+InvoiceSettings+Seeders+StoreLanguages+Roles 3190 passed, 5 skipped; Invoices+Products and the remaining Feature directories 3030 passed, 2 skipped; Browser 347 passed, 3 skipped; 0 failures. Pint unscoped passed; Larastan level 7 0 errors.
- Phase 6 (docs) on 2026-12-17 by docs-keeper — `docs/api/invoices.md` (describer, send throttle; the no-rate-limit limitation removed), `docs/api/orders.md` (second writer, send button and dialog), `docs/testing/backend/feature-integration-tests.md` (DomainQueryLog scope), `docs/conventions/code-style.md` (constructor-free exception), `docs/security/blade-livewire-output-encoding.md` (`Js::from()` form, by appsec-auditor), `docs/README.md`, epic-6 digest; old footers moved to `docs/history/`.
- Phase 7 (closure) on 2026-12-17 — moved to `done/`, link check both directions, tasks map and status regenerated; PR against `main`.
