<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses;

use App\Authorization\Permissions;
use App\Dashboard\Dashboard;
use App\Models\User;
use Illuminate\Support\ServiceProvider;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Expenses\Domain\Expenses;
use Modules\Expenses\Domain\NothingBilled;
use Modules\Expenses\Domain\ProjectExpenses;
use Modules\Invoices\Contracts\BillableExpenses;

/**
 * Expenses on projects (S-0999).
 */
class ExpensesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BillableExpenses::class, ProjectExpenses::class);
        // Invoices rebind this.
        $this->app->bindIf(BilledExpenses::class, NothingBilled::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Dashboard::class)->add('expenses', fn (User $user): array => in_array('expenses.approve', $this->app->make(Permissions::class)->anywhere($user), true)
            ? [['label' => 'expenses:dashboard.approvals', 'value' => (string) $this->app->make(Expenses::class)->decidableBy($user)->where('status', 'submitted')->count(), 'href' => route('expenses.approvals.index', absolute: false)]]
            : []);
    }
}
