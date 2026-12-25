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
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFieldValue;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\Templates;
use Modules\Projects\Domain\WorkPackage;

/*
 * BL-052: own fields of the company on its projects.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
});

function pfUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $changes */
function pfInput(array $changes = []): array
{
    return ['name' => 'GG Operations', 'company_id' => test()->company->id, 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'budget_minutes' => 18000, ...$changes];
}

/** @param list<array<string, mixed>> $fields */
function pfDefine(array $fields, ?User $by = null): TestResponse
{
    return test()->actingAs($by ?? pfUser('admin'))->put('/projects/fields', ['fields' => $fields]);
}

/** The page as the data of the page, so that it needs no built assets. */
function pfPage(string $url): TestResponse
{
    return test()->getJson($url, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
}

/** The fields most tests work with. */
function pfStandard(?User $by = null): array
{
    pfDefine([
        ['name' => 'Cost centre', 'type' => 'text'],
        ['name' => 'Hours cap', 'type' => 'number'],
        ['name' => 'Kickoff', 'type' => 'date'],
        ['name' => 'Region', 'type' => 'select', 'options' => ['North', 'South'], 'in_list' => true],
        ['name' => 'Internal rate', 'type' => 'number', 'restricted' => true],
    ], $by)->assertSessionHasNoErrors();

    return ProjectField::query()->get()->pluck('id', 'name')->all();
}

/** @param array<string, mixed> $values by field name, as the form sends them */
function pfProject(User $by, array $values = [], array $changes = []): Project
{
    $ids = ProjectField::query()->get()->pluck('id', 'name')->all();
    $fields = [];
    foreach ($values as $name => $value) {
        $fields[$ids[$name]] = $value;
    }
    test()->actingAs($by)->post('/projects', pfInput([...$changes, ...($fields === [] ? [] : ['fields' => $fields])]))->assertSessionHasNoErrors();

    return Project::query()->latest('id')->firstOrFail();
}

/** @return array<string, string> what stands in the fields of a project, by field name */
function pfValues(Project $project): array
{
    $names = ProjectField::query()->get()->pluck('name', 'id')->all();

    $values = ProjectFieldValue::query()->where('project_id', $project->id)->get()->mapWithKeys(fn (ProjectFieldValue $v): array => [$names[$v->project_field_id] => $v->value])->all();
    ksort($values);

    return $values;
}

function pfLead(Project $project): User
{
    $lead = pfUser('project_lead');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $lead;
}

function pfToken(User $user, array $scopes, string $role): string
{
    app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    $secret = app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return $secret;
}

it('lets only the rights of the settings define fields, in the order given, and audits their names', function () {
    $this->actingAs(pfUser('controller'));
    pfPage('/projects/fields')->assertForbidden();
    $this->put('/projects/fields', ['fields' => []])->assertForbidden();
    expect(ProjectField::query()->count())->toBe(0);

    $ids = pfStandard();
    expect(ProjectField::query()->orderBy('sort_order')->pluck('name')->all())->toBe(['Cost centre', 'Hours cap', 'Kickoff', 'Region', 'Internal rate'])
        ->and(ProjectField::query()->where('name', 'Internal rate')->sole()->restricted)->toBeTrue()
        ->and(ProjectField::query()->where('name', 'Region')->sole()->options)->toBe(['North', 'South']);
    $entry = AuditEntry::query()->where('action', 'projects.fields.changed')->sole();
    expect($entry->contextData()['added'])->toBe(['Cost centre', 'Hours cap', 'Kickoff', 'Region', 'Internal rate']);

    $this->actingAs(pfUser('admin'));
    pfPage('/projects/fields')->assertOk()->assertJsonPath('component', 'Projects::Fields')->assertJsonCount(5, 'props.fields')->assertJsonPath('props.fields.3.name', 'Region');

    // New order, one renamed, one removed, one added; nothing changes where nothing was touched.
    pfDefine([
        ['id' => $ids['Region'], 'name' => 'Area', 'type' => 'select', 'options' => ['North', 'South', 'East']],
        ['id' => $ids['Cost centre'], 'name' => 'Cost centre', 'type' => 'text'],
        ['name' => 'Notes', 'type' => 'text'],
    ])->assertSessionHasNoErrors();
    expect(ProjectField::query()->orderBy('sort_order')->pluck('name')->all())->toBe(['Area', 'Cost centre', 'Notes'])
        ->and(ProjectField::query()->where('name', 'Area')->sole()->id)->toBe($ids['Region']);
    $last = AuditEntry::query()->where('action', 'projects.fields.changed')->get()->last()->contextData();
    expect($last['added'])->toBe(['Notes'])->and($last['changed'])->toBe(['Area'])->and($last['removed'])->toBe(['Hours cap', 'Kickoff', 'Internal rate']);

    $before = AuditEntry::query()->where('action', 'projects.fields.changed')->count();
    pfDefine(array_map(fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'], 'type' => $f['type'], 'options' => $f['options']], ProjectField::query()->orderBy('sort_order')->get()->toArray()))->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'projects.fields.changed')->count())->toBe($before);
});

it('refuses wrong definitions', function (array $fields, string $error) {
    pfDefine($fields)->assertSessionHasErrors($error);
    expect(ProjectField::query()->count())->toBe(0);
})->with([
    'no name' => [[['name' => '', 'type' => 'text']], 'fields.0.name'],
    'long name' => [[['name' => str_repeat('a', 61), 'type' => 'text']], 'fields.0.name'],
    'same name twice' => [[['name' => 'Region', 'type' => 'text'], ['name' => 'REGION', 'type' => 'text']], 'fields.1.name'],
    'unknown type' => [[['name' => 'A', 'type' => 'file']], 'fields.0.type'],
    'a list without choices' => [[['name' => 'A', 'type' => 'select']], 'fields.0.options'],
    'a list with an empty list of choices' => [[['name' => 'A', 'type' => 'select', 'options' => []]], 'fields.0.options'],
    'too many' => [array_map(fn (int $i): array => ['name' => "F{$i}", 'type' => 'text'], range(1, 21)), 'fields'],
    'an id that is none' => [[['id' => 'nope', 'name' => 'A', 'type' => 'text']], 'fields.0.id'],
]);

it('keeps the type of a field, and drops the values of a removed one', function () {
    $ids = pfStandard();
    $project = pfProject(pfUser('admin'), ['Region' => 'North', 'Cost centre' => 'K-1']);

    pfDefine([['id' => $ids['Region'], 'name' => 'Region', 'type' => 'text']])->assertSessionHasErrors('fields.0.type');
    expect(ProjectField::query()->count())->toBe(5);
    // An id of another kind of thing, or of another company, is no field.
    pfDefine([['id' => (string) Str::ulid(), 'name' => 'Region', 'type' => 'text']])->assertSessionHasErrors('fields.0.id');

    pfDefine([['id' => $ids['Cost centre'], 'name' => 'Cost centre', 'type' => 'text']])->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe(['Cost centre' => 'K-1'])->and(ProjectField::query()->count())->toBe(1);
});

it('checks and stores the values of a project by type', function () {
    pfStandard();
    $admin = pfUser('admin');
    $project = pfProject($admin, ['Cost centre' => '  K-4711 ', 'Hours cap' => '03,50', 'Kickoff' => '2026-12-01', 'Region' => 'South']);

    expect(pfValues($project))->toBe(['Cost centre' => 'K-4711', 'Hours cap' => '3.5', 'Kickoff' => '2026-12-01', 'Region' => 'South']);
    $names = AuditEntry::query()->where('action', 'projects.project.fields_changed')->sole()->contextData()['fields'];
    expect($names)->toBe(['Cost centre', 'Hours cap', 'Kickoff', 'Region'])
        ->and(json_encode(AuditEntry::query()->where('action', 'projects.project.fields_changed')->sole()->getAttributes()))->not->toContain('K-4711')->not->toContain('2026-12-01');

    $this->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('project.fields', fn ($fields) => collect($fields)->sort()->values()->all() === collect(['K-4711', '3.5', '2026-12-01', 'South'])->sort()->values()->all())
        ->has('form.fields', 5));
});

it('refuses a value that does not fit its field', function (string $name, mixed $value) {
    $ids = pfStandard();
    $this->actingAs(pfUser('admin'))->post('/projects', pfInput(['fields' => [$ids[$name] => $value]]))->assertSessionHasErrors("fields.{$ids[$name]}");
    expect(Project::query()->count())->toBe(0);
})->with([
    'a long text' => ['Cost centre', str_repeat('a', 256)],
    'a list as text' => ['Cost centre', ['x']],
    'letters as a number' => ['Hours cap', 'abc'],
    'five decimals' => ['Hours cap', '1.12345'],
    'a number too large' => ['Hours cap', '1234567890123'],
    'a thousand written with a separator' => ['Hours cap', '1.000'],
    'a thousand and a half written with a comma' => ['Hours cap', '1,500'],
    'a day that does not exist' => ['Kickoff', '2026-02-30'],
    'a date in words' => ['Kickoff', 'tomorrow'],
    'a choice that is not offered' => ['Region', 'West'],
    'a choice in other letters' => ['Region', 'south'],
]);

it('refuses a field that does not exist', function () {
    pfStandard();
    $this->actingAs(pfUser('admin'))->post('/projects', pfInput(['fields' => ['01HZZZZZZZZZZZZZZZZZZZZZZZ' => 'x']]))->assertSessionHasErrors('fields');
    $this->post('/projects', pfInput(['fields' => 'x']))->assertSessionHasErrors('fields');
    expect(Project::query()->count())->toBe(0);
});

it('asks a required field for a new project and whenever it is sent', function () {
    $ids = pfStandard();
    pfDefine([['id' => $ids['Cost centre'], 'name' => 'Cost centre', 'type' => 'text', 'required' => true], ['id' => $ids['Region'], 'name' => 'Region', 'type' => 'select', 'options' => ['North', 'South']]])->assertSessionHasNoErrors();
    $admin = pfUser('admin');

    $this->actingAs($admin)->post('/projects', pfInput())->assertSessionHasErrors("fields.{$ids['Cost centre']}");
    $this->post('/projects', pfInput(['fields' => [$ids['Cost centre'] => '  ']]))->assertSessionHasErrors("fields.{$ids['Cost centre']}");
    expect(Project::query()->count())->toBe(0);
    $project = pfProject($admin, ['Cost centre' => 'K-1']);

    // A change that does not send it leaves it; one that sends it empty is refused.
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => 'North']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe(['Cost centre' => 'K-1', 'Region' => 'North']);
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Cost centre'] => '']]), ['budget_minutes']))->assertSessionHasErrors("fields.{$ids['Cost centre']}");
    expect(pfValues($project)['Cost centre'])->toBe('K-1');
});

it('saves and audits a change of own fields alone, and clears a value', function () {
    $ids = pfStandard();
    $admin = pfUser('admin');
    $project = pfProject($admin, ['Region' => 'North']);
    $count = fn () => AuditEntry::query()->where('action', 'projects.project.fields_changed')->count();
    expect($count())->toBe(1);

    // The project itself is as it was: only an own field changes.
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => 'South']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe(['Region' => 'South'])->and($count())->toBe(2)
        ->and(AuditEntry::query()->where('action', 'projects.project.updated')->count())->toBe(0);

    // The same value again is no change.
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => 'South']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect($count())->toBe(2);

    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => '']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe([])->and($count())->toBe(3)
        ->and(AuditEntry::query()->where('action', 'projects.project.fields_changed')->get()->last()->contextData()['fields'])->toBe(['Region']);
});

it('keeps a value that no longer fits until it is changed', function () {
    $ids = pfStandard();
    $project = pfProject(pfUser('admin'), ['Region' => 'South']);
    pfDefine([['id' => $ids['Region'], 'name' => 'Region', 'type' => 'select', 'options' => ['North']]])->assertSessionHasNoErrors();

    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => 'South']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe(['Region' => 'South']);
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Region'] => 'East']]), ['budget_minutes']))->assertSessionHasErrors("fields.{$ids['Region']}");
});

it('hides a restricted field from those without projects.budget.view, in the pages, the API and the list', function () {
    $ids = pfStandard();
    $admin = pfUser('admin');
    $project = pfProject($admin, ['Region' => 'North', 'Internal rate' => '7731.5']);
    $lead = pfLead($project);
    $secret = pfToken($lead, ['projects:read'], 'project_lead');

    $this->actingAs($lead)->get("/projects/{$project->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->has('form.fields', 4)
        ->where('form.fields', fn ($fields) => ! collect($fields)->pluck('id')->contains($ids['Internal rate']))
        ->where('project.fields', fn ($fields) => ! array_key_exists($ids['Internal rate'], collect($fields)->all()) && (collect($fields)->all())[$ids['Region']] === 'North'));
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('form.fields', fn ($fields) => collect($fields)->pluck('name')->doesntContain('Internal rate'))
        ->where('projects.data.0.fields', fn ($fields) => ! array_key_exists($ids['Internal rate'], collect($fields)->all()) && (collect($fields)->all())[$ids['Region']] === 'North'));
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson("/api/v1/projects/{$project->id}")->assertOk()->assertJsonPath("fields.{$ids['Region']}", 'North')->assertJsonMissingPath("fields.{$ids['Internal rate']}");
    $this->getJson('/api/v1/projects')->assertOk()->assertJsonPath("data.0.fields.{$ids['Region']}", 'North')->assertJsonMissingPath("data.0.fields.{$ids['Internal rate']}");
    expect(json_encode($this->getJson("/api/v1/projects/{$project->id}")->json()))->not->toContain('Internal rate')->not->toContain('7731.5');

    // Those who hold the right see it.
    $this->actingAs(pfUser('controller'))->get("/projects/{$project->id}")->assertInertia(fn (AssertableInertia $p) => $p
        ->has('form.fields', 5)->where('project.fields', fn ($fields) => (collect($fields)->all())[$ids['Internal rate']] === '7731.5'));
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->where('form.fields', fn ($fields) => collect($fields)->pluck('name')->contains('Internal rate')));
});

it('neither takes nor wipes a restricted value from those without the right', function () {
    $ids = pfStandard();
    pfDefine([
        ['id' => $ids['Region'], 'name' => 'Region', 'type' => 'select', 'options' => ['North', 'South']],
        ['id' => $ids['Internal rate'], 'name' => 'Internal rate', 'type' => 'number', 'restricted' => true, 'required' => true],
    ])->assertSessionHasNoErrors();
    $project = pfProject(pfUser('controller'), ['Internal rate' => '7731.5']);
    $lead = pfLead($project);

    // A required field the lead cannot see is not asked of the lead, so the lead can still create projects.
    $made = pfProject($lead, ['Region' => 'South']);
    expect(pfValues($made))->toBe(['Region' => 'South']);

    // A restricted field answers like one that does not exist.
    $this->actingAs($lead)->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Internal rate'] => '1']]), ['budget_minutes']))->assertSessionHasErrors('fields');
    $this->post('/projects', pfInput(['fields' => [$ids['Internal rate'] => '1']]))->assertSessionHasErrors('fields');
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['name' => 'Renamed', 'fields' => [$ids['Region'] => 'North']]), ['budget_minutes']))->assertSessionHasNoErrors();
    expect(pfValues($project))->toBe(['Internal rate' => '7731.5', 'Region' => 'North']);
    // Not even an empty value gets through.
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$ids['Internal rate'] => '']]), ['budget_minutes']))->assertSessionHasErrors('fields');
    expect(pfValues($project)['Internal rate'])->toBe('7731.5');
});

it('filters the list of projects by an exact value of a field', function () {
    $ids = pfStandard();
    $admin = pfUser('admin');
    $a = pfProject($admin, ['Region' => 'South', 'Hours cap' => '3.5', 'Kickoff' => '2026-12-01'], ['name' => 'Alpha']);
    $b = pfProject($admin, ['Region' => 'North', 'Hours cap' => '35'], ['name' => 'Beta']);
    $c = pfProject($admin, [], ['name' => 'Gamma']);
    $names = fn (string $query) => collect($this->get("/projects?{$query}")->assertOk()->inertiaProps('projects.data'))->pluck('name')->all();

    expect($names(''))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($names("field[{$ids['Region']}]=South"))->toBe(['Alpha'])
        ->and($names("field[{$ids['Region']}]=North"))->toBe(['Beta'])
        // The way a number is written does not matter.
        ->and($names("field[{$ids['Hours cap']}]=3,50"))->toBe(['Alpha'])
        ->and($names("field[{$ids['Hours cap']}]=35.0"))->toBe(['Beta'])
        ->and($names("field[{$ids['Kickoff']}]=2026-12-01"))->toBe(['Alpha'])
        // Both must match.
        ->and($names("field[{$ids['Region']}]=South&field[{$ids['Hours cap']}]=35"))->toBe([])
        // A value that cannot stand in the field matches nothing; an empty one is no filter.
        ->and($names("field[{$ids['Region']}]=West"))->toBe([])
        ->and($names("field[{$ids['Hours cap']}]=abc"))->toBe([])
        ->and($names("field[{$ids['Region']}]="))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($names("field[{$ids['Region']}][]=South"))->toBe(['Alpha', 'Beta', 'Gamma'])
        ->and($names('field=South'))->toBe(['Alpha', 'Beta', 'Gamma']);

    $this->get("/projects?field[{$ids['Region']}]=South")->assertInertia(fn (AssertableInertia $p) => $p->where('filters', [$ids['Region'] => 'South'])->where('status', 'active'));
    $this->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->where('filters', []));

    $secret = pfToken($admin, ['projects:read'], 'admin');
    $this->withToken($secret)->getJson("/api/v1/projects?field[{$ids['Region']}]=North")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Beta')->assertJsonPath("data.0.fields.{$ids['Region']}", 'North');
    expect([$a->id, $b->id, $c->id])->toHaveCount(3);
});

it('does not let a restricted field be a filter for those without the right', function () {
    $ids = pfStandard();
    $admin = pfUser('admin');
    $first = pfProject($admin, ['Internal rate' => '7731.5'], ['name' => 'Alpha']);
    pfProject($admin, ['Internal rate' => '10'], ['name' => 'Beta']);
    $lead = pfLead($first);
    ProjectMember::query()->create(['project_id' => Project::query()->where('name', 'Beta')->sole()->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    $count = fn (User $user) => count($this->actingAs($user)->get("/projects?field[{$ids['Internal rate']}]=7731.5")->assertOk()->inertiaProps('projects.data'));
    // Filtering would show which projects hold a value the lead may not see.
    expect($count($lead))->toBe(2)->and($count(pfUser('controller')))->toBe(1);
    $this->actingAs($lead)->get("/projects?field[{$ids['Internal rate']}]=7731.5")->assertInertia(fn (AssertableInertia $p) => $p->where('filters', []));
});

it('never shows, matches or takes the fields of another company', function () {
    $ids = pfStandard();
    $admin = pfUser('admin');
    $project = pfProject($admin, ['Region' => 'North'], ['name' => 'Ours']);

    $other = Tenant::factory()->create();
    [$foreignField, $foreignProject] = app(TenantContext::class)->run($other, function () {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Fremd GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $field = ProjectField::query()->create(['name' => 'Secret', 'type' => 'text', 'sort_order' => 0]);
        $foreign = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        ProjectFieldValue::query()->create(['project_id' => $foreign->id, 'project_field_id' => $field->id, 'value' => 'hidden']);

        return [$field, $foreign];
    });

    $this->actingAs($admin)->get('/projects')->assertInertia(fn (AssertableInertia $p) => $p->has('form.fields', 5)->where('form.fields', fn ($fields) => collect($fields)->pluck('name')->doesntContain('Secret')));
    $this->get("/projects/{$foreignProject->id}")->assertNotFound();
    // The field of the other company is no filter, and no field of ours.
    $this->get("/projects?field[{$foreignField->id}]=hidden")->assertInertia(fn (AssertableInertia $p) => $p->has('projects.data', 1)->where('filters', []));
    $this->put("/projects/{$project->id}", Arr::except(pfInput(['fields' => [$foreignField->id => 'x']]), ['budget_minutes']))->assertSessionHasErrors('fields');
    $this->put("/projects/{$foreignProject->id}", pfInput(['fields' => [$ids['Region'] => 'North']]))->assertNotFound();
    // Our definitions neither reach nor remove those of the other company.
    pfDefine([])->assertSessionHasNoErrors();
    expect(ProjectField::query()->count())->toBe(0)
        ->and(app(TenantContext::class)->run($other, fn () => ProjectField::query()->count()))->toBe(1)
        ->and(app(TenantContext::class)->run($other, fn () => ProjectFieldValue::query()->count()))->toBe(1);
    $this->put('/projects/fields', ['fields' => [['id' => $foreignField->id, 'name' => 'Mine', 'type' => 'text']]])->assertSessionHasErrors('fields.0.id');
});

it('serves the definitions over the API with the rights of the settings', function () {
    $admin = pfUser('admin');
    $read = pfToken($admin, ['projects:read'], 'admin');
    $settings = app(ApiTokens::class)->create($admin, 't2', ['projects:read', 'core:admin'], 30)['secret'];
    app('auth')->forgetGuards();

    // Changing what every project holds needs the scope of the settings.
    $this->withToken($read)->putJson('/api/v1/projects/fields', ['fields' => []])->assertForbidden();
    app('auth')->forgetGuards();
    $saved = $this->withToken($settings)->putJson('/api/v1/projects/fields', ['fields' => [
        ['name' => 'Region', 'type' => 'select', 'options' => ['North', 'South'], 'required' => true, 'in_list' => true],
        ['name' => 'Rate', 'type' => 'number', 'restricted' => true],
    ]])->assertOk()->assertJsonPath('fields.0.name', 'Region')->assertJsonPath('fields.0.required', true)->assertJsonPath('fields.1.restricted', true)->json();
    app('auth')->forgetGuards();
    $this->withToken($read)->getJson('/api/v1/projects/fields')->assertOk()->assertJsonPath('fields.0.id', $saved['fields'][0]['id'])->assertJsonPath('fields.0.options', ['North', 'South']);
    $this->putJson('/api/v1/projects/fields', ['fields' => [['name' => '', 'type' => 'text']]])->assertForbidden();

    // A person without the settings does not read them either.
    $controller = pfUser('controller');
    $secret = pfToken($controller, ['projects:read'], 'controller');
    $this->withToken($secret)->getJson('/api/v1/projects/fields')->assertForbidden();
    expect(ProjectField::query()->count())->toBe(2);
});

it('says in the audit log which fields were made open to everybody', function () {
    $ids = pfStandard();
    $fields = ProjectField::query()->orderBy('sort_order')->get()->map(fn (ProjectField $f): array => [
        'id' => $f->id, 'name' => $f->name, 'type' => $f->type, 'options' => $f->options, 'required' => $f->required,
        'restricted' => $f->name === 'Internal rate' ? false : $f->restricted, 'in_list' => $f->in_list,
    ])->all();

    pfDefine($fields)->assertSessionHasNoErrors();
    $last = AuditEntry::query()->where('action', 'projects.fields.changed')->get()->last()->contextData();
    expect($ids)->toHaveKey('Internal rate')->and($last['changed'])->toBe(['Internal rate'])->and($last['unrestricted'])->toBe(['Internal rate']);
});

/*
 * BL-104: required own fields when a project starts from a template or an accepted quote.
 */

/** @return array<string, string> the ids of the fields, by name, with a required text field and a required restricted one */
function pfRequired(bool $restricted = false): array
{
    $ids = pfStandard();
    pfDefine([
        ['id' => $ids['Cost centre'], 'name' => 'Cost centre', 'type' => 'text', 'required' => ! $restricted],
        ['id' => $ids['Region'], 'name' => 'Region', 'type' => 'select', 'options' => ['North', 'South']],
        ['id' => $ids['Internal rate'], 'name' => 'Internal rate', 'type' => 'number', 'restricted' => true, 'required' => $restricted],
    ])->assertSessionHasNoErrors();

    return $ids;
}

it('asks every required own field when a project starts from a template, and names the field that is missing', function () {
    $ids = pfRequired();
    $admin = pfUser('admin');

    $this->actingAs($admin)->post('/projects/templates/website/projects', pfInput())->assertSessionHasErrors("fields.{$ids['Cost centre']}");
    // The field is named in words, so an API user knows which one.
    expect(session('errors')->first("fields.{$ids['Cost centre']}"))->toContain('Cost centre');
    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => '  ']]))->assertSessionHasErrors("fields.{$ids['Cost centre']}");
    // What does not fit its field is refused as it is for a plain project.
    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-1', $ids['Region'] => 'East']]))->assertSessionHasErrors("fields.{$ids['Region']}");
    expect(Project::query()->count())->toBe(0)->and(WorkPackage::query()->count())->toBe(0)->and(ProjectFieldValue::query()->count())->toBe(0);

    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-1', $ids['Internal rate'] => '7.5']]))->assertSessionHasNoErrors();
    $project = Project::query()->sole();
    expect(pfValues($project))->toBe(['Cost centre' => 'K-1', 'Internal rate' => '7.5'])->and(WorkPackage::query()->where('project_id', $project->id)->count())->toBeGreaterThan(0)
        ->and(AuditEntry::query()->where('action', 'projects.project.fields_changed')->count())->toBe(1);
});

it('asks the template dialog for the fields the user may see', function () {
    $ids = pfRequired();
    $this->actingAs(pfUser('admin'));
    pfPage('/projects/templates')->assertOk()->assertJsonPath('props.form.fields.0.id', $ids['Cost centre'])->assertJsonPath('props.form.fields.0.required', true);
    $lead = pfUser('project_lead');
    $this->actingAs($lead);
    pfPage('/projects/templates')->assertOk()->assertJsonCount(2, 'props.form.fields');
});

it('refuses a template start that cannot ask a required restricted field, without naming it and without leaving a project behind', function () {
    $ids = pfRequired(true);
    $lead = pfUser('project_lead');

    $response = $this->actingAs($lead)->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-1']]));
    $response->assertSessionHasErrors('fields');
    expect(session('errors')->first('fields'))->not->toContain('Internal rate')
        ->and(Project::query()->count())->toBe(0)->and(WorkPackage::query()->count())->toBe(0)->and(ProjectMember::query()->count())->toBe(0)->and(ProjectFieldValue::query()->count())->toBe(0);

    // The same refusal where no form is involved (a rule, a job): the domain decides.
    expect(fn () => app(Templates::class)->start('website', pfInput(), $lead))->toThrow(ValidationException::class)
        ->and(Project::query()->count())->toBe(0);

    // Whoever may see it is asked for it.
    $controller = pfUser('controller');
    $this->actingAs($controller)->post('/projects/templates/website/projects', pfInput())->assertSessionHasErrors("fields.{$ids['Internal rate']}");
    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Internal rate'] => '3']]))->assertSessionHasNoErrors();
    expect(pfValues(Project::query()->sole()))->toBe(['Internal rate' => '3']);
});

it('keeps asking only what the user may see when the restricted field is optional', function () {
    $ids = pfRequired();
    $lead = pfUser('project_lead');

    $this->actingAs($lead)->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-2']]))->assertSessionHasNoErrors();
    expect(pfValues(Project::query()->sole()))->toBe(['Cost centre' => 'K-2']);
    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-2', $ids['Internal rate'] => '1']]))->assertSessionHasErrors('fields');
});

it('asks the required own fields over the API when a project starts from a template', function () {
    $ids = pfRequired();
    $secret = pfToken(pfUser('admin'), ['projects:write'], 'admin');

    $this->withToken($secret)->postJson('/api/v1/projects/templates/website/projects', pfInput())->assertUnprocessable()->assertJsonValidationErrors("fields.{$ids['Cost centre']}");
    expect(Project::query()->count())->toBe(0);
    $id = $this->postJson('/api/v1/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-3']]))->assertCreated()->json('id');
    app('auth')->forgetGuards();
    expect(pfValues(Project::query()->findOrFail($id)))->toBe(['Cost centre' => 'K-3']);
});

it('does not let the fields of another company count when a project starts from a template', function () {
    $ids = pfRequired();
    $admin = pfUser('admin');
    $other = Tenant::factory()->create();
    $foreign = app(TenantContext::class)->run($other, fn () => ProjectField::query()->create(['name' => 'Theirs', 'type' => 'text', 'required' => true, 'sort_order' => 0]));

    // Their required field is not asked of us, and their field is not one of ours.
    $this->actingAs($admin)->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-4', $foreign->id => 'x']]))->assertSessionHasErrors('fields');
    $this->post('/projects/templates/website/projects', pfInput(['fields' => [$ids['Cost centre'] => 'K-4']]))->assertSessionHasNoErrors();
    expect(Project::query()->count())->toBe(1)->and(app(TenantContext::class)->run($other, fn () => Project::query()->count() + ProjectFieldValue::query()->count()))->toBe(0);
});

it('asks the required own fields when a project starts from a quote, through the contract', function () {
    $ids = pfRequired(true);
    $project = fn (array $more = []): array => ['name' => 'Rollout', 'company_id' => $this->company->id, 'currency' => 'EUR', 'billing_model' => 'fixed_price', 'contract_number' => 'A-1', 'start_date' => '2026-12-01', 'budget_minutes' => null, 'budget_minor' => null, ...$more];
    $starter = app(ProjectStarter::class);

    // The person who may not see the restricted field cannot start the project.
    expect(fn () => $starter->start($project(['fields' => [$ids['Cost centre'] => 'K-5']]), [], pfUser('project_lead')))->toThrow(ValidationException::class);
    $admin = pfUser('admin');
    expect(fn () => $starter->start($project(), [], $admin))->toThrow(ValidationException::class, 'Internal rate')
        ->and(Project::query()->count())->toBe(0)->and(Contract::query()->count())->toBe(0);

    $made = $starter->start($project(['fields' => [$ids['Internal rate'] => '2', $ids['Cost centre'] => 'K-5']]), [], $admin);
    expect(pfValues(Project::query()->findOrFail($made['id'])))->toBe(['Cost centre' => 'K-5', 'Internal rate' => '2'])
        ->and($starter->fields(pfUser('project_lead')))->toHaveCount(2)->and($starter->fields($admin))->toHaveCount(3);
});

/** Somebody who manages the settings and may not see the budget of projects. */
function pfOffice(): User
{
    $role = Role::query()->create(['key' => 'office', 'name' => 'Office'])->refresh();
    app(RoleManager::class)->grant($role, ['core.settings.manage', 'core.api_tokens.manage', 'projects.view'], pfUser('admin'));
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, $role);
    app()->forgetScopedInstances();

    return $user->fresh();
}

it('says only that there are further fields to who may not see them, and keeps them at every save (S-1797)', function () {
    $ids = pfStandard();
    $project = pfProject(pfUser('admin'), ['Internal rate' => '80', 'Region' => 'North']);
    $office = pfOffice();
    $this->actingAs($office)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    $page = pfPage('/projects/fields')->assertOk();
    expect($page->json('props.hidden'))->toBeTrue()->and($page->json('props.max'))->toBe(19)
        ->and(array_column($page->json('props.fields'), 'name'))->toBe(['Cost centre', 'Hours cap', 'Kickoff', 'Region'])
        ->and($page->getContent())->not->toContain('Internal rate')->not->toContain($ids['Internal rate']);

    // Another field is changed, one is removed, one gets the name of the hidden one: nothing tells that it exists.
    pfDefine([
        ['id' => $ids['Region'], 'name' => 'Area', 'type' => 'select', 'options' => ['North', 'South']],
        ['id' => $ids['Cost centre'], 'name' => 'Cost centre', 'type' => 'text'],
        ['name' => 'Internal rate', 'type' => 'text'],
    ], $office)->assertSessionHasNoErrors();
    $hidden = ProjectField::query()->findOrFail($ids['Internal rate']);
    expect($hidden->restricted)->toBeTrue()->and($hidden->sort_order)->toBe(4)
        ->and(ProjectFieldValue::query()->where('project_field_id', $hidden->id)->sole()->value)->toBe('80')
        ->and(ProjectField::query()->where('name', 'Internal rate')->count())->toBe(2)
        ->and(ProjectField::query()->orderBy('sort_order')->pluck('name')->all())->toBe(['Area', 'Cost centre', 'Internal rate', 'Internal rate']);

    // Its id is as unknown as any other, and it counts for the limit.
    pfDefine([['id' => $hidden->id, 'name' => 'Mine', 'type' => 'number']], $office)->assertSessionHasErrors(['fields.0.id' => __('projects:errors.field_unknown')]);
    pfDefine(array_map(fn (int $i): array => ['name' => "F{$i}", 'type' => 'text'], range(1, 20)), $office)->assertSessionHasErrors(['fields' => __('projects:errors.fields_max', ['max' => 19])]);
    expect(ProjectField::query()->whereKey($hidden->id)->exists())->toBeTrue()->and($project->exists)->toBeTrue();
});

it('keeps the hidden fields over the API as well (S-1797)', function () {
    $ids = pfStandard();
    $office = pfOffice();
    $secret = app(ApiTokens::class)->create($office, 't', ['projects:read', 'core:admin'], 30)['secret'];
    app('auth')->forgetGuards();
    $answer = $this->withToken($secret)->getJson('/api/v1/projects/fields')->assertOk()->assertJsonPath('hidden', true)->assertJsonCount(4, 'fields');
    expect($answer->getContent())->not->toContain('Internal rate');
    $this->putJson('/api/v1/projects/fields', ['fields' => []])->assertOk()->assertExactJson(['fields' => [], 'hidden' => true]);
    expect(ProjectField::query()->pluck('id')->all())->toBe([$ids['Internal rate']]);
});
