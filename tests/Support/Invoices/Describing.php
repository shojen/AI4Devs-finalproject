<?php

namespace Tests\Support\Invoices;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Orders\Shortcut;

/**
 * Story 0109a -- fixtures of the DescribeOrderInvoicing and invoice send throttle tests.
 *
 * `scenario()` builds the order/invoice states of the parity dataset (FD-2); `EXPECTED` pins, per state,
 * the lang key each action refuses with (null = the action succeeds). The parity test first proves the
 * table against the REAL actions (so a wrong row cannot hide behind a wrong describer) and then
 * compares the describer with the same table. A state is listed for an action only when the action is
 * meaningful for it (an invoice-level action needs a target invoice); one defect per state, so the
 * precedence between two simultaneous refusals is not part of the table.
 */
final class Describing
{
    public const PAY_STATE = 'orders.refunds.invalid_payment_state';

    public const NOT_OUT_OF_DATE = 'invoices.errors.not_out_of_date';

    public const OUT_OF_DATE = 'invoices.errors.out_of_date';

    public const THROTTLED = 'invoices.errors.send_throttled';

    /**
     * @var array<string, array<string, string|null>> state => action => refusal key or null
     */
    public const EXPECTED = [
        'no invoice, pending' => ['sendOrder' => null, 'markPaid' => null, 'refund' => self::PAY_STATE, 'cancel' => null, 'regenerate' => self::NOT_OUT_OF_DATE],
        'live invoice never sent' => ['sendOrder' => null, 'sendInvoice' => null, 'collect' => null, 'undo' => 'invoices.errors.not_collected', 'markPaid' => null, 'refund' => self::PAY_STATE, 'cancel' => null, 'regenerate' => self::NOT_OUT_OF_DATE],
        'live invoice already sent' => ['sendOrder' => null, 'sendInvoice' => null],
        'collected invoice, order paid' => ['sendOrder' => null, 'sendInvoice' => null, 'collect' => 'invoices.errors.already_collected', 'undo' => null, 'markPaid' => 'orders.payment.already_paid', 'refund' => null, 'cancel' => 'orders.cancellation.collected_invoices', 'regenerate' => self::NOT_OUT_OF_DATE],
        'out of date, nothing collected' => ['sendOrder' => self::OUT_OF_DATE, 'sendInvoice' => self::OUT_OF_DATE, 'collect' => self::OUT_OF_DATE, 'undo' => self::OUT_OF_DATE, 'markPaid' => 'orders.payment.out_of_date', 'refund' => self::PAY_STATE, 'cancel' => null, 'regenerate' => null],
        'out of date, collected and paid' => ['sendOrder' => self::OUT_OF_DATE, 'sendInvoice' => self::OUT_OF_DATE, 'collect' => self::OUT_OF_DATE, 'undo' => self::OUT_OF_DATE, 'markPaid' => 'orders.payment.out_of_date', 'refund' => self::OUT_OF_DATE, 'cancel' => 'orders.cancellation.collected_invoices', 'regenerate' => null],
        'out of date, collected more than the new billable' => ['regenerate' => 'invoices.errors.collected_exceeds_billable'],
        'out of date, issuer incomplete' => ['regenerate' => 'invoices.errors.issuer_incomplete'],
        'cancelled, no invoice' => ['sendOrder' => 'invoices.errors.cancelled', 'markPaid' => 'orders.payment.cancelled_blocked', 'refund' => self::PAY_STATE, 'regenerate' => self::NOT_OUT_OF_DATE],
        'cancelled, live invoice' => ['sendOrder' => null, 'sendInvoice' => null, 'collect' => 'invoices.errors.collection_cancelled', 'undo' => 'invoices.errors.not_collected', 'markPaid' => 'orders.payment.cancelled_blocked'],
        'cancelled, collected invoice' => ['undo' => 'invoices.errors.collection_cancelled'],
        'cancelled, voided invoice with an unsent corrective' => ['sendOrder' => null, 'sendInvoice' => null, 'markPaid' => 'orders.payment.cancelled_blocked'],
        'voided invoice on a billable order' => ['sendOrder' => null, 'sendInvoice' => 'invoices.errors.nothing_to_send', 'collect' => 'invoices.errors.collect_voided', 'undo' => 'invoices.errors.not_collected', 'markPaid' => null],
        'corrective of a collected invoice' => ['sendInvoice' => null, 'collect' => 'invoices.errors.collect_corrective', 'undo' => 'invoices.errors.not_collected'],
        'collected invoice that has a corrective' => ['undo' => 'invoices.errors.undo_has_corrective'],
        'collected invoice, order has a refund' => ['undo' => 'invoices.errors.undo_has_refund'],
        'partially refunded, nothing collected' => ['markPaid' => 'orders.payment.refunded_blocked'],
        'legacy paid, no invoice' => ['sendOrder' => null, 'markPaid' => 'orders.payment.already_paid', 'refund' => null, 'regenerate' => self::NOT_OUT_OF_DATE],
        'customer soft-deleted, no invoice' => ['sendOrder' => 'invoices.errors.customer_deleted'],
        'customer soft-deleted, live invoice' => ['sendOrder' => 'invoices.errors.customer_deleted', 'sendInvoice' => 'invoices.errors.customer_deleted'],
        'customer e-mail unusable, no invoice' => ['sendOrder' => 'invoices.errors.customer_email_unusable'],
        'customer e-mail unusable, live invoice' => ['sendOrder' => 'invoices.errors.customer_email_unusable', 'sendInvoice' => 'invoices.errors.customer_email_unusable'],
        'customer row missing, no invoice' => ['sendOrder' => 'invoices.errors.customer_missing', 'markPaid' => 'invoices.errors.customer_missing'],
        'issuer incomplete, no invoice' => ['sendOrder' => 'invoices.errors.issuer_incomplete', 'markPaid' => 'invoices.errors.issuer_incomplete'],
        'throttled, live invoice never sent' => ['sendOrder' => self::THROTTLED, 'sendInvoice' => self::THROTTLED],
        'throttled, no invoice' => ['sendOrder' => self::THROTTLED],
        'throttled and out of date' => ['sendOrder' => self::THROTTLED, 'sendInvoice' => self::THROTTLED],
        'four sends counted, live invoice' => ['sendOrder' => null, 'sendInvoice' => null],
        'more live invoices than one mail may carry' => ['sendOrder' => 'invoices.errors.too_many_attachments'],
    ];

    /**
     * Seed the permission catalog, the store language, the issuer settings and the fakes, and sign in a
     * (non-Super-Admin) user holding every permission, so a refusal is always a state refusal.
     */
    public static function prepare(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        test()->seed(RolePermissionSeeder::class);
        Notification::fake();
        FakesPdf::fake();
        Shortcut::prepare();

        return self::actor();
    }

    /**
     * Sign in a user holding every permission of the catalog (and no role).
     */
    public static function actor(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /** @var list<string> $names */
        $names = app(PermissionRegistrar::class)->getPermissionClass()::query()->pluck('name')->all();

        return Numbering::actingWith(...$names);
    }

    /**
     * The names of the states that list the action, as a dataset.
     *
     * @return array<string, array{0: string}>
     */
    public static function statesFor(string $action): array
    {
        $rows = [];

        foreach (self::EXPECTED as $name => $actions) {
            if (array_key_exists($action, $actions)) {
                $rows[$name] = [$name];
            }
        }

        return $rows;
    }

    /**
     * The key the action must refuse with in the state, or null when it must succeed.
     */
    public static function expected(string $state, string $action): ?string
    {
        return self::EXPECTED[$state][$action];
    }

    /**
     * The translated message of a refusal key (`:max` is filled with the configured attachment limit).
     */
    public static function message(string $key): string
    {
        return __($key, ['max' => (int) config('invoicing.delivery.max_attachments')]);
    }

    /**
     * Run the callback inside a transaction that is always rolled back; returns the first validation
     * message it raised (or null when it did not refuse). Any other exception propagates.
     *
     * @param  Closure(): mixed  $callback
     */
    public static function refusalMessage(Closure $callback): ?string
    {
        DB::beginTransaction();

        try {
            $callback();
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();

            return is_string($message) ? $message : '';
        } finally {
            DB::rollBack();
        }

        return null;
    }

    /**
     * The throttle key of an order's sends (FD-9).
     */
    public static function throttleKey(Order|string $order): string
    {
        return 'invoice-send:order:'.($order instanceof Order ? $order->getKey() : $order);
    }

    /**
     * Count `$times` recorded sends against the order, as the actions do after a send.
     */
    public static function hit(Order|string $order, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            RateLimiter::hit(self::throttleKey($order), 3600);
        }
    }

    /**
     * An order of 1000.00 of goods (one line of 10 x 100.00, no tax, no shipping).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function order(array $overrides = []): Order
    {
        return Correcting::order(null, null, '0.00', $overrides);
    }

    /**
     * How many recorded sends the state seeded against its order (to restore after a real send).
     */
    public static function seededHits(string $state): int
    {
        return match ($state) {
            'throttled, live invoice never sent', 'throttled, no invoice', 'throttled and out of date' => 5,
            'four sends counted, live invoice' => 4,
            default => 0,
        };
    }

    /**
     * Put the throttle counter of the state's order back to what the builder seeded.
     */
    public static function restoreHits(string $state, Order $order): void
    {
        RateLimiter::clear(self::throttleKey($order));
        self::hit($order, self::seededHits($state));
    }

    /**
     * Build one state of EXPECTED, re-read from the database.
     *
     * @return array{order: Order, target: Invoice|null}
     */
    public static function scenario(string $state): array
    {
        $target = null;

        switch ($state) {
            case 'no invoice, pending':
                $order = self::order();
                break;

            case 'live invoice never sent':
                $order = self::order();
                $target = Correcting::invoice($order);
                break;

            case 'live invoice already sent':
                $order = self::order();
                $target = Correcting::invoice($order);
                Delivering::deliver($target, 'sent');
                break;

            case 'collected invoice, order paid':
                $order = self::order();
                $target = Correcting::invoice($order, null, true);
                break;

            case 'out of date, nothing collected':
                $order = self::order();
                $target = Correcting::invoice($order);
                Regenerating::edit($order, '800.00');
                break;

            case 'out of date, collected and paid':
                $order = self::order();
                $target = Correcting::invoice($order, null, true);
                Regenerating::edit($order, '1200.00');
                break;

            case 'out of date, collected more than the new billable':
                $order = self::order();
                Correcting::invoice($order, null, true);
                Regenerating::edit($order, '800.00');
                break;

            case 'out of date, issuer incomplete':
                $order = self::order();
                Correcting::invoice($order);
                Regenerating::edit($order, '800.00');
                InvoiceSetting::query()->update(['issuer_legal_name' => '']);
                break;

            case 'cancelled, no invoice':
                $order = self::order(['status' => OrderStatus::Cancelled]);
                break;

            case 'cancelled, live invoice':
                $order = self::order();
                $target = Correcting::invoice($order);
                $order->forceFill(['status' => OrderStatus::Cancelled])->save();
                break;

            case 'cancelled, collected invoice':
                $order = self::order();
                $target = Correcting::invoice($order, null, true);
                $order->forceFill(['status' => OrderStatus::Cancelled])->save();
                break;

            case 'cancelled, voided invoice with an unsent corrective':
                $order = self::order(['status' => OrderStatus::Cancelled]);
                $voided = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
                $target = Collecting::corrective($voided, '-1000.00');
                break;

            case 'voided invoice on a billable order':
                $order = self::order();
                $target = Collecting::invoice($order, '1000.00', false, ['voided_at' => now()]);
                Collecting::corrective($target, '-1000.00');
                break;

            case 'corrective of a collected invoice':
                $order = self::order();
                $original = Correcting::invoice($order, null, true);
                $target = Collecting::corrective($original, '-100.00');
                break;

            case 'collected invoice that has a corrective':
                $order = self::order();
                $target = Correcting::invoice($order, null, true);
                Collecting::corrective($target, '-100.00');
                break;

            case 'collected invoice, order has a refund':
                $order = self::order();
                $target = Correcting::invoice($order, null, true);
                $order->forceFill(['refunded_amount' => '100.00'])->save();
                break;

            case 'partially refunded, nothing collected':
                $order = self::order(['payment_status' => PaymentStatus::PartiallyRefunded, 'refunded_amount' => '100.00']);
                $target = Correcting::invoice($order);
                break;

            case 'legacy paid, no invoice':
                $order = Shortcut::situation(6);
                break;

            case 'customer soft-deleted, no invoice':
                $order = self::order();
                $order->customer->delete();
                break;

            case 'customer soft-deleted, live invoice':
                $order = self::order();
                $target = Correcting::invoice($order);
                $order->customer->delete();
                break;

            case 'customer e-mail unusable, no invoice':
                $order = self::order();
                $order->customer->forceFill(['email' => 'not-an-address'])->save();
                break;

            case 'customer e-mail unusable, live invoice':
                $order = self::order();
                $target = Correcting::invoice($order);
                $order->customer->forceFill(['email' => 'not-an-address'])->save();
                break;

            case 'customer row missing, no invoice':
                $order = self::order();
                self::removeCustomerRow($order);
                break;

            case 'issuer incomplete, no invoice':
                $order = self::order();
                InvoiceSetting::query()->update(['issuer_legal_name' => '']);
                break;

            case 'throttled, live invoice never sent':
                $order = self::order();
                $target = Correcting::invoice($order);
                self::hit($order, 5);
                break;

            case 'throttled, no invoice':
                $order = self::order();
                self::hit($order, 5);
                break;

            case 'throttled and out of date':
                $order = self::order();
                $target = Correcting::invoice($order);
                Regenerating::edit($order, '800.00');
                self::hit($order, 5);
                break;

            case 'four sends counted, live invoice':
                $order = self::order();
                $target = Correcting::invoice($order);
                self::hit($order, 4);
                break;

            case 'more live invoices than one mail may carry':
                config(['invoicing.delivery.max_attachments' => 2]);
                $order = self::order();
                Correcting::invoice($order, '300.00');
                Correcting::invoice($order, '300.00');
                Correcting::invoice($order, '400.00');
                break;

            default:
                throw new \InvalidArgumentException("Unknown state: {$state}");
        }

        return ['order' => $order->fresh(), 'target' => $target?->fresh()];
    }

    /**
     * Delete the customer row for good (the foreign key restricts it, so the check is lifted for the delete).
     */
    public static function removeCustomerRow(Order $order): void
    {
        Schema::disableForeignKeyConstraints();
        Customer::withTrashed()->whereKey($order->customer_id)->forceDelete();
        Schema::enableForeignKeyConstraints();
    }

    /**
     * A paid-up number of orders, each with one live uncollected invoice and some with a delivery or a
     * counted-out throttle, for the query-count tests: every order has its own customer.
     *
     * @return Collection<int, Order>
     */
    public static function crowd(int $orders, int $throttled = 0): Collection
    {
        for ($i = 0; $i < $orders; $i++) {
            $order = self::order();
            $invoice = Collecting::invoice($order, '1000.00');

            if ($i % 2 === 0) {
                Delivering::deliver($invoice, $i % 4 === 0 ? 'sent' : 'failed');
            }

            if ($i < $throttled) {
                self::hit($order, 5);
            }
        }

        return Order::query()->get();
    }
}
