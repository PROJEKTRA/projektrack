<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Plan;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

/*
 * BL-055: several work packages from rows copied out of a spreadsheet, all or
 * none, and taking them back.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->lead = pasteUser('admin');
    $this->project = pasteProject();
    $this->base = "/projects/{$this->project->id}/work-packages/paste";
});

function pasteUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function pasteProject(string $number = 'P-00001'): Project
{
    $company = Company::query()->firstOrCreate(['number' => 'C-00001'], ['name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);

    return Project::query()->create(['number' => $number, 'name' => 'GG Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

/** @return array<string, string> name => code, in the order of the tree */
function pasteCodes(): array
{
    return WorkPackage::query()->orderBy('path')->pluck('wbs_code', 'name')->all();
}

it('creates all rows with codes, minutes and parents, and records the paste', function () {
    $wbs = app(WorkBreakdown::class);
    $design = $wbs->add($this->project, ['name' => 'Design', 'billable' => true], null);
    $wbs->add($this->project, ['name' => 'Build', 'billable' => true], null);

    $response = $this->actingAs($this->lead)->postJson($this->base, ['rows' => [
        ['name' => 'Wireframes', 'planned_minutes' => 90, 'parent_code' => '1'],
        ['name' => 'Backend', 'planned_minutes' => null, 'parent_code' => null],
        ['name' => 'API', 'planned_minutes' => 600, 'parent_code' => '2'],
    ]])->assertCreated()->assertJsonCount(3, 'packages');

    expect(pasteCodes())->toBe(['Design' => '1', 'Wireframes' => '1.1', 'Build' => '2', 'API' => '2.1', 'Backend' => '3'])
        ->and(WorkPackage::query()->where('name', 'Wireframes')->sole()->parent_id)->toBe($design->id)
        ->and(WorkPackage::query()->where('name', 'API')->sole()->planned_minutes)->toBe(600)
        ->and(WorkPackage::query()->whereNotNull('paste_id')->distinct()->pluck('paste_id')->all())->toBe([$response->json('paste_id')])
        ->and($response->json('packages.0.wbs_code'))->toBe('1.1');
    // Each package is also created in the history of the project, as one made by hand.
    expect(AuditEntry::query()->where('action', 'projects.work_package.created')->where('subject_type', 'work_packages')->count())->toBe(3);
    $entry = AuditEntry::query()->where('action', 'projects.work_package.pasted')->sole();
    expect($entry->contextData())->toMatchArray(['paste_id' => $response->json('paste_id'), 'count' => 3]);
});

it('creates nothing when one row is wrong', function (array $row, string $field) {
    $this->actingAs($this->lead)->postJson($this->base, ['rows' => [['name' => 'Fine', 'planned_minutes' => 60], $row]])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(WorkPackage::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'projects.work_package.pasted')->count())->toBe(0);
})->with([
    'empty name' => [['name' => '   '], 'rows.1.name'],
    'name too long' => [['name' => str_repeat('x', 192)], 'rows.1.name'],
    'minutes with a fraction' => [['name' => 'x', 'planned_minutes' => 1.5], 'rows.1.planned_minutes'],
    'minutes as text' => [['name' => 'x', 'planned_minutes' => '1:30'], 'rows.1.planned_minutes'],
    'negative minutes' => [['name' => 'x', 'planned_minutes' => -1], 'rows.1.planned_minutes'],
    'unknown parent' => [['name' => 'x', 'parent_code' => '7'], 'rows.1.parent_code'],
]);

it('takes at most 200 rows and at least one', function () {
    $this->actingAs($this->lead);
    $row = ['name' => 'x'];
    $this->postJson($this->base, ['rows' => array_fill(0, 201, $row)])->assertUnprocessable()->assertJsonValidationErrors('rows');
    $this->postJson($this->base, ['rows' => []])->assertUnprocessable()->assertJsonValidationErrors('rows');
    expect(WorkPackage::query()->count())->toBe(0);

    $this->postJson($this->base, ['rows' => array_fill(0, 200, $row)])->assertCreated();
    expect(WorkPackage::query()->count())->toBe(200)->and(WorkPackage::query()->where('wbs_code', '200')->exists())->toBeTrue();
});

it('refuses a paste below the deepest level and creates nothing', function () {
    $this->actingAs($this->lead);
    $code = '';
    foreach (range(1, WorkPackage::MAX_DEPTH) as $level) {
        $this->postJson($this->base, ['rows' => [['name' => "Level {$level}", 'parent_code' => $code === '' ? null : $code]]])->assertCreated();
        $code .= ($code === '' ? '' : '.').'1';
    }
    $deepest = trim($code, '.');

    $this->postJson($this->base, ['rows' => [['name' => 'Too deep', 'parent_code' => $deepest]]])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    expect(WorkPackage::query()->count())->toBe(WorkPackage::MAX_DEPTH);
});

it('lets only those who change the work breakdown paste and undo', function () {
    $employee = pasteUser('employee');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $employee->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    $paste = $this->actingAs($this->lead)->postJson($this->base, ['rows' => [['name' => 'One']]])->assertCreated()->json('paste_id');

    foreach ([$employee, pasteUser('employee')] as $user) {
        app()->forgetScopedInstances();
        $this->actingAs($user)->postJson($this->base, ['rows' => [['name' => 'Two']]])->assertStatus(403);
        $this->postJson("{$this->base}/undo", ['paste_id' => $paste])->assertStatus(403);
    }
    expect(WorkPackage::query()->pluck('name')->all())->toBe(['One']);
});

it('undoes exactly the packages of the paste and numbers the rest as before', function () {
    $wbs = app(WorkBreakdown::class);
    $wbs->add($this->project, ['name' => 'Design', 'billable' => true], null);
    $this->actingAs($this->lead);
    $first = $this->postJson($this->base, ['rows' => [['name' => 'A', 'parent_code' => '1'], ['name' => 'B']]])->assertCreated()->json('paste_id');
    $second = $this->postJson($this->base, ['rows' => [['name' => 'C']]])->assertCreated()->json('paste_id');
    expect(pasteCodes())->toBe(['Design' => '1', 'A' => '1.1', 'B' => '2', 'C' => '3']);

    $this->postJson("{$this->base}/undo", ['paste_id' => $first])->assertOk()->assertExactJson(['removed' => 2]);

    expect(pasteCodes())->toBe(['Design' => '1', 'C' => '2'])
        ->and(WorkPackage::query()->where('paste_id', $second)->count())->toBe(1);
    expect(AuditEntry::query()->where('action', 'projects.work_package.paste_undone')->sole()->contextData())->toMatchArray(['paste_id' => $first, 'count' => 2]);

    // Once only; an identifier that is none is missing.
    $this->postJson("{$this->base}/undo", ['paste_id' => $first])->assertNotFound();
    $this->postJson("{$this->base}/undo", ['paste_id' => 'nope'])->assertUnprocessable();
});

it('refuses the undo and removes nothing while something hangs on the packages', function (Closure $change) {
    $this->actingAs($this->lead);
    $paste = $this->postJson($this->base, ['rows' => [['name' => 'A'], ['name' => 'B']]])->assertCreated()->json('paste_id');
    $change(WorkPackage::query()->where('name', 'A')->sole(), $this);

    $this->postJson("{$this->base}/undo", ['paste_id' => $paste])->assertUnprocessable()->assertJsonValidationErrors('paste_id');

    expect(WorkPackage::query()->where('paste_id', $paste)->count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'projects.work_package.paste_undone')->count())->toBe(0);
})->with([
    'a package added below' => [function (WorkPackage $a, $test) {
        $test->postJson("/projects/{$a->project_id}/work-packages", ['name' => 'Below', 'parent_id' => $a->id, 'billable' => true]);
    }],
    'a package pasted below' => [function (WorkPackage $a, $test) {
        $test->postJson("/projects/{$a->project_id}/work-packages/paste", ['rows' => [['name' => 'Below', 'parent_code' => $a->wbs_code]]])->assertCreated();
    }],
    'a milestone' => [function (WorkPackage $a) {
        Milestone::query()->create(['project_id' => $a->project_id, 'work_package_id' => $a->id, 'name' => 'Go live', 'due_date' => '2026-12-01', 'status' => 'open', 'billing_relevant' => false]);
    }],
    'a dependency' => [function (WorkPackage $a) {
        $milestone = Milestone::query()->create(['project_id' => $a->project_id, 'name' => 'Go live', 'due_date' => '2026-12-01', 'status' => 'open', 'billing_relevant' => false]);
        app(Plan::class)->link(Project::query()->findOrFail($a->project_id), "package:{$a->id}", "milestone:{$milestone->id}", 'FS', 0, test()->lead);
    }],
    'work of another module' => [function (WorkPackage $a) {
        app()->bind(PackageUse::class, fn () => new class($a->id) implements PackageUse
        {
            public function __construct(private readonly string $id) {}

            public function used(array $packageIds): array
            {
                return array_values(array_intersect($packageIds, [$this->id]));
            }
        });
    }],
]);

it('works over the API with the scope projects:write', function () {
    $secret = app(ApiTokens::class)->create($this->lead, 'w', ['projects:read', 'projects:write'], 30)['secret'];
    $url = "/api/v1/projects/{$this->project->id}/work-packages/paste";

    $paste = $this->withToken($secret)->postJson($url, ['rows' => [['name' => 'A', 'planned_minutes' => 30]]])->assertCreated()->assertJsonPath('packages.0.planned_minutes', 30)->json('paste_id');
    $this->postJson("{$url}/undo", ['paste_id' => $paste])->assertOk()->assertExactJson(['removed' => 1]);
    expect(WorkPackage::query()->count())->toBe(0);

    $reader = app(ApiTokens::class)->create($this->lead, 'r', ['projects:read'], 30)['secret'];
    $this->app['auth']->forgetGuards();
    $this->withToken($reader)->postJson($url, ['rows' => [['name' => 'A']]])->assertForbidden();
    expect(WorkPackage::query()->count())->toBe(0);
});

it('never reaches the packages or the project of another tenant', function () {
    $other = Tenant::factory()->create();
    [$foreign, $paste] = app(TenantContext::class)->run($other, function () {
        $project = pasteProject('P-00001');
        $package = app(WorkBreakdown::class)->paste($project, [['name' => 'Foreign', 'planned_minutes' => null, 'parent_code' => null]], '01jd8qa2h6w4c8e0g2j4m6n8q0');

        return [$project, $package[0]->paste_id];
    });
    $this->actingAs($this->lead);

    // A project of another tenant is missing, whatever is sent to it.
    $this->postJson("/projects/{$foreign->id}/work-packages/paste", ['rows' => [['name' => 'x']]])->assertNotFound();
    $this->postJson("/projects/{$foreign->id}/work-packages/paste/undo", ['paste_id' => $paste])->assertNotFound();
    // The paste of another tenant is none of the own project, and its parent codes are not read.
    $this->postJson("{$this->base}/undo", ['paste_id' => $paste])->assertNotFound();
    $this->postJson($this->base, ['rows' => [['name' => 'x', 'parent_code' => '1']]])->assertUnprocessable()->assertJsonValidationErrors('rows.0.parent_code');

    expect(WorkPackage::query()->count())->toBe(0)
        ->and(app(TenantContext::class)->run($other, fn (): array => WorkPackage::query()->pluck('name')->all()))->toBe(['Foreign']);
});

it('never undoes the paste of another project of the same tenant', function () {
    $this->actingAs($this->lead);
    $second = pasteProject('P-00002');
    $paste = $this->postJson("/projects/{$second->id}/work-packages/paste", ['rows' => [['name' => 'Elsewhere']]])->assertCreated()->json('paste_id');

    $this->postJson("{$this->base}/undo", ['paste_id' => $paste])->assertNotFound();

    expect(WorkPackage::query()->where('project_id', $second->id)->count())->toBe(1);
});
