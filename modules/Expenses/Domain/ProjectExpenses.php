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
use Modules\Invoices\Contracts\BillableExpenses;

/**
 * Approved expenses for invoices: the net amount, because the company gets the
 * tax on the receipt back and the invoice adds its own (S-0999).
 */
final class ProjectExpenses implements BillableExpenses
{
    private const int LIMIT = 500;

    public function __construct(private readonly TenantModules $modules, private readonly Strings $strings, private readonly Pdf $pdf) {}

    public function open(array $projectIds, string $locale): array
    {
        return $this->modules->isEnabled('expenses') ? $this->rows($this->billable($projectIds)->get(), $locale) : [];
    }

    public function lock(array $ids, array $projectIds, string $locale): array
    {
        return $this->modules->isEnabled('expenses') ? $this->rows($this->billable($projectIds)->whereIn('id', $ids)->lockForUpdate()->get(), $locale) : [];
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

        return array_values($expenses->map(function (Expense $e) use ($names, $format, $locale): array {
            $args = ['type' => $this->strings->get("expenses:type.{$e->type}", [], $locale), 'date' => $format->day($e->spent_on->toDateString()), 'description' => $e->description];
            if ($e->quantity !== null) {
                $quantity = BigDecimal::of($e->quantity)->strippedOfTrailingZeros();
                $args['quantity'] = $format->number((float) (string) $quantity, max(0, $quantity->getScale()));
            }

            return [
                'id' => $e->id, 'date' => $e->spent_on->toDateString(), 'person' => $names->get($e->user_id)->name ?? '',
                'description' => mb_substr($this->strings->get($e->type === 'mileage' ? 'expenses:billed.mileage' : 'expenses:billed.other', $args, $locale), 0, 500),
                'net_minor' => $e->netMinor(), 'currency' => $e->currency,
            ];
        })->all());
    }
}
