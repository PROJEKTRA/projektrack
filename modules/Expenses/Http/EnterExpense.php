<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Http;

use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Assistant\TakesDocument;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\Expenses;

/** "Taxi 25 KM yesterday for the website" (S-1862). */
final class EnterExpense implements TakesDocument
{
    public function __construct(private readonly Expenses $expenses, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'enter_expense';
    }

    public function module(): string
    {
        return 'expenses';
    }

    public function shape(): string
    {
        return '{"action":"enter_expense","project":name of the project,"kind":one of "mileage","per_diem","hotel","transport","meals","other","day":day it was paid,"amount":number paid with tax,"tax":amount of the tax in it, never the percentage,"currency":three letters such as "BAM" or "EUR","quantity":kilometres or days, only for "mileage" and "per_diem","description":what for,"own_cost":true when the customer is not to pay for it}';
    }

    public function takes(): array
    {
        return ['project' => 'name', 'kind' => 'word', 'day' => 'day', 'amount' => 'number', 'tax' => 'number', 'currency' => 'currency', 'quantity' => 'number', 'description' => 'text', 'own_cost' => 'yes'];
    }

    public function scopes(): array
    {
        return ['expenses:read', 'expenses:write', 'projects:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('expenses.submit');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        // A receipt says its day and currency, or the person does.
        $day = $given->text('day') ?? ($given->document() ? null : $this->expenses->today());
        $projects = array_map(fn (array $p): array => Names::option($p['id'], $p['name'], $p['name']), array_values($this->expenses->projectsOf($user, $day ?? $this->expenses->today())));
        if ($projects === []) {
            throw Refused::noMatch('expenses:no_projects');
        }
        $kind = $given->one('kind', Expense::TYPES);
        $rated = in_array($kind, Expense::RATED, true);
        $note = [];
        $fields = [
            $context->choice('project', 'project_id', 'expenses:field.project', $given->text('project'), $projects, 'expenses:assistant.no_project')->from($given, 'project'),
            // Kilometres and days have other fields than what was paid.
            Field::choice('type', 'expenses:field.type', Field::words('expenses:type.', $rated ? Expense::RATED : array_values(array_diff(Expense::TYPES, Expense::RATED))), value: $kind),
            Field::of('spent_on', 'expenses:field.spent_on', $day, true, 'day')->from($given, 'day'),
            Field::of('description', 'expenses:field.description', $given->text('description'), true)->from($given, 'description'),
        ];
        // Kilometres and days are paid by the rate of the company, all else as it was paid.
        if ($rated) {
            $rates = $this->expenses->rates($day ?? $this->expenses->today(), $kind);
            $fields[] = Field::of('quantity', 'expenses:field.quantity', $given->text('quantity'), true, 'amount')->from($given, 'quantity');
            if ($given->any('amount') || $given->doubt('amount') !== null) {
                $note[] = __('expenses:assistant.by_rate');
            }
            if ($rates->count() > 1) {
                $fields[] = Field::choice('rate_id', 'expenses:field.rate', array_values($rates->map(fn ($r): array => ['value' => $r->id, 'text' => $r->name])->all()));
            }
        } else {
            $currency = $given->text('currency') ?? ($given->document() ? null : $this->tenant->current()->base_currency);
            array_push($fields, Field::of('amount', 'expenses:field.amount_paid', $given->text('amount'), true, 'amount')->from($given, 'amount'), Field::of('tax', 'expenses:field.tax', $given->text('tax'), kind: 'amount')->from($given, 'tax'),
                Field::of('currency', 'expenses:field.currency', $currency, true)->from($given, 'currency'));
            if ($given->document() && $given->text('tax') === null) {
                $note[] = __('expenses:assistant.no_tax');
            }
            if ($day !== null && $currency !== null && $given->text('amount') !== null && $this->expenses->isThere($user, $day, $given->text('amount'), $currency)) {
                $note[] = __('expenses:assistant.same');
            }
        }
        $fields[] = Field::yes('rebillable', 'expenses:field.rebillable', ! $given->yes('own_cost') && $given->doubt('own_cost') === null);

        return new Step($fields, note: $note === [] ? null : implode(' ', array_filter($note, is_string(...))));
    }

    public function run(User $user, array $values): Done
    {
        return $this->enter($user, Request::create('/', 'POST', $values));
    }

    public function runWith(User $user, array $values, UploadedFile $document): Done
    {
        return $this->enter($user, Request::create('/', 'POST', $values, files: ['receipt' => $document]));
    }

    private function enter(User $user, Request $request): Done
    {
        [$data, $receipt] = ExpenseController::input($request);
        $expense = $this->expenses->enter($user, $data, $receipt);

        return new Done($expense->id, $expense->description, route('expenses.index', ['month' => $expense->spent_on->format('Y-m')], false));
    }
}
