<?php

namespace App\Models;

use App\Actions\Orders\ToNumericString;
use App\Enums\InvoiceType;
use App\Enums\OrderPaymentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderSaved;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * An order: a customer plus one or more priced line items, with the price
 * frozen at the moment of ordering (story 0045, PRD §3.2).
 *
 * `#[Fillable]` lists the administrator-writable columns only.
 * Deliberately omitted, written via `forceFill()` from
 * App\Actions\Orders\CreateOrder alone: `order_number` (derived, D-1),
 * `status`, `payment_status`, `subtotal`, `tax_amount`, `shipping_amount`,
 * `total`, `tax_rate`, `flagged_for_review`, `sales_region_id`,
 * `shipping_rate_id`, and (story 0054) `ip_address`, `ip_derived_country`,
 * `flag_reason` -- a caller able to set its own `ip_derived_country` could
 * mirror its billing country and disable the geo check from outside. Every one of these is either derived arithmetic, a
 * status a later story owns, or a tax input -- none may ever arrive from a
 * form. `customer_id` and `payment_method_id` are the operator-supplied
 * inputs a new order genuinely needs; the twelve address columns are
 * fillable too -- they are a frozen COPY of the resolved Customer's
 * addresses at creation time (D-4), not a derived/computed value the way
 * the omitted columns are, and a legitimate future caller (an order-address
 * edit screen) could reasonably need to write them directly.
 *
 * `refunded_amount` (story 0051) joins the omitted list too -- a running
 * total written only via `forceFill()` by App\Actions\Orders\RecordRefund,
 * kept consistent with the SUM of this order's line items' `refunds` rows'
 * `amount`. It is a MERCHANDISE total only (quantity x unit_price): it
 * excludes tax and shipping, which are both `0.00` on every order today, so
 * the distinction is unobservable until 0053/0054 populate them (R-2).
 *
 * Story 0084: the payment itself (method, type, moment) lives in the single
 * `order_payments` row reachable through `payment()`, written only by
 * App\Actions\Orders\MarkOrderAsPaid. An order marked Paid before that table
 * existed has no such row (`payment` is null).
 *
 * Story 0106: `collected_amount` is the money collected through the order's invoices, written only
 * by App\Actions\Invoices\SyncOrderCollection (never fillable); `order_payments` is frozen as the
 * legacy payment record.
 *
 * No `SoftDeletes`: orders are never deleted this phase; `Cancelled` is a
 * `status` value, not a soft delete.
 *
 * @property string $id
 * @property string $order_number
 * @property string $customer_id
 * @property OrderStatus $status
 * @property PaymentStatus $payment_status
 * @property string|null $sales_region_id
 * @property string|null $shipping_rate_id
 * @property string $payment_method_id
 * @property string|null $tax_rate 'decimal:3' casts to a STRING, not a float
 * @property string $subtotal 'decimal:2' casts to a STRING, not a float
 * @property string $tax_amount 'decimal:2' casts to a STRING, not a float
 * @property string $shipping_amount 'decimal:2' casts to a STRING, not a float
 * @property string $total 'decimal:2' casts to a STRING, not a float
 * @property string $refunded_amount 'decimal:2' casts to a STRING, not a float
 * @property string $collected_amount 'decimal:2' casts to a STRING, not a float
 * @property Carbon|null $invoice_out_of_date_at
 * @property bool $flagged_for_review
 * @property string|null $ip_address
 * @property string|null $ip_derived_country
 * @property string|null $flag_reason
 * @property string|null $shipping_address_line1
 * @property string|null $shipping_address_line2
 * @property string|null $shipping_city
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_province
 * @property string|null $shipping_country
 * @property string|null $billing_address_line1
 * @property string|null $billing_address_line2
 * @property string|null $billing_city
 * @property string|null $billing_postal_code
 * @property string|null $billing_province
 * @property string|null $billing_country
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Customer $customer
 * @property-read PaymentMethod $paymentMethod
 * @property-read SalesRegion|null $salesRegion
 * @property-read ShippingRate|null $shippingRate
 * @property-read Collection<int, OrderItem> $items
 * @property-read OrderPayment|null $payment
 * @property-read Collection<int, Invoice> $invoices
 */
#[Fillable([
    'customer_id', 'payment_method_id',
    'shipping_address_line1', 'shipping_address_line2', 'shipping_city',
    'shipping_postal_code', 'shipping_province', 'shipping_country',
    'billing_address_line1', 'billing_address_line2', 'billing_city',
    'billing_postal_code', 'billing_province', 'billing_country',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, HasUuids;

    /** @var array<string, class-string> */
    protected $dispatchesEvents = ['saved' => OrderSaved::class];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            // decimal:N casts return a STRING, never a float -- the
            // @property string annotations above document this
            // deliberately rather than as an oversight.
            'tax_rate' => 'decimal:3',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'shipping_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'collected_amount' => 'decimal:2',
            'invoice_out_of_date_at' => 'datetime',
            'flagged_for_review' => 'boolean',
        ];
    }

    /**
     * The customer this order belongs to.
     *
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The configured payment method this order references.
     *
     * @return BelongsTo<PaymentMethod, $this>
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * The sales region used to resolve this order's tax -- null until a
     * sibling story resolves it (D-9).
     *
     * @return BelongsTo<SalesRegion, $this>
     */
    public function salesRegion(): BelongsTo
    {
        return $this->belongsTo(SalesRegion::class);
    }

    /**
     * The shipping rate selected for this order's delivery -- null until a
     * sibling story resolves it (D-9).
     *
     * @return BelongsTo<ShippingRate, $this>
     */
    public function shippingRate(): BelongsTo
    {
        return $this->belongsTo(ShippingRate::class);
    }

    /**
     * Story 0084: the order's single recorded payment, or null while none exists.
     *
     * @return HasOne<OrderPayment, $this>
     */
    public function payment(): HasOne
    {
        return $this->hasOne(OrderPayment::class);
    }

    /**
     * The line items belonging to this order.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * The invoices issued for this order (story 0101b).
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The invoice most recently collected, by `collected_at` (story 0106, FD-10); null when none is.
     *
     * @return HasOne<Invoice, $this>
     */
    public function latestCollectedInvoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->ofMany(
            ['collected_at' => 'max'],
            fn (Builder $query): Builder => $query->whereNotNull('collected_at'),
        );
    }

    /**
     * What the order still owes (story 0106): `max(0.00, billable - collected_amount)`, a
     * two-decimal string. Read from the stored amounts, so it costs no query.
     */
    public function debt(): string
    {
        $toNumeric = app(ToNumericString::class);
        $debt = bcsub($toNumeric($this->billableAmount()), $toNumeric((string) ($this->collected_amount ?? '0.00')), 2);

        return bccomp($debt, '0.00', 2) < 0 ? '0.00' : $debt;
    }

    /**
     * What may be invoiced in total: `total - refunded_amount`, 0.00 when the order is Cancelled
     * (story 0101b, shared definitions).
     */
    public function billableAmount(): string
    {
        if ($this->status === OrderStatus::Cancelled) {
            return '0.00';
        }

        $toNumeric = app(ToNumericString::class);

        return bcsub($toNumeric($this->total), $toNumeric($this->refunded_amount), 2);
    }

    /**
     * Are this order's invoices stale after an edit (FD-15)? Set and cleared only by story 0108.
     */
    public function isInvoiceOutOfDate(): bool
    {
        return $this->invoice_out_of_date_at !== null;
    }

    /**
     * May this order's line items be added, removed or re-quantified right now?
     *
     * Non-throwing predicate (story 0055, D-4 shape (b)): PRD §3.2 hard-blocks line-item
     * edits on Shipped/Delivered orders with no confirmation path around it. Every write
     * action in App\Actions\Orders that guards that block reads this ONE method and throws
     * OrderNotEditableException itself, and the order-detail screen's edit controls read it
     * too -- so a UI hint cannot drift from the rule that refuses. Deliberately says nothing
     * about the ACTOR (a policy concern) and reproduces the shipped guard exactly: Cancelled
     * is not blocked, since the PRD names only these two statuses.
     */
    public function isLineItemEditable(): bool
    {
        return ! in_array($this->status, [OrderStatus::Shipped, OrderStatus::Delivered], true);
    }

    /**
     * Is this order in a payment state that can take a refund?
     *
     * Non-throwing predicate (story 0055, D-10): PRD §3.2 accepts a refund from Paid and
     * PartiallyRefunded, and (story 0107, U-11) PartiallyPaid; it refuses PendingPayment and Refunded. App\Actions\Orders\RecordRefund's
     * state guard and the order-detail screen's refund control both read this ONE method, so the UI
     * (which omits the control entirely in the two refused states) cannot drift from the rule that
     * refuses. Says nothing about the ACTOR -- `orders.refund` is a separate dimension -- and
     * nothing about the fulfilment status, which a refund never consults.
     */
    public function isRefundable(): bool
    {
        return in_array($this->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::PartiallyPaid], true);
    }

    /**
     * The most a refund may take right now (story 0107, FD-7), a two-decimal string; the ONE place
     * the cap lives, read by App\Actions\Orders\RecordRefund and by any screen that shows it.
     *
     * With any invoice (live or voided): the lower of the value of the still-refundable units and the
     * remaining BASE of the collected live standard invoices (an invoice voided by a refund therefore
     * counts for nothing). Without any invoice (legacy): the lower of `collected_amount` and that value.
     * Plain reads only: call it under the order's row lock.
     *
     * @return numeric-string
     */
    public function maxRefundableAmount(): string
    {
        $toNumeric = app(ToNumericString::class);
        $units = '0.00';

        foreach ($this->items()->get() as $item) {
            $units = bcadd($units, bcmul($toNumeric((string) $item->unit_price), (string) ($item->quantity - $item->refunded_quantity), 2), 2);
        }

        $invoices = $this->invoices()->get();

        if ($invoices->isEmpty()) {
            $collected = $toNumeric((string) ($this->collected_amount ?? '0.00'));

            return bccomp($collected, $units, 2) < 0 ? $collected : $units;
        }

        $collectedLiveIds = $invoices
            ->filter(fn (Invoice $invoice): bool => $invoice->type === InvoiceType::Standard && $invoice->isCollected() && $invoice->voided_at === null)
            ->pluck('id')
            ->flip();
        $remaining = '0.00';

        foreach ($invoices as $invoice) {
            $chainId = $invoice->type === InvoiceType::Standard ? $invoice->id : $invoice->corrects_invoice_id;

            if ($collectedLiveIds->has($chainId)) {
                $remaining = bcadd($remaining, $toNumeric((string) $invoice->subtotal), 2);
            }
        }

        if (bccomp($remaining, '0.00', 2) < 0) {
            $remaining = '0.00';
        }

        return bccomp($remaining, $units, 2) < 0 ? $remaining : $units;
    }

    /**
     * May this order be cancelled by an administrator right now?
     *
     * Non-throwing predicate over BOTH status dimensions (story 0050, PRD
     * §3.2): permitted only from Pending/Processing, and never while the
     * payment state is PartiallyRefunded unless nothing collected remains (story 0107, U-12). App\Actions\Orders\CancelOrder's
     * guard and OrderPolicy::cancel()'s state clause are both wrappers
     * around exactly this call, so the rule has ONE implementation and a
     * later UI hint cannot drift from the rule that refuses -- the same
     * predicate/wrapper shape as OrderStatus::isBackwardFrom() and
     * App\Actions\Auth\EnsureRecentPasswordConfirmation.
     *
     * Deliberately says nothing about the ACTOR, and nothing about the
     * already-Cancelled case, which CancelOrder rejects earlier and
     * differently (as a ValidationException, not via this predicate).
     * Reads `Cancelled` as simply not being in the permitted set --
     * `in_array(..., strict: true)` rather than a `match`, since this
     * method must answer for every OrderStatus case including Cancelled,
     * unlike OrderStatus::rank().
     *
     * The 100%-refund auto-cancel (a future story) does NOT consult this
     * predicate: it is a system side effect that cancels regardless of
     * state, by design (PRD §3.2).
     */
    public function isManuallyCancellable(): bool
    {
        return in_array($this->status, [OrderStatus::Pending, OrderStatus::Processing], true)
            && ($this->payment_status !== PaymentStatus::PartiallyRefunded
                || bccomp(app(ToNumericString::class)((string) ($this->collected_amount ?? '0.00')), '0.00', 2) === 0);
    }

    /**
     * Can this order be marked as paid right now?
     *
     * Non-throwing predicate: payment still pending or partially paid (story 0106) and the order not
     * cancelled (story 0084, D-5). The order-detail control reads this so the
     * UI cannot drift from App\Actions\Orders\MarkOrderAsPaid, which checks
     * the two clauses separately because its two refusals differ. Says nothing
     * about the ACTOR.
     */
    public function isAwaitingPayment(): bool
    {
        return in_array($this->payment_status, [PaymentStatus::PendingPayment, PaymentStatus::PartiallyPaid], true)
            && $this->status !== OrderStatus::Cancelled;
    }

    /**
     * Can the "Mark as paid" shortcut run on this order, as far as its stored state goes (story 0106a, FD-8)?
     *
     * Awaiting payment, something still owed and not out of date; stored columns only, no query. A pending
     * order with refunds recorded is offered on purpose. Says nothing about the ACTOR.
     */
    public function canMarkAsPaid(): bool
    {
        return $this->isAwaitingPayment()
            && bccomp(app(ToNumericString::class)($this->debt()), '0.00', 2) > 0
            && ! $this->isInvoiceOutOfDate();
    }

    /**
     * Must the shortcut issue an invoice first, i.e. is some billable amount not yet invoiced (story 0106a, FD-8)?
     *
     * Reads the pre-loaded `invoices_sum_total` aggregate (`loadSum('invoices', 'total')` or `withSum`); a null
     * sum counts as 0.00. No query of its own.
     *
     * @throws LogicException when the aggregate was not loaded
     */
    public function needsInvoiceToMarkAsPaid(): bool
    {
        if (! array_key_exists('invoices_sum_total', $this->attributes)) {
            throw new LogicException('Load the invoice total aggregate (withSum/loadSum of invoices.total) before asking whether an invoice is needed.');
        }

        $toNumeric = app(ToNumericString::class);
        $invoiced = $this->attributes['invoices_sum_total'] === null ? '0.00' : $toNumeric((string) $this->attributes['invoices_sum_total']);

        return bccomp(bcsub($toNumeric($this->billableAmount()), $invoiced, 2), '0.00', 2) > 0;
    }

    /**
     * The data of the order detail's payment line (story 0106a, FD-10): the latest collected invoice, falling
     * back to the legacy `order_payments` row; null when neither exists.
     *
     * `invoices.collection_type` is NULL on carried-over collections, so the type label falls back to the
     * collection payment method's label (and to an empty string when even that is missing). Reads the loaded
     * `latestCollectedInvoice` / `payment` relations.
     *
     * @return array{at: Carbon, type: string, collector: string|null, partial: bool}|null
     */
    public function paymentLine(): ?array
    {
        $invoice = $this->latestCollectedInvoice;
        $legacy = $invoice === null ? $this->payment : null;

        if ($invoice === null && $legacy === null) {
            return null;
        }

        $partial = in_array($this->payment_status, [PaymentStatus::PendingPayment, PaymentStatus::PartiallyPaid], true);

        if ($invoice !== null) {
            $type = OrderPaymentType::tryFrom((string) $invoice->collection_type)?->label()
                ?? $invoice->collectionPaymentMethod?->code->label()
                ?? '';

            return ['at' => $invoice->collected_at, 'type' => $type, 'collector' => $invoice->collectedBy?->name, 'partial' => $partial];
        }

        return ['at' => $legacy->paid_at, 'type' => $legacy->type->label(), 'collector' => $legacy->recordedBy?->name, 'partial' => $partial];
    }
}
