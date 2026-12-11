<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkPackage;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\JobRole;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * PRD-AI-08: a draft fills the form and nothing else. PRD-AI-09: what was
 * done on a day, without AI.
 */

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetInstance(InstanceLicense::class);
    foreach (['quotes', 'work', 'quote_drafts'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => 'Admina']);
    app(RoleManager::class)->assign($this->admin, Role::query()->where('key', 'admin')->firstOrFail());
    app()->forgetScopedInstances();
});

it('takes from a draft only what fits the form, and never a price', function () {
    $role = JobRole::query()->create(['name' => 'Consultant']);
    $quote = app(Quotes::class)->create($this->company->id, 'New portal', $this->admin);
    $fake = Mockery::mock(Gateway::class);
    $fake->shouldReceive('available')->andReturn(true);
    $fake->shouldReceive('ask')->once()->withArgs(fn ($user, $use, $data, $task, $locale, $hide) => $use === 'quote_drafts.draft' && str_contains($data['texts'], 'A portal for 50 people') && ! str_contains($data['texts'], 'Demo') && $data['customers'] === 'Customer: Demo' && str_contains($task, 'Consultant') && $hide === ['Demo'])
        ->andReturn(new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', '', ['intro' => ' You get a portal. ', 'closing' => 7, 'lines' => [
            ['kind' => 'hours', 'role' => 'Consultant', 'description' => 'Set up', 'quantity' => 12.5, 'unit' => 'day', 'price' => 999],
            ['kind' => 'hours', 'role' => 'Nobody', 'description' => 'Training', 'quantity' => '4', 'optional' => true],
            ['kind' => 'bribe', 'description' => 'License', 'quantity' => 1, 'unit' => 'box'],
            ['kind' => 'fixed', 'description' => '', 'quantity' => 1], ['kind' => 'fixed', 'description' => 'Minus', 'quantity' => -1], 'text',
        ]]));
    $this->app->instance(Gateway::class, $fake);

    $this->actingAs($this->admin)->postJson("/quotes/{$quote->id}/proposal", [])->assertUnprocessable();
    $this->postJson("/quotes/{$quote->id}/proposal", ['request' => 'A portal for 50 people'])->assertOk()->assertExactJson(['request' => '01JD8QA2H6W4C8E0G2J4L6N8Q0', 'intro' => 'You get a portal.', 'closing' => '', 'lines' => [
        ['kind' => 'hours', 'job_role_id' => $role->id, 'description' => 'Set up', 'quantity' => '12.5', 'unit' => 'hour', 'choice' => 'included'],
        ['kind' => 'hours', 'job_role_id' => null, 'description' => 'Training', 'quantity' => '4', 'unit' => 'hour', 'choice' => 'optional'],
        ['kind' => 'fixed', 'job_role_id' => null, 'description' => 'License', 'quantity' => '1', 'unit' => 'piece', 'choice' => 'included'],
    ]]);
    expect($quote->latest()->lines()->count())->toBe(0);
    $this->get("/quotes/{$quote->id}")->assertInertia(fn ($page) => $page->where('past', []));
});

it('shows what a person did on a day and has not booked', function () {
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Portal', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $package = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Build', 'status' => 'open', 'bookable' => true]);
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $issue = app(Issues::class)->create($project->id, ['title' => 'Login page', 'issue_type_id' => $type, 'work_package_id' => $package->id], [], $this->admin);
    app(Issues::class)->create($project->id, ['title' => 'Without a package', 'issue_type_id' => $type], [], $this->admin);
    $this->travel(1)->hours();
    $this->actingAs($this->admin)->post("/tasks/{$issue->id}/comments", ['body' => 'Done so far'])->assertSessionHasNoErrors();
    $hints = app(DayHints::class);
    expect($hints->of($this->admin, '2026-12-01'))->toBe([['work_package_id' => $package->id, 'text' => 'PORT-1: Login page']])
        ->and($hints->of($this->admin, '2026-12-02'))->toBe([]);
    $other = User::factory()->withTwoFactor()->create();
    expect($hints->of($other, '2026-12-01'))->toBe([]);
});
