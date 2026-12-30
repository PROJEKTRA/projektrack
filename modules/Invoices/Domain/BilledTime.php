<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Authorization\Permissions;
use App\Domain\Money\Amount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Contracts\BilledWork;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\ApprovedTime;

/**
 * Approved time of a project on issued invoices, per work package (S-0945),
 * for those who may see invoices. An entry counts while an issued invoice
 * holds it; a cancelled invoice gives it back, a draft has not billed it yet.
 */
final class BilledTime implements BilledWork
{
    public function __construct(
        private readonly ApprovedTime $time,
        private readonly TimeValues $values,
        private readonly Permissions $permissions,
    ) {}

    public function seenBy(User $user, string $projectId): bool
    {
        return $this->permissions->allows($user, 'invoices.view', $projectId);
    }

    public function byWorkPackage(string|array $projectIds, string $currency): array
    {
        // The tenant scope of the held time comes first; the invoice must be of the same tenant.
        $query = InvoiceTime::query()
            ->joinSub($this->time->approvedQuery($projectIds), 't', 't.id', '=', 'invoice_times.active_key')
            ->join('invoices', fn (JoinClause $join) => $join->on('invoices.id', '=', 'invoice_times.invoice_id')->on('invoices.tenant_id', '=', 'invoice_times.tenant_id'))
            ->leftJoinSub($this->values->amounts('sales', $currency), 's', 's.time_entry_id', '=', 't.id')
            ->where('invoices.status', 'finalized')
            ->toBase();
        // One row per invoice, work package, contract booked on (P-4), job (BL-113) and rate: the lines of an invoice from time (FIN-08), split by contract.
        $rows = $query->select(['t.work_package_id', 't.contract_id', 't.job_role_id', 'invoice_times.invoice_id', 'invoices.service_report_id', 'invoices.report_active_key', 's.rate'])
            ->selectRaw('sum(t.billable_minutes) as minutes, sum(s.minutes_valued) as valued')
            ->selectRaw('sum(case when s.time_entry_id is null and t.billable_minutes <> 0 then 1 else 0 end) as without_sales')
            ->groupBy('t.work_package_id', 't.contract_id', 't.job_role_id', 'invoice_times.invoice_id', 'invoices.service_report_id', 'invoices.report_active_key', 's.rate')->get();

        // Some databases hand sums back as strings, an empty sum as null.
        $int = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;
        // An invoice made from a report rounds as the report does, once per work package and rate, whatever the job.
        // Per invoice line (invoice, work package, job, rate), the parts per contract booked on kept apart ('' for none).
        $lines = [];
        $time = [];
        foreach ($rows as $row) {
            if (! is_string($row->work_package_id ?? null)) {
                continue;
            }
            $package = $row->work_package_id;
            $part = is_string($row->contract_id ?? null) ? $row->contract_id : '';
            $time[$package][$part]['minutes'] = ($time[$package][$part]['minutes'] ?? 0) + $int($row->minutes ?? null);
            $time[$package][$part]['without_sales'] = ($time[$package][$part]['without_sales'] ?? 0) + $int($row->without_sales ?? null);
            $rate = $row->rate ?? null;
            // SQLite hands decimals back as numbers.
            $rate = is_string($rate) ? $rate : (is_int($rate) || is_float($rate) ? number_format($rate, 4, '.', '') : null);
            if ($rate !== null) {
                // The corrected copy of a report's invoice holds its version under report_active_key alone.
                $job = ($row->service_report_id ?? null) === null && ($row->report_active_key ?? null) === null && is_string($row->job_role_id ?? null) ? $row->job_role_id : '';
                $line = (is_string($row->invoice_id ?? null) ? $row->invoice_id : '').'|'.$job.'|'.$rate;
                $lines[$package][$line]['rate'] = $rate;
                $lines[$package][$line]['parts'][$part] = ($lines[$package][$line]['parts'][$part] ?? 0) + $int($row->valued ?? null);
            }
        }

        $result = [];
        foreach ($time as $package => $parts) {
            $own = ['minutes' => 0, 'sales_minor' => 0, 'without_sales' => 0];
            $contracts = [];
            foreach ($parts as $part => $sum) {
                $own['minutes'] += $sum['minutes'];
                $own['without_sales'] += $sum['without_sales'];
                if ($part !== '') {
                    $contracts[$part] = ['minutes' => $sum['minutes'], 'sales_minor' => 0, 'without_sales' => $sum['without_sales']];
                }
            }
            foreach ($lines[$package] ?? [] as $line) {
                // Rounded once per line, as the invoice did, then split over the contracts so the parts add up to it (FIN-11 of 0.11).
                foreach (Amount::timeParts($line['parts'], $line['rate'], $currency) as $part => $value) {
                    $own['sales_minor'] += $value;
                    if ($part !== '' && isset($contracts[$part])) {
                        $contracts[$part]['sales_minor'] += $value;
                    }
                }
            }
            $result[$package] = [...$own, 'contracts' => $contracts];
        }

        return $result;
    }

    public function invoiced(array $projects, string $currency, ?string $from = null, ?string $to = null): array
    {
        $contracts = array_merge(...array_column($projects, 'contracts'));
        $plans = RecurringInvoice::query()->whereIn('contract_id', array_keys($contracts))->pluck('contract_id', 'id')->all();
        $issued = fn () => Invoice::query()->whereNotNull('number')->select(['id', 'tenant_id', 'kind', 'status', 'currency', 'net_minor', 'project_id', 'company_id', 'contract_number', 'recurring_invoice_id', 'cancels_id', 'credits_id', 'issue_date']);
        // A monthly invoice, its corrected copy and one written by hand name no project: they belong to the customer and name the contract.
        $documents = $issued()->where(fn ($q) => $q->whereIn('project_id', array_keys($projects))->orWhereIn('recurring_invoice_id', array_keys($plans))
            ->orWhere(fn ($q) => $q->whereIn('company_id', array_unique(array_column($projects, 'company')))->whereNull('project_id')->whereIn('contract_number', array_unique(array_values($contracts)))))->get()->keyBy('id');
        // Their credit notes and cancellations, and what took a credit note back, name neither.
        $corrections = [];
        $opened = [];
        for ($open = $documents->whereNull('project_id')->keys()->all(); $open !== []; $open = array_values(array_diff($more->keys()->all(), array_keys($opened)))) {
            $more = $issued()->where(fn ($q) => $q->whereIn('cancels_id', $open)->orWhereIn('credits_id', $open))->get()->keyBy('id');
            $opened += array_fill_keys($open, true);
            foreach ($more as $document) {
                foreach (array_filter([$document->cancels_id, $document->credits_id]) as $corrected) {
                    $corrections[$corrected][] = $document->id;
                }
            }
            $documents = $documents->union($more);
        }
        $passedOn = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', $documents->keys())->whereNotNull('expense_id')->toBase()->get(['invoice_id', 'position']) as $line) {
            if (is_string($line->invoice_id) && is_numeric($line->position)) {
                $passedOn[$line->invoice_id][] = (int) $line->position;
            }
        }
        $result = [];
        // Expenses passed on in a document, taken off below where it counts.
        $lines = [];
        $places = [];
        $ofProject = self::documentsOf($projects, $documents->all(), $plans, $corrections);
        foreach ($projects as $id => $project) {
            $result[$id] = ['contracts' => [], 'left_out' => 0];
            $own = $ofProject[$id] ?? [];
            $numbers = array_flip($project['contracts']);
            $only = count($project['contracts']) === 1 ? array_key_first($project['contracts']) : null;
            foreach ($own as $document) {
                $day = $document->issue_date?->toDateString() ?? '';
                if (($from !== null && $day < $from) || ($to !== null && $day > $to)) {
                    continue;
                }
                // A cancellation or credit note goes where the invoice it corrects went.
                $root = $document;
                while (($corrected = $root->cancels_id ?? $root->credits_id) !== null && isset($own[$corrected])) {
                    $root = $own[$corrected];
                }
                $contract = $plans[$root->recurring_invoice_id ?? ''] ?? ($root->contract_number === null ? $only : $numbers[$root->contract_number] ?? null);
                if (! is_string($contract) || $document->currency !== $currency) {
                    $result[$id]['left_out'] += $document->kind === 'invoice' && $document->status === 'finalized' ? 1 : 0;

                    continue;
                }
                $result[$id]['contracts'][$contract] = ($result[$id]['contracts'][$contract] ?? 0) + $document->net_minor;
                if (isset($passedOn[$root->id])) {
                    $lines[$document->id] = $passedOn[$root->id];
                    $places[$document->id][] = [$id, $contract];
                }
            }
        }
        foreach ($lines === [] ? [] : Invoice::query()->whereIn('id', array_keys($lines))->get() as $document) {
            $off = self::onLines($document, $lines[$document->id] ?? []);
            foreach ($places[$document->id] ?? [] as [$id, $contract]) {
                $of = $result[$id] ?? ['contracts' => [], 'left_out' => 0];
                $of['contracts'][$contract] = ($of['contracts'][$contract] ?? 0) - $off;
                $result[$id] = $of;
            }
        }

        return $result;
    }

    /**
     * The issued documents of each project among those read for all of them, gone through once.
     *
     * @param  array<string, array{contracts: array<string, string>, company: string}>  $projects
     * @param  array<Invoice>  $documents  by id
     * @param  array<array-key, mixed>  $plans  contract by monthly invoice
     * @param  array<string, list<string>>  $corrections  by the document they correct
     * @return array<string, array<string, Invoice>>
     */
    private static function documentsOf(array $projects, array $documents, array $plans, array $corrections): array
    {
        $ofContract = $ofNumber = $own = $open = [];
        foreach ($projects as $id => $project) {
            foreach ($project['contracts'] as $contract => $number) {
                $ofContract[$contract] = $id;
                $ofNumber[$project['company']][$number][$id] = $id;
            }
        }
        foreach ($documents as $document) {
            $at = $document->project_id !== null ? [$document->project_id] : $ofNumber[$document->company_id][$document->contract_number ?? ''] ?? [];
            $plan = $plans[$document->recurring_invoice_id ?? ''] ?? null;
            foreach (array_unique([...array_values($at), ...(is_string($plan) && isset($ofContract[$plan]) ? [$ofContract[$plan]] : [])]) as $id) {
                $own[$id][$document->id] = $document;
                if ($document->project_id === null) {
                    $open[$id][] = $document->id;
                }
            }
        }
        foreach ($open as $id => $waiting) {
            while (($at = array_pop($waiting)) !== null) {
                foreach ($corrections[$at] ?? [] as $correction) {
                    if (! isset($own[$id][$correction]) && isset($documents[$correction])) {
                        $own[$id][$correction] = $documents[$correction];
                        $waiting[] = $correction;
                    }
                }
            }
        }

        return $own;
    }

    /**
     * What the lines at these positions count for in the net sum of an issued document, their share of a discount off.
     *
     * @param  list<int>  $positions
     */
    public static function onLines(Invoice $document, array $positions): int
    {
        $sum = 0;
        $lines = $document->content()['lines'] ?? null;
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line) && in_array($line['position'] ?? null, $positions, true)) {
                $sum += (is_int($line['net_minor'] ?? null) ? $line['net_minor'] : 0) - (is_int($line['discount_share_minor'] ?? null) ? $line['discount_share_minor'] : 0);
            }
        }

        return $sum;
    }

    public function notInvoiced(array $projectIds, string $currency, ?array $months): array
    {
        $starts = array_map(fn (string $month): CarbonImmutable => CarbonImmutable::parse("{$month}-01", 'UTC'), $months ?? []);
        // One question for all months: the place of the month in the list, by the first day after it.
        $place = $starts === [] ? '0' : 'case '.str_repeat('when t.work_date < ? then ? ', count($starts)).'end';
        $ends = array_merge(...array_map(fn (int $i, CarbonImmutable $start): array => [$start->addMonth()->toDateString(), $i], array_keys($starts), $starts));
        // $place is made of literals and question marks only.
        // nosemgrep: semgrep.raw-sql-from-variables
        $rows = DB::query()->fromSub($this->time->approvedQuery($projectIds, ($starts[0] ?? null)?->toDateString(), ($starts[count($starts) - 1] ?? null)?->endOfMonth()->toDateString()), 't')
            ->leftJoinSub(self::held(), 'h', 'h.active_key', '=', 't.id')
            ->leftJoinSub($this->values->amounts('sales', $currency), 's', 's.time_entry_id', '=', 't.id')
            ->where(fn (Builder $q) => $q->whereNull('h.status')->orWhere('h.status', 'draft'))->where('t.billable_minutes', '!=', 0)
            ->select(['t.work_package_id', 't.contract_id', 's.rate'])
            ->selectRaw("{$place} as month_place", $ends)
            ->selectRaw('sum(t.billable_minutes) as minutes, sum(s.minutes_valued) as valued')
            ->selectRaw('sum(case when h.active_key is null then 0 else t.billable_minutes end) as drafted')
            ->selectRaw('sum(case when s.time_entry_id is null then t.billable_minutes else 0 end) as without_rate')
            ->groupBy('month_place', 't.work_package_id', 't.contract_id', 's.rate')->orderBy('month_place')->orderBy('t.work_package_id')->get();
        // Some databases hand sums and decimals back as strings, SQLite decimals as numbers.
        $int = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;
        $sums = [];
        foreach ($rows as $row) {
            if (! is_string($row->work_package_id ?? null)) {
                continue;
            }
            $contract = is_string($row->contract_id ?? null) ? $row->contract_id : null;
            $rate = $row->rate ?? null;
            $rate = is_string($rate) ? $rate : (is_int($rate) || is_float($rate) ? number_format($rate, 4, '.', '') : null);
            $month = $months[$int($row->month_place ?? null)] ?? '';
            $key = "{$month}|{$row->work_package_id}|{$contract}";
            $sum = $sums[$key] ?? ['month' => $month, 'work_package_id' => $row->work_package_id, 'contract_id' => $contract, 'minutes' => 0, 'draft_minutes' => 0, 'sales_minor' => 0, 'without_rate_minutes' => 0];
            $sum['minutes'] += $int($row->minutes ?? null);
            $sum['draft_minutes'] += $int($row->drafted ?? null);
            $sum['without_rate_minutes'] += $int($row->without_rate ?? null);
            $sum['sales_minor'] += $rate === null ? 0 : Amount::time($int($row->valued ?? null), $rate, $currency);
            $sums[$key] = $sum;
        }

        return array_values($sums);
    }

    public function notInvoicedBefore(array $projectIds, string $day): array
    {
        $rows = DB::query()->fromSub($this->time->approvedQuery($projectIds, null, CarbonImmutable::parse($day, 'UTC')->subDay()->toDateString()), 't')->leftJoinSub(self::held(), 'h', 'h.active_key', '=', 't.id')
            ->where(fn (Builder $q) => $q->whereNull('h.status')->orWhere('h.status', 'draft'))->where('t.billable_minutes', '!=', 0)
            ->select(['t.work_package_id', 't.contract_id'])->selectRaw('sum(t.billable_minutes) as minutes')->groupBy('t.work_package_id', 't.contract_id')->get();
        $result = [];
        foreach ($rows as $row) {
            if (is_string($row->work_package_id ?? null) && is_numeric($row->minutes ?? null)) {
                $result[] = ['work_package_id' => $row->work_package_id, 'contract_id' => is_string($row->contract_id ?? null) ? $row->contract_id : null, 'minutes' => (int) $row->minutes];
            }
        }

        return $result;
    }

    /** Entries on an invoice or a draft, with its status. */
    private static function held(): Builder
    {
        return InvoiceTime::query()->join('invoices', fn (JoinClause $join) => $join->on('invoices.id', '=', 'invoice_times.invoice_id')->on('invoices.tenant_id', '=', 'invoice_times.tenant_id'))
            ->whereNotNull('invoice_times.active_key')->select(['invoice_times.active_key', 'invoices.status'])->toBase();
    }

    public function hasInvoices(string $projectId): bool
    {
        return Invoice::query()->where('project_id', $projectId)->exists();
    }
}
