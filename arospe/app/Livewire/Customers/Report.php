<?php

namespace App\Livewire\Customers;

use App\Actions\Auth\LogRefusedPrivilegedAttempt;
use App\Actions\Customers\CustomerReportRevision;
use App\Actions\Customers\GetCustomerReportSummary;
use App\Concerns\ChecksAbilitiesSafely;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SalesGranularity;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

use function Livewire\store;

/**
 * One customer's order report (story 0112): tiles, a chart (the lazy child ReportChart) and the
 * period's orders, over the last 30 days or a chosen period.
 *
 * Every figure comes from GetCustomerReportSummary; nothing is calculated here. The report needs
 * `customers.view` and `orders.view` (CustomerPolicy::viewReport). Every entry point authorizes
 * BEFORE it reveals that a customer was deleted (FD-1), which is why the customer is read with
 * trashed rows and refused afterwards.
 *
 * The period lives in the URL. Both dates are set or neither is: the two date inputs are drafts that
 * applyRange() applies together (FD-3). A refused change keeps the previous period and figures.
 *
 * An open report follows the database: the view polls refreshIfChanged(), which redraws when a saved
 * order (App\Events\OrderSaved) has changed the customer's CustomerReportRevision.
 *
 * @phpstan-type ReportSummary array{from: CarbonImmutable, to: CarbonImmutable, orderCount: int, totalSpent: string, averageSpend: ?string, totalCollected: string, debtInRange: string, owedNow: string, orders: list<array{id: string, orderNumber: string, createdAt: CarbonImmutable, status: OrderStatus, paymentStatus: PaymentStatus, total: string, billable: string, debt: string}>, ordersTruncated: bool}
 */
#[Title('Customer report')]
class Report extends Component
{
    use ChecksAbilitiesSafely;

    private const array URL_PROPERTIES = ['from', 'to', 'granularity'];

    private const array DRAFT_PROPERTIES = ['draftFrom', 'draftTo'];

    #[Locked]
    public string $customerId;

    /** The CustomerReportRevision the figures on the page belong to. */
    #[Locked]
    public string $revision = '';

    /** First day of a chosen period (Y-m-d); '' (with an empty `$to`) means the last 30 days. */
    #[Url(as: 'from', except: '')]
    public string $from = '';

    /** Last day, included, of a chosen period (Y-m-d). */
    #[Url(as: 'to', except: '')]
    public string $to = '';

    #[Url(as: 'g', except: 'day')]
    public string $granularity = 'day';

    public string $draftFrom = '';

    public string $draftTo = '';

    /** @var array{key: string, value: ReportSummary}|null */
    protected ?array $memo = null;

    /**
     * The state before this request's writes, and whether one was refused. Livewire swallows a
     * ValidationException thrown from `updating()` and still assigns the property, so `updated()` puts
     * the WHOLE state back: restoring only the refused property could leave a single date behind.
     *
     * @var array{from: string, to: string, granularity: string}|null
     */
    protected ?array $stateBeforeUpdates = null;

    protected bool $hasRefusedUpdate = false;

    public function mount(Customer $customer): void
    {
        $this->authorizeReport($customer);

        $this->customerId = $customer->id;

        $this->sanitizeUrlState();
        $this->syncDrafts();
    }

    /**
     * Refuses a tampered write with a 422, and validates a new period or grouping before it is assigned.
     */
    public function updating(string $name, mixed $value): void
    {
        $property = explode('.', $name)[0];

        if (! in_array($property, [...self::URL_PROPERTIES, ...self::DRAFT_PROPERTIES], true)) {
            return;
        }

        abort_unless($name === $property && is_string($value), 422);

        // Inert until applyRange() authorizes and applies it; it also travels with every poll.
        if (in_array($property, self::DRAFT_PROPERTIES, true)) {
            return;
        }

        $this->authorizeReport($this->storedCustomer());

        if (! $this->hasRefusedUpdate) {
            $this->resetErrorBag();
        }

        $this->stateBeforeUpdates ??= $this->currentState();
        $state = [...$this->currentState(), $property => $value];

        try {
            $this->summaryFor($state['from'], $state['to'], $state['granularity']);
        } catch (ValidationException $exception) {
            $this->hasRefusedUpdate = true;

            throw $exception;
        }
    }

    /**
     * Livewire runs this after every write of the request has been assigned.
     */
    public function updated(): void
    {
        if ($this->hasRefusedUpdate && $this->stateBeforeUpdates !== null) {
            $this->fill($this->stateBeforeUpdates);
        }
    }

    /**
     * A preset sets the period AND the grouping. An unknown one is ignored.
     */
    public function applyPreset(string $preset): void
    {
        $this->authorizeReport($this->storedCustomer());

        $today = $this->today();

        $state = match ($preset) {
            'last_7_days' => [$today->subDays(6)->format('Y-m-d'), $today->format('Y-m-d'), SalesGranularity::Day],
            'last_30_days' => ['', '', SalesGranularity::Day],
            'this_month' => [$today->startOfMonth()->format('Y-m-d'), $today->format('Y-m-d'), SalesGranularity::Day],
            'this_year' => [$today->startOfYear()->format('Y-m-d'), $today->format('Y-m-d'), SalesGranularity::Month],
            default => null,
        };

        if ($state === null) {
            return;
        }

        $this->applyState($state[0], $state[1], $state[2]->value);
        $this->syncDrafts();
    }

    /**
     * Applies the two typed dates together; clearing both goes back to the last 30 days.
     */
    public function applyRange(): void
    {
        $this->authorizeReport($this->storedCustomer());

        $this->applyState($this->draftFrom, $this->draftTo, $this->granularity);
    }

    /**
     * The poll. It reads one cache entry and renders nothing unless an order of the customer was saved.
     * No refusal is logged here: the page asks on its own every few seconds, the actor did nothing.
     * A change of the period or grouping can share the poll's request, before or after it, and must
     * still be drawn: a write before it is checked here, applyState() forces the render after it.
     */
    public function refreshIfChanged(): void
    {
        if ($this->stateBeforeUpdates !== null || $this->memo !== null) {
            return;
        }

        if (! $this->allowsSafely('viewReport', new Customer)
            || app(CustomerReportRevision::class)->current($this->customerId) === $this->revision) {
            $this->skipRender();
        }
    }

    public function render(): View
    {
        $customer = $this->storedCustomer();
        $this->authorizeReport($customer);

        $summary = $this->summaryFor($this->from, $this->to, $this->granularity);

        return view('livewire.customers.report', [
            'customer' => $customer,
            'summary' => $summary,
            'hasNeverOrdered' => $summary['orderCount'] === 0 && ! $customer->orders()->exists(),
            'presets' => ['last_7_days', 'last_30_days', 'this_month', 'this_year'],
            'activePreset' => $this->activePreset($summary['from'], $summary['to']),
            'periodFrom' => $summary['from']->settings(['locale' => app()->getLocale()])->isoFormat('LL'),
            'periodTo' => $summary['to']->settings(['locale' => app()->getLocale()])->isoFormat('LL'),
            'today' => $this->today()->format('Y-m-d'),
        ]);
    }

    /**
     * Authorization first (a refusal is logged), existence second.
     */
    protected function authorizeReport(Customer $customer): void
    {
        app(LogRefusedPrivilegedAttempt::class)->authorize('viewReport', $customer, targetType: 'customer', targetId: $customer->id);

        abort_if($customer->trashed(), 404);
    }

    /**
     * Re-read on every request, once; deleted rows included so the caller can authorize first.
     */
    protected function storedCustomer(): Customer
    {
        return once(fn (): Customer => Customer::withTrashed()->findOrFail($this->customerId));
    }

    /**
     * @return array{from: string, to: string, granularity: string}
     */
    protected function currentState(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'granularity' => $this->granularity];
    }

    /**
     * Validates a whole state, then assigns it. A refusal leaves everything as it was.
     */
    protected function applyState(string $from, string $to, string $granularity): void
    {
        // Undoes a poll that already skipped the render in this request, and keeps a later one from skipping.
        store($this)->set('skipRender', false);
        $this->forceRender();
        $this->resetErrorBag();
        $this->summaryFor($from, $to, $granularity);

        $this->from = $from;
        $this->to = $to;
        $this->granularity = $granularity;
    }

    protected function syncDrafts(): void
    {
        $this->draftFrom = $this->from;
        $this->draftTo = $this->to;
    }

    /**
     * The summary of a state, memoised so validating a change and rendering it share one read.
     *
     * @return ReportSummary
     *
     * @throws ValidationException
     */
    protected function summaryFor(string $from, string $to, string $granularity): array
    {
        $key = (string) json_encode([$from, $to, $granularity], JSON_INVALID_UTF8_SUBSTITUTE);

        if ($this->memo !== null && $this->memo['key'] === $key) {
            return $this->memo['value'];
        }

        $groupBy = SalesGranularity::tryFrom($granularity)
            ?? throw ValidationException::withMessages(['granularity' => __('dashboard.sales.granularity_invalid')]);

        if (($from === '') !== ($to === '')) {
            throw ValidationException::withMessages(['range' => __('customers.report.errors.range_both_bounds')]);
        }

        // Read BEFORE the figures: an order saved in between is then picked up by the next poll.
        $this->revision = app(CustomerReportRevision::class)->current($this->customerId);

        $value = app(GetCustomerReportSummary::class)(
            $this->storedCustomer(),
            $from === '' ? null : $this->parseDay($from),
            $to === '' ? null : $this->parseDay($to),
            $groupBy,
        );

        $this->memo = ['key' => $key, 'value' => $value];

        return $value;
    }

    /**
     * Strict `Y-m-d`: Carbon alone would roll 2026-02-30 over to 2 March.
     *
     * @throws ValidationException
     */
    protected function parseDay(string $value): CarbonImmutable
    {
        try {
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
                ? CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'))
                : null;
        } catch (InvalidFormatException) {
            $day = null;
        }

        if ($day === null || $day->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages(['range' => __('dashboard.sales.date_invalid')]);
        }

        return $day;
    }

    /**
     * A broken link opens the default report: an unknown grouping becomes Day, a period the backend
     * refuses (or one with a single date) becomes the last 30 days.
     */
    protected function sanitizeUrlState(): void
    {
        if (SalesGranularity::tryFrom($this->granularity) === null) {
            $this->granularity = SalesGranularity::Day->value;
        }

        try {
            $this->summaryFor($this->from, $this->to, $this->granularity);
        } catch (ValidationException) {
            $this->from = '';
            $this->to = '';
        }
    }

    protected function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }

    /**
     * The preset whose period and grouping are the ones shown, for the highlight.
     */
    protected function activePreset(CarbonImmutable $from, CarbonImmutable $to): ?string
    {
        $today = $this->today();

        if (! $to->equalTo($today)) {
            return null;
        }

        $isDay = $this->granularity === SalesGranularity::Day->value;

        return match (true) {
            $isDay && $from->equalTo($today->subDays(6)) => 'last_7_days',
            $isDay && $from->equalTo($today->subDays(29)) => 'last_30_days',
            $isDay && $from->equalTo($today->startOfMonth()) => 'this_month',
            $this->granularity === SalesGranularity::Month->value && $from->equalTo($today->startOfYear()) => 'this_year',
            default => null,
        };
    }
}
