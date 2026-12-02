<?php

namespace App\Actions\Invoices;

use App\Actions\Orders\ToNumericString;
use App\Enums\InvoiceCorrectionReason;
use App\Enums\InvoiceLineKind;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The transaction-bound writer of ONE corrective invoice against one live standard invoice (story 0107,
 * FD-1 to FD-5). Authorizes nothing and opens no transaction of its own: the caller has locked the order,
 * locked the corrective sequence through `AllocateInvoiceNumber::lock()` and taken the locking read of the
 * order's invoices, all in the same transaction closure; this class then allocates the number at that same
 * nesting level.
 *
 * A refund corrective (`$reason` Refund) is tax-exclusive: `$amount` is its base (a positive string, at most
 * the remaining base of the corrected invoice) and its tax and shipping are 0.00. Any other reason voids: the
 * corrective takes the invoice's whole remaining base, tax and shipping, and `$amount` must be its remaining
 * total. The identity and look of the corrected invoice are copied, never read from the settings, so a refund
 * or a cancellation is never blocked by them. `voided_at` is set on the corrected invoice when its remaining
 * total reaches 0.00; its collection columns are never touched.
 */
class CreateCorrectiveInvoice
{
    public function __construct(
        private readonly AllocateInvoiceNumber $allocateInvoiceNumber,
        private readonly ComputeInvoiceRemainder $computeInvoiceRemainder,
        private readonly BuildInvoiceLines $buildInvoiceLines,
        private readonly ResolveInvoiceLocale $resolveInvoiceLocale,
        private readonly ToNumericString $toNumericString,
    ) {}

    /**
     * @param  string  $amount  A positive decimal string (see the class docblock).
     * @param  list<array<string, mixed>>|null  $lines  Rows of `invoice_lines` (without `invoice_id`); null means one concept line.
     *
     * @throws LogicException
     * @throws ValidationException
     */
    public function __invoke(Invoice $lockedCorrected, string $amount, InvoiceCorrectionReason $reason, ?User $actor, ?array $lines = null, ?CarbonInterface $at = null): Invoice
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('A corrective invoice must be created inside the transaction that locked its order.');
        }

        if ($lockedCorrected->type !== InvoiceType::Standard || $lockedCorrected->voided_at !== null) {
            throw new LogicException('Only a live standard invoice can be corrected.');
        }

        $at ??= now();
        $toNumeric = $this->toNumericString;
        $amount = bcadd($toNumeric($amount), '0', 2);
        $remainder = ($this->computeInvoiceRemainder)(
            $lockedCorrected,
            Invoice::query()->where('corrects_invoice_id', $lockedCorrected->getKey())->orderBy('id')->lockForUpdate()->get(),
        );

        if ($reason === InvoiceCorrectionReason::Refund) {
            if (bccomp($amount, '0.00', 2) <= 0 || bccomp($amount, $remainder['base'], 2) > 0) {
                throw new LogicException('A refund corrective must be positive and at most the remaining base of the corrected invoice.');
            }

            $parts = ['base' => $amount, 'tax' => '0.00', 'shipping' => '0.00'];
        } else {
            if (bccomp($remainder['total'], '0.00', 2) <= 0 || bccomp($amount, $remainder['total'], 2) !== 0) {
                throw new LogicException('A voiding corrective must take the whole remaining total of the corrected invoice.');
            }

            $parts = ['base' => $remainder['base'], 'tax' => $remainder['tax'], 'shipping' => $remainder['shipping']];
        }

        $total = bcadd(bcadd($parts['base'], $parts['tax'], 2), $parts['shipping'], 2);
        $number = $this->allocateInvoiceNumber->__invoke(InvoiceType::Corrective, $at);

        $corrective = Invoice::forceCreate([
            'order_id' => $lockedCorrected->order_id,
            'order_number' => $lockedCorrected->order_number,
            'type' => InvoiceType::Corrective,
            'reason' => $reason,
            'series' => $number['series'],
            'sequence_year' => $number['sequence_year'],
            'sequence_number' => $number['sequence_number'],
            'number' => $number['number'],
            'issued_at' => $at,
            'corrects_invoice_id' => $lockedCorrected->getKey(),
            'voided_at' => null,
            'template' => $lockedCorrected->template,
            'primary_color' => $lockedCorrected->primary_color,
            'accent_color' => $lockedCorrected->accent_color,
            'logo_media_id' => $lockedCorrected->logo_media_id,
            'issuer_legal_name' => $lockedCorrected->issuer_legal_name,
            'issuer_tax_id' => $lockedCorrected->issuer_tax_id,
            'issuer_address_line1' => $lockedCorrected->issuer_address_line1,
            'issuer_address_line2' => $lockedCorrected->issuer_address_line2,
            'issuer_city' => $lockedCorrected->issuer_city,
            'issuer_postal_code' => $lockedCorrected->issuer_postal_code,
            'issuer_province' => $lockedCorrected->issuer_province,
            'issuer_country' => $lockedCorrected->issuer_country,
            'recipient_name' => $lockedCorrected->recipient_name,
            'recipient_tax_id' => $lockedCorrected->recipient_tax_id,
            'recipient_address_line1' => $lockedCorrected->recipient_address_line1,
            'recipient_address_line2' => $lockedCorrected->recipient_address_line2,
            'recipient_city' => $lockedCorrected->recipient_city,
            'recipient_postal_code' => $lockedCorrected->recipient_postal_code,
            'recipient_province' => $lockedCorrected->recipient_province,
            'recipient_country' => $lockedCorrected->recipient_country,
            'tax_rate' => $lockedCorrected->tax_rate,
            'subtotal' => $this->negate($parts['base']),
            'shipping_amount' => $this->negate($parts['shipping']),
            'tax_amount' => $this->negate($parts['tax']),
            'total' => $this->negate($total),
            'issued_by' => $actor?->getKey(),
        ]);

        foreach ($lines ?? [$this->conceptLine($lockedCorrected, $reason, $parts)] as $line) {
            InvoiceLine::forceCreate($line + ['invoice_id' => $corrective->getKey()]);
        }

        if (bccomp(bcsub($remainder['total'], $total, 2), '0.00', 2) === 0) {
            $lockedCorrected->forceFill(['voided_at' => $at])->save();
        }

        return $corrective;
    }

    /**
     * The single concept line of a corrective issued without lines: quantity -1 at the positive amount.
     *
     * @param  array{base: numeric-string, tax: numeric-string, shipping: numeric-string}  $parts
     * @return array<string, mixed>
     */
    private function conceptLine(Invoice $corrected, InvoiceCorrectionReason $reason, array $parts): array
    {
        $key = $reason === InvoiceCorrectionReason::Refund ? 'refund_on_order' : 'order_cancelled';
        $line = $this->buildInvoiceLines->adjustment(
            __('invoices.lines.'.$key, ['number' => $corrected->order_number], ($this->resolveInvoiceLocale)()),
            $this->negate($parts['base']),
            $this->negate($parts['tax']),
            $reason === InvoiceCorrectionReason::Refund ? null : $corrected->tax_rate,
        );

        return ['quantity' => -1, 'unit_price' => $parts['base'], 'refund_id' => null, 'kind' => InvoiceLineKind::Adjustment] + $line;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private function negate(string $value): string
    {
        return bccomp($value, '0.00', 2) === 0 ? '0.00' : bcmul($value, '-1', 2);
    }
}
