<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Domain\Tax\TaxCase;
use App\Domain\Tax\TaxContext;
use App\Domain\Tax\TaxDecision;
use App\Domain\Tax\TaxEngine;
use App\Domain\Tax\TaxReviewRequired;
use App\Domain\Tax\TaxTotals;
use App\I18n\Strings;
use App\I18n\UsStates;
use App\Models\User;
use App\SecondLook\SecondLook;
use App\SecondLook\SecondLooks;
use App\SecondLook\Subject;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\BillableExpenses;
use Modules\Invoices\Contracts\InvoicePaid;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Contracts\ServiceCategories;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Rates\Contracts\TimeValues;
use Modules\ServiceReports\Contracts\ApprovedReports;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\BookingRoles;
use Throwable;

/**
 * Drafting, finalizing, cancelling and paying invoices (ADR-0004).
 *
 * @phpstan-import-type BillableExpense from BillableExpenses
 * @phpstan-import-type Advance from Advances
 * @phpstan-import-type Rest from Advances
 *
 * @phpstan-type LineData array{description: string, quantity: string, unit: string, unit_price: string, rate_class: string, discount_ppm?: int}
 */
final class Invoices
{
    /** The threshold for VAT registration in Bosnia and Herzegovina, 100,000 KM of a year, and the warning from 90,000. */
    private const int BA_VAT_THRESHOLD_MINOR = 10_000_000;

    private const int BA_TURNOVER_WARNING_MINOR = 9_000_000;

    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly ProjectDirectory $projects,
        private readonly ApprovedTime $time,
        private readonly TimeValues $values,
        private readonly TaxEngine $tax,
        private readonly Seller $seller,
        private readonly VatStatus $vat,
        private readonly Numbers $numbers,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly Pdf $pdf,
        private readonly EInvoice $einvoice,
        private readonly ApprovedReports $reports,
        private readonly Originals $originals,
        private readonly CurrencyRates $exchange,
        private readonly BillableExpenses $expenses,
        private readonly Strings $strings,
        private readonly SalesTaxes $salesTaxes,
        private readonly Advances $advances,
        private readonly ServiceCategories $categories,
        private readonly OfficialCheck $official,
        private readonly SecondLooks $looks,
    ) {}

    /**
     * @param  list<LineData>  $lines
     * @param  User|null  $actor  null for the drafts of recurring invoices
     */
    public function draft(string $companyId, string $from, string $to, array $lines, ?User $actor): Invoice
    {
        $company = $this->companies->billing($companyId, $to) ?? abort(404);

        return DB::transaction(function () use ($company, $from, $to, $lines, $actor): Invoice {
            $invoice = $this->create($company, null, $from, $to, $company['currency']);
            $this->writeLines($invoice, $lines);
            $this->audit->record('invoices.drafted', $invoice, [], $actor);

            return $this->drafted($invoice, $actor);
        }, 3);
    }

    /**
     * A draft of agreed lines, such as those of an accepted quote (GS-06).
     *
     * @param  list<LineData>  $lines
     * @param  array<string, string>  $documents  numbers of the documents of the same agreement, by kind
     */
    public function agreedDraft(string $companyId, string $from, string $to, string $currency, array $lines, int $discountPpm, string $reference, User $actor, ?string $projectId = null, array $documents = []): Invoice
    {
        $company = $this->companies->billing($companyId, $to) ?? abort(404);

        return DB::transaction(function () use ($company, $from, $to, $currency, $lines, $discountPpm, $reference, $actor, $projectId, $documents): Invoice {
            $invoice = $this->create($company, $projectId, $from, $to, $currency);
            $invoice->update(['discount_ppm' => $discountPpm, 'origin' => 'quote']);
            $this->writeLines($invoice, $lines);
            $design = $this->seller->design();
            $locale = $this->preview($invoice)['locale'];
            $referred = __('invoices:document.quote_reference', ['number' => $reference], $locale);
            foreach ($documents as $kind => $numbers) {
                $referred .= "\n".__("invoices:document.{$kind}_reference", ['number' => $numbers], $locale);
            }
            $invoice->update(['intro' => trim(($design['intro'] ?? '')."\n\n".$referred)]);
            $this->audit->record('invoices.drafted', $invoice, ['reference' => $reference], $actor);

            return $this->drafted($invoice, $actor);
        }, 3);
    }

    /**
     * A draft that asks for a part before the work is done (S-1823): a percent of a sum, or an amount. A sum of
     * several tax classes is split over them, so the down payment has the taxes of what it is for.
     *
     * @param  array<string, int>  $sums  net minor units of what it is for, by tax class
     * @param  string  $reference  the contract or order it is for, as it is printed; of a quote its number
     * @param  bool  $quote  whether the reference is the number of a quote
     */
    public function downPayment(string $companyId, ?string $projectId, string $currency, array $sums, ?int $percentPpm, ?int $amountMinor, string $reference, User $actor, bool $quote = false): Invoice
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $company = $this->companies->billing($companyId, $today) ?? abort(404);
        if (! $this->advances->allowed()) {
            throw ValidationException::withMessages(['down_payment' => __('invoices:problem.advance_closed')]);
        }
        $all = array_sum($sums);
        $wanted = $percentPpm === null ? (int) $amountMinor : Amount::share($all, min(max($percentPpm, 0), 1_000_001));
        if ($all <= 0 || $wanted <= 0 || $wanted > Amount::MAX_MINOR || $percentPpm > 1_000_000) {
            throw ValidationException::withMessages([$percentPpm === null ? 'amount' : 'percent' => __('invoices:errors.advance_amount')]);
        }

        return DB::transaction(function () use ($company, $projectId, $currency, $sums, $percentPpm, $all, $wanted, $reference, $today, $actor, $quote): Invoice {
            $invoice = $this->create($company, $projectId, $today, $today, $currency);
            $invoice->update(['advance' => true, 'contract_number' => $this->contractNamed($company['id'], $projectId, $reference)]);
            $locale = $this->preview($invoice)['locale'];
            $format = $this->pdf->format($locale);
            $of = $quote ? $this->strings->get('invoices:document.quote_reference', ['number' => $reference], $locale) : $reference;
            $text = $percentPpm === null ? $this->strings->get('invoices:down_payment.line', [], $locale)
                : $this->strings->get('invoices:down_payment.line_percent', ['percent' => Pdf::decimal(Amount::percent($percentPpm), 0, $format->locale), 'amount' => $format->money($all, $currency)], $locale);
            $lines = [];
            foreach (array_filter($percentPpm === null ? Amount::split($wanted, $sums) : Amount::discountParts($sums, $percentPpm)) as $class => $minor) {
                $lines[] = ['description' => mb_substr($text.($of === '' ? '' : ": {$of}"), 0, 500), 'quantity' => '1', 'unit' => 'flat', 'unit_price' => Amount::decimal($minor, $currency), 'rate_class' => $class];
            }
            $this->writeLines($invoice, $lines);
            $this->audit->record('invoices.drafted', $invoice, ['down_payment' => true, 'reference' => $reference], $actor);

            return $this->drafted($invoice, $actor);
        }, 3);
    }

    /** Told to the rules once everything of it is saved, also what the caller adds (S-1887). */
    private function drafted(Invoice $invoice, ?User $actor): Invoice
    {
        DB::afterCommit(function () use ($invoice, $actor): void {
            $draft = Invoice::query()->find($invoice->id);
            if ($draft?->isDraft() === true) {
                app(InvoiceAutomation::class)->raise('drafted', $draft, $actor?->id);
            }
        });

        return $invoice->refresh();
    }

    /** The reference when it is the number of a contract of this customer or project, so the invoice belongs to the contract. */
    private function contractNamed(string $companyId, ?string $projectId, string $reference): ?string
    {
        $projects = $projectId === null ? array_column(array_filter($this->projects->all(), fn (array $p): bool => $p['company_id'] === $companyId), 'id') : [$projectId];
        $contracts = $reference === '' ? [] : array_merge(...array_column($this->projects->outline($projects), 'contracts'));

        return in_array($reference, array_column($contracts, 'number'), true) ? $reference : null;
    }

    /**
     * The down payments a draft takes off: exactly these from now on. Each belongs to one invoice at most.
     *
     * @param  list<string>  $ids
     */
    public function takeOff(Invoice $invoice, array $ids, User $actor): void
    {
        DB::transaction(function () use ($invoice, $ids, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $ids = array_values(array_unique($ids));
            $rows = $locked->kind === 'invoice' && ! $locked->advance ? $this->advances->free($locked)->orderBy('id')->lockForUpdate()->get() : new Collection;
            if ($rows->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['down_payments' => __('invoices:errors.advance_not_free')]);
            }
            $before = $rows->where('taken_off_by_id', $locked->id)->pluck('id')->sort()->values()->all();
            foreach ($rows as $advance) {
                $advance->update(['taken_off_by_id' => in_array($advance->id, $ids, true) ? $locked->id : null]);
            }
            $this->total($locked);
            sort($ids);
            if ($before !== $ids) {
                $this->audit->record('invoices.down_payments_changed', $locked, ['numbers' => $rows->whereIn('id', $ids)->pluck('number')->sort()->values()->all()], $actor);
            }
        }, 3);
    }

    /**
     * A down payment an issued invoice took off stays as it is, or that invoice would say something wrong.
     *
     * @return Invoice|null the draft that takes it off, to be added up again after the change
     */
    private function takenOffBy(Invoice $advance, string $field = 'invoice'): ?Invoice
    {
        if ($advance->taken_off_by_id === null) {
            return null;
        }
        $final = $this->locked($advance->taken_off_by_id);
        if (! $final->isDraft()) {
            throw ValidationException::withMessages([$field => __('invoices:errors.advance_taken', ['number' => (string) $final->number])]);
        }

        return $final;
    }

    /** The invoice takes nothing off any more: thrown away or cancelled. */
    private function release(Invoice $final): void
    {
        foreach (Invoice::query()->where('taken_off_by_id', $final->id)->orderBy('id')->lockForUpdate()->get() as $advance) {
            $advance->update(['taken_off_by_id' => null]);
        }
    }

    /** One line per work package and rate, from approved time that no other invoice holds. */
    public function draftFromTime(string $projectId, string $from, string $to, User $actor): Invoice
    {
        $project = $this->projects->projects([$projectId])[$projectId] ?? abort(404);
        if (! in_array($project['billing_model'], ['time_and_material', 'mixed'], true)) {
            throw ValidationException::withMessages(['project_id' => __('invoices:errors.billing_model')]);
        }
        $company = $this->companies->billing($project['company_id'], $to) ?? abort(404);

        return DB::transaction(function () use ($project, $company, $from, $to, $actor): Invoice {
            $invoice = $this->create($company, $project['id'], $from, $to, $project['currency']);
            $all = $this->time->between($project['id'], $from, $to);
            $rows = array_values(array_filter($all, fn (array $r): bool => $r['billable_minutes'] !== 0));
            $held = InvoiceTime::query()->whereIn('active_key', array_column($rows, 'id'))->pluck('active_key')->all();
            $rows = array_values(array_filter($rows, fn (array $r): bool => ! in_array($r['id'], $held, true)));
            // An agreed price is billed as such, never by its hours (S-1920); the draft says how many were left out.
            $agreed = $this->projects->agreedContracts($project['id']);
            $left = array_sum(array_column(array_filter($rows, fn (array $r): bool => in_array($r['contract_id'], $agreed, true)), 'billable_minutes'));
            $rows = array_values(array_filter($rows, fn (array $r): bool => ! in_array($r['contract_id'], $agreed, true)));
            $all = array_values(array_filter($all, fn (array $r): bool => ! in_array($r['contract_id'], $agreed, true)));
            if ($rows === [] && $left !== 0) {
                throw ValidationException::withMessages(['period_from' => __('invoices:errors.agreed_time', ['hours' => self::clock($left)])]);
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['period_from' => __('invoices:errors.no_time')]);
            }
            $this->values->valueMissing($all, $actor);
            $values = $this->values->of(array_column($rows, 'id'));
            $packages = $this->projects->workPackages(array_values(array_unique(array_column($rows, 'work_package_id'))));

            // Time charged in a job of the project says which one (BL-113).
            $jobs = app(BookingRoles::class)->names(array_column($rows, 'job_role_id'));

            $groups = [];
            foreach ($rows as $row) {
                $missing = in_array($row['id'], $this->values->tooLarge(), true) ? 'invoices:errors.too_large_value' : 'invoices:errors.no_rate';
                $value = $values[$row['id']] ?? throw ValidationException::withMessages(['period_from' => __($missing, ['date' => $row['date'], 'user' => $row['user']])]);
                if ($value['currency'] !== $project['currency']) {
                    throw ValidationException::withMessages(['period_from' => __('invoices:errors.currency', ['currency' => $project['currency']])]);
                }
                $job = $jobs[$row['job_role_id'] ?? ''] ?? null;
                $key = ($packages[$row['work_package_id']]['code'] ?? '').'|'.$row['work_package_id'].'|'.$value['rate'].'|'.$job;
                // A package has one category, so no line mixes two classes (S-1829).
                $name = trim(($packages[$row['work_package_id']]['code'] ?? '').' '.($packages[$row['work_package_id']]['name'] ?? ''));
                $groups[$key] ??= ['name' => $job === null ? $name : "{$name} · {$job}", 'rate' => $value['rate'], 'minutes' => 0, 'class' => $this->categories->rateClass($packages[$row['work_package_id']]['category'] ?? null)];
                $groups[$key]['minutes'] += $value['minutes'];
                if (isset($value['surcharges'])) {
                    $label = $this->values->surchargeLabel($value['surcharges'], $invoice->locale);
                    $groups[$key]['surcharges'][$label] = ($groups[$key]['surcharges'][$label] ?? 0) + $value['minutes'];
                }
                InvoiceTime::query()->create(['invoice_id' => $invoice->id, 'time_entry_id' => $row['id'], 'active_key' => $row['id']]);
            }
            uksort($groups, strnatcmp(...));

            $position = 0;
            foreach ($groups as $group) {
                if ($group['minutes'] !== 0) {
                    try {
                        $net = Amount::time($group['minutes'], $group['rate'], $project['currency']);
                    } catch (MathException) {
                        $net = PHP_INT_MAX;
                    }
                    if (abs($net) > Amount::MAX_MINOR) {
                        throw ValidationException::withMessages(['period_from' => __('invoices:errors.too_large')]);
                    }
                    InvoiceLine::query()->create([
                        'invoice_id' => $invoice->id, 'position' => ++$position, 'description' => self::withSurcharges($group), 'minutes' => $group['minutes'], 'quantity' => null, 'unit' => 'hour',
                        'unit_price' => $group['rate'], 'rate_class' => $group['class'], 'net_minor' => $net,
                    ]);
                }
            }
            if ($position === 0) {
                throw ValidationException::withMessages(['period_from' => __('invoices:errors.no_time')]);
            }
            $this->total($invoice, 'period_from');
            $invoice->update(['contract_number' => $this->contractOf($invoice)]);
            $this->audit->record('invoices.drafted', $invoice, ['project' => $project['number'], 'entries' => count($rows)], $actor);

            return $this->drafted($invoice, $actor);
        }, 3);
    }

    /**
     * A draft from an approved service report version (S-0961): its sealed lines, one line per
     * work package or job role and rate, each rounded once, to exactly the amount total of the
     * report. Its billable entries are held by the draft; the version goes into one invoice only.
     */
    public function draftFromReport(string $reportId, string $groupBy, User $actor): Invoice
    {
        if (! in_array($groupBy, ['package', 'role'], true)) {
            throw ValidationException::withMessages(['group_by' => __('invoices:errors.group_by')]);
        }

        return DB::transaction(function () use ($reportId, $groupBy, $actor): Invoice {
            // Locked until the draft stands, so neither a second invoice nor the outdated mark come in between.
            $report = $this->reports->forInvoice($reportId, $actor);
            $project = $this->projects->projects([$report['project_id']])[$report['project_id']] ?? abort(404);
            if (! in_array($project['billing_model'], ['time_and_material', 'mixed'], true)) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.billing_model')]);
            }
            $company = $this->companies->billing($project['company_id'], $report['to']) ?? abort(404);
            // A cancelled invoice gives the version back; a standing one keeps it.
            if (Invoice::query()->where('report_active_key', $report['id'])->exists()) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_invoiced', ['number' => $report['label']])]);
            }
            // The report shows what the client signs; the invoice is in the language the client gets documents in now.
            if ($report['locale'] !== $company['document_locale']) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_language', ['number' => $report['label']])]);
            }
            $currency = $project['currency'];

            // The class of the category as it is now: the report is about time, not about tax (S-1829).
            $rows = $this->time->between($project['id'], $report['from'], $report['to']);
            $this->refuseAgreed($project['id'], array_filter($rows, fn (array $r): bool => in_array($r['id'], $report['entries'], true)));
            $of = array_column($rows, 'work_package_id', 'id');
            $packages = $this->projects->workPackages(array_values(array_unique(array_values($of))));
            $groups = ['package' => [], 'role' => []];
            foreach ($report['lines'] as $line) {
                $class = $this->categories->rateClass($packages[$of[$line['entry'] ?? ''] ?? '']['category'] ?? null);
                if ($line['currency'] !== $currency) {
                    throw ValidationException::withMessages(['report_id' => __('invoices:errors.currency', ['currency' => $currency])]);
                }
                // A line without billable time bills nothing and names no entry.
                if ($line['minutes'] === 0) {
                    continue;
                }
                foreach (['package', 'role'] as $by) {
                    $key = $line[$by].'|'.$line['rate'].($by === 'role' ? "|{$class}" : '');
                    $groups[$by][$key] ??= ['name' => $line[$by], 'rate' => $line['rate'], 'minutes' => 0, 'class' => $class];
                    $groups[$by][$key]['minutes'] += $line['minutes'];
                    if ($line['surcharge'] !== null) {
                        $groups[$by][$key]['surcharges'][$line['surcharge']] = ($groups[$by][$key]['surcharges'][$line['surcharge']] ?? 0) + $line['minutes'];
                    }
                }
            }
            $total = $report['amounts'][$currency] ?? 0;
            // The report rounds once per work package and rate; anything else is not what was approved.
            // A line or total beyond what an invoice holds is refused first (QA-07).
            if (self::timeTotal($groups['package'], $currency) !== $total || array_diff(array_keys($report['amounts']), [$currency]) !== []) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_total')]);
            }
            // Lines per job role round on their own: the draft is refused, never off by a cent.
            $chosen = self::timeTotal($groups[$groupBy], $currency);
            if ($chosen !== $total) {
                throw ValidationException::withMessages(['group_by' => __('invoices:errors.report_rounding', ['invoice' => Amount::decimal($chosen, $currency), 'report' => Amount::decimal($total, $currency), 'currency' => $currency])]);
            }
            if ($report['entries'] === []) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.no_time')]);
            }
            if (InvoiceTime::query()->whereIn('active_key', $report['entries'])->exists()) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_time_held')]);
            }

            $invoice = $this->create($company, $project['id'], $report['from'], $report['to'], $currency);
            try {
                $invoice->update(['service_report_id' => $report['id'], 'report_active_key' => $report['id']]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_invoiced', ['number' => $report['label']])]);
            }
            try {
                foreach ($report['entries'] as $entry) {
                    InvoiceTime::query()->create(['invoice_id' => $invoice->id, 'time_entry_id' => $entry, 'active_key' => $entry]);
                }
            } catch (UniqueConstraintViolationException) {
                // Another draft took the time after the check above.
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_time_held')]);
            }
            $lines = $groups[$groupBy];
            uksort($lines, strnatcmp(...));
            $position = 0;
            foreach ($lines as $group) {
                if ($group['minutes'] !== 0) {
                    InvoiceLine::query()->create([
                        'invoice_id' => $invoice->id, 'position' => ++$position, 'description' => self::withSurcharges($group), 'minutes' => $group['minutes'], 'quantity' => null, 'unit' => 'hour',
                        'unit_price' => $group['rate'], 'rate_class' => $group['class'], 'net_minor' => Amount::time($group['minutes'], $group['rate'], $currency),
                    ]);
                }
            }
            if ($position === 0) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.no_time')]);
            }
            $this->total($invoice);
            $invoice->update(['contract_number' => $this->contractOf($invoice)]);
            $this->audit->record('invoices.drafted', $invoice, ['project' => $project['number'], 'service_report' => $report['label'], 'group_by' => $groupBy, 'entries' => count($report['entries']), 'net_minor' => $total], $actor);

            return $this->drafted($invoice, $actor);
        }, 3);
    }

    /**
     * Hours of an agreed price are billed by that price (S-1920). A report cannot leave them out as a draft from time
     * does, or it would not be what was approved.
     *
     * @param  array<array{contract_id: string|null, billable_minutes: int, ...}>  $rows
     */
    private function refuseAgreed(string $projectId, array $rows): void
    {
        $agreed = $this->projects->agreedContracts($projectId);
        $on = array_filter($rows, fn (array $r): bool => in_array($r['contract_id'], $agreed, true));
        if ($on === []) {
            return;
        }
        $numbers = array_map(fn (string $id): string => $this->projects->contract($id)['number'] ?? '', array_values(array_unique(array_filter(array_column($on, 'contract_id')))));
        sort($numbers, SORT_NATURAL);
        throw ValidationException::withMessages(['report_id' => __('invoices:errors.report_agreed', ['hours' => self::clock(array_sum(array_column($on, 'billable_minutes'))), 'contracts' => implode(', ', $numbers)])]);
    }

    /**
     * Each group rounded once and added up exactly; a line or total no invoice holds is refused
     * on "report_id" rather than turned into a float.
     *
     * @param  array<string, array{name: string, rate: string, minutes: int}>  $groups
     */
    private static function timeTotal(array $groups, string $currency): int
    {
        $sum = BigInteger::zero();
        foreach ($groups as $group) {
            try {
                $net = Amount::time($group['minutes'], $group['rate'], $currency);
            } catch (MathException) {
                $net = PHP_INT_MAX;
            }
            if (abs($net) > Amount::MAX_MINOR) {
                throw ValidationException::withMessages(['report_id' => __('invoices:errors.too_large')]);
            }
            $sum = $sum->plus($net);
        }
        if ($sum->abs()->isGreaterThan(Amount::MAX_MINOR)) {
            throw ValidationException::withMessages(['report_id' => __('invoices:errors.too_large')]);
        }

        return $sum->toInt();
    }

    /** @param list<LineData> $lines free lines replace free lines; time lines stay */
    public function change(Invoice $invoice, string $from, string $to, array $lines, User $actor): void
    {
        DB::transaction(function () use ($invoice, $from, $to, $lines, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            if (($locked->service_from->toDateString() !== $from || $locked->service_to->toDateString() !== $to) && InvoiceTime::query()->where('invoice_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['service_from' => __('invoices:errors.period_of_time')]);
            }
            $locked->update(['service_from' => $from, 'service_to' => $to]);
            $this->writeLines($locked, $lines);
            $this->audit->record('invoices.draft_changed', $locked, [], $actor);
        }, 3);
    }

    /**
     * Approved expenses the customer pays for that no invoice holds: of the project of the
     * draft, or of all projects of the customer when it has none (S-0999).
     *
     * @return list<BillableExpense>
     */
    public function openExpenses(Invoice $invoice): array
    {
        return $this->expenses->open($this->projectsOf($invoice), $invoice->locale);
    }

    /**
     * Adds chosen expenses to a draft, one line each with its net amount. One in another
     * currency is converted at the rate of its day and rounded once, half up, to the minor unit;
     * the line and the audit log say the amount paid, the rate and its day.
     *
     * @param  list<string>  $ids
     */
    public function addExpenses(Invoice $invoice, array $ids, string $rateClass, User $actor): void
    {
        DB::transaction(function () use ($invoice, $ids, $rateClass, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            if ($locked->kind !== 'invoice' || $locked->advance) {
                throw ValidationException::withMessages(['ids' => __('invoices:errors.expense_held')]);
            }
            $rows = $this->expenses->lock($ids, $this->projectsOf($locked), $locked->locale);
            if (count($rows) !== count(array_unique($ids)) || InvoiceExpense::query()->whereIn('active_key', $ids)->exists()) {
                throw ValidationException::withMessages(['ids' => __('invoices:errors.expense_held')]);
            }
            $last = $locked->lines()->max('position');
            $position = is_numeric($last) ? (int) $last : 0;
            $rates = [];
            foreach ($rows as $row) {
                [$price, $rate, $description] = $this->priced($row, $locked);
                if ($rate !== null) {
                    $rates[] = ['expense' => $row['id'], 'amount_minor' => $row['net_minor'], ...$rate];
                }
                try {
                    InvoiceExpense::query()->create(['invoice_id' => $locked->id, 'expense_id' => $row['id'], 'active_key' => $row['id'], 'spent_on' => $row['date']]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['ids' => __('invoices:errors.expense_held')]);
                }
                InvoiceLine::query()->create([
                    'invoice_id' => $locked->id, 'position' => ++$position, 'description' => $description, 'minutes' => null, 'quantity' => '1', 'unit' => 'flat',
                    'unit_price' => $price, 'rate_class' => $rateClass, 'net_minor' => Amount::line('1', $price, $locked->currency), 'expense_id' => $row['id'],
                ]);
            }
            $this->total($locked, 'ids');
            $this->audit->record('invoices.expenses_added', $locked, ['expenses' => count($rows), ...($rates === [] ? [] : ['rates' => $rates])], $actor);
        }, 3);
    }

    public function removeExpense(Invoice $invoice, string $expenseId, User $actor): void
    {
        DB::transaction(function () use ($invoice, $expenseId, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $locked->lines()->where('expense_id', $expenseId)->firstOrFail()->delete();
            InvoiceExpense::query()->where('invoice_id', $locked->id)->where('expense_id', $expenseId)->delete();
            $this->renumber($locked);
            $this->total($locked);
            $this->audit->record('invoices.expenses_removed', $locked, ['expenses' => 1], $actor);
        }, 3);
    }

    /** Throw a draft away; its time can be billed again and no number was used. */
    public function discard(Invoice $invoice, User $actor): void
    {
        DB::transaction(function () use ($invoice, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            InvoiceTime::query()->where('invoice_id', $locked->id)->delete();
            InvoiceExpense::query()->where('invoice_id', $locked->id)->delete();
            $this->release($locked);
            foreach ($locked->lines()->get() as $line) {
                $line->delete();
            }
            $this->audit->record('invoices.discarded', $locked, [], $actor);
            $this->looks->forget($locked);
            try {
                $locked->delete();
            } catch (Throwable $e) {
                // Another module holds the draft, for example an order.
                throw $e instanceof QueryException && in_array($e->getCode(), ['23000', '23503', '23001'], true) ? ValidationException::withMessages(['invoice' => __('invoices:errors.held')]) : $e;
            }
        }, 3);
    }

    /**
     * A new draft with the lines of an invoice (draft, issued or cancelled) as plain lines:
     * same customer, project, currency and period, no number, no tax case chosen. It never
     * holds time or a service report version, so nothing is billed twice through a link.
     * A time line becomes its hours (to four decimals, half up) at its hourly rate, with the
     * amount of its minutes as long as nobody changes it (S-1857). Expenses are left out: they were paid once and stay with the invoice that holds them.
     */
    public function copy(Invoice $invoice, User $actor, bool $correction = false): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor, $correction): Invoice {
            $source = $this->locked($invoice->id);
            if ($source->kind !== 'invoice') {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.not_copyable')]);
            }
            if (! $this->companies->isActive($source->company_id)) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.company_inactive')]);
            }
            $company = $this->companies->billing($source->company_id, $source->service_to->toDateString()) ?? abort(404);
            $copy = $this->create($company, $source->project_id, $source->service_from->toDateString(), $source->service_to->toDateString(), $source->currency);
            $lines = $times = [];
            foreach ($source->lines()->get() as $line) {
                if ($line->expense_id !== null && ! $correction) {
                    continue;
                }
                $times[] = $line->minutes ?? $line->billed_minutes;
                $quantity = $line->minutes === null ? (string) $line->quantity : self::hours($line->minutes);
                $lines[] = ['description' => $line->description, 'quantity' => $quantity, 'unit' => $line->unit, 'unit_price' => $line->unit_price, 'rate_class' => $line->rate_class, 'discount_ppm' => $line->discount_ppm];
            }
            $copy->update(['discount_ppm' => $source->discount_ppm]);
            $this->writeLines($copy, $lines, $times);
            $copy->update(['advance' => $source->advance, 'copied_from_id' => $source->id, 'po_number' => $source->po_number, 'contract_number' => $source->contract_number, 'ship_to' => $source->ship_to, 'custom_values' => $source->custom_values, 'intro' => $source->intro, 'closing' => $source->closing, 'internal_note' => $source->internal_note, 'bank_charges' => $source->bank_charges, 'payment_days' => $source->payment_days, 'document_look_id' => $source->document_look_id]);
            $this->audit->record('invoices.drafted', $copy, ['copy_of' => $source->number ?? $source->id, ...($correction ? ['correction' => true] : [])], $actor);

            return $this->drafted($copy, $actor);
        }, 3);
    }

    /**
     * Correct an issued invoice: its cancellation (cancel(), with its own number) and a new
     * draft with its lines (copy()), in one transaction; nothing happens if either is refused.
     * The cancellation gives the time and the service report version of the invoice back, so
     * they can be billed again; the new draft holds neither, its lines are plain lines. Billing
     * that time again from time or from the report next to the new draft would bill it twice.
     */
    public function correct(Invoice $invoice, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor): Invoice {
            $locked = $this->locked($invoice->id);
            // A credit note is taken back on its own (cancel()); it has no lines to start again from.
            if ($locked->kind !== 'invoice' || $locked->status !== 'finalized') {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.not_cancellable')]);
            }
            // Refused before anything is issued, so no cancellation is written for nothing.
            if (! $this->companies->isActive($locked->company_id)) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.company_inactive')]);
            }
            // Locked first, so no expense is taken back between its release and the new draft.
            $held = InvoiceExpense::query()->where('invoice_id', $locked->id)->get()->keyBy('expense_id');
            $rows = $held->isEmpty() ? [] : array_column($this->expenses->lock(array_values($held->map(fn (InvoiceExpense $e): string => $e->expense_id)->all()), $this->projectsOf($locked), $locked->locale), null, 'id');
            $seller = $locked->content()['seller'] ?? null;
            $status = is_array($seller) ? ($seller['vat_status'] ?? null) : null;
            $advances = Invoice::query()->where('taken_off_by_id', $locked->id)->pluck('id')->all();
            $this->cancel($locked, $actor);
            $copy = $this->copy($locked, $actor, true);
            foreach (Invoice::query()->whereKey($advances)->get() as $advance) {
                $advance->update(['taken_off_by_id' => $copy->id]);
            }
            // The new draft bills what the cancelled invoice billed, so its time and service report
            // version stay held by it and are not billed twice (QA-67); discarded, it gives them back.
            foreach (InvoiceTime::query()->where('invoice_id', $locked->id)->pluck('time_entry_id') as $entry) {
                InvoiceTime::query()->create(['invoice_id' => $copy->id, 'time_entry_id' => $entry, 'active_key' => $entry]);
            }
            // An expense stays the line it was, so it can also be taken off the new draft (S-0999).
            $lines = $copy->lines()->get()->values();
            foreach ($locked->lines()->get()->values() as $i => $line) {
                $expense = $held->get($line->expense_id ?? '');
                if ($expense !== null) {
                    InvoiceExpense::query()->create(['invoice_id' => $copy->id, 'expense_id' => $expense->expense_id, 'active_key' => $expense->expense_id, 'spent_on' => $expense->spent_on->toDateString()]);
                    $lines[$i]->update(['expense_id' => $line->expense_id]);
                    // Taken with or without the tax on the receipt by another VAT status: taken again, or it is taxed twice (S-1787).
                    if (isset($rows[$expense->expense_id]) && $this->vat->on($expense->spent_on->toDateString()) !== $status) {
                        [$price, , $description] = $this->priced($rows[$expense->expense_id], $copy);
                        $lines[$i]->update(['description' => $description, 'unit_price' => $price, 'net_minor' => self::lineNet('1', $price, $line->discount_ppm, $copy->currency)]);
                    }
                }
            }
            $this->total($copy);
            $copy->update(['origin' => $locked->origin, 'replaces_id' => $locked->id, 'report_active_key' => $locked->service_report_id, 'billed_in_advance' => $locked->billed_in_advance]);

            return $copy;
        }, 3);
    }

    /**
     * Why a draft keeps its currency, as the name of its text; null while it can be changed.
     *
     * Time and a service report are in the currency of their project: their values are frozen in it and must add up to
     * the report, so a second rounding is refused rather than made. A down payment names its sum in words, and one that
     * is taken off has its own currency (S-1823). An order would no longer fit its invoice (S-1830).
     */
    public function currencyKept(Invoice $invoice): ?string
    {
        return match (true) {
            $invoice->service_report_id !== null, InvoiceTime::query()->where('invoice_id', $invoice->id)->exists(), $invoice->lines()->whereNotNull('minutes')->exists() => 'currency_of_time',
            $invoice->advance, Invoice::query()->where('taken_off_by_id', $invoice->id)->exists() => 'currency_of_advance',
            $invoice->origin === 'order' => 'currency_of_order',
            $invoice->lines()->whereNotNull('expense_id')->exists() => 'currency_of_expenses',
            default => null,
        };
    }

    /**
     * Another currency for a draft of plain lines. Each unit price is converted exactly at the
     * rate of today, the day it would be issued, and rounded once, half up (away from zero), to
     * the minor unit of the new currency, as Amount rounds; the lines and the total follow from
     * the converted prices. The rate is kept and printed on the document.
     *
     * A line whose price nobody changed since gets back the one it had in that currency (S-1830); when all do,
     * nothing is converted any more and no rate is printed.
     *
     * @return array{rate: array{from: string, to: string, rate: string, date: string}|null, restored: int, converted: int}
     */
    public function changeCurrency(Invoice $invoice, string $currency, User $actor): array
    {
        return DB::transaction(function () use ($invoice, $currency, $actor): array {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            if (! Amount::isCurrency($currency)) {
                throw ValidationException::withMessages(['currency' => __('invoices:errors.unknown_currency')]);
            }
            if ($locked->currency === $currency) {
                return ['rate' => self::exchangeOf($locked), 'restored' => 0, 'converted' => 0];
            }
            if (($kept = $this->currencyKept($locked)) !== null) {
                throw ValidationException::withMessages(['currency' => __("invoices:errors.{$kept}")]);
            }
            $from = $locked->currency;
            [$back, $lines] = $locked->lines()->get()->partition(fn (InvoiceLine $l): bool => $l->prior_price !== null && $l->prior_currency === $currency);
            // A draft without a line keeps the rate of the day, for the ones that are still to come.
            $quote = $lines->isEmpty() && $back->isNotEmpty() ? null : $this->rateOfToday($from, $currency);
            $digits = Currency::of($currency)->getDefaultFractionDigits();
            foreach ([...$back, ...$lines] as $line) {
                $prior = $line->prior_currency === $currency ? $line->prior_price : null;
                try {
                    $price = $prior !== null || $quote === null ? BigDecimal::of((string) $prior) : BigRational::of($line->unit_price)->multipliedBy($quote['rate'])->toScale($digits, RoundingMode::HalfUp);
                    // The price column holds 15 digits before the decimal point.
                    $net = $price->abs()->isGreaterThanOrEqualTo('1000000000000000') ? PHP_INT_MAX : self::lineNet((string) $line->quantity, (string) $price, $line->discount_ppm, $currency, $line->billed_minutes);
                } catch (MathException) {
                    [$price, $net] = [BigDecimal::zero(), PHP_INT_MAX];
                }
                if (abs($net) > Amount::MAX_MINOR) {
                    throw ValidationException::withMessages(['currency' => __('invoices:errors.too_large')]);
                }
                $line->update(['unit_price' => (string) $price, 'net_minor' => $net,
                    // The first price stays known over a third currency.
                    'prior_price' => $prior !== null ? null : ($line->prior_price ?? $line->unit_price), 'prior_currency' => $prior !== null ? null : ($line->prior_currency ?? $from)]);
            }
            $printed = $quote === null ? null : [...self::printedRate($from, $currency, $quote['rate']), 'date' => $quote['date']];
            $locked->update(['currency' => $currency, 'exchange_from' => $printed['from'] ?? null, 'exchange_to' => $printed['to'] ?? null, 'exchange_rate' => $printed['rate'] ?? null, 'exchange_date' => $printed['date'] ?? null]);
            $this->total($locked, 'currency');
            $this->audit->record('invoices.currency_changed', $locked, ['from' => $from, 'to' => $currency, ...($printed === null ? [] : ['rate' => "1 {$printed['from']} = {$printed['rate']} {$printed['to']}", 'date' => $printed['date']]), ...($back->isEmpty() ? [] : ['restored' => $back->count()])], $actor);

            return ['rate' => $printed, 'restored' => $back->count(), 'converted' => $lines->count()];
        }, 3);
    }

    /** @return array{rate: BigRational, date: string} the day is that of the stored rate, which may be before today (QA-67); the fixed one has none of its own */
    private function rateOfToday(string $from, string $to): array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $quote = $this->exchange->quote($from, $to, $today)
            ?? throw ValidationException::withMessages(['currency' => __('invoices:errors.no_exchange_rate', ['from' => $from, 'to' => $to, 'date' => $today])]);

        return ['rate' => $quote['rate'], 'date' => $quote['date'] ?? $today];
    }

    /**
     * The rate as printed, "1 from = rate to", in the direction that is an exact decimal (a
     * stored or the fixed rate is exact in one of them); of two exact ones the one of 1 or more.
     *
     * @return array{from: string, to: string, rate: string}
     */
    private static function printedRate(string $source, string $target, BigRational $rate): array
    {
        $exact = static function (BigRational $r): ?BigDecimal {
            try {
                return $r->toScale(10)->strippedOfTrailingZeros();
            } catch (MathException) {
                return null;
            }
        };
        $direct = $exact($rate);
        $inverse = $exact(BigRational::one()->dividedBy($rate));
        if ($inverse !== null && ($direct === null || $inverse->isGreaterThan($direct))) {
            return ['from' => $target, 'to' => $source, 'rate' => (string) $inverse];
        }

        return ['from' => $source, 'to' => $target, 'rate' => (string) ($direct ?? $rate->toScale(10, RoundingMode::HalfUp)->strippedOfTrailingZeros())];
    }

    /** @return array{from: string, to: string, rate: string, date: string}|null the rate a draft was converted with, as printed */
    private static function exchangeOf(Invoice $invoice): ?array
    {
        if ($invoice->exchange_rate === null || $invoice->exchange_from === null || $invoice->exchange_to === null || $invoice->exchange_date === null) {
            return null;
        }

        return ['from' => $invoice->exchange_from, 'to' => $invoice->exchange_to, 'rate' => (string) BigDecimal::of($invoice->exchange_rate)->strippedOfTrailingZeros(), 'date' => $invoice->exchange_date->toDateString()];
    }

    /**
     * The notices of a preview as the screen shows them: in the language of the reader and,
     * where the document says them in Bosnian too, in Bosnian.
     *
     * @param  array{notices: list<string>, locale: string}  $preview
     * @return list<string>
     */
    public function noticeTexts(array $preview): array
    {
        $country = $this->seller->data()['country'];
        if ($country !== 'BA') {
            return array_values(array_unique(array_filter(array_map(fn (string $id): string => __($id), $preview['notices']))));
        }

        // What the document will say, in the languages it will say it.
        return $this->noticesOf($preview['notices'], $country, $preview['locale']) ?? [];
    }

    /**
     * The legal notes as the document prints them, in the words of each language itself, never of a
     * fallback. A seller in Bosnia and Herzegovina writes them in Bosnian and English, a German document
     * in German and Bosnian.
     *
     * @param  list<string>  $ids
     * @return list<string>|null null where a language has no words for a note
     */
    private function noticesOf(array $ids, string $country, string $locale): ?array
    {
        $notices = [];
        foreach (TaxEngine::noticeLanguages($country, $locale) as $language) {
            $words = $this->pdf->labels(['invoices:legal_notice.'], $language);
            foreach (TaxEngine::noticesIn($ids, $country, $locale) as $id) {
                if (! isset($words[$id])) {
                    return null;
                }
                $notices[] = $words[$id];
            }
        }

        // Two notices can read the same in one language.
        return array_values(array_unique($notices));
    }

    /**
     * The document as it would be issued on a day, or what is missing.
     *
     * @return array{problems: list<string>, totals: TaxTotals|null, notices: list<string>, decisions: array<string, TaxDecision>, locale: string, seen: string|null, warnings: list<string>, shares: array<string, int>, advances: list<Advance>, rest: Rest|null}
     */
    public function preview(Invoice $invoice, ?string $day = null): array
    {
        // A down payment has no service yet: its day is the one it is asked for, so also when it is issued later.
        if ($invoice->advance && $invoice->isDraft()) {
            $today = $day ?? now($this->tenant->current()->timezone)->toDateString();
            $invoice->fill(['service_from' => $today, 'service_to' => $today]);
        }
        $date = $invoice->service_to->toDateString();
        $seller = $this->seller->data($date);
        $company = $this->companies->billing($invoice->company_id, $date);
        // A draft follows the language the customer gets documents in now (BL-035).
        $locale = $invoice->isDraft() && is_string($company['document_locale'] ?? null) ? $company['document_locale'] : $invoice->locale;
        $problems = [];
        foreach (['name', 'street', 'postal_code', 'city'] as $field) {
            if ($seller[$field] === '') {
                $problems[] = 'seller_'.$field;
            }
        }
        // In the United States an EIN is usual, but a sole proprietor may have none.
        if ($seller['tax_number'] === '' && $seller['vat_id'] === '' && $seller['country'] !== 'US') {
            $problems[] = 'seller_tax';
        }
        if ($company === null || $company['address'] === null) {
            $problems[] = 'customer_address';
        } elseif (trim((string) $company['address']['postal_code']) === '' && TaxEngine::needsPostalCode($company['address']['country_code'])) {
            $problems[] = 'customer_postal_code';
        }
        if ($seller['country'] === 'BA' && $seller['vat_status'] === 'registered' && $seller['vat_id'] === '') {
            $problems[] = 'seller_vat_id_ba';
        }
        if ($seller['country'] === 'BA' && ($company['tax']['country_code'] ?? '') === 'BA' && $company['tax']['tax_status'] !== 'private' && ($company['tax']['vat_id'] ?? '') === '' && ($company['tax']['tax_number'] ?? '') === '') {
            $problems[] = 'customer_id_ba';
        }
        // A draft of a service report version that is outdated or superseded is not issued (S-0961).
        if ($invoice->service_report_id !== null && ! $this->reports->isCurrent($invoice->service_report_id)) {
            $problems[] = 'report_outdated';
        }
        // The report shows what the client signed, in its language; a new draft is needed for another one.
        if ($invoice->service_report_id !== null && $locale !== $invoice->locale) {
            $problems[] = 'report_language';
        }
        // No single tax fits a period in which the VAT status of the company changes (S-1787).
        if ($invoice->isDraft() && $this->vat->changesWithin($invoice->service_from->toDateString(), $date)) {
            $problems[] = 'vat_status_split';
        }
        if ($this->prefixesShared()) {
            $problems[] = 'number_prefix';
        }
        if ($invoice->isDraft() && $invoice->advance && ! $this->advances->allowed()) {
            $problems[] = 'advance_closed';
        }
        if ($invoice->isDraft() && $invoice->custom_values !== null && InvoiceDesign::current()->hasMisfits($invoice->custom_values)) {
            $problems[] = 'field_values';
        }
        if ($seller['country'] === 'US' && UsStates::code($seller['region']) === null) {
            $problems[] = 'seller_region';
        }
        if (! $this->pdf->speaks(['invoices:document.', 'invoices:document_us.', 'invoices:unit.', 'invoices:legal_notice.'], $locale)) {
            $problems[] = 'language';
        }
        if ($company !== null) {
            array_push($problems, ...EInvoice::missing($seller, $company, $invoice->currency));
        }
        // Every invoice of a seller in Bosnia and Herzegovina names its fiscal receipt: entered before the
        // issue, because a sealed document can not take it later.
        if ($invoice->fiscal_reference === null && $seller['country'] === 'BA' && $invoice->kind === 'invoice') {
            $problems[] = 'fiscal_number_missing';
        }
        $warnings = $this->warnings($invoice, $company);
        if ($company === null || $company['tax'] === null) {
            return ['problems' => [...$problems, 'customer_tax'], 'totals' => null, 'notices' => [], 'decisions' => [], 'locale' => $locale, 'seen' => null, 'warnings' => $warnings, 'shares' => [], 'advances' => [], 'rest' => null];
        }

        $place = $seller['country'] === 'US' ? $this->salesTaxes->at($invoice->ship_to ?? $company['address'], $company['id'], $date) : null;
        $lines = [];
        $decisions = [];
        $notices = [];
        $shown = [];
        /** @var array<string, array<string, int>> $byClass */
        $byClass = [];
        $classDecision = [];
        try {
            foreach ($invoice->lines()->orderBy('position')->get() as $line) {
                $context = new TaxContext($seller['country'], $seller['vat_status'], $company['tax']['country_code'], $company['tax']['tax_status'], ($company['tax']['vat_id'] ?? '') !== '', $line->rate_class, $date, $place);
                $override = $invoice->override_case === null ? null : TaxCase::tryFrom($invoice->override_case);
                $d = $override === null ? $this->tax->decide($context) : $this->tax->chosen($override, $context);
                $decisions[$line->id] = $d;
                $lines[] = ['decision' => $d, 'net_minor' => $line->net_minor];
                $byClass[$line->rate_class][$line->id] = $line->net_minor;
                $classDecision[$line->rate_class] = $d;
                $shown[] = [...$line->printed(), 'rate_class' => $line->rate_class, 'tax_case' => $d->case->value, ...($line->discount_ppm === 0 ? [] : ['discount_ppm' => $line->discount_ppm])];
                $notices = array_values(array_unique([...$notices, ...TaxEngine::notices($d, $company['tax']['country_code'], $company['tax']['tax_status'])]));
                // An e-invoice with reverse charge names the recipient by the VAT ID (BR-AE-02).
                if (in_array($d->case, [TaxCase::BaExportService, TaxCase::BaNotRegistered], true) && in_array($company['einvoice_format'], ['zugferd', 'xrechnung_cii', 'xrechnung_ubl'], true) && $company['tax']['tax_status'] !== 'private' && TaxEngine::inEu($company['tax']['country_code']) && ($company['tax']['vat_id'] ?? '') === '') {
                    $problems[] = 'tax_vat_id_missing';
                }
                if ($d->case === TaxCase::EuB2bReverseCharge && $seller['vat_id'] === '') {
                    $problems[] = 'seller_vat_id';
                }
            }
        } catch (TaxReviewRequired $e) {
            return ['problems' => [...$problems, 'tax_'.$e->reason], 'totals' => null, 'notices' => [], 'decisions' => [], 'locale' => $locale, 'seen' => null, 'warnings' => $warnings, 'shares' => [], 'advances' => [], 'rest' => null];
        }
        if ($lines === []) {
            $problems[] = 'no_lines';
        }
        // Only where the recipient owes the tax, with the number this document names. It says it and never stops one (S-1799).
        if ($invoice->isDraft() && array_any($decisions, fn (TaxDecision $d): bool => $d->category === 'AE')) {
            $hint = $this->companies->vatIdHint($company['id'], (string) $company['tax']['vat_id'], $company['tax']['country_code'], $date);
            if ($hint !== null) {
                $warnings[] = "vat_id_{$hint}";
            }
        }
        // In the VAT system since: the document must not say that the company is not (S-1787).
        if ($this->vat->on() === 'registered') {
            $notices = array_map(fn (string $n): string => $n === 'invoices:legal_notice.ba_not_registered' ? 'invoices:legal_notice.ba_not_registered_then' : $n, $notices);
        }
        if ($notices !== [] && ! $this->seller->textsConfirmed()) {
            $problems[] = 'texts_not_confirmed';
        }

        // The discount on the whole invoice, split as on the quote, then on the lines of each class (GS-08).
        $shares = [];
        if ($invoice->discount_ppm > 0) {
            foreach (Amount::discountParts(array_map(array_sum(...), $byClass), $invoice->discount_ppm) as $class => $share) {
                $lines[] = ['decision' => $classDecision[$class], 'net_minor' => -$share, 'discount' => true];
                $shares += Amount::split($share, $byClass[$class]);
            }
        }
        $totals = TaxTotals::of($lines);
        // Up to 250 EUR with tax any form will do (§ 33 UStDV).
        if ($invoice->currency === 'EUR' && $totals->grossMinor() <= 25_000) {
            $warnings = array_values(array_diff($warnings, ['einvoice_de']));
        }
        if ($totals->grossMinor() < 0) {
            $problems[] = 'negative_total';
        }
        $advances = $this->advances->of($invoice);
        [$rest, $wrong] = $advances === [] ? [null, []] : Advances::rest($totals, $advances);
        array_push($problems, ...$wrong);
        if ($totals->taxMinor !== 0 && $invoice->currency !== TaxEngine::taxCurrency($seller['country'])) {
            $problems[] = 'tax_currency';
        }
        if ($invoice->service_to->toDateString() > now($this->tenant->current()->timezone)->toDateString()) {
            if ($invoice->billed_in_advance) {
                $warnings[] = 'billed_in_advance';
                // Tax of a status that does not count yet is not shown before its day (S-1787).
                if ($invoice->isDraft() && $this->vat->on() !== $this->vat->on($date)) {
                    $problems[] = 'vat_status_early';
                }
            } else {
                $problems[] = 'future_service';
            }
        }

        // Everything the person looks at before issuing, so a change of any of it is noticed (BL-035).
        $seen = hash('sha256', CanonicalJson::encode([
            'lines' => $shown, 'groups' => $totals->groups, 'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'notices' => $notices,
            'buyer' => $company, 'seller' => $seller, 'locale' => $locale, 'currency' => $invoice->currency,
            ...($invoice->discount_ppm === 0 ? [] : ['discount_ppm' => $invoice->discount_ppm]),
            'service_from' => $invoice->service_from->toDateString(), 'service_to' => $date, 'override' => [$invoice->override_case, $invoice->override_reason],
            'project' => $invoice->project_id === null ? null : $this->project($invoice), 'design' => $this->design($invoice),
            // Only when converted, so the hash of every other draft stays as it was.
            ...(self::exchangeOf($invoice) === null ? [] : ['exchange' => self::exchangeOf($invoice)]),
            ...self::references($invoice),
            ...($invoice->bank_charges === null ? [] : ['bank_charges' => $invoice->bank_charges]),
            ...($invoice->payment_days === null ? [] : ['payment_days' => $invoice->payment_days]),
            ...($invoice->fiscal_reference === null ? [] : ['fiscal_reference' => $invoice->fiscal_reference]),
            ...$this->ownFields($invoice, $locale),
            ...($this->seller->payment() === [] ? [] : ['payment' => $this->seller->payment()]),
            ...($invoice->advance ? ['advance' => true] : []),
            ...($advances === [] ? [] : ['advances' => $advances]),
        ]));

        return ['problems' => array_values(array_unique($problems)), 'totals' => $totals, 'notices' => $notices, 'decisions' => $decisions, 'locale' => $locale, 'seen' => $seen, 'warnings' => $warnings, 'shares' => $shares, 'advances' => $advances, 'rest' => $rest];
    }

    /**
     * What was issued in this calendar year, in KM minor units, and whether every document could
     * be counted. Cancellations and credit notes are negative; one that corrects an invoice of an
     * earlier year does not lower this year. A document is converted at the rate of the day of its
     * invoice.
     *
     * @return array{0: int, 1: bool}
     */
    private function turnoverInBam(): array
    {
        $year = substr(now($this->tenant->current()->timezone)->toDateString(), 0, 4);
        $issued = Invoice::query()->whereNotNull('number')->whereDate('issue_date', '>=', "{$year}-01-01")->whereDate('issue_date', '<=', "{$year}-12-31")
            ->get(['id', 'currency', 'gross_minor', 'issue_date', 'cancels_id', 'credits_id'])->keyBy('id');
        $sum = BigRational::zero();
        $complete = true;
        $rates = [];
        foreach ($issued as $document) {
            $invoice = $document;
            while (($corrected = $invoice->cancels_id ?? $invoice->credits_id) !== null) {
                $invoice = $issued->get($corrected);
                if ($invoice === null) {
                    continue 2;
                }
            }
            $date = (string) $invoice->issue_date?->toDateString();
            $rate = $rates["{$document->currency} {$date}"] ??= $this->rateToBam($document->currency, $date);
            if ($rate === null) {
                $complete = false;

                continue;
            }
            $sum = $sum->plus(self::inBam($rate, (int) $document->gross_minor, $document->currency));
        }

        return [$sum->toScale(0, RoundingMode::HalfUp)->toInt(), $complete];
    }

    /** Minor units of a currency as KM minor units, unrounded. */
    private static function inBam(BigRational $rate, int $minor, string $currency): BigRational
    {
        return $rate->multipliedBy($minor)->multipliedBy(100)->dividedBy(10 ** Currency::of($currency)->getDefaultFractionDigits());
    }

    /** The rate to KM of a day, through the euro where there is none to KM; none is guessed. */
    private function rateToBam(string $currency, string $date): ?BigRational
    {
        $direct = $this->exchange->quote($currency, 'BAM', $date);
        if ($direct !== null) {
            return $direct['rate'];
        }
        $euro = $this->exchange->quote($currency, 'EUR', $date);
        $peg = $this->exchange->quote('EUR', 'BAM', $date);

        return $euro === null || $peg === null ? null : $euro['rate']->multipliedBy($peg['rate']);
    }

    /**
     * What may be right but should be looked at before issuing (BL-031); never a block.
     *
     * @param  array<string, mixed>|null  $company
     * @return list<string>
     */
    private function warnings(Invoice $invoice, ?array $company): array
    {
        if (! $invoice->isDraft()) {
            return [];
        }
        $warnings = [];
        $tax = is_array($company['tax'] ?? null) ? $company['tax'] : null;
        $address = is_array($company['address'] ?? null) ? $company['address'] : null;
        if ($tax !== null && $address !== null && $tax['country_code'] !== $address['country_code']) {
            $warnings[] = 'tax_country_differs';
        }
        $seller = $this->seller->data($invoice->service_to->toDateString());
        // Between businesses in Germany an e-invoice is the rule. There are exceptions the program does not know, so it says it and never stops (S-1803).
        if ($seller['country'] === 'DE' && $seller['vat_status'] !== 'small_business' && $company !== null && $tax !== null && $tax['country_code'] === 'DE' && $tax['tax_status'] !== 'private'
            && ($company['einvoice_format'] === 'pdf' || $this->companies->invoiceChannel($invoice->company_id) === 'paper')) {
            $warnings[] = 'einvoice_de';
        }
        if ($seller['country'] === 'BA' && $seller['vat_status'] === 'not_registered' && $this->vat->on() === 'not_registered') {
            [$turnover, $complete] = $this->turnoverInBam();
            // This draft on top of it, at the rate of today.
            $rate = $this->rateToBam($invoice->currency, now($this->tenant->current()->timezone)->toDateString());
            $with = $turnover + ($rate === null ? 0 : self::inBam($rate, (int) $invoice->net_minor, $invoice->currency)->toScale(0, RoundingMode::HalfUp)->toInt());
            if ($with >= self::BA_VAT_THRESHOLD_MINOR) {
                $warnings[] = 'vat_threshold_crossed';
            } elseif ($turnover >= self::BA_TURNOVER_WARNING_MINOR) {
                $warnings[] = 'vat_threshold';
            } elseif (! $complete || $rate === null) {
                $warnings[] = 'vat_threshold_incomplete';
            }
        }
        // A correction of held time that came after the draft is not on it.
        $held = InvoiceTime::query()->where('invoice_id', $invoice->id)->pluck('time_entry_id')->all();
        if ($invoice->project_id !== null && $held !== []) {
            foreach ($this->time->between($invoice->project_id, $invoice->service_from->toDateString(), $invoice->service_to->toDateString()) as $row) {
                if ($row['correction'] && in_array($row['corrects'], $held, true) && ! in_array($row['id'], $held, true)) {
                    $warnings[] = 'time_corrected';
                    break;
                }
            }
        }
        // Hours corrected after their invoice, which then got a credit note: the same may be given back twice.
        $corrected = $held === [] || $invoice->project_id === null ? [] : array_filter(array_column(array_filter($this->time->between($invoice->project_id, $invoice->service_from->toDateString(), $invoice->service_to->toDateString()), fn (array $r): bool => $r['correction'] && in_array($r['id'], $held, true)), 'corrects'));
        if ($corrected !== [] && InvoiceTime::query()->whereIn('active_key', $corrected)->whereIn('invoice_id', Invoice::query()->where('status', 'finalized')->where('credited_minor', '!=', 0)->select('id'))->exists()) {
            $warnings[] = 'correction_credited';
        }
        // Time of several contracts, or partly of none: a person says which one the invoice names (S-1824).
        if ($invoice->contract_number === null && $held !== [] && count($contracts = $this->contractsOf($invoice)) > 1 && array_filter($contracts) !== []) {
            $warnings[] = 'contracts_several';
        }
        // The tax follows the day of the service, so the period should hold the expenses.
        if (InvoiceExpense::query()->where('invoice_id', $invoice->id)->whereDate('spent_on', '>', $invoice->service_to->toDateString())->exists()) {
            $warnings[] = 'expense_after_period';
        }
        // A copy bills the same work again while its original stands (QA-67 review); hours
        // of time lines copied before S-1857 are rounded to four decimals and can move a line by a cent.
        $source = $invoice->copied_from_id === null ? null : Invoice::query()->find($invoice->copied_from_id);
        if ($source !== null && $invoice->replaces_id === null && $source->status === 'finalized') {
            $warnings[] = 'copy_of_issued';
        }
        if ($source !== null && $source->net_minor !== $invoice->net_minor && self::roundsTime($source, $invoice)) {
            $warnings[] = 'copy_rounded';
        }
        // Paid before and not taken off: the customer would pay it twice (S-1823).
        array_push($warnings, ...array_unique(array_column($this->advances->left($invoice), 'warning')));
        // The own payment code chosen but no picture to print: the invoice would go out without (S-1745).
        $design = $invoice->kind === 'invoice' ? $this->seller->design() : [];
        if (($design['payment_qr'] ?? null) === 'own' && PaymentQr::own($design['payment_qr_file'] ?? null) === null) {
            $warnings[] = 'payment_qr_missing';
        }

        return $warnings;
    }

    /**
     * Issues without a preview anyone saw. Only for internal callers that never
     * show one (seeds, tests); every person issues through finalize() with the
     * hash of what they saw.
     */
    public function finalizeUnseen(Invoice $invoice, User $actor): Invoice
    {
        // Read in the tenant first, as finalize() does.
        return DB::transaction(fn (): Invoice => $this->finalize($invoice, $actor, (string) $this->preview($this->locked($invoice->id))['seen']));
    }

    /**
     * A draft as the document it would become, for the preview: nothing is stored and no
     * number is used. The number reads "Draft" in the language of the document.
     *
     * @return array<array-key, mixed>
     */
    public function draftContent(Invoice $invoice): array
    {
        $content = $this->unissued($invoice);
        // Nothing to pay on a draft, and a line that says so in the document itself, besides the mark.
        unset($content['payment']);
        $words = $this->pdf->labels(['invoices:draft.'], is_string($content['locale'] ?? null) ? $content['locale'] : $invoice->locale);
        $content['notices'] = [...(is_array($content['notices'] ?? null) ? $content['notices'] : []), $words['invoices:draft.notice'] ?? 'Draft, not a valid invoice'];

        return $content;
    }

    /**
     * A draft as it would be sealed today, with the word of a draft where its number will be.
     *
     * @return array<array-key, mixed>
     */
    private function unissued(Invoice $invoice): array
    {
        $preview = $this->preview($invoice);
        if ($preview['totals'] === null) {
            throw ValidationException::withMessages(['invoice' => array_map(fn (string $p): string => __("invoices:problem.{$p}"), $preview['problems'])]);
        }
        // As at issue, the language follows the customer; only on a copy, so nothing of it can be saved.
        $invoice = clone $invoice;
        $invoice->setAttribute('locale', $preview['locale']);
        $today = now($this->tenant->current()->timezone)->toDateString();
        $company = $this->companies->billing($invoice->company_id, $invoice->service_to->toDateString());
        $due = self::dueDay($invoice, $company, $today);
        // Words outside the prefixes that are sealed into an invoice.
        $words = $this->pdf->labels(['invoices:draft.'], $invoice->locale);

        return $this->issuedContent($invoice, $preview, $words['invoices:draft.mark'] ?? 'Draft', $today, $due, $company);
    }

    /** @param array<string, mixed>|null $company */
    private static function termDays(Invoice $invoice, ?array $company): int
    {
        $client = $company['payment_days'] ?? null;

        return $invoice->payment_days ?? (is_int($client) ? $client : 0);
    }

    /**
     * Calendar days from the day of issue, which is a date in the time zone of the company; a weekend does not move it.
     *
     * @param  array<string, mixed>|null  $company
     */
    private static function dueDay(Invoice $invoice, ?array $company, string $today): string
    {
        return CarbonImmutable::parse($today, 'UTC')->addDays(self::termDays($invoice, $company))->toDateString();
    }

    /** @param string $seen the hash of what the person saw (preview); anything else is not issued */
    public function finalize(Invoice $invoice, User $actor, string $seen): Invoice
    {
        // Before the locks: a service that is slow to answer must not hold back every other invoice.
        return $this->issue($invoice, $actor, $seen, $this->officially($invoice, $seen));
    }

    /** @param 'passed'|'missing'|null $official what officially() said of exactly this */
    private function issue(Invoice $invoice, User $actor, string $seen, ?string $official): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor, $seen, $official): Invoice {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            // Held until the document says what it takes off.
            Invoice::query()->where('taken_off_by_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $preview = $this->preview($locked);
            $look = [];
            // The fiscal receipt is often printed at the very end, so its number does not keep anybody from asking (S-1891).
            if ($preview['totals'] !== null && array_diff($preview['problems'], ['fiscal_number_missing']) === [] && hash_equals((string) $preview['seen'], $seen)) {
                $look = $this->lookAtIssue($locked, $preview['totals']);
            }
            if ($preview['problems'] !== [] || $preview['totals'] === null) {
                throw ValidationException::withMessages(['invoice' => array_map(fn (string $p): string => __("invoices:problem.{$p}"), $preview['problems'])]);
            }
            if (! hash_equals((string) $preview['seen'], $seen)) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.changed')]);
            }
            // Nobody was asked, because the draft was another one a moment ago.
            if ($official === null && $this->official->on() && $this->formatOf($locked) !== 'pdf') {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.changed')]);
            }
            if ($locked->locale !== $preview['locale']) {
                $locked->update(['locale' => $preview['locale']]);
            }
            $locked->official_check = $official;
            // Issued documents wait for each other, so numbers and dates never cross.
            $taken = $this->number('invoice');
            $number = $taken['number'];
            $today = now($this->tenant->current()->timezone)->toDateString();
            $this->ensureYear($taken['series_period'], $today);
            $company = $this->companies->billing($locked->company_id, $locked->service_to->toDateString());
            $due = self::dueDay($locked, $company, $today);
            $content = $this->issuedContent($locked, $preview, $number, $today, $due, $company);
            $this->seal($locked, $content, $actor, $taken);
            $this->audit->record('invoices.finalized', $locked, ['number' => $number, 'gross_minor' => $locked->gross_minor, 'hash' => $locked->content_hash, ...($official === null ? [] : ['official_check' => $official]), ...$look], $actor);

            app(InvoiceAutomation::class)->raise('finalized', $locked, $actor->id);

            return $locked;
        }, 3);
    }

    /**
     * From the amount of the company on, somebody else says yes before an invoice gets its number (S-1891). What
     * counts is the whole service, also where something was paid before.
     *
     * @return array{look?: string}
     */
    private function lookAtIssue(Invoice $invoice, TaxTotals $totals): array
    {
        return ! $this->looks->on('invoices') ? [] : $this->looks->ensure(new Subject('invoices', $invoice, 'finalize', $this->markOf($invoice), $totals->grossMinor(), $invoice->currency, $this->lookName($invoice), "/invoices/{$invoice->id}", $this->authors($invoice)), $this->rate(...));
    }

    /**
     * The same for a cancellation and a credit note; the yes is for this reason and these lines only.
     *
     * @param  array{reason: string|null, lines?: array<int, string>, before?: string}  $details
     * @return array{look?: string}
     */
    private function lookAt(Invoice $invoice, string $action, int $grossMinor, array $details): array
    {
        if (! $this->looks->on('invoices')) {
            return [];
        }
        $details['reason'] = trim((string) $details['reason']);
        $mark = hash('sha256', CanonicalJson::encode([$action, $invoice->id, $invoice->content_hash, $invoice->credited_minor, $details]));

        return $this->looks->ensure(new Subject('invoices', $invoice, $action, $mark, abs($grossMinor), $invoice->currency, $this->lookName($invoice), "/invoices/{$invoice->id}", [], $details), $this->rate(...));
    }

    /**
     * What a second person looked at: all the preview shows, the texts and the day it is due. Left out are the number
     * of the fiscal receipt, which is printed after the yes, and the day of a down payment, which is always today: what
     * the taxes and both sides are on that day counts, or a yes would hold for another tax.
     */
    public function markOf(Invoice $invoice): string
    {
        $copy = clone $invoice;
        if ($copy->advance) {
            $copy->fill(['service_from' => $copy->getRawOriginal('service_from'), 'service_to' => $copy->getRawOriginal('service_to')]);
        }
        $copy->fiscal_reference = null;
        $seen = $this->preview($copy, $copy->advance ? $copy->service_to->toDateString() : null)['seen'];

        $parts = [$seen, $invoice->intro, $invoice->closing];
        if ($copy->advance) {
            $today = now($this->tenant->current()->timezone)->toDateString();
            $issued = $this->preview(clone $invoice);
            array_push($parts, $issued['totals']?->groups, $issued['notices'], $this->companies->billing($invoice->company_id, $today), $this->seller->data($today));
        }

        return hash('sha256', CanonicalJson::encode($parts));
    }

    /** @return list<string> who wrote the draft, or the plan it comes from, and everybody who changed it */
    public function authors(Invoice $invoice): array
    {
        $plan = $invoice->recurring_invoice_id === null ? null : RecurringInvoice::query()->find($invoice->recurring_invoice_id);

        return array_values(array_unique([
            ...$this->looks->authors('invoices', $invoice, ['invoices.downloaded', 'invoices.note_changed', 'invoices.fiscal_reference']),
            ...($plan === null ? [] : [$plan->created_by, ...$this->looks->authors('invoices', $plan, [])]),
        ]));
    }

    /** Whether a draft is issued only with the yes of somebody else. */
    public function needsLook(Invoice $invoice): bool
    {
        $totals = $invoice->isDraft() && $this->looks->on('invoices') ? $this->preview(clone $invoice)['totals'] : null;

        return $totals !== null && $this->looks->needs('invoices', $totals->grossMinor(), $invoice->currency, $this->rate(...));
    }

    /**
     * Asks for the yes to what would be done.
     *
     * @param  array{seen?: string, reason?: string|null, credits?: array<int, int>}  $with
     * @param  User|null  $actor  null for a repeated invoice
     */
    public function askLook(Invoice $invoice, string $action, array $with, ?User $actor): SecondLook
    {
        return $this->looks->ask('invoices', fn (): Invoice => $this->acting($invoice, $action, $with, $actor ?? new User), $actor, $this->rate(...));
    }

    public function decideLook(Invoice $invoice, string $id, bool $yes, ?string $reason, User $actor): SecondLook
    {
        // The service for e-invoices is asked before the invoice is held, as finalize() does.
        $seen = $yes && $invoice->isDraft() ? (string) $this->preview(clone $invoice)['seen'] : '';
        $official = $seen === '' ? null : $this->officially($invoice, $seen);

        return $this->looks->decide('invoices', $invoice, $id, $yes, $reason, $actor, ['name' => $this->lookName($invoice), 'url' => "/invoices/{$invoice->id}", 'authors' => $invoice->isDraft() ? $this->authors($invoice) : [], 'rate' => $this->rate(...)],
            function (SecondLook $look) use ($invoice, $actor, $seen, $official): Invoice {
                if ($look->action === 'finalize') {
                    return $this->issue($invoice, $actor, $seen, $official);
                }
                $details = $look->details ?? [];
                $credits = [];
                foreach (is_array($details['lines'] ?? null) ? $details['lines'] : [] as $position => $amount) {
                    $credits[(int) $position] = Money::of(is_string($amount) ? $amount : '0', $invoice->currency)->getMinorAmount()->toInt();
                }

                return $this->acting($invoice, $look->action, [
                    'reason' => is_string($details['reason'] ?? null) ? $details['reason'] : null,
                    'credits' => $credits,
                ], $actor);
            });
    }

    /** @param array{seen?: string, reason?: string|null, credits?: array<int, int>} $with */
    private function acting(Invoice $invoice, string $action, array $with, User $actor): Invoice
    {
        return match ($action) {
            'finalize' => $this->finalize($invoice, $actor, $with['seen'] ?? ''),
            'cancel' => $this->cancel($invoice, $actor, $with['reason'] ?? null),
            'credit' => $this->credit($invoice, $with['credits'] ?? [], $with['reason'] ?? '', $actor),
            default => abort(404),
        };
    }

    /** A draft has no number: the client says which one it is. */
    private function lookName(Invoice $invoice): string
    {
        return $invoice->number ?? ($this->companies->names([$invoice->company_id])[$invoice->company_id] ?? '');
    }

    private function rate(string $from, string $to): ?BigRational
    {
        return $this->exchange->on($from, $to, now($this->tenant->current()->timezone)->toDateString());
    }

    /**
     * What the official rules say of the e-invoice this draft would become (S-1838). What the person saw is what is
     * asked: anything changed until the issue is refused there by its hash. The number is the one of the draft.
     *
     * @return 'passed'|'missing'|null null when there is nothing to ask or nobody
     */
    private function officially(Invoice $invoice, string $seen): ?string
    {
        if (! $this->official->on()) {
            return null;
        }
        $draft = Invoice::query()->findOrFail($invoice->id);
        $preview = $draft->isDraft() ? $this->preview($draft) : null;
        // The issue says what is wrong with it.
        if ($preview === null || $preview['problems'] !== [] || $preview['totals'] === null || ! hash_equals((string) $preview['seen'], $seen) || $this->formatOf($draft) === 'pdf') {
            return null;
        }
        $result = $this->official->check($this->einvoice->write($this->unissued($draft)));
        if ($result['state'] === 'failed') {
            throw ValidationException::withMessages(['invoice' => array_map(self::officialText(...), $result['errors'])]);
        }

        return $result['state'] === 'passed' ? 'passed' : 'missing';
    }

    /**
     * Every check of a draft as an e-invoice, and which of them were made (S-1838). A plain PDF has none.
     *
     * @return array{steps: list<array{step: 'schema'|'rules'|'official', state: string}>, problems: list<array{code: string, field: string, text: string, stops: bool}>}
     */
    public function check(Invoice $invoice): array
    {
        if ($this->formatOf($invoice) === 'pdf') {
            return ['steps' => [], 'problems' => []];
        }
        $preview = $this->preview($invoice);
        $problems = $this->problems($invoice, $preview);
        $stops = array_any($problems, fn (array $p): bool => $p['stops']);
        $schema = match (true) {
            array_any($problems, fn (array $p): bool => str_starts_with($p['code'], 'XSD-')) => 'failed',
            $preview['problems'] !== [] => 'not_run',
            default => 'passed',
        };
        // What breaks the own rules does not leave the server.
        $official = $stops ? ['state' => 'not_run', 'errors' => [], 'hints' => []] : $this->official->check($this->official->on() ? $this->einvoice->write($this->unissued($invoice)) : '');

        return [
            'steps' => [['step' => 'schema', 'state' => $schema], ['step' => 'rules', 'state' => $stops ? 'failed' : 'passed'], ['step' => 'official', 'state' => $official['state']]],
            'problems' => [...$problems, ...self::officialProblems($official['errors'], true), ...self::officialProblems($official['hints'], false)],
        ];
    }

    /**
     * @param  list<array{code: string, text: string}>  $messages
     * @return list<array{code: string, field: string, text: string, stops: bool}>
     */
    private static function officialProblems(array $messages, bool $stop): array
    {
        return array_map(fn (array $m): array => ['code' => $m['code'], 'field' => '', 'text' => self::officialText($m), 'stops' => $stop], $messages);
    }

    /** @param array{code: string, text: string} $message */
    private static function officialText(array $message): string
    {
        return $message['code'] === '' ? ($message['text'] === '' ? __('invoices:official.refused') : $message['text']) : __('invoices:official.error', $message);
    }

    /** The form in which the customer gets this invoice. */
    public function formatOf(Invoice $invoice): string
    {
        return $this->companies->billing($invoice->company_id, $invoice->service_to->toDateString())['einvoice_format'] ?? 'pdf';
    }

    /**
     * What an issued invoice says: one place for the sealed document and for the preview of a
     * draft, so the two can not drift apart. The number and dates are those of the issue, or
     * placeholders in a preview.
     *
     * @param  array{problems: list<string>, totals: TaxTotals|null, notices: list<string>, decisions: array<string, TaxDecision>, locale: string, seen: string|null, warnings: list<string>, shares: array<string, int>, advances: list<Advance>, rest: Rest|null}  $preview
     * @param  array<string, mixed>|null  $company
     * @return array<array-key, mixed>
     */
    private function issuedContent(Invoice $locked, array $preview, string $number, string $today, string $due, ?array $company): array
    {
        $totals = $preview['totals'] ?? throw new \LogicException('A document needs its totals.');

        $lines = [];
        foreach ($locked->lines()->get() as $line) {
            $d = $preview['decisions'][$line->id];
            $lines[] = [
                ...$line->printed(), 'tax_case' => $d->case->value, 'category' => $d->category, 'rate_ppm' => $d->ratePpm, 'rule' => $d->ruleRef,
                // Only with a discount, so other documents stay as they were: what the line lost, and its part of the discount on the whole.
                ...($line->discount_ppm === 0 ? [] : ['discount_ppm' => $line->discount_ppm, 'allowance_minor' => Amount::line((string) $line->quantity, (string) $line->unit_price, $locked->currency) - $line->net_minor]),
                ...(($preview['shares'][$line->id] ?? 0) === 0 ? [] : ['discount_share_minor' => $preview['shares'][$line->id]]),
            ];
        }
        $seller = $this->seller->data($locked->service_to->toDateString());
        $notices = $this->noticesOf($preview['notices'], $seller['country'], $locked->locale)
            ?? throw ValidationException::withMessages(['invoice' => __('invoices:problem.language')]);

        return $this->localDetails([
            'kind' => 'invoice', 'number' => $number, 'issue_date' => $today, 'due_date' => $due, 'service_from' => $locked->service_from->toDateString(), 'service_to' => $locked->service_to->toDateString(),
            'currency' => $locked->currency, 'locale' => $locked->locale, 'seller' => $seller, 'buyer' => $company, 'lines' => $lines, 'groups' => $totals->groups,
            'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'gross_minor' => $totals->grossMinor(),
            ...($locked->advance ? ['advance' => true] : []),
            // With down payments the amounts of the invoice are what is left; the whole and what was paid before stand beside them (S-1823).
            ...($preview['rest'] === null ? [] : [
                ...$preview['rest'], 'before_advances' => ['groups' => $totals->groups, 'net_minor' => $totals->netMinor, 'tax_minor' => $totals->taxMinor, 'gross_minor' => $totals->grossMinor()],
                'advances' => array_map(fn (array $a): array => Arr::except($a, ['id', 'open_minor']), $preview['advances']),
            ]),
            ...($locked->discount_ppm === 0 ? [] : ['discount_ppm' => $locked->discount_ppm, 'discount_minor' => $discount = array_sum(array_column($totals->groups, 'discount_minor')), 'subtotal_minor' => $totals->netMinor + $discount]),
            'override' => $locked->override_case === null ? null : ['case' => $locked->override_case, 'reason' => $locked->override_reason, 'by' => $locked->override_by, 'original' => $this->originalCases($locked)],
            'labels' => $this->seller->labels($this->pdf, $locked->locale), 'format' => $this->pdf->format($locked->locale)->locale,
            'notices' => $notices,
            // Entered before the issue, so the sealed document can name it.
            ...($locked->fiscal_reference === null ? [] : ['fiscal_reference' => $locked->fiscal_reference]),
            // The approved service report version it bills, named on the document and in the e-invoice (BT-122).
            ...($locked->service_report_id === null ? [] : ['service_report' => $this->reports->reference($locked->service_report_id)]),
            // The look as chosen at issue, so a later choice leaves the document as issued (BL-067).
            'design' => $this->design($locked),
            // The project it bills, on the document and in the e-invoice (BT-11, BL-066).
            ...($locked->project_id === null ? [] : ['project' => $this->project($locked)]),
            // Purchase order and ship to, and how to pay with the terms (PRD-US-03).
            ...self::references($locked),
            // Who bears the costs of the bank transfer, said beside how to pay (S-1707).
            ...($locked->bank_charges === null ? [] : ['bank_charges' => $locked->bank_charges]),
            // The own fields filled in, with their names and whether they print (BL-068).
            ...$this->ownFields($locked, $locked->locale),
            ...($this->seller->payment() === [] ? [] : ['payment' => [...$this->seller->payment(), 'days' => self::termDays($locked, $company)]]),
            // The rate the prices were converted with, printed as "1 EUR = 1.95583 BAM".
            ...(self::exchangeOf($locked) === null ? [] : ['exchange' => self::exchangeOf($locked)]),
            // A correction names the invoice it replaces (QA-67).
            ...(($replaced = $locked->replaces_id === null ? null : Invoice::query()->find($locked->replaces_id)) === null ? [] : ['replaces' => $replaced->number, 'replaces_date' => $replaced->issue_date?->toDateString()]),
        ]);
    }

    /**
     * What a document of a seller in Bosnia and Herzegovina also says: where it was issued, and for
     * one in euros what is to pay in KM at the rate of the currency board, for the books.
     *
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    private function localDetails(array $content): array
    {
        $seller = is_array($content['seller'] ?? null) ? $content['seller'] : [];
        unset($content['place_of_issue'], $content['counter']);
        if (($seller['country'] ?? null) !== 'BA') {
            return $content;
        }
        $locale = is_string($content['locale'] ?? null) ? $content['locale'] : 'bs';
        $content['labels'] = (is_array($content['labels'] ?? null) ? $content['labels'] : []) + $this->seller->labels($this->pdf, $locale);
        if (is_string($seller['city'] ?? null) && $seller['city'] !== '') {
            $content['place_of_issue'] = $seller['city'];
        }
        // The fixed rate of the currency board, whatever the day.
        $rate = ($content['currency'] ?? null) === 'EUR' ? ($this->exchange->quote('EUR', 'BAM', now()->toDateString())['rate'] ?? null) : null;
        if ($rate !== null) {
            // Both currencies have two decimals: the minor units convert as the amount does.
            $content['counter'] = ['currency' => 'BAM', 'date' => $content['issue_date'] ?? null, 'gross_minor' => BigRational::of($this->int($content, 'gross_minor'))->multipliedBy($rate)->toScale(0, RoundingMode::HalfUp)->toInt(), 'rate' => (string) $rate->toScale(5, RoundingMode::HalfUp)];
        }

        return $content;
    }

    /**
     * A document of its own that takes the whole invoice back.
     *
     * @param  string|null  $reason  required to take a credit note back (BL-036)
     */
    public function cancel(Invoice $invoice, User $actor, ?string $reason = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor, $reason): Invoice {
            $locked = $this->locked($invoice->id);
            if ($locked->kind === 'credit_note' && $locked->status === 'finalized') {
                return $this->takeBack($locked, $actor, $reason);
            }
            if ($locked->kind !== 'invoice' || $locked->status !== 'finalized') {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.not_cancellable')]);
            }
            $final = $this->takenOffBy($locked);
            if ($locked->credited_minor !== 0) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.credited')]);
            }
            if ($locked->paid_minor !== 0) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.paid')]);
            }
            $content = $locked->content();
            $look = $this->lookAt($locked, 'cancel', is_array($content['before_advances'] ?? null) ? $this->int($content['before_advances'], 'gross_minor') : (int) $locked->gross_minor, ['reason' => $reason]);
            $taken = $this->number('cancellation');
            $number = $taken['number'];
            $today = now($this->tenant->current()->timezone)->toDateString();
            $this->ensureYear($taken['series_period'], $today);
            $negate = fn (array $rows): array => array_map(fn (mixed $row): array => array_map(fn (mixed $v): mixed => $v, $this->negated(is_array($row) ? $row : [])), $rows);

            $cancellation = Invoice::query()->create([
                'kind' => 'cancellation', 'status' => 'draft', 'company_id' => $locked->company_id, 'project_id' => $locked->project_id, 'cancels_id' => $locked->id,
                'service_from' => $locked->service_from, 'service_to' => $locked->service_to, 'currency' => $locked->currency, 'locale' => $locked->locale,
            ]);
            $this->seal($cancellation, [
                ...self::withoutTexts($content), 'kind' => 'cancellation', 'number' => $number, 'cancels' => $locked->number, 'cancels_date' => $locked->issue_date?->toDateString(), 'issue_date' => $today, 'due_date' => $today,
                'lines' => $negate(is_array($content['lines'] ?? null) ? $content['lines'] : []), 'groups' => $negate(is_array($content['groups'] ?? null) ? $content['groups'] : []),
                'net_minor' => -$locked->net_minor, 'tax_minor' => -$locked->tax_minor, 'gross_minor' => -$locked->gross_minor,
                ...(isset($content['discount_minor']) ? ['discount_minor' => -$this->int($content, 'discount_minor'), 'subtotal_minor' => -$this->int($content, 'subtotal_minor')] : []),
                ...(is_array($content['before_advances'] ?? null) ? ['before_advances' => $this->negated($content['before_advances']), 'advances' => $negate($this->rows($content['advances'] ?? null))] : []),
            ], $actor, $taken);
            // The time and the service report version can be billed again; which invoice billed them first stays visible.
            $locked->update(['status' => 'cancelled', 'report_active_key' => null, 'taken_off_by_id' => null]);
            $this->release($locked);
            if ($final !== null) {
                $this->total($final);
            }
            InvoiceTime::query()->where('invoice_id', $locked->id)->update(['active_key' => null]);
            InvoiceExpense::query()->where('invoice_id', $locked->id)->update(['active_key' => null]);
            $this->audit->record('invoices.cancelled', $locked, ['number' => $locked->number, 'cancellation' => $number, 'hash' => $cancellation->content_hash, ...$look], $actor);
            app(InvoiceAutomation::class)->raise('cancelled', $locked, $actor->id, $number);

            return $cancellation;
        }, 3);
    }

    /**
     * A wrong credit note is taken back by a document of its own with the amounts turned,
     * never deleted (BL-036); the invoice is open again by what the note gave back.
     */
    private function takeBack(Invoice $note, User $actor, ?string $reason): Invoice
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('invoices:errors.take_back_reason')]);
        }
        $invoice = $this->locked((string) $note->credits_id);
        $final = $this->takenOffBy($invoice);
        $content = $note->content();
        $look = $this->lookAt($note, 'cancel', (int) $note->gross_minor, ['reason' => $reason]);
        $taken = $this->number('cancellation');
        $number = $taken['number'];
        $today = now($this->tenant->current()->timezone)->toDateString();
        $this->ensureYear($taken['series_period'], $today);
        $negate = fn (array $rows): array => array_map(fn (mixed $row): array => $this->negated(is_array($row) ? $row : []), $rows);

        $cancellation = Invoice::query()->create([
            'kind' => 'cancellation', 'status' => 'draft', 'company_id' => $note->company_id, 'project_id' => $note->project_id, 'cancels_id' => $note->id,
            'service_from' => $note->service_from, 'service_to' => $note->service_to, 'currency' => $note->currency, 'locale' => $note->locale,
        ]);
        $this->seal($cancellation, [
            ...self::withoutTexts($content), 'kind' => 'cancellation', 'number' => $number, 'cancels' => $note->number, 'cancels_date' => $note->issue_date?->toDateString(), 'issue_date' => $today, 'due_date' => $today,
            // Named as what it is: the cancellation of a credit note to an invoice, with its own reason and its own words.
            'cancels_kind' => 'credit_note', 'invoice' => $invoice->number, 'reason' => $reason,
            'labels' => $this->seller->labels($this->pdf, $note->locale),
            'lines' => $negate(is_array($content['lines'] ?? null) ? $content['lines'] : []), 'groups' => $negate(is_array($content['groups'] ?? null) ? $content['groups'] : []),
            'net_minor' => -$note->net_minor, 'tax_minor' => -$note->tax_minor, 'gross_minor' => -$note->gross_minor,
        ], $actor, $taken);
        $note->update(['status' => 'cancelled']);
        $invoice->update(['credited_minor' => $invoice->credited_minor - $note->gross_minor]);
        if ($final !== null) {
            $this->total($final);
        }
        $this->audit->record('invoices.credit_note_cancelled', $note, ['number' => $note->number, 'invoice' => $invoice->number, 'cancellation' => $number, 'gross_minor' => -$note->gross_minor, 'reason' => $reason, 'hash' => $cancellation->content_hash, ...$look], $actor);

        return $cancellation;
    }

    /** Choose another tax case for a draft, or (null) go back to the rules. */
    public function override(Invoice $invoice, ?TaxCase $case, string $reason, User $actor): void
    {
        DB::transaction(function () use ($invoice, $case, $reason, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            if ($case !== null && ! in_array($case, TaxEngine::choices($this->seller->data()['country']), true)) {
                throw ValidationException::withMessages(['case' => __('invoices:errors.case')]);
            }
            $original = $this->originalCases($locked);
            // The values before and after, so the audit shows what was corrected (BL-035).
            $from = ['case' => $locked->override_case, 'reason' => $locked->override_reason];
            $locked->update(['override_case' => $case?->value, 'override_reason' => $case === null ? null : $reason, 'override_by' => $case === null ? null : $actor->id]);
            $to = ['case' => $locked->override_case, 'reason' => $locked->override_reason];
            $this->audit->record('invoices.tax_overridden', $locked, ['case' => $case?->value, 'original' => $original, 'reason' => $reason, 'from' => $from, 'to' => $to], $actor);
        }, 3);
    }

    /**
     * Give back part of an issued invoice, with the tax of its lines.
     *
     * @param  array<int, int>  $credits  line position => net minor units to give back
     */
    public function credit(Invoice $invoice, array $credits, string $reason, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $credits, $reason, $actor): Invoice {
            $locked = $this->locked($invoice->id);
            if ($locked->kind !== 'invoice' || $locked->status !== 'finalized') {
                throw ValidationException::withMessages(['lines' => __('invoices:errors.not_cancellable')]);
            }
            $final = $this->takenOffBy($locked, 'lines');
            $content = $locked->content();
            $asked = $credits;
            ksort($asked);
            $given = [];
            $done = [];
            // A credit note that was taken back gives nothing back (BL-036).
            foreach (Invoice::query()->where('credits_id', $locked->id)->where('status', 'finalized')->get() as $earlier) {
                $note = $earlier->content();
                foreach ($this->rows($note['lines'] ?? null) as $row) {
                    $given[$this->int($row, 'position')] = ($given[$this->int($row, 'position')] ?? 0) - $this->int($row, 'net_minor');
                }
                foreach ($this->rows($note['groups'] ?? null) as $group) {
                    $key = $this->groupKey($group);
                    $done[$key]['net'] = ($done[$key]['net'] ?? 0) - $this->int($group, 'net_minor');
                    $done[$key]['tax'] = ($done[$key]['tax'] ?? 0) - $this->int($group, 'tax_minor');
                }
            }
            $lines = [];
            $now = [];
            foreach ($this->rows($content['lines'] ?? null) as $row) {
                $position = $this->int($row, 'position');
                $amount = $credits[$position] ?? 0;
                unset($credits[$position]);
                if ($amount === 0) {
                    continue;
                }
                $share = is_int($row['discount_share_minor'] ?? null) ? $row['discount_share_minor'] : 0;
                if ($amount < 0 || $amount > $this->int($row, 'net_minor') - $share - ($given[$position] ?? 0)) {
                    throw ValidationException::withMessages(["lines.{$position}" => __('invoices:errors.credit_amount')]);
                }
                $lines[] = [...Arr::except($row, ['discount_ppm', 'allowance_minor', 'discount_share_minor']), 'minutes' => null, 'quantity' => '-1.0000', 'unit' => 'flat', 'unit_price' => Amount::decimal($amount, $locked->currency), 'net_minor' => -$amount];
                $key = is_string($row['tax_case'] ?? null) ? $this->groupKey([...$row, 'case' => $row['tax_case']]) : '';
                $now[$key] = ($now[$key] ?? 0) + $amount;
            }
            if ($lines === [] || $credits !== []) {
                throw ValidationException::withMessages(['lines' => __('invoices:errors.credit_empty')]);
            }
            // Per tax group never more than the invoice holds (discount lines count), and the
            // tax of all notes together is rounded once, so the last note ends at zero.
            $groups = [];
            foreach ($this->rows($content['groups'] ?? null) as $group) {
                $key = $this->groupKey($group);
                $net = $now[$key] ?? 0;
                if ($net === 0) {
                    continue;
                }
                $total = ($done[$key]['net'] ?? 0) + $net;
                if ($total > $this->int($group, 'net_minor')) {
                    throw ValidationException::withMessages(['lines' => __('invoices:errors.credit_amount')]);
                }
                $tax = $total === $this->int($group, 'net_minor') ? $this->int($group, 'tax_minor') : Amount::share($total, $this->int($group, 'rate_ppm'));
                $given = -($tax - ($done[$key]['tax'] ?? 0));
                $groups[] = [...Arr::except($group, ['discount_minor']), 'net_minor' => -$net, 'tax_minor' => $given, ...self::parts($group, $given)];
            }
            $sumNet = array_sum(array_column($groups, 'net_minor'));
            $sumTax = array_sum(array_column($groups, 'tax_minor'));
            // Also when another group is negative: never more than the whole invoice.
            if ($locked->gross_minor + $locked->credited_minor + $sumNet + $sumTax < 0) {
                throw ValidationException::withMessages(['lines' => __('invoices:errors.credit_amount')]);
            }
            // With what was given back before: many small notes are not less than one large one.
            $look = $this->lookAt($locked, 'credit', $locked->credited_minor + $sumNet + $sumTax, [
                'reason' => $reason, 'lines' => array_map(fn (int $minor): string => Amount::decimal($minor, $locked->currency), $asked),
                ...($locked->credited_minor === 0 ? [] : ['before' => Amount::decimal(-$locked->credited_minor, $locked->currency)]),
            ]);
            $taken = $this->number('cancellation');
            $number = $taken['number'];
            $today = now($this->tenant->current()->timezone)->toDateString();
            $this->ensureYear($taken['series_period'], $today);
            $note = Invoice::query()->create([
                'kind' => 'credit_note', 'status' => 'draft', 'company_id' => $locked->company_id, 'project_id' => $locked->project_id, 'credits_id' => $locked->id,
                'service_from' => $locked->service_from, 'service_to' => $locked->service_to, 'currency' => $locked->currency, 'locale' => $locked->locale,
            ]);
            $this->seal($note, [
                // A credit note states what is given back; the discounts are already in it.
                ...Arr::except(self::withoutTexts($content), ['discount_ppm', 'discount_minor', 'subtotal_minor', 'before_advances', 'advances']), 'kind' => 'credit_note', 'number' => $number, 'cancels' => $locked->number, 'cancels_date' => $locked->issue_date?->toDateString(), 'issue_date' => $today, 'due_date' => $today, 'reason' => $reason,
                'lines' => $lines, 'groups' => $groups, 'net_minor' => $sumNet, 'tax_minor' => $sumTax, 'gross_minor' => $sumNet + $sumTax,
            ], $actor, $taken);
            $before = $locked->openMinor();
            $locked->update(['credited_minor' => $locked->credited_minor + $sumNet + $sumTax]);
            if ($final !== null) {
                if ($locked->gross_minor + $locked->credited_minor === 0) {
                    $locked->update(['taken_off_by_id' => null]);
                }
                $this->total($final);
            }
            $this->announcePaid($locked, $before);
            $this->audit->record('invoices.credited', $locked, ['number' => $locked->number, 'credit_note' => $number, 'gross_minor' => $sumNet + $sumTax, 'reason' => $reason, 'hash' => $note->content_hash, ...$look], $actor);

            return $note;
        }, 3);
    }

    /**
     * The jurisdictions of US sales tax with their share of a part given back.
     *
     * @param  array<array-key, mixed>  $group
     * @return array{parts?: list<array{name: string, level: string, rate_ppm: int, tax_minor: int}>}
     */
    private static function parts(array $group, int $tax): array
    {
        $parts = [];
        foreach (is_array($group['parts'] ?? null) ? $group['parts'] : [] as $part) {
            if (is_array($part) && is_string($part['name'] ?? null) && is_string($part['level'] ?? null) && is_int($part['rate_ppm'] ?? null)) {
                $parts[] = ['name' => $part['name'], 'level' => $part['level'], 'rate_ppm' => $part['rate_ppm']];
            }
        }

        return $parts === [] ? [] : ['parts' => TaxTotals::split($tax, $parts)];
    }

    /**
     * The prices of a draft were entered with the tax in them: takes it out, so
     * that the total is what was meant (PRD-US-02). Prices keep four decimals,
     * which can move a line with a large quantity by a cent.
     */
    public function taxOutOfPrices(Invoice $invoice, User $actor): void
    {
        DB::transaction(function () use ($invoice, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $decisions = $this->preview($locked)['decisions'];
            $changed = 0;
            foreach ($locked->lines()->get() as $line) {
                $ppm = isset($decisions[$line->id]) ? $decisions[$line->id]->ratePpm : 0;
                // Time, also copied time, and expenses come with net prices from the rates.
                if ($ppm === 0 || $line->minutes !== null || $line->billed_minutes !== null || $line->expense_id !== null) {
                    continue;
                }
                $price = BigRational::of($line->unit_price)->multipliedBy(1_000_000)->dividedBy(1_000_000 + $ppm)->toScale(4, RoundingMode::HalfUp);
                $line->update(['unit_price' => (string) $price, 'prior_price' => null, 'prior_currency' => null, 'net_minor' => self::lineNet((string) $line->quantity, (string) $price, $line->discount_ppm, $locked->currency)]);
                $changed++;
            }
            if ($changed === 0) {
                throw ValidationException::withMessages(['invoice' => __('invoices:errors.no_tax_in_prices')]);
            }
            $this->total($locked);
            $this->audit->record('invoices.tax_taken_out', $locked, ['lines' => $changed, 'net_minor' => $locked->net_minor], $actor);
        }, 3);
    }

    /**
     * What the customer wants to find on the document (PRD-US-03). The place the
     * goods or services go to decides the sales tax in the United States.
     *
     * @param  array{payment_days?: int|null, po_number?: string|null, contract_number?: string|null, ship_to?: array{line1: string, line2: string|null, postal_code: string|null, city: string, region: string|null, country_code: string}|null}  $changes  only what changes: a key left out stays
     */
    public function setReferences(Invoice $invoice, array $changes, User $actor): void
    {
        DB::transaction(function () use ($invoice, $changes, $actor): void {
            // Written under the lock: what is left out is never taken from a copy read before it.
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $changes = array_intersect_key($changes, ['po_number' => true, 'contract_number' => true, 'ship_to' => true, 'bank_charges' => true, 'payment_days' => true]);
            if ($changes === []) {
                return;
            }
            $locked->update($changes);
            $this->audit->record('invoices.references_changed', $locked, ['po_number' => $locked->po_number, 'contract_number' => $locked->contract_number, 'ship_to' => $locked->ship_to !== null, 'bank_charges' => $locked->bank_charges, 'payment_days' => $locked->payment_days], $actor);
        }, 3);
    }

    /**
     * Opening and closing text of a draft (GS-07). A text like the one of the
     * design is not stored, so it keeps following the design until issue.
     */
    public function setTexts(Invoice $invoice, ?string $intro, ?string $closing, User $actor): void
    {
        DB::transaction(function () use ($invoice, $intro, $closing, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $design = $this->seller->design();
            $own = fn (string $text, string $default): ?string => ($text = trim(str_replace("\r\n", "\n", $text))) === $default ? null : $text;
            $locked->update([
                ...($intro === null ? [] : ['intro' => $own($intro, $design['intro'] ?? '')]),
                ...($closing === null ? [] : ['closing' => $own($closing, $design['outro'] ?? '')]),
            ]);
            $this->audit->record('invoices.texts_changed', $locked, [], $actor);
        }, 3);
    }

    /** The look of a draft (S-1853); null for that of its customer. */
    public function setLook(Invoice $invoice, ?string $lookId, User $actor): void
    {
        DB::transaction(function () use ($invoice, $lookId, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $before = $locked->document_look_id;
            if ($before !== $lookId) {
                $locked->update(['document_look_id' => $lookId]);
                $this->audit->record('invoices.look_changed', $locked, ['from' => $before, 'to' => $lookId], $actor);
            }
        }, 3);
    }

    /** The note for the team: never printed or sealed, so it may also change after issue (GS-07). */
    public function setInternalNote(Invoice $invoice, ?string $note, User $actor): void
    {
        DB::transaction(function () use ($invoice, $note, $actor): void {
            $locked = $this->locked($invoice->id);
            $note = trim((string) $note);
            $locked->update(['internal_note' => $note === '' ? null : $note]);
            // Not the text itself: the audit log is read by more people than the invoice.
            $this->audit->record('invoices.note_changed', $locked, [], $actor);
        }, 3);
    }

    /** @return array<string, mixed> the look of the document with the texts of this invoice */
    private function design(Invoice $invoice): array
    {
        $design = $this->seller->design('invoices', $invoice->company_id, $invoice->document_look_id);
        foreach (['intro' => $invoice->intro, 'outro' => $invoice->closing] as $key => $text) {
            if ($text === '') {
                unset($design[$key]);
            } elseif ($text !== null) {
                $design[$key] = $text;
            }
        }

        return $design;
    }

    /** A discount on the whole draft, rounded once on the sum of its lines (GS-08). */
    public function setDiscount(Invoice $invoice, int $discountPpm, User $actor): void
    {
        DB::transaction(function () use ($invoice, $discountPpm, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            if ($discountPpm < 0 || $discountPpm > 1_000_000) {
                throw ValidationException::withMessages(['discount' => __('invoices:errors.discount')]);
            }
            $locked->discount_ppm = $discountPpm;
            $locked->save();
            $this->total($locked, 'discount');
            if ($discountPpm > 0 && $locked->net_minor < 0 && (int) $locked->lines()->sum('net_minor') < 0) {
                throw ValidationException::withMessages(['discount' => __('invoices:errors.discount_negative')]);
            }
            $this->audit->record('invoices.discount_changed', $locked, ['discount_ppm' => $discountPpm, 'net_minor' => $locked->net_minor], $actor);
        }, 3);
    }

    /** @param array<string, string> $values field key => value, already checked against the fields */
    public function setCustomValues(Invoice $invoice, array $values, User $actor): void
    {
        DB::transaction(function () use ($invoice, $values, $actor): void {
            $locked = $this->locked($invoice->id);
            $this->ensureDraft($locked);
            $locked->update(['custom_values' => $values === [] ? null : $values]);
            $this->audit->record('invoices.fields_changed', $locked, ['fields' => array_keys($values)], $actor);
        }, 3);
    }

    /** @return array{fields?: list<array{label: string, type: string, value: string, print: bool, text: string}>} */
    private function ownFields(Invoice $invoice, string $locale): array
    {
        if ($invoice->custom_values === null) {
            return [];
        }
        $format = $this->pdf->format($locale);
        $fields = array_map(fn (array $f): array => [...$f, 'text' => InvoiceDesign::display($f['type'], $f['value'], $format)], InvoiceDesign::current()->filled($invoice->custom_values));

        return $fields === [] ? [] : ['fields' => $fields];
    }

    /**
     * The design of an issued invoice for the document that takes it back: the
     * free texts were written for an invoice, so they are left off.
     *
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    private static function withoutTexts(array $content): array
    {
        // Nor the fiscal receipt: it belongs to the one document it was entered on. Nor who bears
        // the costs of a payment: the document asks for none.
        unset($content['fiscal_reference'], $content['bank_charges']);

        if (is_array($content['design'] ?? null)) {
            unset($content['design']['intro'], $content['design']['outro']);
        }

        return $content;
    }

    /** @return list<string|null> the contracts the held time was booked on, null for none */
    private function contractsOf(Invoice $invoice): array
    {
        return $invoice->project_id === null ? [] : array_values($this->time->approvedQuery($invoice->project_id)
            ->whereIn('id', InvoiceTime::query()->where('invoice_id', $invoice->id)->select('time_entry_id')->toBase())
            ->select('contract_id')->distinct()->pluck('contract_id')->map(fn (mixed $id): ?string => is_string($id) ? $id : null)->all());
    }

    /** Approved hours of the period of a draft from time that are on contracts with an agreed price, as "20:00", or null. */
    public function agreedTime(Invoice $draft): ?string
    {
        if ($draft->project_id === null || ! $draft->isDraft() || ! InvoiceTime::query()->where('invoice_id', $draft->id)->exists()) {
            return null;
        }
        $agreed = $this->projects->agreedContracts($draft->project_id);
        $rows = $agreed === [] ? [] : array_filter($this->time->between($draft->project_id, $draft->service_from->toDateString(), $draft->service_to->toDateString()), fn (array $r): bool => in_array($r['contract_id'], $agreed, true));
        $held = $rows === [] ? [] : InvoiceTime::query()->whereIn('active_key', array_column($rows, 'id'))->pluck('active_key')->all();
        $minutes = array_sum(array_column(array_filter($rows, fn (array $r): bool => ! in_array($r['id'], $held, true)), 'billable_minutes'));

        return $minutes === 0 ? null : self::clock($minutes);
    }

    /** Hours this very draft holds of contracts that have an agreed price now, as "20:00", or null: made by an older version, or the contract was changed since. */
    public function agreedHeld(Invoice $draft): ?string
    {
        $agreed = $draft->project_id === null || ! $draft->isDraft() ? [] : $this->projects->agreedContracts($draft->project_id);
        $minutes = $agreed === [] ? 0 : (int) $this->time->approvedQuery((string) $draft->project_id)->whereIn('contract_id', $agreed)
            ->whereIn('id', InvoiceTime::query()->where('invoice_id', $draft->id)->select('time_entry_id')->toBase())->sum('billable_minutes');

        return $minutes === 0 ? null : self::clock($minutes);
    }

    /** Minutes in words of the page: 20:00. */
    private static function clock(int $minutes): string
    {
        return ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.str_pad((string) (abs($minutes) % 60), 2, '0', STR_PAD_LEFT);
    }

    /** The number of the one contract all of the held time is for. */
    private function contractOf(Invoice $invoice): ?string
    {
        $contracts = $this->contractsOf($invoice);

        return count($contracts) === 1 && $contracts[0] !== null ? $this->projects->contract($contracts[0])['number'] ?? null : null;
    }

    /**
     * What stops a draft, in words and with the field to look at (S-1824): the problems of the
     * preview, then those of the e-invoice it would become. One that does not stop it is a hint.
     *
     * @param  array{problems: list<string>, totals: TaxTotals|null, notices: list<string>, decisions: array<string, TaxDecision>, locale: string, seen: string|null, warnings: list<string>, shares: array<string, int>, advances: list<Advance>, rest: Rest|null}  $preview
     * @return list<array{code: string, field: string, text: string, stops: bool}>
     */
    public function problems(Invoice $invoice, array $preview): array
    {
        $problems = array_map(fn (string $p): array => ['code' => $p, 'field' => self::fieldOf($p), 'text' => __("invoices:problem.{$p}"), 'stops' => true], $preview['problems']);
        $format = $this->formatOf($invoice);
        // Without the legal texts of the language there is nothing to look at yet.
        if ($format === 'pdf' || $preview['totals'] === null || in_array('language', $preview['problems'], true)) {
            return $problems;
        }

        // Next to other problems one without a sentence only says that something is missing that is named already.
        return [...$problems, ...array_filter($this->einvoice->problems($this->draftContent($invoice)), fn (array $p): bool => $problems === [] || $p['field'] !== '')];
    }

    /** Where a problem is solved: "seller" are the settings of the company, "buyer" is the customer, "draft" the invoice itself. */
    private static function fieldOf(string $problem): string
    {
        return match (true) {
            $problem === 'x_contact' => 'seller.contact_name',
            $problem === 'x_iban' => 'seller.iban',
            $problem === 'x_leitweg' => 'buyer.leitweg_id',
            $problem === 'x_email' => 'buyer.email',
            $problem === 'texts_not_confirmed' => 'seller.legal_texts_confirmed',
            $problem === 'number_prefix' => 'seller.number_prefix',
            in_array($problem, ['seller_tax', 'tax_seller_status', 'tax_seller_country'], true) => 'seller.tax_number',
            $problem === 'seller_vat_id_ba' => 'seller.vat_id',
            in_array($problem, ['customer_address', 'customer_postal_code', 'x_postal'], true) => 'buyer.address',
            in_array($problem, ['customer_id_ba', 'tax_vat_id_missing'], true) => 'buyer.vat_id',
            in_array($problem, ['customer_tax', 'tax_customer_status', 'tax_private_abroad', 'tax_private_outside_eu', 'tax_us_state', 'tax_certificate_missing'], true) => 'buyer.tax_status',
            in_array($problem, ['no_lines', 'negative_total', 'tax_rate_class'], true) => 'draft.lines',
            in_array($problem, ['future_service', 'vat_status_split', 'vat_status_early'], true) => 'draft.service_to',
            $problem === 'fiscal_number_missing' => 'draft.fiscal_reference',
            $problem === 'field_values' => 'draft.values',
            in_array($problem, ['x_currency', 'tax_currency'], true) => 'draft.currency',
            in_array($problem, ['advance_unpaid', 'advance_tax', 'advance_exceeds'], true) => 'draft.down_payments',
            str_starts_with($problem, 'seller_') => 'seller.'.substr($problem, 7),
            default => '',
        };
    }

    /** @return array{po_number?: string, contract_number?: string, ship_to?: array<string, mixed>} */
    private static function references(Invoice $invoice): array
    {
        return [...($invoice->po_number === null ? [] : ['po_number' => $invoice->po_number]), ...($invoice->contract_number === null ? [] : ['contract_number' => $invoice->contract_number]), ...($invoice->ship_to === null ? [] : ['ship_to' => $invoice->ship_to])];
    }

    /** @return list<string> what the rules decide for the lines, or why they refuse */
    private function originalCases(Invoice $invoice): array
    {
        $date = $invoice->service_to->toDateString();
        $seller = $this->seller->data($date);
        $company = $this->companies->billing($invoice->company_id, $date);
        $tax = $company['tax'] ?? null;
        $place = $seller['country'] === 'US' ? $this->salesTaxes->at($invoice->ship_to ?? $company['address'] ?? null, $invoice->company_id, $date) : null;
        $cases = [];
        foreach ($invoice->lines()->get() as $line) {
            if ($tax === null) {
                break;
            }
            try {
                $cases[] = $this->tax->decide(new TaxContext($seller['country'], $seller['vat_status'], $tax['country_code'], $tax['tax_status'], ($tax['vat_id'] ?? '') !== '', $line->rate_class, $date, $place))->case->value;
            } catch (TaxReviewRequired $e) {
                $cases[] = 'review:'.$e->reason;
            }
        }

        return array_values(array_unique($cases));
    }

    /** Told when the rest was paid, not when nothing was ever paid. A return and a new payment tell it again. */
    private function announcePaid(Invoice $invoice, int $openBefore): void
    {
        if ($openBefore > 0 && $invoice->openMinor() <= 0 && $invoice->paid_minor > 0 && $invoice->credited_minor > -$invoice->gross_minor) {
            DB::afterCommit(fn () => event(new InvoicePaid($invoice->id)));
            app(InvoiceAutomation::class)->raise('paid', $invoice);
        }
    }

    /** @param array<array-key, mixed> $group */
    private function groupKey(array $group): string
    {
        return implode('|', array_map(fn (string $k): string => is_scalar($group[$k] ?? null) ? (string) $group[$k] : '', ['case', 'category', 'rate_ppm']));
    }

    /** @param array<array-key, mixed> $row */
    private function int(array $row, string $key): int
    {
        return is_int($row[$key] ?? null) ? $row[$key] : 0;
    }

    /** @return list<array<array-key, mixed>> */
    private function rows(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_array(...)));
    }

    /** @return string the id of the payment */
    public function pay(Invoice $invoice, string $paidOn, int $amountMinor, ?string $note, User $actor): string
    {
        return DB::transaction(function () use ($invoice, $paidOn, $amountMinor, $note, $actor): string {
            $locked = $this->locked($invoice->id);
            if ($locked->kind !== 'invoice' || $locked->status !== 'finalized') {
                throw ValidationException::withMessages(['amount' => __('invoices:errors.not_payable')]);
            }
            if ($paidOn > now($this->tenant->current()->timezone)->toDateString()) {
                throw ValidationException::withMessages(['paid_on' => __('invoices:errors.future')]);
            }
            $paid = $locked->paid_minor + $amountMinor;
            if ($amountMinor === 0 || $paid < 0 || ($amountMinor > 0 && $paid > $locked->gross_minor + $locked->credited_minor)) {
                throw ValidationException::withMessages(['amount' => __('invoices:errors.amount')]);
            }
            if ($amountMinor < 0) {
                $this->takenOffBy($locked, 'amount');
            }
            $payment = InvoicePayment::query()->create(['invoice_id' => $locked->id, 'paid_on' => $paidOn, 'amount_minor' => $amountMinor, 'note' => $note, 'recorded_by' => $actor->id]);
            $before = $locked->openMinor();
            $locked->update(['paid_minor' => $paid]);
            $this->audit->record('invoices.payment_recorded', $locked, ['number' => $locked->number, 'amount_minor' => $amountMinor], $actor);
            $this->announcePaid($locked, $before);

            return $payment->id;
        }, 3);
    }

    public function setFiscalReference(Invoice $invoice, string $reference, ?string $reason, User $actor, bool $draftOnly = false): void
    {
        DB::transaction(function () use ($invoice, $reference, $reason, $actor, $draftOnly): void {
            $locked = $this->locked($invoice->id);
            if ($draftOnly) {
                $this->ensureDraft($locked);
            }
            // On a draft it is still being filled in; an issued document keeps one and changes it with a reason.
            if (! $locked->isDraft() && $reference === '') {
                throw ValidationException::withMessages(['fiscal_reference' => __('validation.required', ['attribute' => 'fiscal_reference'])]);
            }
            if (! $locked->isDraft() && $locked->fiscal_reference !== null && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => __('invoices:errors.fiscal_reason')]);
            }
            $this->audit->record('invoices.fiscal_reference', $locked, ['number' => $locked->number, 'from' => $locked->fiscal_reference, 'to' => $reference, 'reason' => $reason], $actor);
            $locked->update(['fiscal_reference' => $reference === '' ? null : $reference]);
        }, 3);
    }

    /** @param array{id: string, currency: string, document_locale: string, ...} $company */
    private function create(array $company, ?string $projectId, string $from, string $to, string $currency): Invoice
    {
        if (! Amount::isCurrency($currency)) {
            throw ValidationException::withMessages(['currency' => __('invoices:errors.unknown_currency')]);
        }

        return Invoice::query()->create(['kind' => 'invoice', 'status' => 'draft', 'company_id' => $company['id'], 'project_id' => $projectId, 'service_from' => $from, 'service_to' => $to, 'currency' => $currency, 'locale' => $company['document_locale'], 'bank_charges' => $this->seller->bankCharges()]);
    }

    /** @return list<string> the project of the invoice, else every project of its customer */
    private function projectsOf(Invoice $invoice): array
    {
        return $invoice->project_id !== null ? [$invoice->project_id] : array_column(array_filter($this->projects->all(), fn (array $p): bool => $p['company_id'] === $invoice->company_id), 'id');
    }

    /**
     * @param  BillableExpense  $expense
     * @return array{0: string, 1: array{from: string, to: string, rate: string, date: string}|null} the price and the rate it was converted at
     */
    private function converted(array $expense, string $currency): array
    {
        $quote = $this->exchange->quote($expense['currency'], $currency, $expense['date'])
            ?? throw ValidationException::withMessages(['ids' => __('invoices:errors.no_expense_rate', ['from' => $expense['currency'], 'to' => $currency, 'date' => $this->pdf->format(app()->getLocale())->day($expense['date'])])]);
        $price = (string) $quote['rate']->multipliedBy($expense['net_minor'])->dividedBy(10 ** Currency::of($expense['currency'])->getDefaultFractionDigits())->toScale(Currency::of($currency)->getDefaultFractionDigits(), RoundingMode::HalfUp);

        return [$price, $expense['currency'] === $currency ? null : [...self::printedRate($expense['currency'], $currency, $quote['rate']), 'date' => $quote['date'] ?? $expense['date']]];
    }

    /**
     * An expense as a line of this invoice: its price, the rate where it was paid in another currency, and its words.
     *
     * @param  BillableExpense  $row
     * @return array{string, array{from: string, to: string, rate: string, date: string}|null, string}
     */
    private function priced(array $row, Invoice $invoice): array
    {
        [$price, $rate] = $this->converted($row, $invoice->currency);
        $description = $row['description'];
        if ($rate !== null) {
            $format = $this->pdf->format($invoice->locale);
            $note = $this->strings->get('invoices:expenses.converted', ['amount' => $format->money($row['net_minor'], $row['currency']), 'rate' => "1 {$rate['from']} = {$rate['rate']} {$rate['to']}", 'date' => $format->day($rate['date'])], $invoice->locale);
            $description = mb_substr($description, 0, 499 - mb_strlen($note)).' '.$note;
        }

        return [$price, $rate, $description];
    }

    /** @return array{number: string, name: string} the project an invoice bills, as it is printed */
    private function project(Invoice $invoice): array
    {
        $project = $this->projects->projects([(string) $invoice->project_id])[(string) $invoice->project_id] ?? abort(404);

        return ['number' => $project['number'], 'name' => $project['name']];
    }

    /**
     * @param  list<LineData>  $lines
     * @param  list<int|null>  $times  of a copy: the minutes behind the hours of each line (S-1857)
     */
    private function writeLines(Invoice $invoice, array $lines, array $times = []): void
    {
        $converted = $timed = [];
        foreach ($invoice->lines()->whereNull('minutes')->whereNull('expense_id')->get() as $old) {
            if ($old->billed_minutes !== null) {
                $timed[] = $old;
            }
            if ($old->prior_price !== null) {
                $converted[] = $old->only(['description', 'unit_price', 'prior_price', 'prior_currency']);
            }
            $old->delete();
        }
        $last = $invoice->lines()->max('position');
        $position = is_numeric($last) ? (int) $last : 0;
        $times = $times === [] ? self::minutesOf($timed, $lines) : $times;
        foreach ($lines as $i => $line) {
            $minutes = $times[$i] ?? null;
            try {
                $net = self::lineNet($line['quantity'], $line['unit_price'], $line['discount_ppm'] ?? 0, $invoice->currency, $minutes);
            } catch (MathException) {
                $net = PHP_INT_MAX;
            }
            if (abs($net) > Amount::MAX_MINOR) {
                throw ValidationException::withMessages(['lines' => __('invoices:errors.too_large')]);
            }
            InvoiceLine::query()->create([...$line, ...self::prior($converted, $line), 'invoice_id' => $invoice->id, 'position' => ++$position, 'minutes' => null, 'billed_minutes' => $minutes, 'net_minor' => $net]);
        }
        $this->renumber($invoice);
        $this->total($invoice);
    }

    /**
     * The minutes behind the hours of copied time lines (S-1857), by the place of the line. A line has them as long as
     * hours and price stay and it has no discount: those with the same text first, then the others.
     *
     * @param  list<InvoiceLine>  $timed
     * @param  list<LineData>  $lines
     * @return array<int, int|null>
     */
    private static function minutesOf(array $timed, array $lines): array
    {
        $minutes = [];
        foreach ([true, false] as $sameText) {
            foreach ($lines as $i => $line) {
                if (isset($minutes[$i]) || ($line['discount_ppm'] ?? 0) !== 0 || $line['unit'] !== 'hour') {
                    continue;
                }
                try {
                    [$quantity, $price] = [BigDecimal::of($line['quantity']), BigDecimal::of($line['unit_price'])];
                } catch (MathException) {
                    continue;
                }
                $key = array_find_key($timed, fn (InvoiceLine $old): bool => $quantity->isEqualTo((string) $old->quantity) && $price->isEqualTo($old->unit_price) && (! $sameText || $old->description === $line['description']));
                if ($key !== null) {
                    $minutes[$i] = $timed[$key]->billed_minutes;
                    unset($timed[$key]);
                }
            }
        }

        return $minutes;
    }

    /** Whether a time line of the first invoice stands on the copy with its rounded hours alone. */
    private static function roundsTime(Invoice $source, Invoice $copy): bool
    {
        $rounded = $copy->lines()->whereNull('minutes')->whereNull('billed_minutes')->where('unit', 'hour')->where('discount_ppm', 0)->get();

        // A first invoice that is a copy itself holds the minutes behind its hours, which stand on it as they were rounded.
        return $rounded->isNotEmpty() && $source->lines()->get()->contains(fn (InvoiceLine $time): bool => ($time->minutes !== null || $time->billed_minutes !== null) && $rounded->contains(fn (InvoiceLine $line): bool => $line->quantity === ($time->minutes !== null ? self::hours($time->minutes) : $time->quantity) && $line->unit_price === $time->unit_price && $line->net_minor !== $time->net_minor));
    }

    private static function hours(int $minutes): string
    {
        return (string) BigRational::of($minutes)->dividedBy(60)->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * What the price of a line was before the draft was converted (S-1830). A line has it as long as its price stays:
     * the one with the same text first, then the first with the same price.
     *
     * @param  array<int, array<string, mixed>>  $converted  those not taken yet
     * @param  LineData  $line
     * @return array{prior_price?: mixed, prior_currency?: mixed}
     */
    private static function prior(array &$converted, array $line): array
    {
        try {
            $price = (string) BigDecimal::of($line['unit_price'])->toScale(4);
        } catch (MathException) {
            return [];
        }
        $same = array_filter($converted, fn (array $old): bool => $old['unit_price'] === $price);
        $key = array_find_key($same, fn (array $old): bool => $old['description'] === $line['description']) ?? array_key_first($same);
        if ($key === null) {
            return [];
        }
        $prior = $converted[$key];
        unset($converted[$key]);

        return ['prior_price' => $prior['prior_price'], 'prior_currency' => $prior['prior_currency']];
    }

    /** Positions from 1 without a gap, as printed and in the e-invoice; expenses come last. */
    private function renumber(Invoice $invoice): void
    {
        $lines = $invoice->lines()->get()->sortBy(fn (InvoiceLine $l): array => [$l->expense_id === null ? 0 : 1, $l->position])->values();
        $moved = $lines->filter(fn (InvoiceLine $l, int $i): bool => $l->position !== $i + 1);
        // A position is taken once per invoice, so the moved lines step aside first;
        // PostgreSQL counts a small number only to 32,767.
        foreach ([intdiv(32_767, 2), 0] as $aside) {
            foreach ($moved as $i => $line) {
                $line->update(['position' => $aside + $i + 1]);
            }
        }
    }

    /** Added up exactly; a total no amount holds is refused rather than turned into a float. */
    private function total(Invoice $invoice, string $field = 'lines'): void
    {
        $sum = BigInteger::zero();
        foreach ($invoice->lines()->get() as $line) {
            $sum = $sum->plus($line->net_minor);
        }
        if ($sum->abs()->isGreaterThan(Amount::MAX_MINOR)) {
            throw ValidationException::withMessages([$field => __('invoices:errors.too_large')]);
        }
        // What was paid before is taken off, so the figures count the supply once (S-1823).
        $before = array_sum(array_column($this->advances->of($invoice), 'net_minor'));
        $invoice->update(['net_minor' => $sum->toInt() - Amount::share($sum->toInt(), $invoice->discount_ppm) - $before]);
    }

    /** Quantity times price less the discount of the line, rounded once, as on a quote. */
    public static function lineNet(string $quantity, string $price, int $discountPpm, string $currency, ?int $minutes = null): int
    {
        if ($minutes !== null) {
            return Amount::time($minutes, $price, $currency);
        }

        return Amount::line((string) BigRational::of($quantity)->multipliedBy(1_000_000 - $discountPpm)->dividedBy(1_000_000), $price, $currency);
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  array{series_period: string, series_value: int}  $taken  what the number in the content counts
     */
    private function seal(Invoice $invoice, array $content, User $actor, array $taken): void
    {
        $content = $this->localDetails($content);
        // Part of the sealed content, so the hash covers it too.
        if (is_array($content['buyer'] ?? null) && in_array($content['buyer']['einvoice_format'] ?? null, ['zugferd', 'xrechnung_cii', 'xrechnung_ubl'], true)) {
            $content['xml'] = $this->einvoice->write($content);
        }
        $snapshot = CanonicalJson::encode($content);
        $invoice->update([
            'status' => 'finalized', 'number' => $content['number'], 'issue_date' => $content['issue_date'], 'due_date' => $content['due_date'],
            'net_minor' => $content['net_minor'], 'tax_minor' => $content['tax_minor'], 'gross_minor' => $content['gross_minor'],
            'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'finalized_at' => now(), 'finalized_by' => $actor->id,
            // What the number counts, whatever its format: the nightly check reads it (S-1711).
            'series_period' => $taken['series_period'], 'series_value' => $taken['series_value'],
        ]);
        // The files as issued, kept unchanged from now on (S-0972).
        $this->originals->keep($invoice, $actor);
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private function negated(array $row): array
    {
        foreach (['minutes', 'net_minor', 'tax_minor', 'gross_minor', 'discount_minor', 'allowance_minor', 'discount_share_minor'] as $key) {
            if (is_int($row[$key] ?? null)) {
                $row[$key] = -$row[$key];
            }
        }
        foreach (['parts', 'groups'] as $key) {
            if (is_array($row[$key] ?? null)) {
                $row[$key] = array_map(fn (mixed $part): array => $this->negated(is_array($part) ? $part : []), $row[$key]);
            }
        }
        if (is_string($row['quantity'] ?? null)) {
            $row['quantity'] = str_starts_with($row['quantity'], '-') ? substr($row['quantity'], 1) : '-'.$row['quantity'];
        }

        return $row;
    }

    /**
     * The next number of a series, with the prefix, format and first number of the settings (BL-031).
     *
     * @return array{number: string, series_period: string, series_value: int}
     */
    private function number(string $type): array
    {
        if ($this->prefixesShared()) {
            throw ValidationException::withMessages(['invoice' => __('invoices:problem.number_prefix')]);
        }
        $series = $this->seller->series($type);
        $taken = $this->numbers->take($type, $series['prefix'], $series['start'], $series['startYear'], $series['pattern']);
        // Never a number twice, whatever the prefixes were before; the transaction gives the number back.
        if (Invoice::query()->where('number', $taken['number'])->exists()) {
            throw ValidationException::withMessages(['invoice' => __('invoices:problem.number_prefix')]);
        }

        return $taken;
    }

    /**
     * Two series with one prefix would print the same number twice; so would a
     * prefix the other series used this year (BL-031).
     */
    private function prefixesShared(): bool
    {
        $invoice = $this->seller->series('invoice')['prefix'];
        $cancellation = $this->seller->series('cancellation')['prefix'];
        if ($invoice === $cancellation) {
            return true;
        }
        $year = now($this->tenant->current()->timezone)->format('Y');

        // Prefixes are letters and digits only, so they are plain in a pattern.
        return Invoice::query()->where('kind', 'invoice')->where('number', 'like', "{$cancellation}-{$year}-%")->exists()
            || Invoice::query()->whereIn('kind', ['cancellation', 'credit_note'])->where('number', 'like', "{$invoice}-{$year}-%")->exists();
    }

    private function locked(string $id): Invoice
    {
        return Invoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** Number and date were taken around midnight of a new year: try again. */
    private function ensureYear(string $year, string $today): void
    {
        if (substr($today, 0, 4) !== $year) {
            throw ValidationException::withMessages(['invoice' => __('invoices:errors.changed')]);
        }
    }

    private function ensureDraft(Invoice $invoice): void
    {
        if (! $invoice->isDraft()) {
            throw ValidationException::withMessages(['invoice' => __('invoices:errors.finalized')]);
        }
    }

    /**
     * The name of a line from time with the surcharges its rate holds (PRD-RATE-05),
     * with their hours when other time of the line has the same rate without them.
     *
     * @param  array{name: string, rate: string, minutes: int, surcharges?: array<string, int>}  $group
     */
    private static function withSurcharges(array $group): string
    {
        $texts = [];
        $surcharges = array_filter($group['surcharges'] ?? []);
        // The same line in whatever order the time stands.
        ksort($surcharges);
        foreach ($surcharges as $label => $minutes) {
            $texts[] = $minutes === $group['minutes'] ? $label : sprintf('%s: %s%d:%02d h', $label, $minutes < 0 ? '-' : '', intdiv(abs($minutes), 60), abs($minutes) % 60);
        }

        return $group['name'].($texts === [] ? '' : ' ('.implode(', ', $texts).')');
    }
}
