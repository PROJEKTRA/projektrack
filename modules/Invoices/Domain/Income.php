<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Invoices\Contracts\IssuedIncome;
use Modules\Rates\Contracts\CurrencyRates;

final readonly class Income implements IssuedIncome
{
    public function __construct(private CurrencyRates $rates) {}

    public function sums(string $from, string $to): array
    {
        $columns = ['id', 'tenant_id', 'company_id', 'project_id', 'contract_number', 'recurring_invoice_id', 'cancels_id', 'credits_id', 'currency', 'net_minor', 'issue_date'];
        $documents = $this->issued($from, $to)->orderBy('number')->get($columns)->keyBy('id');
        $roots = $this->roots($documents, $columns);
        $plans = RecurringInvoice::query()->whereIn('id', $roots->pluck('recurring_invoice_id')->filter()->unique()->values()->all())->pluck('contract_id', 'id')->all();
        $passedOn = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', $roots->pluck('id')->unique()->values()->all())->whereNotNull('expense_id')->toBase()->get(['invoice_id', 'position']) as $line) {
            if (is_string($line->invoice_id) && is_numeric($line->position)) {
                $passedOn[$line->invoice_id][] = (int) $line->position;
            }
        }
        $holding = $documents->filter(fn (Invoice $i): bool => isset($passedOn[$roots->get($i->id)?->id]))->keys()->all();
        $full = $holding === [] ? new Collection : Invoice::query()->whereIn('id', $holding)->get()->keyBy('id');

        $sums = [];
        foreach ($documents as $document) {
            $root = $roots->get($document->id) ?? $document;
            $plan = $plans[$root->recurring_invoice_id ?? ''] ?? null;
            $of = ['month' => (string) $document->issue_date?->format('Y-m'), 'company_id' => $document->company_id, 'project_id' => $root->project_id, 'contract_id' => is_string($plan) ? $plan : null, 'contract_number' => $root->contract_number, 'currency' => $document->currency];
            $key = implode('|', $of);
            $sum = $sums[$key] ?? [...$of, 'net_minor' => 0, 'expenses_minor' => 0];
            $sum['net_minor'] += $document->net_minor;
            $with = $full->get($document->id);
            $sum['expenses_minor'] += $with === null ? 0 : BilledTime::onLines($with, $passedOn[$root->id] ?? []);
            $sums[$key] = $sum;
        }

        return array_values($sums);
    }

    public function inCurrency(string $from, string $to, string $currency): array
    {
        // In euros with the counter value in KM sealed in it: that rate is fixed by law, so it is the one on
        // the document (S-1833). Quotation marks in texts of people are escaped there and never match.
        $rate = $this->rates->quote('EUR', $currency, $to)['rate'] ?? null;
        $converted = new Collection;
        if ($currency === 'BAM' && $rate !== null) {
            // A cancellation or credit note follows the document it corrects, or the pair would not come to zero.
            $columns = ['id', 'cancels_id', 'credits_id', 'issue_date', 'net_minor'];
            $euros = $this->issued($from, $to)->where('currency', 'EUR')->get($columns)->keyBy('id');
            $roots = $this->roots($euros, $columns);
            $sealed = Invoice::query()->whereIn('id', $roots->pluck('id')->unique()->values()->all())->where('snapshot', 'like', '%"counter":{"currency":"BAM"%')->pluck('id')->all();
            $converted = $euros->filter(fn (Invoice $i): bool => in_array($roots->get($i->id)?->id, $sealed, true))->values();
        }

        return [
            'amounts' => [
                ...$this->issued($from, $to)->where('currency', $currency)->get(['issue_date', 'net_minor'])->map(fn (Invoice $i): array => [(string) $i->issue_date?->format('Y-m'), $i->net_minor])->all(),
                ...$converted->map(fn (Invoice $i): array => [(string) $i->issue_date?->format('Y-m'), BigRational::of($i->net_minor)->multipliedBy($rate ?? 0)->toScale(0, RoundingMode::HalfUp)->toInt()])->all(),
            ],
            'other' => $this->issued($from, $to)->where('currency', '!=', $currency)->count() > $converted->count(),
            'converted' => $converted->isNotEmpty(),
        ];
    }

    /**
     * The document each one goes back to: a cancellation or a credit note names the one it corrects, maybe one of an earlier month.
     *
     * @param  Collection<string, Invoice>  $documents  by id
     * @param  list<string>  $columns
     * @return Collection<string, Invoice>
     */
    private function roots(Collection $documents, array $columns): Collection
    {
        $all = $documents->all();
        for ($ask = $documents; $ask->isNotEmpty();) {
            $before = $ask->map(fn (Invoice $i): ?string => $i->cancels_id ?? $i->credits_id)->filter()->reject(fn (string $id): bool => isset($all[$id]))->unique()->values()->all();
            $ask = $before === [] ? new Collection : Invoice::query()->whereIn('id', $before)->get($columns)->keyBy('id');
            $all += $ask->all();
        }

        return $documents->map(function (Invoice $document) use ($all): Invoice {
            while (($corrected = $all[$document->cancels_id ?? $document->credits_id ?? ''] ?? null) !== null) {
                $document = $corrected;
            }

            return $document;
        });
    }

    /** @return Builder<Invoice> */
    private function issued(string $from, string $to): Builder
    {
        return Invoice::query()->where('status', '!=', 'draft')->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to);
    }
}
