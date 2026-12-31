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
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Domain\Company;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\Products;
use Modules\Product\Domain\Release;
use Modules\Product\Domain\ReleasePlan;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * The company of the tests of products (E19): a license of the Business edition, the projects App and Backend whose
 * teams build Order App, and people with different rights.
 */

function pdLicense(): void
{
    $file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2028-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2028-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 20, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    @unlink($file);
}

/** The license is not there any more, as after its days of grace. */
function pdEndLicense(): void
{
    DB::table('instance_licenses')->update(['is_active' => false]);
    app()->forgetScopedInstances();
}

/** App, Backend and Website, with Selma, who leads the product, and Emir, who works in App. */
function pdWorld(string $now = '2027-01-04 09:00:00'): void
{
    $test = test();
    $test->travelTo($now);
    // The pages are not built for these tests.
    $test->withoutVite();
    app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'EUR', 'timezone' => 'Europe/Sarajevo']);
    pdLicense();
    foreach (['projects', 'work', 'product'] as $module) {
        app(TenantModules::class)->enable($module);
        app()->forgetScopedInstances();
    }
    $test->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Muster GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $test->app_ = pdProject('App');
    $test->backend = pdProject('Backend');
    $test->website = pdProject('Website');
    $test->selma = pdUser('Selma', ['product.view', 'product.manage', 'product.ideas.submit', 'product.ideas.manage', 'product.roadmaps.share', 'projects.view', 'work.view', 'work.create', 'work.edit']);
    $test->emir = pdUser('Emir', ['product.view', 'product.ideas.submit'], [$test->app_, $test->backend]);
    $test->amra = pdUser('Amra', []);
}

function pdProject(string $name): Project
{
    return Project::query()->create(['number' => 'P-'.str_pad((string) (Project::query()->count() + 1), 5, '0', STR_PAD_LEFT), 'name' => $name, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

/**
 * @param  list<string>  $rights  in the whole company
 * @param  list<Project>  $in  projects the person is a member of
 */
function pdUser(string $name, array $rights, array $in = []): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    $role = Role::query()->create(['key' => 'pd_'.strtolower($name), 'name' => $name])->refresh();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage', ...$rights]);
    app(RoleManager::class)->assign($user, $role);
    foreach ($in as $project) {
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

/** @param list<Project>|null $projects null for App and Backend */
function pdProduct(string $name = 'Order App', string $key = 'ORD', ?array $projects = null, string $measure = 'points'): Product
{
    $ids = array_map(fn (Project $p): string => $p->id, $projects ?? [test()->app_, test()->backend]);

    return app(Products::class)->save(null, ['name' => $name, 'key' => $key, 'description' => null, 'responsible_id' => test()->selma->id, 'color' => 'blue', 'measure' => $measure], $ids, test()->selma);
}

/** @param array<string, mixed> $values */
function pdTask(Project $project, string $title, array $values = [], string $type = 'task'): Issue
{
    $id = array_find(app(IssueTypes::class)->all(), fn ($t): bool => $t->standard === $type)->id;

    return app(Issues::class)->create($project->id, ['title' => $title, 'issue_type_id' => $id, ...$values], [], test()->selma);
}

function pdDone(Issue $task): void
{
    app(Issues::class)->move($task->id, 'done', true, null, test()->selma);
}

/** @param array<string, mixed> $values */
function pdInitiative(Product $product, string $title, array $values = []): Initiative
{
    return app(Initiatives::class)->save($product, null, ['title' => $title, 'description' => null, 'goal_id' => null, 'responsible_id' => null, 'state' => 'planned', 'starts_on' => null, 'ends_on' => null, 'horizon' => 'later', ...$values], test()->selma);
}

/** @return array<string, mixed> an initiative as Selma reads it, or somebody else */
function pdInitiativeRow(Initiative $initiative, ?User $user = null): array
{
    return app(Initiatives::class)->read(Product::query()->findOrFail($initiative->product_id), [$initiative->refresh()->load('items')], $user ?? test()->selma)[0];
}

function pdRelease(string $version = '1.4', array $more = []): Release
{
    return app(ReleasePlan::class)->save(test()->product, null, ['name' => 'Order App', 'version' => $version, 'description' => null, 'state' => 'planned', 'starts_on' => '2027-03-01', 'planned_on' => '2027-04-30', ...$more], test()->selma);
}

/** Many tasks like this one, written at once; the values may depend on the number. */
function pdCopies(Issue $task, int $from, int $to, ?callable $more = null): void
{
    $row = (array) DB::table('issues')->where('id', $task->id)->first();
    foreach (array_chunk(range($from, $to), 25) as $some) {
        DB::table('issues')->insert(array_map(fn (int $n): array => [...$row, 'id' => sprintf('01JD8QA2H6W4C8E0G2%08d', $n), 'no' => $n + 100, ...($more === null ? [] : $more($n))], $some));
    }
}
