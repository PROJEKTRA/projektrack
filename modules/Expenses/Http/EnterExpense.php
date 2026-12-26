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
        return '{"action":"enter_expense","project":name of the project,"kind":one of "mileage","per_diem","hotel","transport","meals","other","day":day it was paid,"amount":number paid with tax,"tax":number of the tax in it,"currency":three letters such as "BAM" or "EUR","quantity":kilometres or days, only for "mileage" and "per_diem","description":what for}';
    }

    public function takes(): array
    {
        return ['project' => 'text', 'kind' => 'text', 'day' => 'day', 'amount' => 'number', 'tax' => 'number', 'currency' => 'text', 'quantity' => 'number', 'description' => 'text'];
    }

    public function scopes(): array
    {
        return ['expenses:read', 'expenses:write'];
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
            throw Refused::noMatch('expenses:errors.project');
        }
        $kind = $given->one('kind', Expense::TYPES);
        $fields = [
            $context->choice('project', 'project_id', 'expenses:field.project', $given->text('project'), $projects, 'expenses:assistant.no_project')->from($given, 'project'),
            Field::choice('type', 'expenses:field.type', Field::words('expenses:type.', Expense::TYPES), value: $kind),
            Field::of('spent_on', 'expenses:field.spent_on', $day, true, 'day')->from($given, 'day'),
            Field::of('description', 'expenses:field.description', $given->text('description'), true)->from($given, 'description'),
        ];
        // Kilometres and days are paid by the rate of the company, all else as it was paid.
        if (in_array($kind, Expense::RATED, true)) {
            $rates = $this->expenses->rates($day ?? $this->expenses->today(), $kind);
            $fields[] = Field::of('quantity', 'expenses:field.quantity', $given->text('quantity'), true, 'amount')->from($given, 'quantity');
            if ($rates->count() > 1) {
                $fields[] = Field::choice('rate_id', 'expenses:field.rate', array_values($rates->map(fn ($r): array => ['value' => $r->id, 'text' => $r->name])->all()));
            }
        } else {
            array_push($fields, Field::of('amount', 'expenses:field.amount_paid', $given->text('amount'), true, 'amount')->from($given, 'amount'), Field::of('tax', 'expenses:field.tax_decimal', $given->text('tax'), kind: 'amount')->from($given, 'tax'),
                Field::of('currency', 'expenses:field.currency', strtoupper($given->text('currency') ?? ($given->document() ? '' : $this->tenant->current()->base_currency)) ?: null, true)->from($given, 'currency'));
        }

        return new Step($fields);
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
