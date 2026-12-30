<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Crm\Domain\Company;
use Modules\Planning\Domain\Allocation;
use Modules\Planning\Domain\Allocations;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;

/*
 * The company of the tests of planning: Selma leads "Website" only, Emir works in "Website" and "App", Tarik in "App",
 * Amra has the right for the company. Everybody works 40 hours a week; it is Monday, 8.3.2027.
 */

function plLicense(): void
{
    $file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2028-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2028-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 40, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    @unlink($file);
}

function plWorld(): void
{
    $test = test();
    $test->travelTo('2027-03-08 09:00:00');
    $test->withoutVite();
    app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'EUR', 'timezone' => 'Europe/Sarajevo']);
    plLicense();
    foreach (['projects', 'timesheets', 'absences', 'rates', 'planning'] as $module) {
        app(TenantModules::class)->enable($module);
        app()->forgetScopedInstances();
    }
    $test->customer = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $test->website = plProject('Website');
    $test->app_ = plProject('App');
    $test->build = plPackage($test->website, 'Build');
    $test->design = plPackage($test->website, 'Design', 2400);
    $test->screens = plPackage($test->app_, 'Screens');
    $test->selma = plUser('Selma', [], [[$test->website, 'project_lead']]);
    $test->emir = plUser('Emir', [], [[$test->website, 'project_member'], [$test->app_, 'project_member']]);
    $test->tarik = plUser('Tarik', [], [[$test->app_, 'project_member']]);
    $test->amra = plUser('Amra', ['projects.view', 'planning.view', 'planning.plan', 'core.settings.manage', 'absences.manage']);
    app(Settings::class)->save('absences', ['region' => 'none', 'vacation_days' => 20, 'second_step' => false, 'deputies_decide' => false, 'hourly' => false], $test->amra);
    foreach ([$test->selma, $test->emir, $test->tarik, $test->amra] as $person) {
        plWeek($person, [480, 480, 480, 480, 480, 0, 0]);
    }
}

/** @param list<int> $minutes from Monday to Sunday */
function plWeek(User $person, array $minutes, string $from = '2027-01-01'): void
{
    app(WorkingTimes::class)->set($person, $from, $minutes, test()->amra);
}

function plProject(string $name): Project
{
    return Project::query()->create(['number' => 'P-'.str_pad((string) (Project::query()->count() + 1), 5, '0', STR_PAD_LEFT), 'name' => $name, 'company_id' => test()->customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function plPackage(Project $project, string $name, ?int $planned = null): WorkPackage
{
    $n = WorkPackage::query()->where('project_id', $project->id)->count() + 1;

    return WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => (string) $n, 'path' => "00{$n}", 'sort_order' => $n, 'name' => $name, 'status' => 'open', 'billable' => true, 'planned_minutes' => $planned]);
}

/**
 * @param  list<string>  $rights  in the whole company
 * @param  list<array{0: Project, 1: string}>  $in  projects and the role there
 */
function plUser(string $name, array $rights = [], array $in = []): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name, 'created_at' => '2026-01-01 08:00:00']);
    $role = Role::query()->create(['key' => 'pl_'.strtolower($name), 'name' => $name])->refresh();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage', ...$rights]);
    app(RoleManager::class)->assign($user, $role);
    foreach ($in as [$project, $as]) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $as)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user->refresh();
}

/** The company shows figures as it says here (S-2037); Selma and Amra get the right to see those of single people. */
function plShow(string $step, User ...$to): void
{
    $settings = app(Settings::class);
    $settings->save('timesheets', [...$settings->values('timesheets'), 'people_figures' => $step], test()->amra);
    foreach ($to as $user) {
        app(RoleManager::class)->grant(Role::query()->where('key', 'pl_'.strtolower($user->name))->firstOrFail(), ['timesheets.view', 'timesheets.view_utilization']);
    }
    app()->forgetScopedInstances();
}

function plAway(User $person, string $day, string $status = 'approved', string $type = 'vacation', int $halves = 2): void
{
    $request = AbsenceRequest::query()->create(['user_id' => $person->id, 'type' => $type, 'start_date' => $day, 'end_date' => $day, 'half_start' => $halves === 1, 'half_end' => false, 'halves' => $halves, 'status' => $status]);
    AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $person->id, 'day' => $day, 'halves' => $halves]);
}

/** @return array<string, mixed> */
function plInput(WorkPackage $package, User $person, string $from, string $to, ?int $minutes, array $more = []): array
{
    return ['work_package_id' => $package->id, 'user_id' => $person->id, 'start_date' => $from, 'end_date' => $to, ...($minutes === null ? [] : ['minutes' => $minutes]), ...$more];
}

/** Planned by somebody with the right for the company, past the checks of the page. */
function plPlan(WorkPackage $package, User $person, string $from, string $to, ?int $minutes, array $more = []): Allocation
{
    return app(Allocations::class)->save(null, $package, ['minutes' => null, 'minutes_per_week' => null, 'tentative' => false, ...plInput($package, $person, $from, $to, $minutes, $more)], test()->amra);
}

/** @return array<string, int> */
function plDays(Allocation $allocation): array
{
    $days = [];
    foreach ($allocation->days()->get() as $day) {
        $days[$day->day->toDateString()] = $day->minutes;
    }

    return $days;
}

/** @param list<string> $scopes */
function plApi(User $user, array $scopes = ['planning:read', 'planning:write']): void
{
    app()->forgetScopedInstances();
    Sanctum::actingAs($user->refresh(), $scopes);
}
