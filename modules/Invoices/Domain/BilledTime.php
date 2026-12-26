<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Authorization\Permissions;
use App\Domain\Money\Amount;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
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

    public function byWorkPackage(string $projectId, string $currency): array
    {
        // The tenant scope of the held time comes first; the invoice must be of the same tenant.
        $query = InvoiceTime::query()
            ->joinSub($this->time->approvedQuery($projectId), 't', 't.id', '=', 'invoice_times.active_key')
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

    public function invoiced(string $projectId, string $currency, array $contracts, string $companyId): array
    {
        $plans = RecurringInvoice::query()->whereIn('contract_id', array_keys($contracts))->pluck('contract_id', 'id')->all();
        $issued = fn () => Invoice::query()->whereNotNull('number')->select(['id', 'tenant_id', 'kind', 'status', 'currency', 'net_minor', 'project_id', 'contract_number', 'recurring_invoice_id', 'cancels_id', 'credits_id']);
        // A monthly invoice, its corrected copy and one written by hand name no project: they belong to the customer and name the contract.
        $documents = $issued()->where(fn ($q) => $q->where('project_id', $projectId)->orWhereIn('recurring_invoice_id', array_keys($plans))
            ->orWhere(fn ($q) => $q->where('company_id', $companyId)->whereNull('project_id')->whereIn('contract_number', array_values($contracts))))->get()->keyBy('id');
        // Their credit notes and cancellations, and what took a credit note back, name neither.
        for ($open = $documents->whereNull('project_id')->keys()->all(); $open !== []; $open = $more->keys()->all()) {
            $more = $issued()->where(fn ($q) => $q->whereIn('cancels_id', $open)->orWhereIn('credits_id', $open))->get()->keyBy('id')->diffKeys($documents);
            $documents = $documents->union($more);
        }
        $passedOn = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', $documents->keys())->whereNotNull('expense_id')->toBase()->get(['invoice_id', 'position']) as $line) {
            if (is_string($line->invoice_id) && is_numeric($line->position)) {
                $passedOn[$line->invoice_id][] = (int) $line->position;
            }
        }
        $numbers = array_flip($contracts);
        $only = count($contracts) === 1 ? array_key_first($contracts) : null;
        $result = ['contracts' => [], 'left_out' => 0];
        foreach ($documents as $document) {
            // A cancellation or credit note goes where the invoice it corrects went.
            $root = $document;
            while (($corrected = $root->cancels_id ?? $root->credits_id) !== null && $documents->has($corrected)) {
                $root = $documents->get($corrected) ?? $root;
            }
            $contract = $plans[$root->recurring_invoice_id ?? ''] ?? ($root->contract_number === null ? $only : $numbers[$root->contract_number] ?? null);
            if (! is_string($contract) || $document->currency !== $currency) {
                $result['left_out'] += $document->kind === 'invoice' && $document->status === 'finalized' ? 1 : 0;

                continue;
            }
            $result['contracts'][$contract] = ($result['contracts'][$contract] ?? 0) + $document->net_minor - (isset($passedOn[$root->id]) ? self::onLines($document, $passedOn[$root->id]) : 0);
        }

        return $result;
    }

    /**
     * What the lines at these positions count for in the net sum of an issued document, their share of a discount off.
     *
     * @param  list<int>  $positions
     */
    private static function onLines(Invoice $document, array $positions): int
    {
        $sum = 0;
        $lines = Invoice::query()->findOrFail($document->id)->content()['lines'] ?? null;
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line) && in_array($line['position'] ?? null, $positions, true)) {
                $sum += (is_int($line['net_minor'] ?? null) ? $line['net_minor'] : 0) - (is_int($line['discount_share_minor'] ?? null) ? $line['discount_share_minor'] : 0);
            }
        }

        return $sum;
    }

    public function hasInvoices(string $projectId): bool
    {
        return Invoice::query()->where('project_id', $projectId)->exists();
    }
}
