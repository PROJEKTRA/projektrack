<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Step;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteLine;
use Modules\Quotes\Domain\Quotes;

/** "Quote for Demo d.o.o.: website, 10 hours at 80" (S-1862). */
final class DraftQuote implements Action
{
    public function __construct(private readonly Quotes $quotes, private readonly CompanyDirectory $companies) {}

    public function key(): string
    {
        return 'draft_quote';
    }

    public function module(): string
    {
        return 'quotes';
    }

    public function shape(): string
    {
        return '{"action":"draft_quote","customer":name or number of the customer,"title":what is offered,"lines":list of {"description","quantity":number,"unit":one of "hour","day","piece","flat","price":number for one unit without tax},"with_tax":true when the prices include tax,"currency":three letters of the prices such as "BAM","discount":percent off the whole, never one for paying early}';
    }

    public function takes(): array
    {
        return ['customer' => 'name', 'title' => 'text', 'lines' => 'lines', 'with_tax' => 'yes', 'currency' => 'currency', 'discount' => 'percent'];
    }

    public function scopes(): array
    {
        return ['quotes:read', 'quotes:write', 'crm:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('quotes.view') && $user->can('quotes.create');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $currencies = $this->companies->currencies();
        $companies = array_map(fn (array $c): array => Names::option($c['id'], "{$c['number']} {$c['name']} ({$currencies[$c['id']]})", $c['number'], $c['name']), $this->companies->choices());

        $company = $context->choice('company', 'company_id', 'quotes:field.company', $given->text('customer'), $companies, 'quotes:assistant.no_company')->from($given, 'customer');
        [$lines, $note] = $context->items($given, $company, $currencies);

        return new Step([
            $company,
            Field::of('title', 'quotes:field.title', $given->text('title'), true)->from($given, 'title'),
            Field::lines('lines', 'quotes:lines', $lines, Field::words('core:assistant.unit.', QuoteLine::UNITS)),
            ...($given->text('discount') === null ? [] : [Field::of('discount', 'quotes:field.discount', $given->text('discount'), kind: 'amount')->from($given, 'discount')]),
        ], note: __('quotes:assistant.draft').$note);
    }

    public function run(User $user, array $values): Done
    {
        // Together or not at all.
        $quote = DB::transaction(function () use ($user, $values): Quote {
            $quote = QuoteController::newQuote(Request::create('/', 'POST', array_intersect_key($values, ['company_id' => 0, 'title' => 0])), $this->quotes, $user);
            $lines = array_map(fn (mixed $l): mixed => ! is_array($l) ? $l : ['description' => $l['description'] ?? null, 'quantity' => $l['quantity'] ?? null, 'unit' => $l['unit'] ?? null, 'unit_price' => $l['price'] ?? null,
                'kind' => ($l['unit'] ?? null) === 'hour' ? 'hours' : 'fixed', 'rate_class' => 'standard', 'choice' => 'included'], is_array($values['lines'] ?? null) ? array_values($values['lines']) : []);
            if ($lines !== [] || isset($values['discount'])) {
                $version = $quote->latest();
                $data = QuoteController::input(Request::create('/', 'PUT', ['title' => $quote->title, 'valid_until' => $version->valid_until->toDateString(), 'intro' => $version->intro, 'closing' => $version->closing, 'lines' => $lines, 'discount' => $values['discount'] ?? null]));
                $this->quotes->save($quote, $data, $user, $user->can('rates.view_cost'));
            }

            return $quote;
        });

        return new Done($quote->id, "{$quote->number} {$quote->title}", route('quotes.show', $quote->id, false));
    }
}
