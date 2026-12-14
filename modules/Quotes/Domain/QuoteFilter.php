<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Support\Contains;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * The search, filters and order of the quote list (GS-05); the same for the
 * page, the API and the export. Status and amount are those of the newest
 * version.
 */
final class QuoteFilter
{
    public const array STATUSES = ['draft', 'sent', 'expired', 'accepted', 'declined'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(self::STATUSES)], 'company_id' => ['nullable', 'ulid'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'], 'valid_to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['nullable', Rule::in(['number', 'net', 'valid_until'])], 'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    /**
     * @param  Builder<Quote>  $query
     * @param  array<string, string>  $filters
     * @param  string  $zone  time zone in which "from" and "to" are days
     * @return Builder<Quote>
     */
    public static function apply(Builder $query, array $filters, CompanyDirectory $companies, string $today, string $zone): Builder
    {
        $text = trim($filters['q'] ?? '');
        if ($text !== '') {
            $found = $companies->search($text);
            $query->where(function (Builder $any) use ($text, $found): void {
                $any->where(function (Builder $q) use ($text): void {
                    Contains::where($q, 'number', $text);
                })->orWhere(function (Builder $q) use ($text): void {
                    Contains::where($q, 'title', $text);
                })->orWhereIn('company_id', $found);
            });
        }
        if (($filters['company_id'] ?? '') !== '') {
            $query->where('company_id', strtolower($filters['company_id']));
        }
        if (($filters['from'] ?? '') !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc());
        }
        if (($filters['to'] ?? '') !== '') {
            $query->where('created_at', '<=', CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc());
        }
        foreach (['valid_from' => '>=', 'valid_to' => '<='] as $key => $compare) {
            if (($filters[$key] ?? '') !== '') {
                $query->whereHas('versions', fn (Builder $v) => $v->whereRaw('quote_versions.version = (select max(newest.version) from quote_versions newest where newest.quote_id = quote_versions.quote_id)')->whereDate('valid_until', $compare, $filters[$key]));
            }
        }
        $status = $filters['status'] ?? '';
        if ($status !== '') {
            $query->whereHas('versions', function (Builder $v) use ($status, $today): void {
                $v->whereRaw('quote_versions.version = (select max(newest.version) from quote_versions newest where newest.quote_id = quote_versions.quote_id)');
                match ($status) {
                    'sent' => $v->where('status', 'sent')->whereDate('valid_until', '>=', $today),
                    'expired' => $v->where('status', 'sent')->whereDate('valid_until', '<', $today),
                    default => $v->where('status', $status),
                };
            });
        }
        $direction = ($filters['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
        $of = fn (string $column) => QuoteVersion::query()->select($column)->whereColumn('quote_id', 'quotes.id')->orderByDesc('version')->limit(1);
        match ($filters['sort'] ?? '') {
            'net' => $query->orderBy($of('net_minor'), $direction),
            'valid_until' => $query->orderBy($of('valid_until'), $direction),
            default => null,
        };

        // The number also keeps equal values in a fixed order.
        return $query->orderBy('number', $direction);
    }
}
