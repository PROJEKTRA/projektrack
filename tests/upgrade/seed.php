<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoices;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Quotes\Domain\Quotes;
use Modules\Timesheets\Domain\RecurringBooking;
use Modules\Timesheets\Domain\RecurringBookingAnswer;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timer;

// Synthetic data of an installation on the old release, written by its own code
// (run from its folder): an issued and a draft invoice, a sent, an expiring and an
// accepted quote, and what the migrations of the next release rebuild or extend: time
// on two work packages with a draft, a running timer, a recurring booking with its
// answers, a custom role, a project lead. Quotes and recurring bookings came with
// v0.13.0; UPGRADE_FROM (set by run.sh) names the release the code is from.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel would print an uncaught error and still exit with 0.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
});

$from = ltrim((string) getenv('UPGRADE_FROM'), 'v');
$since = fn (string $version): bool => $from === '' || version_compare($from, $version, '>=');

$tenant = Tenant::query()->where('slug', 'e2e-company')->firstOrFail();
app(TenantContext::class)->run($tenant, function () use ($since): void {
    $user = User::query()->where('email', 'e2e-seed@example.test')->firstOrFail();
    app(RoleManager::class)->assign($user, Role::query()->where('key', Role::ADMIN)->firstOrFail());
    $company = Company::query()->where('name', 'E2E Customer GmbH')->firstOrFail();

    $invoices = app(Invoices::class);
    $work = ['description' => 'Consulting', 'quantity' => '3', 'unit' => 'hour', 'unit_price' => '99.99', 'rate_class' => 'standard'];
    $from = now()->startOfMonth()->subMonth()->toDateString();
    $to = now()->startOfMonth()->subDay()->toDateString();
    $first = $invoices->draft($company->id, $from, $to, [$work], $user);
    if ($since('0.17.0')) {
        // The fiscal receipt number a seller in Bosnia and Herzegovina enters before issuing.
        $invoices->setFiscalReference($first, 'BF-1000', null, $user);
    }
    $issued = $invoices->finalizeUnseen($first->refresh(), $user);
    $invoices->draft($company->id, $from, $to, [$work], $user);

    if ($since('0.13.0')) {
        $quotes = app(Quotes::class);
        $line = ['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Rollout', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => '500', 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included'];
        // The sent quote gets the lowest number and the accepted one the highest; the one
        // that runs out in 4 days (the reminder) stays sent, in between.
        foreach (['sent' => 20, 'expiring' => 4, 'accepted' => 20] as $state => $days) {
            $quote = $quotes->create($company->id, "Quote {$state}", $user);
            $data = ['title' => "Quote {$state}", 'valid_until' => now()->addDays($days)->toDateString(), 'discount_ppm' => 0, 'intro' => '', 'closing' => '', 'lines' => [$line]];
            $quotes->save($quote, $data, $user, false);
            $version = $quotes->send($quote->refresh(), ['buyer@example.test'], $user);
            if ($state === 'accepted') {
                $quotes->decide($version, true, [], 'Buyer', null, $quotes->today(), $user);
            }
        }
    }

    // Time, a timer and a recurring booking, with roles, as a company that has worked in the tool.
    $modules = app(TenantModules::class);
    foreach (['projects', 'timesheets'] as $module) {
        if (! $modules->isEnabled($module)) {
            $modules->enable($module);
        }
    }
    $roles = app(RoleManager::class);

    // Each package of its own: the package under the timer and the one under the recurring
    // booking carry no booked time, so only the foreign key of the next release holds them.
    $project = Project::query()->create(['number' => 'UPG-1', 'name' => 'Update project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
    $packages = [];
    foreach (['booked a', 'booked b', 'timer', 'recurring', 'spare'] as $index => $name) {
        $packages[$name] = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => (string) ($index + 1), 'path' => sprintf('%04d', $index + 1), 'sort_order' => $index + 1, 'name' => "Upgrade {$name}", 'status' => 'open', 'billable' => true]);
    }

    $worker = User::factory()->create(['name' => 'Upgrade worker', 'email' => 'upgrade-worker@example.test']);
    $lead = User::factory()->create(['name' => 'Upgrade lead', 'email' => 'upgrade-lead@example.test']);
    $roles->assign($worker, Role::query()->where('key', 'employee')->firstOrFail());
    $roles->assign($lead, Role::query()->where('key', 'employee')->firstOrFail());
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $worker->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);

    // Approved time on two packages and a draft: add_job_role_to_time fills a column of rows that exist.
    foreach ([['booked a', 60, 'approved', 12], ['booked b', 90, 'approved', 11], ['booked b', 30, 'draft', 10]] as [$name, $minutes, $status, $ago]) {
        TimeEntry::query()->create([
            'user_id' => $worker->id, 'project_id' => $project->id, 'work_package_id' => $packages[$name]->id,
            'work_date' => now()->startOfMonth()->subDays($ago)->toDateString(), 'duration_minutes' => $minutes, 'billable_minutes' => $minutes,
            'description' => "Upgrade {$status}", 'status' => $status,
            ...($status === 'approved' ? ['approved_by' => $user->id, 'approved_at' => now()] : []),
        ]);
    }

    // keep_packages_under_timers drops and adds again the foreign keys of both tables.
    Timer::query()->create(['user_id' => $worker->id, 'work_package_id' => $packages['timer']->id, 'started_at' => now()->subMinutes(30)]);
    if ($since('0.13.0')) {
        $rule = RecurringBooking::query()->create(['user_id' => $worker->id, 'work_package_id' => $packages['recurring']->id, 'weekdays' => 31, 'minutes' => 60, 'description' => 'Weekly planning', 'valid_from' => now()->startOfMonth()->subMonth()->toDateString()]);
        foreach ([[3, true], [4, false]] as [$ago, $booked]) {
            RecurringBookingAnswer::query()->create(['recurring_booking_id' => $rule->id, 'work_date' => now()->subDays($ago)->toDateString(), 'booked' => $booked]);
        }
    }

    // The status report rights go to the system roles that manage projects and only to them.
    // Those three hold projects.manage whatever the module defaults of this release were; the
    // custom role holds it too and is left alone.
    $roles->grant(Role::query()->where('key', Role::ADMIN)->firstOrFail(), ['projects.manage']);
    $roles->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['projects.manage']);
    $roles->grantInProject(ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->firstOrFail(), ['projects.manage']);
    $custom = Role::query()->create(['key' => 'upgrade-custom', 'name_string' => 'Upgrade custom', 'is_system' => false, 'is_portal' => false]);
    $roles->grant($custom, ['projects.view', 'projects.manage', 'timesheets.view']);
    $roles->assign($worker, $custom);

    // Memberships were written without the service, so the license type of the two people is
    // settled here: an update that moves it afterwards is a finding.
    app(Permissions::class)->flush();
    foreach ([$worker, $lead] as $person) {
        $roles->refreshUserType($person->refresh());
    }

    echo "seeded {$issued->number}\n";
});
