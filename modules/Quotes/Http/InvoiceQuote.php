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
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\Quotes;

/** "Invoice the accepted quote of Demo d.o.o." (S-1723). */
final class InvoiceQuote implements Action
{
    public function __construct(private readonly Quotes $quotes, private readonly BillableQuotes $waiting) {}

    public function key(): string
    {
        return 'invoice_quote';
    }

    public function module(): string
    {
        return 'quotes';
    }

    public function shape(): string
    {
        return '{"action":"invoice_quote","quote":number of the accepted quote, else its customer or title,"from":first day of the service,"to":last day}';
    }

    public function takes(): array
    {
        return ['quote' => 'text', 'from' => 'day', 'to' => 'day'];
    }

    public function scopes(): array
    {
        return ['quotes:read', 'quotes:write', 'invoices:read', 'invoices:write'];
    }

    public function may(User $user): bool
    {
        return $this->waiting->offered($user) && $user->can('invoices.view') && $user->can('quotes.view');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $found = Names::matching($given->text('quote'), $this->waiting->waiting($user), fn (array $q): array => [$q['number'], $q['company'], $q['title']]);
        if ($found === []) {
            throw Refused::noMatch('quotes:assistant.no_quote');
        }

        return new Step([
            Field::choice('quote', 'quotes:assistant.quote', array_map(fn (array $q): array => ['value' => $q['id'], 'text' => "{$q['number']} {$q['company']}: {$q['title']}"], $found)),
            // Empty as on the page: then the day the invoice is made.
            Field::of('service_from', 'invoices:field.from', $given->text('from') ?? $given->text('to'), kind: 'day'), Field::of('service_to', 'invoices:field.to', $given->text('to') ?? $given->text('from'), kind: 'day'),
        ], note: (string) __('invoices:assistant.draft'));
    }

    public function run(User $user, array $values): Done
    {
        $quote = Quote::query()->findOrFail(is_string($values['quote'] ?? null) ? $values['quote'] : '');
        $id = QuoteController::newInvoice(Request::create('/', 'POST', array_intersect_key($values, ['service_from' => 0, 'service_to' => 0])), $quote, $this->quotes, $user);

        return new Done($id, (string) __('invoices:assistant.made'), route('invoices.show', $id, false));
    }
}
