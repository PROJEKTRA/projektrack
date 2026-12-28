<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Originals;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\Quotes;

// The data of the old release after the update: documents still open, open work
// can be finished, what the migrations rebuilt or extended is intact. Run from the
// repository root by run.sh; UPGRADE_FROM names the release the data is from.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel would print an uncaught error and still exit with 0.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
});

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name."\n";
}

$from = ltrim((string) getenv('UPGRADE_FROM'), 'v');
// Quotes and recurring bookings came with v0.13.0: before that nothing of them was seeded.
$since = fn (string $version): bool => $from === '' || version_compare($from, $version, '>=');

/** A check that does not apply to the start version; it is said, never counted as passed. */
function skip(string $name): void
{
    echo 'skip  '.$name."\n";
}

$tenant = Tenant::query()->where('slug', 'e2e-company')->firstOrFail();
app(TenantContext::class)->run($tenant, function () use ($tenant, $since): void {
    $user = User::query()->where('email', 'e2e-seed@example.test')->firstOrFail();
    $invoices = app(Invoices::class);
    $quotes = app(Quotes::class);

    $issued = Invoice::query()->whereNotNull('number')->firstOrFail();
    check('issued invoice keeps its amount', $issued->gross_minor === 35096);
    check('issued invoice: original PDF', str_starts_with(app(Originals::class)->pdf($issued, $user), '%PDF'));
    check('issued invoice: PDF of this code', str_starts_with(app(InvoicePdf::class)->render($issued), '%PDF'));
    check('issued invoice: Word file', str_starts_with(app(InvoiceDoc::class)->render($issued), 'PK'));

    // Since 0.17 a seller in Bosnia and Herzegovina enters the fiscal receipt number before issuing, also on
    // drafts of before. A synthetic number stands in for the person who types it.
    $draft = Invoice::query()->whereNull('number')->firstOrFail();
    try {
        $refused = $invoices->finalizeUnseen($draft, $user)->number === null;
    } catch (ValidationException) {
        $refused = $draft->refresh()->number === null;
    }
    check('open draft waits for its fiscal receipt number', $refused);
    $invoices->setFiscalReference($draft, 'BF-1001', null, $user);
    $final = $invoices->finalizeUnseen($draft->refresh(), $user);
    check('open draft is issued with the same amount', $final->number !== null && $final->gross_minor === 35096);

    if ($since('0.13.0')) {
        $accepted = Quote::query()->orderByDesc('number')->firstOrFail();
        $id = $quotes->toInvoice($accepted, $user);
        $invoices->setFiscalReference(Invoice::query()->findOrFail($id), 'BF-1002', null, $user);
        $made = $invoices->finalizeUnseen(Invoice::query()->findOrFail($id), $user);
        check('quote accepted before is invoiced with its amounts', $made->net_minor === 100000 && $made->gross_minor === 117000);
        try {
            $again = $quotes->toInvoice($accepted->refresh(), $user) !== $id;
        } catch (ValidationException) {
            $again = false;
        }
        check('the same quote is not invoiced twice', ! $again);

        $sent = Quote::query()->orderBy('number')->firstOrFail();
        check('quote sent before can be accepted', $quotes->decide($sent->latest(), true, [], 'Buyer', null, $quotes->today(), $user)->status === 'accepted');

        // add_reminded_on_to_quote_versions: the column is there, empty on every version
        // of before; the run of the reminder marks the one that runs out in 4 days, once.
        check('quote versions: reminded_on exists and is empty everywhere', Schema::hasColumn('quote_versions', 'reminded_on') && ! DB::table('quote_versions')->whereNotNull('reminded_on')->exists());
        $expiring = Quote::query()->where('title', 'Quote expiring')->firstOrFail();
        check('the reminder tells about the quote that runs out in 4 days', $quotes->remind() === 1 && $expiring->latest()->reminded_on?->toDateString() === $quotes->today());
        check('the reminder marks only that version and does not repeat', DB::table('quote_versions')->whereNotNull('reminded_on')->count() === 1 && $quotes->remind() === 0);
    } else {
        skip('quotes, invoicing of a quote and the reminder (the start version has no quotes)');
    }

    check('the new right reached the system roles', DB::table('role_permissions')->where('permission_key', 'crm.prospects.create')->exists());

    // add_added_in_project_to_project_members (R28-20): no place of before gives a lead a say.
    if (! $since('0.29.0')) {
        check('places in projects of before do not count for the leads who decide on absences', DB::table('project_members')->exists() && ! DB::table('project_members')->where('added_in_project', false)->exists());
    }

    // add_job_role_to_time: the column exists and is empty on time booked before.
    check('time entries and timers: job_role_id exists and is empty on earlier rows', Schema::hasColumn('time_entries', 'job_role_id') && Schema::hasColumn('timers', 'job_role_id')
        && ! DB::table('time_entries')->whereNotNull('job_role_id')->exists() && ! DB::table('timers')->whereNotNull('job_role_id')->exists());
    check('recurring bookings: job_role_id exists and is empty on earlier rows', Schema::hasColumn('recurring_bookings', 'job_role_id') && ! DB::table('recurring_bookings')->whereNotNull('job_role_id')->exists());
    $worker = User::query()->where('email', 'upgrade-worker@example.test')->firstOrFail();
    $entries = DB::table('time_entries')->where('user_id', $worker->id);
    check('time on two work packages and a draft survived', (clone $entries)->count() === 3 && (clone $entries)->distinct()->count('work_package_id') === 2 && (clone $entries)->where('status', 'draft')->count() === 1 && (int) (clone $entries)->where('status', 'approved')->sum('duration_minutes') === 150);

    // The status report rights (BL-060) went to the system roles and the project lead, not to the others.
    $rights = ['projects.reports.manage', 'projects.reports.approve', 'projects.reports.send'];
    $holds = fn (Role|ProjectRole $role): array => array_values(array_intersect($rights, $role->permissionKeys()));
    foreach (['admin', 'controller'] as $key) {
        check("role {$key} got the three status report rights", $holds(Role::query()->where('key', $key)->firstOrFail()) === $rights);
    }
    check('project role project_lead got the three status report rights', $holds(ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->firstOrFail()) === $rights);
    check('project role project_member got none of them', $holds(ProjectRole::query()->where('key', 'project_member')->firstOrFail()) === []);
    check('the three rights are in the permission catalog', DB::table('permissions')->whereIn('key', $rights)->count() === 3);
    // The steps this update brings; a start version that has a step already ran it before the company was there.
    $steps = [...($since('0.30.0') ? [] : ['users.light_rules_by_hand']), ...($since('0.29.0') ? [] : ['bank.cash.write', 'role.tax_adviser', 'role.service_agent', 'role.product_owner']), ...($since('0.16.0') ? [] : ['projects.reports', 'projects.reports.send'])];
    check('the upgrade steps are marked once for the tenant', DB::table('tenant_upgrades')->where('tenant_id', $tenant->id)->whereIn('step', $steps)->count() === count($steps));
    $adviser = Role::query()->where('key', 'tax_adviser')->get();
    check('the tax adviser role came once, only with rights to view, and nobody holds it', $adviser->count() === 1 && array_filter($adviser[0]->permissionKeys(), fn (string $right): bool => ! str_ends_with($right, '.view')) === []
        && ! DB::table('user_roles')->where('role_id', $adviser[0]->id)->exists());
    $new = Role::query()->whereIn('key', ['service_agent', 'product_owner'])->get();
    check('the roles service agent and product owner came once, and nobody holds them', $new->count() === 2 && ! DB::table('user_roles')->whereIn('role_id', $new->pluck('id'))->exists());
    // The setup guide opens by itself for new companies only (S-1713), and a new module waits for its switch (S-1727).
    if ($since('0.17.0')) {
        skip('setup guide and module Bank (the start version has both)');
    } else {
        check('companies from before are not sent to the setup guide', ! DB::table('tenants')->whereNull('setup_offered_at')->exists());
        check('the module Bank is not switched on by the update', ! DB::table('tenant_modules')->where('module_key', 'bank')->where('enabled', true)->exists());
    }
    // Who changes a person has to hold everything the person was given, so administrators must not lack a right of a project role.
    check('administrators hold every right that a role in a project gives', array_diff(DB::table('project_role_permissions')->distinct()->pluck('permission_key')->all(), Role::query()->where('key', 'admin')->sole()->permissionKeys()) === []);
    $custom = Role::query()->where('key', 'upgrade-custom')->firstOrFail();
    check('a custom role that managed projects got none and keeps its own', $holds($custom) === [] && $custom->permissionKeys() === ['projects.manage', 'projects.view', 'timesheets.view']);

    // keep_packages_under_timers (BL-103): the rows survived and the database now refuses.
    $package = fn (string $name): object => DB::table('work_packages')->where('tenant_id', $tenant->id)->where('name', "Upgrade {$name}")->first() ?? throw new RuntimeException("The work package {$name} of the seed is gone.");
    // A package with a timer or a recurring booking is not removed with it; before, the delete cascaded.
    $refused = function (object $package, string $table): bool {
        try {
            DB::transaction(fn () => DB::table('work_packages')->where('tenant_id', $package->tenant_id)->where('id', $package->id)->delete());
        } catch (QueryException $e) {
            // SQLite does not name the table.
            return str_starts_with((string) $e->getCode(), '23') && (DB::getDriverName() === 'sqlite' || str_contains($e->getMessage(), $table));
        }

        return false;
    };

    $timerPackage = $package('timer');
    check('the running timer survived the update', DB::table('timers')->where('user_id', $worker->id)->where('work_package_id', $timerPackage->id)->exists());
    check('a work package under a timer cannot be removed any more', $refused($timerPackage, 'timers'));
    check('the package and the timer are still there after the refusal', DB::table('work_packages')->where('id', $timerPackage->id)->exists() && DB::table('timers')->where('user_id', $worker->id)->where('work_package_id', $timerPackage->id)->exists());

    if ($since('0.13.0')) {
        $recurringPackage = $package('recurring');
        $rule = DB::table('recurring_bookings')->where('user_id', $worker->id)->where('work_package_id', $recurringPackage->id)->first();
        check('the recurring booking survived the update with its answers', $rule !== null && DB::table('recurring_booking_answers')->where('recurring_booking_id', $rule->id)->count() === 2 && DB::table('recurring_booking_answers')->where('recurring_booking_id', $rule->id)->where('booked', false)->count() === 1);
        check('a work package under a recurring booking cannot be removed any more', $refused($recurringPackage, 'recurring_bookings'));
        check('the package, the booking and its answers are still there after the refusal', DB::table('work_packages')->where('id', $recurringPackage->id)->exists() && DB::table('recurring_bookings')->where('id', $rule?->id)->exists() && DB::table('recurring_booking_answers')->where('recurring_booking_id', $rule?->id)->count() === 2);
    } else {
        skip('recurring bookings (the start version has none)');
    }

    // Not too strict: a package nothing hangs on is removed as before.
    $spare = $package('spare');
    check('a work package that nothing hangs on can still be removed', DB::table('work_packages')->where('id', $spare->id)->delete() === 1);

    // The project lead is still a lead (the license type of the person is compared with the rows before).
    $lead = User::query()->where('email', 'upgrade-lead@example.test')->firstOrFail();
    check('the project lead keeps the role in the project', DB::table('project_members')->where('user_id', $lead->id)->where('project_role_id', ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id)->exists());
});

exit($failed === 0 ? 0 : 1);
