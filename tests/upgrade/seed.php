<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoices;
use Modules\Quotes\Domain\Quotes;

// Synthetic data of an installation on the old release, written by its own code
// (run from its folder): an issued and a draft invoice, a sent and an accepted quote.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel would print an uncaught error and still exit with 0.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
});

$tenant = Tenant::query()->where('slug', 'e2e-company')->firstOrFail();
app(TenantContext::class)->run($tenant, function (): void {
    $user = User::query()->where('email', 'e2e-seed@example.test')->firstOrFail();
    app(RoleManager::class)->assign($user, Role::query()->where('key', Role::ADMIN)->firstOrFail());
    $company = Company::query()->where('name', 'E2E Customer GmbH')->firstOrFail();

    $invoices = app(Invoices::class);
    $work = ['description' => 'Consulting', 'quantity' => '3', 'unit' => 'hour', 'unit_price' => '99.99', 'rate_class' => 'standard'];
    $from = now()->startOfMonth()->subMonth()->toDateString();
    $to = now()->startOfMonth()->subDay()->toDateString();
    $issued = $invoices->finalizeUnseen($invoices->draft($company->id, $from, $to, [$work], $user), $user);
    $invoices->draft($company->id, $from, $to, [$work], $user);

    $quotes = app(Quotes::class);
    $line = ['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Rollout', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => '500', 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included'];
    // The sent quote gets the lower number.
    foreach (['sent', 'accepted'] as $state) {
        $quote = $quotes->create($company->id, "Quote {$state}", $user);
        $data = ['title' => "Quote {$state}", 'valid_until' => now()->addDays(20)->toDateString(), 'discount_ppm' => 0, 'intro' => '', 'closing' => '', 'lines' => [$line]];
        $quotes->save($quote, $data, $user, false);
        $version = $quotes->send($quote->refresh(), ['buyer@example.test'], $user);
        if ($state === 'accepted') {
            $quotes->decide($version, true, [], 'Buyer', null, $quotes->today(), $user);
        }
    }

    echo "seeded {$issued->number}\n";
});
