<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Support\Contains;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * The search, filters and order of the invoice list (GS-05); the same for the
 * page, the API and the export. "open", "overdue" and "paid" are about issued
 * invoices, not about credit notes.
 */
final class InvoiceFilter
{
    public const array STATUSES = ['draft', 'finalized', 'cancelled', 'open', 'overdue', 'paid'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(self::STATUSES)], 'company_id' => ['nullable', 'ulid'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(['number', 'net', 'due_date'])], 'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    /**
     * How many invoices each tab of the list holds, under the other filters but not the chosen status (S-1742).
     * One query; "open" holds the overdue ones as well, as the filter does.
     *
     * @param  array<string, string>  $filters
     * @return array{all: int, draft: int, open: int, overdue: int, paid: int}
     */
    public static function counts(array $filters, CompanyDirectory $companies, string $today): array
    {
        unset($filters['status']);
        /** @var object{total: numeric-string|int, drafts: numeric-string|int, open_count: numeric-string|int, overdue_count: numeric-string|int, paid_count: numeric-string|int} $row an aggregate query always answers with one row */
        $row = self::apply(Invoice::query(), $filters, $companies, $today)->reorder()->toBase()->selectRaw(
            "count(*) as total,
            coalesce(sum(case when status = 'draft' then 1 else 0 end), 0) as drafts,
            coalesce(sum(case when kind = 'invoice' and status = 'finalized' and paid_minor < gross_minor + credited_minor then 1 else 0 end), 0) as open_count,
            coalesce(sum(case when kind = 'invoice' and status = 'finalized' and paid_minor < gross_minor + credited_minor and due_date < ? then 1 else 0 end), 0) as overdue_count,
            coalesce(sum(case when kind = 'invoice' and status = 'finalized' and paid_minor >= gross_minor + credited_minor and (paid_minor > 0 or gross_minor = 0) then 1 else 0 end), 0) as paid_count",
            [$today],
        )->first();

        return ['all' => (int) $row->total, 'draft' => (int) $row->drafts, 'open' => (int) $row->open_count, 'overdue' => (int) $row->overdue_count, 'paid' => (int) $row->paid_count];
    }

    /**
     * @param  Builder<Invoice>  $query
     * @param  array<string, string>  $filters
     * @param  string  $today  in the time zone of the tenant
     * @return Builder<Invoice>
     */
    public static function apply(Builder $query, array $filters, CompanyDirectory $companies, string $today): Builder
    {
        $text = trim($filters['q'] ?? '');
        if ($text !== '') {
            $found = $companies->search($text);
            $query->where(function (Builder $any) use ($text, $found): void {
                $any->where(function (Builder $q) use ($text): void {
                    Contains::where($q, 'number', $text);
                })->orWhereIn('company_id', $found);
            });
        }
        if (($filters['company_id'] ?? '') !== '') {
            $query->where('company_id', strtolower($filters['company_id']));
        }
        if (($filters['from'] ?? '') !== '') {
            $query->whereDate('issue_date', '>=', $filters['from']);
        }
        if (($filters['to'] ?? '') !== '') {
            $query->whereDate('issue_date', '<=', $filters['to']);
        }
        $status = $filters['status'] ?? '';
        $issued = fn (Builder $q): Builder => $q->where('kind', 'invoice')->where('status', 'finalized');
        match ($status) {
            '' => null,
            'open' => $issued($query)->whereRaw('paid_minor < gross_minor + credited_minor'),
            'overdue' => $issued($query)->whereRaw('paid_minor < gross_minor + credited_minor')->whereDate('due_date', '<', $today),
            'paid' => $issued($query)->whereRaw('paid_minor >= gross_minor + credited_minor')->where(fn (Builder $q) => $q->where('paid_minor', '>', 0)->orWhere('gross_minor', 0)),
            default => $query->where('status', $status),
        };
        $direction = ($filters['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
        match ($filters['sort'] ?? '') {
            'net' => $query->orderBy('net_minor', $direction),
            'due_date' => $query->orderByRaw('case when due_date is null then 1 else 0 end')->orderBy('due_date', $direction),
            'number' => null,
            // Without a chosen order, drafts wait on top.
            default => $query->orderByRaw("case when status = 'draft' then 0 else 1 end"),
        };

        // Without a number yet, as MySQL sorts an empty value, on every database.
        return $query->orderByRaw('case when number is null then 0 else 1 end '.$direction)->orderBy('number', $direction)->orderBy('created_at', $direction)->orderBy('id', $direction);
    }
}
