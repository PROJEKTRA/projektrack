<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Domain\Tax\TaxTotals;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Down payments (S-1823): invoices of their own that a final invoice takes off once, with their tax.
 *
 * @phpstan-type Group array{case: string, category: string, rate_ppm: int, net_minor: int, tax_minor: int, parts?: list<array{name: string, level: string, rate_ppm: int, tax_minor: int}>}
 * @phpstan-type Advance array{id: string, number: string, date: string, groups: list<Group>, net_minor: int, tax_minor: int, gross_minor: int, open_minor: int}
 * @phpstan-type Rest array{groups: list<Group>, net_minor: int, tax_minor: int, gross_minor: int}
 */
final class Advances
{
    public function __construct(private readonly VatStatus $vat, private readonly TenantContext $tenant) {}

    /** Whether the rules for a down payment are settled for this seller today: the others wait for an accountant. */
    public function allowed(): bool
    {
        $rules = config('projektrack.down_payments');
        $settled = is_array($rules) ? ($rules[$this->tenant->current()->country_code] ?? null) : null;

        return is_array($settled) && in_array($this->vat->on(), $settled, true);
    }

    /** @return list<Advance> those the invoice takes off, the oldest first */
    public function of(Invoice $final): array
    {
        return self::rows(Invoice::query()->where('taken_off_by_id', $final->id));
    }

    /** @return list<Advance> those of the customer that no invoice, or this draft, takes off */
    public function offered(Invoice $draft): array
    {
        return self::rows($this->free($draft));
    }

    /**
     * Issued, of the same customer in the same currency, and not given back in full.
     *
     * @return Builder<Invoice>
     */
    public function free(Invoice $draft): Builder
    {
        return Invoice::query()->where('advance', true)->where('kind', 'invoice')->where('status', 'finalized')
            ->where('company_id', $draft->company_id)->where('currency', $draft->currency)->whereKeyNot($draft->id)
            ->whereRaw('gross_minor + credited_minor > 0')
            ->where(fn (Builder $q) => $q->whereNull('taken_off_by_id')->orWhere('taken_off_by_id', $draft->id));
    }

    /**
     * Down payments of the customer that no standing invoice takes off, with why this one does not: another
     * currency, another draft, or an invoice that was given back in full and still holds them.
     *
     * @return list<array{warning: string, number: string, by: string}>
     */
    public function left(Invoice $draft): array
    {
        $rows = Invoice::query()->where('advance', true)->where('kind', 'invoice')->where('status', 'finalized')->where('company_id', $draft->company_id)->whereKeyNot($draft->id)
            ->whereRaw('gross_minor + credited_minor > 0')
            ->where(fn (Builder $q) => $q->whereNull('taken_off_by_id')->orWhere('taken_off_by_id', '!=', $draft->id))
            ->when($draft->project_id !== null, fn (Builder $q) => $q->where(fn (Builder $p) => $p->whereNull('project_id')->orWhere('project_id', $draft->project_id)))
            ->orderBy('issue_date')->orderBy('number')->get();
        $holders = Invoice::query()->whereIn('id', $rows->pluck('taken_off_by_id')->filter()->values()->all())->get()->keyBy('id');
        $left = [];
        foreach ($rows as $row) {
            $holder = $holders->get((string) $row->taken_off_by_id);
            $warning = match (true) {
                $holder !== null && $holder->isDraft() => 'advance_in_draft',
                $holder !== null => $holder->credited_minor !== 0 && $holder->gross_minor + $holder->credited_minor === 0 ? 'advance_held' : null,
                $draft->advance => 'advance_more',
                $row->currency !== $draft->currency => 'advance_currency',
                default => 'advance_left',
            };
            // A further down payment asks only whether all of them together are not too much.
            if ($warning !== null && (! $draft->advance || $warning === 'advance_more')) {
                $left[] = ['warning' => $warning, 'number' => (string) $row->number, 'by' => (string) $holder?->number];
            }
        }

        return $left;
    }

    /**
     * What is left of the whole for each tax after the down payments, and what is wrong with it. The tax of
     * each down payment is taken off as it was issued, so both documents together owe the tax of the whole.
     *
     * @param  list<Advance>  $advances
     * @return array{0: Rest, 1: list<string>}
     */
    public static function rest(TaxTotals $whole, array $advances): array
    {
        $groups = [];
        $problems = [];
        foreach ($whole->groups as $group) {
            unset($group['discount_minor']);
            $key = self::key($group);
            $groups[$key] = isset($groups[$key]) ? [...$groups[$key], 'net_minor' => $groups[$key]['net_minor'] + $group['net_minor'], 'tax_minor' => $groups[$key]['tax_minor'] + $group['tax_minor']] : $group;
        }
        foreach ($advances as $advance) {
            if ($advance['open_minor'] !== 0) {
                $problems[] = 'advance_unpaid';
            }
            foreach ($advance['groups'] as $group) {
                $key = self::key($group);
                if (! isset($groups[$key])) {
                    $problems[] = 'advance_tax';
                }
                $groups[$key] ??= [...$group, 'net_minor' => 0, 'tax_minor' => 0];
                $groups[$key]['net_minor'] -= $group['net_minor'];
                $groups[$key]['tax_minor'] -= $group['tax_minor'];
            }
        }
        $net = array_sum(array_column($groups, 'net_minor'));
        $tax = array_sum(array_column($groups, 'tax_minor'));
        if ($net + $tax < 0 || array_any($groups, fn (array $g): bool => $g['net_minor'] < 0)) {
            $problems[] = 'advance_exceeds';
        }

        return [['groups' => array_values($groups), 'net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $net + $tax], $problems];
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return list<Advance>
     */
    private static function rows(Builder $query): array
    {
        return array_values($query->orderBy('issue_date')->orderBy('number')->get()->map(self::amounts(...))->all());
    }

    /** @return Advance as issued, less what credit notes gave back */
    private static function amounts(Invoice $advance): array
    {
        $groups = [];
        $notes = Invoice::query()->where('credits_id', $advance->id)->where('status', 'finalized')->get();
        foreach ([$advance, ...$notes->all()] as $document) {
            $rows = $document->content()['groups'] ?? null;
            foreach (is_array($rows) ? $rows : [] as $group) {
                if (! is_array($group)) {
                    continue;
                }
                $key = self::key($group);
                $groups[$key] ??= ['case' => is_string($group['case'] ?? null) ? $group['case'] : '', 'category' => is_string($group['category'] ?? null) ? $group['category'] : '', 'rate_ppm' => self::int($group, 'rate_ppm'), 'net_minor' => 0, 'tax_minor' => 0];
                $groups[$key]['net_minor'] += self::int($group, 'net_minor');
                $groups[$key]['tax_minor'] += self::int($group, 'tax_minor');
            }
        }

        return [
            'id' => $advance->id, 'number' => (string) $advance->number, 'date' => (string) $advance->issue_date?->toDateString(), 'groups' => array_values($groups),
            'net_minor' => $net = array_sum(array_column($groups, 'net_minor')), 'tax_minor' => $tax = array_sum(array_column($groups, 'tax_minor')), 'gross_minor' => $net + $tax,
            'open_minor' => $advance->openMinor(),
        ];
    }

    /**
     * The case and the rate decide the tax. The category does not: it changes when the customer gets a VAT number in between.
     *
     * @param  array<array-key, mixed>  $group
     */
    private static function key(array $group): string
    {
        return implode('|', array_map(fn (string $k): string => is_scalar($group[$k] ?? null) ? (string) $group[$k] : '', ['case', 'rate_ppm']));
    }

    /** @param array<array-key, mixed> $row */
    private static function int(array $row, string $key): int
    {
        return is_int($row[$key] ?? null) ? $row[$key] : 0;
    }
}
