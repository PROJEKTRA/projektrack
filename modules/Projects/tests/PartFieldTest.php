<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFieldValue;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\WorkPackage;

/*
 * S-1811 and S-1812: own fields of the company on work packages and contracts. Both by the same tests:
 * the rules are the same.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->admin = partUser('admin');
    $this->actingAs($this->admin)->post('/projects', ['name' => 'Operations', 'company_id' => $this->company->id, 'billing_model' => 'time_and_material', 'currency' => 'EUR'])->assertSessionHasNoErrors();
    $this->project = Project::query()->sole();
});

function partUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function partLead(): User
{
    $lead = partUser('project_lead');
    ProjectMember::query()->create(['project_id' => test()->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    // What a lead may do with contracts depends on the company; here they may.
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    DB::table('project_role_permissions')->insertOrIgnore(['tenant_id' => $lead->tenant_id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id, 'permission_key' => 'projects.contracts.manage']);
    app()->forgetScopedInstances();

    return $lead;
}

/** @return array<string, string> ids of the fields by name */
function partDefine(string $object): array
{
    test()->actingAs(test()->admin)->put('/projects/fields', ['object' => $object, 'fields' => [
        ['name' => 'Cost centre', 'type' => 'text', 'required' => true],
        ['name' => 'Region', 'type' => 'select', 'options' => ['North', 'South'], 'in_list' => true],
        ['name' => 'Margin note', 'type' => 'text', 'restricted' => true],
    ]])->assertSessionHasNoErrors()->assertRedirect("/projects/fields?object={$object}");
    app()->forgetScopedInstances();

    return ProjectField::query()->where('object', $object)->pluck('id', 'name')->all();
}

/** @param array<string, string|null> $values by field name */
function partSave(string $object, array $values, ?string $id = null): TestResponse
{
    $ids = ProjectField::query()->where('object', $object)->pluck('id', 'name')->all();
    $fields = [];
    foreach ($values as $name => $value) {
        $fields[$ids[$name]] = $value;
    }
    $url = '/projects/'.test()->project->id.($object === 'contract' ? '/contracts' : '/work-packages').($id === null ? '' : "/{$id}");
    $input = $object === 'contract'
        ? ['number' => $id === null ? 'SOW-'.uniqid() : 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]
        : ['name' => 'Consulting', 'billable' => true];

    return test()->json($id === null ? 'POST' : 'PUT', $url, [...$input, 'fields' => $fields]);
}

function partShown(string $object): array
{
    $page = test()->getJson('/projects/'.test()->project->id, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk();

    return ['row' => $page->json('props.project.'.($object === 'contract' ? 'contracts' : 'work_packages').'.0.fields'), 'meta' => array_column($page->json('props.form.'.($object === 'contract' ? 'contractFields' : 'packageFields')), 'name'), 'raw' => (string) $page->getContent()];
}

function partRow(string $object): Contract|WorkPackage
{
    return $object === 'contract' ? Contract::query()->latest('id')->firstOrFail() : WorkPackage::query()->latest('id')->firstOrFail();
}

dataset('parts', ['work_package', 'contract']);

it('keeps the fields of projects, work packages and contracts apart (S-1811, S-1812)', function (string $object) {
    $ids = partDefine($object);
    expect($ids)->toHaveCount(3)->and(ProjectField::query()->where('object', 'project')->count())->toBe(0)
        // Only projects have a list with columns.
        ->and(ProjectField::query()->where('in_list', true)->count())->toBe(0);
    $this->put('/projects/fields', ['fields' => [['name' => 'Cost centre', 'type' => 'number']]])->assertSessionHasNoErrors()->assertRedirect('/projects/fields');
    expect(ProjectField::query()->where('object', $object)->count())->toBe(3);
    // A field of one kind is unknown to the others.
    $this->put('/projects/fields', ['object' => 'project', 'fields' => [['id' => $ids['Region'], 'name' => 'Region', 'type' => 'select', 'options' => ['x']]]])->assertSessionHasErrors('fields.0.id');
    $this->put('/projects/fields', ['object' => 'invoice', 'fields' => []])->assertSessionHasErrors('object');
    $this->actingAs(partUser('controller'))->put('/projects/fields', ['object' => $object, 'fields' => []])->assertForbidden();
})->with('parts');

it('asks for a required field in the window, checks the values and keeps them (S-1811, S-1812)', function (string $object) {
    partDefine($object);
    $fields = ProjectField::query()->where('object', $object)->pluck('id', 'name');
    partSave($object, [])->assertJsonValidationErrors("fields.{$fields['Cost centre']}");
    partSave($object, ['Cost centre' => 'K-1', 'Region' => 'West'])->assertJsonValidationErrors("fields.{$fields['Region']}");
    expect($object === 'contract' ? Contract::query()->count() : WorkPackage::query()->count())->toBe(0);

    partSave($object, ['Cost centre' => 'K-1', 'Region' => 'North'])->assertRedirect();
    $row = partRow($object);
    expect(partShown($object)['row'])->toEqual([$fields['Cost centre'] => 'K-1', $fields['Region'] => 'North']);
    partSave($object, ['Cost centre' => 'K-2', 'Region' => null], $row->id)->assertRedirect();
    app()->forgetScopedInstances();
    expect(partShown($object)['row'])->toEqual([$fields['Cost centre'] => 'K-2']);
    partSave($object, ['Cost centre' => ''], $row->id)->assertJsonValidationErrors("fields.{$fields['Cost centre']}");
    // The names and ids of what changed, never the values.
    $entry = AuditEntry::query()->where('action', "projects.{$object}.fields_changed")->orderByDesc('seq')->firstOrFail();
    expect($entry->contextData()['fields'])->toEqual(['Cost centre', 'Region'])->and($entry->context)->not->toContain('K-2');

    // A field that is removed takes its values along.
    $this->put('/projects/fields', ['object' => $object, 'fields' => []])->assertSessionHasNoErrors();
    expect(ProjectFieldValue::query()->count())->toBe(0);
})->with('parts');

it('hides a restricted field and its value from who may not see it: page, API and history (S-1811, S-1812)', function (string $object) {
    $ids = partDefine($object);
    partSave($object, ['Cost centre' => 'K-1', 'Margin note' => 'twelve percent'])->assertRedirect();
    $row = partRow($object);
    expect(partShown($object)['raw'])->toContain('twelve percent');
    partSave($object, ['Margin note' => 'thirteen percent'], $row->id)->assertRedirect();

    $lead = partLead();
    $this->actingAs($lead);
    $shown = partShown($object);
    expect($shown['raw'])->not->toContain('Margin')->not->toContain('teen percent')->not->toContain($ids['Margin note'])
        ->and($shown['meta'])->toBe(['Cost centre', 'Region']);
    partSave($object, ['Margin note' => 'none'], $row->id)->assertJsonValidationErrors('fields');
    partSave($object, ['Cost centre' => 'K-3'], $row->id)->assertRedirect();
    expect(ProjectFieldValue::query()->where('project_field_id', $ids['Margin note'])->sole()->value)->toBe('thirteen percent');

    $token = app(ApiTokens::class)->create($lead, 't', ['projects:read', 'projects:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $url = "/api/v1/projects/{$this->project->id}";
    foreach ([$url, "{$url}/history", '/api/v1/projects/latest-changes'] as $address) {
        $text = (string) $this->withToken($token)->getJson($address)->assertOk()->getContent();
        expect($text)->not->toContain('Margin')->not->toContain('teen percent')->not->toContain($ids['Margin note']);
    }
    // The change of the restricted field alone is not told, the one after it is.
    expect($this->getJson("{$url}/history")->json('data.0'))->toMatchArray(['action' => 'fields_changed', 'fields' => ['Cost centre']])
        ->and($this->getJson("{$url}/history")->json('data.1.action'))->not->toBe('created');
    $fill = $url.($object === 'contract' ? '/contracts/' : '/work-packages/')."{$row->id}/fields";
    $this->putJson($fill, ['fields' => [$ids['Margin note'] => 'x']])->assertUnprocessable();
    $this->putJson($fill, ['fields' => [$ids['Region'] => 'South']])->assertOk()->assertExactJson(['fields' => [$ids['Cost centre'] => 'K-3', $ids['Region'] => 'South']]);
})->with('parts');

it('lets only who may change the part fill in its fields, in the own project and company (S-1811, S-1812)', function (string $object) {
    $ids = partDefine($object);
    partSave($object, ['Cost centre' => 'K-1'])->assertRedirect();
    $row = partRow($object);
    $token = fn (User $user): string => tap(app(ApiTokens::class)->create($user, 't', ['projects:read', 'projects:write'], 30)['secret'], fn () => app('auth')->forgetGuards());
    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['core.api_tokens.manage']);
    $path = ($object === 'contract' ? '/contracts/' : '/work-packages/')."{$row->id}/fields";
    $this->withToken($token(partUser('project_lead')))->putJson("/api/v1/projects/{$this->project->id}{$path}", ['fields' => [$ids['Region'] => 'South']])->assertForbidden();

    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn () => ProjectField::query()->create(['object' => $object, 'name' => 'Theirs', 'type' => 'text', 'sort_order' => 0]));
    app()->forgetScopedInstances();
    $this->withToken($token($this->admin))->putJson("/api/v1/projects/{$this->project->id}{$path}", ['fields' => [$foreign->id => 'x']])->assertUnprocessable();
})->with('parts');

it('takes the values of work packages into a template, without what the starter or reader may not see (S-1811)', function () {
    $ids = partDefine('work_package');
    partSave('work_package', ['Cost centre' => 'K-1', 'Region' => 'North', 'Margin note' => 'twelve percent'])->assertRedirect();
    $this->post("/projects/{$this->project->id}/template", ['name' => 'Ours'])->assertSessionHasNoErrors();
    $key = ProjectTemplate::query()->sole()->id;
    // A choice that was taken back is no longer filled in.
    ProjectField::query()->whereKey($ids['Region'])->update(['options' => ['South']]);
    app()->forgetScopedInstances();
    $values = function (User $by) use ($key): array {
        $this->actingAs($by)->post("/projects/templates/{$key}/projects", ['name' => 'Again', 'company_id' => $this->company->id, 'billing_model' => 'time_and_material', 'currency' => 'EUR'])->assertSessionHasNoErrors()->assertRedirect();
        app()->forgetScopedInstances();
        $package = WorkPackage::query()->where('project_id', Project::query()->latest('id')->firstOrFail()->id)->sole();

        return ProjectFieldValue::query()->where('work_package_id', $package->id)->pluck('value', 'project_field_id')->all();
    };
    expect($values($this->admin))->toEqual([$ids['Cost centre'] => 'K-1', $ids['Margin note'] => 'twelve percent'])
        ->and((string) $this->get("/projects/templates/{$key}")->assertOk()->getContent())->toContain('twelve percent');

    app(RoleManager::class)->grant(Role::query()->where('key', 'project_lead')->firstOrFail(), ['projects.create', 'core.api_tokens.manage']);
    app()->forgetScopedInstances();
    expect($values($lead = partUser('project_lead')))->toEqual([$ids['Cost centre'] => 'K-1']);
    expect((string) $this->actingAs($lead)->get("/projects/templates/{$key}")->assertOk()->getContent())->not->toContain('twelve percent')->not->toContain($ids['Margin note'])->toContain('K-1');

    // Whoever starts a project leads it: a right that comes only with that role opens nothing of the template (review of 0.26).
    DB::table('project_role_permissions')->insert(['tenant_id' => $lead->tenant_id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id, 'permission_key' => 'projects.budget.view']);
    app()->forgetScopedInstances();
    expect($values(partUser('project_lead')))->toEqual([$ids['Cost centre'] => 'K-1']);

    $token = app(ApiTokens::class)->create($lead, 't', ['projects:read'], 30)['secret'];
    app('auth')->forgetGuards();
    expect((string) $this->withToken($token)->getJson("/api/v1/projects/templates/{$key}")->assertOk()->getContent())->not->toContain('twelve percent')->toContain('K-1');
});

it('changes only what is sent when a card is moved, and leaves packages from a spreadsheet to be filled in later (S-1811)', function () {
    partDefine('work_package');
    partSave('work_package', ['Cost centre' => 'K-1'])->assertRedirect();
    $row = partRow('work_package');
    $this->put("/projects/{$this->project->id}/work-packages/{$row->id}", ['status' => 'closed'])->assertSessionHasNoErrors()->assertRedirect();
    expect($row->refresh()->status)->toBe('closed')->and(ProjectFieldValue::query()->sole()->value)->toBe('K-1');
});
