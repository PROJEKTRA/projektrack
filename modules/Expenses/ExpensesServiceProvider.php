<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses;

use App\Assistant\Actions;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\SavedViews\ListSource;
use App\Settings\CompanyBasics;
use Illuminate\Support\ServiceProvider;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Expenses\Contracts\ExpenseCosts;
use Modules\Expenses\Contracts\ExpensePayables;
use Modules\Expenses\Contracts\ExpensePayouts;
use Modules\Expenses\Contracts\ReplacedExpenses;
use Modules\Expenses\Domain\ComparedExpenses;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpensePayment;
use Modules\Expenses\Domain\Expenses;
use Modules\Expenses\Domain\NothingBilled;
use Modules\Expenses\Domain\NothingReplaced;
use Modules\Expenses\Domain\PayeeAccounts;
use Modules\Expenses\Domain\Payouts;
use Modules\Expenses\Domain\PersonalExpenses;
use Modules\Expenses\Domain\ProjectExpenses;
use Modules\Expenses\Http\EnterExpense;
use Modules\Expenses\Http\ExpenseViews;
use Modules\Invoices\Contracts\BillableExpenses;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Projects\Contracts\RebilledExpenses;

/**
 * Expenses on projects (S-0999).
 */
class ExpensesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalExpenses::class], PersonalRecords::TAG);
        $this->app->tag([ExpenseViews::class], ListSource::TAG);
        $this->app->bind(BillableExpenses::class, ProjectExpenses::class);
        $this->app->bind(RebilledExpenses::class, ProjectExpenses::class);
        $this->app->bind(ExpensePayables::class, PayeeAccounts::class);
        $this->app->bind(ExpensePayouts::class, Payouts::class);
        // Invoices rebind this.
        $this->app->bindIf(BilledExpenses::class, NothingBilled::class);
        $this->app->bind(ExpenseCosts::class, ComparedExpenses::class);
        // The invoices of suppliers rebind this.
        $this->app->bindIf(ReplacedExpenses::class, NothingReplaced::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('expenses', ['expense_rates', 'expenses', 'expense_payments', 'undone_expense_payments', 'expense_payee_accounts'], ['projects'], fn (): int => ExpensePayment::query()->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(EnterExpense::class);
        // S-1787: amounts of the company, so its currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => Expense::query()->exists());
        // Whether the tax on a receipt comes back depends on the country.
        $this->app->make(CompanyBasics::class)->lock('country', fn (): bool => Expense::query()->whereIn('status', ['submitted', 'approved'])->where('tax_minor', '>', 0)->exists());
        $this->app->make(Dashboard::class)->action('expenses', fn (User $user): array => $user->can('expenses.submit')
            ? [['label' => 'expenses:dashboard.upload', 'href' => route('expenses.index', ['new' => 1], absolute: false), 'icon' => 'receipt']]
            : [], 20);
        // Expenses of the result of the period (S-1742): approved ones by the day spent, without the tax
        // the company gets back. Totals of everybody, so only for who approves for the whole company.
        $this->app->make(Dashboard::class)->figures('expenses', 'expense', function (User $user, string $first, string $last, string $currency): ?array {
            if (! $user->can('expenses.approve')) {
                return null;
            }
            $approved = fn () => Expense::query()->where('status', 'approved')->whereDate('spent_on', '>=', $first)->whereDate('spent_on', '<=', $last);
            $basis = $this->app->make(DocumentBasis::class);
            // One cost once: what a person said is the same as an invoice of a supplier counts there (S-1833).
            $replaced = $this->app->make(ReplacedExpenses::class)->amounts();

            return [
                'amounts' => array_values($approved()->where('currency', $currency)->get(['id', 'spent_on', 'type', 'currency', 'amount_minor', 'tax_minor'])
                    ->reject(fn (Expense $e): bool => ($replaced[$e->id] ?? null) === [$e->amount_minor, $e->currency])
                    ->map(fn (Expense $e): array => [$e->spent_on->format('Y-m'), $e->amount_minor - (ProjectExpenses::refunded($e, $basis->seller($e->spent_on->toDateString())) ? $e->tax_minor : 0)])->all()),
                'other' => $approved()->where('currency', '!=', $currency)->exists(),
                'converted' => false,
                'link' => $user->can('expenses.submit') ? ['label' => 'core:dashboard.result_enter_expense', 'href' => route('expenses.index', ['new' => 1], absolute: false)] : null,
            ];
        });
        $this->app->make(Dashboard::class)->add('expenses', fn (User $user): array => $this->app->make(Expenses::class)->decides($user)
            ? [['label' => 'expenses:dashboard.approvals', 'value' => (string) $this->app->make(Expenses::class)->waitingFor($user)->count(), 'href' => route('expenses.approvals.index', absolute: false)]]
            : []);
    }
}
