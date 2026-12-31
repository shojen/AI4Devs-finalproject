<?php

namespace App\Actions\Invoices;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Enums\InvoiceType;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The page of invoices behind the Billing section (story 0110): a pure read, ordered `issued_at desc,
 * id desc`. Authorizes `viewAny` on Invoice first, through the refusal-logging wrapper.
 *
 * Exactly three statements whatever the page size: the count, the page (a left self-join reads the
 * collected state of the invoice a corrective corrects) and one eager batch of correctives for the
 * remainders. The order number and recipient name are the invoice's own snapshot columns.
 *
 * Filters (all optional; the screen validates them with `InvoiceValidationRules::invoiceFilterRules`):
 * `type`, `state` (standard invoices only), `collected` (a corrective follows the invoice it corrects),
 * `issued_from` / `issued_to` (inclusive for the user, half-open in the app timezone) and `search`.
 */
class ListInvoices
{
    private const int SEARCH_MAX_LENGTH = 100;

    public function __construct(private readonly LogRefusedPrivilegedAttempt $logRefusedPrivilegedAttempt) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array{id: string, number: string, type: InvoiceType, issuedAt: CarbonImmutable, orderId: string, orderNumber: string, recipientName: string, total: string, remaining: string, state: string, collected: bool}>
     */
    public function __invoke(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->logRefusedPrivilegedAttempt->authorize('viewAny', Invoice::class, targetType: 'invoice');

        $query = Invoice::query()
            ->leftJoin('invoices as corrected', 'corrected.id', '=', 'invoices.corrects_invoice_id')
            ->select('invoices.*')
            ->selectRaw('corrected.collected_at as corrected_collected_at')
            ->with('correctives')
            ->orderByDesc('invoices.issued_at')
            ->orderByDesc('invoices.id');

        $this->applyFilters($query, $filters);

        return $query->paginate($perPage)->through($this->row(...));
    }

    /**
     * @return array{id: string, number: string, type: InvoiceType, issuedAt: CarbonImmutable, orderId: string, orderNumber: string, recipientName: string, total: string, remaining: string, state: 'live'|'voided'|'corrective', collected: bool}
     */
    private function row(Invoice $invoice): array
    {
        $isCorrective = $invoice->type === InvoiceType::Corrective;

        return [
            'id' => (string) $invoice->getKey(),
            'number' => (string) $invoice->number,
            'type' => $invoice->type,
            'issuedAt' => CarbonImmutable::instance($invoice->issued_at),
            'orderId' => (string) $invoice->order_id,
            'orderNumber' => (string) $invoice->order_number,
            'recipientName' => (string) $invoice->recipient_name,
            'total' => (string) $invoice->total,
            'remaining' => $isCorrective ? '0.00' : app(ComputeInvoiceRemainder::class)($invoice, $invoice->correctives)['total'],
            'state' => $this->state($invoice),
            'collected' => $isCorrective
                ? $invoice->getAttribute('corrected_collected_at') !== null
                : $invoice->collected_at !== null,
        ];
    }

    /**
     * @return 'live'|'voided'|'corrective'
     */
    private function state(Invoice $invoice): string
    {
        if ($invoice->type === InvoiceType::Corrective) {
            return 'corrective';
        }

        return $invoice->voided_at !== null ? 'voided' : 'live';
    }

    /**
     * @param  Builder<Invoice>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $type = InvoiceType::tryFrom($this->text($filters, 'type'));

        if ($type !== null) {
            $query->where('invoices.type', $type->value);
        }

        match ($this->text($filters, 'state')) {
            'live' => $query->where('invoices.type', InvoiceType::Standard->value)->whereNull('invoices.voided_at'),
            'voided' => $query->where('invoices.type', InvoiceType::Standard->value)->whereNotNull('invoices.voided_at'),
            default => null,
        };

        $corrective = InvoiceType::Corrective->value;

        match ($this->text($filters, 'collected')) {
            'yes' => $query->whereRaw('(case when invoices.type = ? then corrected.collected_at else invoices.collected_at end) is not null', [$corrective]),
            'no' => $query->whereRaw('(case when invoices.type = ? then corrected.collected_at else invoices.collected_at end) is null', [$corrective]),
            default => null,
        };

        $from = $this->day($this->text($filters, 'issued_from'));
        $to = $this->day($this->text($filters, 'issued_to'));

        if ($from !== null) {
            $query->where('invoices.issued_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('invoices.issued_at', '<', $to->addDay());
        }

        $search = mb_substr(trim($this->text($filters, 'search')), 0, self::SEARCH_MAX_LENGTH);

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');

            $query->where(function (Builder $match) use ($escaped): void {
                $match->where('invoices.number', 'like', $escaped.'%')
                    ->orWhere('invoices.order_number', 'like', '%'.$escaped.'%')
                    ->orWhere('invoices.recipient_name', 'like', '%'.$escaped.'%');
            });
        }
    }

    /**
     * A filter value as a string; anything that is not a string is the empty default.
     *
     * @param  array<string, mixed>  $filters
     */
    private function text(array $filters, string $key): string
    {
        $value = $filters[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * The start of a `Y-m-d` day in the app timezone, or null when it is empty, not a real date or
     * outside the dashboard's supported years (1000..9998).
     */
    private function day(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (InvalidFormatException) {
            return null;
        }

        if ($day === null || $day->format('Y-m-d') !== $value || $day->year < 1000 || $day->year > 9998) {
            return null;
        }

        return $day;
    }
}
