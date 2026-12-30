<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Documents\Pdf;
use App\I18n\Strings;
use App\Models\User;
use App\Modules\TenantModules;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Expenses\Contracts\ReplacedExpenses;
use Modules\Invoices\Contracts\BillableExpenses;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Projects\Contracts\RebilledExpenses;

/**
 * Approved expenses for invoices. Without the tax on the receipt only where the company
 * gets it back; the invoice adds its own tax (S-0999).
 */
final class ProjectExpenses implements BillableExpenses, RebilledExpenses
{
    private const int LIMIT = 500;

    public function __construct(private readonly TenantModules $modules, private readonly Strings $strings, private readonly Pdf $pdf, private readonly BilledExpenses $billed, private readonly DocumentBasis $basis, private readonly ReplacedExpenses $replaced) {}

    public function open(array $projectIds, string $locale): array
    {
        if (! $this->modules->isEnabled('expenses')) {
            return [];
        }
        $open = new Collection;
        // Those on invoices are left out before the limit, or old ones would hide all new ones.
        for ($page = 0; $open->count() < self::LIMIT; $page++) {
            $rows = $this->billable($projectIds)->offset($page * self::LIMIT)->get();
            $held = $this->billed->invoices(array_values($rows->map(fn (Expense $e): string => $e->id)->all()));
            $open = $open->concat($rows->reject(fn (Expense $e): bool => isset($held[$e->id])));
            if ($rows->count() < self::LIMIT) {
                break;
            }
        }

        return $this->rows($open->take(self::LIMIT), $locale);
    }

    public function lock(array $ids, array $projectIds, string $locale): array
    {
        return $this->modules->isEnabled('expenses') ? $this->rows($this->billable($projectIds)->whereIn('id', $ids)->lockForUpdate()->get(), $locale) : [];
    }

    public function approved(string $projectId, string $currency): array
    {
        return $this->approvedOf([$projectId], $currency)[$projectId] ?? ['count' => 0, 'minor' => 0, 'other' => 0];
    }

    public function approvedOf(array $projectIds, string $currency): array
    {
        $sums = [];
        foreach ($this->modules->isEnabled('expenses') ? $this->billable($projectIds)->limit(null)->get() : [] as $expense) {
            $sum = $sums[$expense->project_id] ?? ['count' => 0, 'minor' => 0, 'other' => 0];
            $sums[$expense->project_id] = $expense->currency === $currency
                ? [...$sum, 'count' => $sum['count'] + 1, 'minor' => $sum['minor'] + $this->net($expense)]
                : [...$sum, 'other' => $sum['other'] + 1];
        }

        return $sums;
    }

    public function own(array $projectIds, string $currency, ?string $countedFrom, ?string $from = null, ?string $to = null): array
    {
        if (! $this->modules->isEnabled('expenses')) {
            return [];
        }
        $sums = [];
        // One a person marked as the same cost as an invoice of a supplier counts with that invoice, once it is on a project.
        $replaced = $this->replaced->amounts(assigned: true);
        foreach (Expense::query()->where('status', 'approved')->where('rebillable', false)->whereIn('project_id', $projectIds)
            ->when($from !== null, fn (Builder $q) => $q->whereDate('spent_on', '>=', $from))->when($to !== null, fn (Builder $q) => $q->whereDate('spent_on', '<=', $to))->get() as $expense) {
            if (isset($replaced[$expense->id])) {
                continue;
            }
            $sum = $sums[$expense->project_id] ?? ['minor' => 0, 'counted' => 0, 'other' => 0, 'missing' => 0];
            $counts = $countedFrom !== null && $expense->spent_on->toDateString() >= $countedFrom;
            if ($expense->currency !== $currency) {
                $sum['other']++;
                $sum['missing'] += (int) $counts;
            } else {
                $minor = $this->net($expense);
                $sum['minor'] += $minor;
                $sum['counted'] += $counts ? $minor : 0;
            }
            $sums[$expense->project_id] = $sum;
        }

        return $sums;
    }

    /** What the invoice takes from the receipt, before its own tax. */
    private function net(Expense $e): int
    {
        return $e->amount_minor - (self::refunded($e, $this->basis->seller($e->spent_on->toDateString())) ? $e->tax_minor : 0);
    }

    /**
     * @param  list<string>  $projectIds
     * @return Builder<Expense>
     */
    private function billable(array $projectIds): Builder
    {
        return Expense::query()->where('status', 'approved')->where('rebillable', true)->whereIn('project_id', $projectIds)->orderBy('spent_on')->orderBy('id')->limit(self::LIMIT);
    }

    /**
     * @param  Collection<int, Expense>  $expenses
     * @return list<array{id: string, date: string, person: string, description: string, net_minor: int, currency: string}>
     */
    private function rows(Collection $expenses, string $locale): array
    {
        $names = User::query()->whereIn('id', $expenses->pluck('user_id')->unique()->values())->get()->keyBy('id');
        $format = $this->pdf->format($locale);
        $seller = $this->basis->seller();

        return array_values($expenses->map(function (Expense $e) use ($names, $format, $locale, $seller): array {
            $args = ['type' => $this->strings->get("expenses:type.{$e->type}", [], $locale), 'date' => $format->day($e->spent_on->toDateString()), 'description' => $e->description];
            if ($e->quantity !== null) {
                $quantity = BigDecimal::of($e->quantity)->strippedOfTrailingZeros();
                $args['quantity'] = $format->number((float) (string) $quantity, max(0, $quantity->getScale()));
            }

            return [
                'id' => $e->id, 'date' => $e->spent_on->toDateString(), 'person' => $names->get($e->user_id)->name ?? '',
                'description' => mb_substr($this->strings->get('expenses:billed.'.($e->quantity === null ? 'other' : $e->type.($e->type === 'mileage' && $seller['country'] === 'US' ? '_mi' : '')), $args, $locale), 0, 500),
                'net_minor' => $this->net($e), 'currency' => $e->currency,
            ];
        })->all());
    }

    /**
     * Whether the company gets the tax on the receipt back; otherwise it is part of the cost.
     * Only a registered company, only tax of its own country, which the currency of the receipt
     * stands for, and in Bosnia and Herzegovina not for hotels and meals.
     *
     * @param  array{country: string, vat_status: string, ...}  $seller  on the day of the expense
     */
    public static function refunded(Expense $expense, array $seller): bool
    {
        $bosnia = $seller['country'] === 'BA';

        return $seller['vat_status'] === 'registered' && $expense->currency === ($bosnia ? 'BAM' : 'EUR') && ! ($bosnia && in_array($expense->type, ['hotel', 'meals'], true));
    }
}
