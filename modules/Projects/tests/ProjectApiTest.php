<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;

/*
 * S-1867, S-1868: projects, their people and their work packages by API, with the checks of the pages.
 */
beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->selma = User::factory()->withTwoFactor()->create(['name' => 'Selma', 'locale' => 'en']);
    app(RoleManager::class)->assign($this->selma, Role::query()->where('key', 'admin')->firstOrFail());
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
});

/** @param list<string> $scopes */
function paToken(User $by, array $scopes = ['projects:read', 'projects:write']): array
{
    $secret = app(ApiTokens::class)->create($by, 't', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

/** @param array<string, mixed> $changes */
function paInput(array $changes = []): array
{
    return ['name' => 'Website', 'company_id' => test()->company->id, 'billing_model' => 'time_and_material', 'currency' => 'EUR', 'start_date' => '2027-03-01', ...$changes];
}

function paProject(): Project
{
    return Project::query()->findOrFail(test()->postJson('/api/v1/projects', paInput(), paToken(test()->selma))->assertCreated()->json('id'));
}

/** Somebody who may manage the project, but not see money. */
function paLead(Project $project): User
{
    $lead = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    $role = Role::query()->create(['key' => 'own', 'name' => 'Own', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['core.api_tokens.manage'], test()->selma);
    app(RoleManager::class)->assign($lead, $role);
    $inProject = ProjectRole::query()->create(['key' => 'own_lead', 'name' => 'Lead without money'])->refresh();
    app(RoleManager::class)->grantInProject($inProject, ['projects.view', 'projects.manage', 'projects.wbs.manage', 'projects.members.manage']);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => $inProject->id]);
    app(RoleManager::class)->refreshUserType($lead);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();

    return $lead->fresh();
}

it('makes a project by API with the person of the token as its lead (S-1867)', function () {
    $answer = $this->postJson('/api/v1/projects', paInput(), paToken($this->selma))->assertCreated();
    $project = Project::query()->sole();
    expect($answer->json())->toEqual(['id' => $project->id, 'number' => $project->number, 'status' => 'active'])
        ->and([$project->name, $project->currency, $project->start_date?->toDateString(), $project->status])->toBe(['Website', 'EUR', '2027-03-01', 'active'])
        ->and(ProjectMember::query()->where('project_id', $project->id)->sole()->user_id)->toBe($this->selma->id);
    // Only with the scope, and the checks of the page.
    $this->postJson('/api/v1/projects', paInput(), paToken($this->selma, ['projects:read']))->assertForbidden();
    $this->postJson('/api/v1/projects', paInput(['company_id' => $project->id]), paToken($this->selma))->assertUnprocessable()->assertJsonValidationErrors('company_id');
    $this->postJson('/api/v1/projects', paInput(['status' => 'closed']), paToken($this->selma))->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(Project::query()->count())->toBe(1);
});

it('keeps an identifier sent in capitals as the one it stands for (reviews of 0.31)', function () {
    $id = $this->postJson('/api/v1/projects', paInput(['company_id' => strtoupper($this->company->id)]), paToken($this->selma))->assertCreated()->json('id');
    $project = Project::query()->findOrFail($id);
    expect($project->company_id)->toBe($this->company->id);
    // Who may not change the client sends the one it has.
    $this->putJson("/api/v1/projects/{$id}", ['company_id' => strtoupper($this->company->id)], paToken(paLead($project)))->assertOk();
    $this->putJson("/api/v1/projects/{$id}", ['company_id' => strtoupper($this->company->id)], paToken($this->selma))->assertOk();
    expect($project->refresh()->company_id)->toBe($this->company->id);

    $contract = Contract::query()->create(['project_id' => $id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $package = $this->postJson("/api/v1/projects/{$id}/work-packages", ['name' => 'Build', 'billable' => true, 'contract_id' => strtoupper($contract->id)], paToken($this->selma))->assertCreated()->json('id');
    expect(WorkPackage::query()->findOrFail($package)->contract_id)->toBe($contract->id);
    $this->putJson("/api/v1/projects/{$id}/work-packages/{$package}", ['contract_id' => strtoupper($contract->id)], paToken($this->selma))->assertOk();
    expect(WorkPackage::query()->findOrFail($package)->contract_id)->toBe($contract->id);

    $this->actingAs($this->selma)->post("/projects/{$id}/plan/milestones", ['name' => 'Start', 'due_date' => '2027-04-01', 'work_package_id' => strtoupper($package)])->assertSessionHasNoErrors();
    expect(Milestone::query()->sole()->work_package_id)->toBe($package);
});

it('asks by API for the own fields that must be filled (S-1867)', function () {
    $this->actingAs($this->selma)->put('/projects/fields', ['fields' => [['name' => 'Cost center', 'type' => 'text', 'required' => true]]])->assertSessionHasNoErrors()->assertRedirect();
    $field = ProjectField::query()->sole()->id;
    $this->postJson('/api/v1/projects', paInput(), paToken($this->selma))->assertUnprocessable()->assertJsonValidationErrors("fields.{$field}");
    $id = $this->postJson('/api/v1/projects', paInput(['fields' => [$field => '4711']]), paToken($this->selma))->assertCreated()->json('id');
    $this->getJson("/api/v1/projects/{$id}", paToken($this->selma))->assertOk()->assertJsonPath("fields.{$field}", '4711');
});

it('changes a project by API and keeps what was not sent, but no budget one may not see (S-1867)', function () {
    $project = paProject();
    $this->putJson("/api/v1/projects/{$project->id}", ['name' => 'Shop', 'budget_minor' => 500000, 'budget_minutes' => 6000], paToken($this->selma))->assertOk()->assertJson(['id' => $project->id]);
    expect($project->refresh()->only(['name', 'budget_minor', 'budget_minutes', 'billing_model']))->toEqual(['name' => 'Shop', 'budget_minor' => 500000, 'budget_minutes' => 6000, 'billing_model' => 'time_and_material'])
        ->and($project->start_date?->toDateString())->toBe('2027-03-01');

    $lead = paToken(paLead($project));
    foreach ([['budget_minor' => 1], ['budget_minutes' => 60], ['currency' => 'USD']] as $refused) {
        $this->putJson("/api/v1/projects/{$project->id}", ['name' => 'Other', ...$refused], $lead)->assertForbidden();
    }
    expect($project->refresh()->name)->toBe('Shop');
    $answer = $this->putJson("/api/v1/projects/{$project->id}", ['name' => 'Other'], $lead)->assertOk();
    expect($answer->getContent())->not->toContain('budget')->and($project->refresh()->budget_minor)->toBe(500000);
    $this->getJson("/api/v1/projects/{$project->id}", $lead)->assertOk()->assertJsonMissingPath('budget_minor')->assertJsonMissingPath('budget_minutes');
});

it('closes a project by API and keeps the day (S-1867)', function () {
    $project = paProject();
    $this->travelTo('2027-04-02 09:00:00');
    $this->putJson("/api/v1/projects/{$project->id}", ['status' => 'closed'], paToken($this->selma))->assertOk()->assertJsonPath('status', 'closed');
    expect($project->refresh()->only(['status']))->toBe(['status' => 'closed'])->and($project->closed_at?->toDateString())->toBe('2027-04-02')
        ->and(AuditEntry::query()->where('action', 'projects.project.updated')->where('subject_id', $project->id)->sole()->contextData()['fields'])->toContain('status');
});

it('forgets the day when a closed project is opened again by API (S-1867)', function () {
    $project = paProject();
    $token = paToken($this->selma);
    $this->putJson("/api/v1/projects/{$project->id}", ['status' => 'closed'], $token)->assertOk();
    expect($project->refresh()->closed_at)->not->toBeNull();
    $this->putJson("/api/v1/projects/{$project->id}", ['status' => 'active'], $token)->assertOk();
    expect($project->refresh()->closed_at)->toBeNull();
});

it('keeps the currency when a budget is entered at the same moment (finance review of 0.31, F2)', function () {
    $project = paProject();
    $token = paToken($this->selma);
    $checked = $entered = false;
    // The budgets were looked at and the change was allowed; before it is written, somebody else is faster.
    DB::listen(function (QueryExecuted $query) use (&$checked): void {
        $checked = $checked || str_contains($query->sql, 'budget_minor');
    });
    Event::listen(TransactionBeginning::class, function () use ($project, &$checked, &$entered): void {
        if ($checked && ! $entered) {
            $entered = true;
            Contract::query()->create(['project_id' => $project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minor' => 500000, 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
        }
    });
    $this->putJson("/api/v1/projects/{$project->id}", ['currency' => 'USD'], $token)->assertUnprocessable()->assertJsonValidationErrors(['currency' => __('projects:errors.currency_held', [], 'en')]);
    expect($entered)->toBeTrue()->and($project->refresh()->currency)->toBe('EUR');
});

it('enters no amount in the currency of a project while that is being changed (finance review of 0.31, F2)', function () {
    $project = paProject();
    app(TenantModules::class)->enable('rates');
    app()->forgetScopedInstances();
    $token = paToken($this->selma, ['projects:read', 'projects:write', 'rates:read', 'rates:write']);
    $base = "/api/v1/projects/{$project->id}";
    $contract = $this->postJson("{$base}/contracts", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active'], $token)->assertCreated()->json('id');
    $package = $this->postJson("{$base}/work-packages", ['name' => 'Build', 'billable' => true], $token)->assertCreated()->json('id');
    // The transaction that writes the amount begins with waiting for the project.
    $first = '';
    $written = false;
    Event::listen(TransactionBeginning::class, function () use (&$first, &$written): void {
        $first = $written ? $first : '';
    });
    DB::listen(function (QueryExecuted $query) use (&$first, &$written): void {
        $first = $first === '' ? $query->sql : $first;
        $written = $written || preg_match('/^(insert|update) .*(budget_minor|planned_cost_minor)/', $query->sql) === 1;
    });
    foreach ([
        ['POST', 'contracts', ['number' => 'SOW-2', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minor' => 500000]],
        ['PUT', "contracts/{$contract}", ['number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'budget_minor' => 500000]],
        ['PUT', "work-packages/{$package}", ['name' => 'Build', 'billable' => true, 'planned_cost_minor' => 100]],
        ['PUT', "work-packages/{$package}/plan", ['planned_cost_minor' => 200]],
    ] as [$method, $path, $data]) {
        [$first, $written] = ['', false];
        $this->json($method, "{$base}/{$path}", $data, $token)->assertSuccessful();
        expect(preg_replace('/[`"]/', '', $first))->toStartWith('select * from projects', "{$method} {$path}");
    }
});

it('adds people to a project by API and takes them out (S-1867)', function () {
    $project = paProject();
    $emir = User::factory()->create(['name' => 'Emir']);
    app(RoleManager::class)->assign($emir, Role::query()->where('key', 'employee')->firstOrFail());
    $role = ProjectRole::query()->where('key', 'project_member')->sole()->id;
    $url = "/api/v1/projects/{$project->id}/members";
    $token = paToken($this->selma);
    $member = $this->postJson($url, ['user_id' => $emir->id, 'project_role_id' => $role], $token)->assertCreated()->json('id');
    expect(ProjectMember::query()->findOrFail($member)->user_id)->toBe($emir->id);
    $this->postJson($url, ['user_id' => $emir->id, 'project_role_id' => $role], $token)->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->deleteJson("{$url}/{$member}", [], $token)->assertNoContent();
    expect(ProjectMember::query()->whereKey($member)->exists())->toBeFalse();
    $emir->forceFill(['deactivated_at' => now()])->save();
    $this->postJson($url, ['user_id' => $emir->id, 'project_role_id' => $role], $token)->assertUnprocessable()->assertJsonValidationErrors('user_id');
    // Nobody gives a role with more than they have.
    $lead = paToken(paLead($project));
    $this->postJson($url, ['user_id' => $this->selma->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->sole()->id], $lead)->assertForbidden();
    $this->postJson($url, ['user_id' => $emir->id, 'project_role_id' => $role], paToken($this->selma, ['projects:read']))->assertForbidden();
});

it('starts the list for the beginning of a project by API (S-1867)', function () {
    $project = paProject();
    $token = paToken($this->selma);
    $points = $this->postJson("/api/v1/projects/{$project->id}/kickoff", [], $token)->assertOk()->json('points');
    expect($points)->toHaveCount(5)
        ->and($this->postJson("/api/v1/projects/{$project->id}/kickoff", [], $token)->assertOk()->json('points'))->toEqual($points);
});

it('makes and changes work packages by API (S-1868)', function () {
    app(TenantModules::class)->enable('rates');
    app(Permissions::class)->flush();
    $project = paProject();
    $token = paToken($this->selma, ['projects:read', 'projects:write', 'rates:write']);
    $url = "/api/v1/projects/{$project->id}/work-packages";
    $design = $this->postJson($url, ['name' => 'Design', 'billable' => true], $token)->assertCreated()->json('id');
    $answer = $this->postJson($url, ['name' => 'Sketches', 'billable' => true, 'parent_id' => $design, 'planned_minutes' => 960], $token)->assertCreated()->assertJsonPath('wbs_code', '1.1');
    $row = WorkPackage::query()->findOrFail($answer->json('id'));
    expect($row->planned_minutes)->toBe(960)->and($row->billable)->toBeTrue();
    foreach ([-1, 'many'] as $wrong) {
        $this->postJson($url, ['name' => 'X', 'billable' => true, 'planned_minutes' => $wrong], $token)->assertUnprocessable()->assertJsonValidationErrors('planned_minutes');
    }
    $this->putJson("{$url}/{$row->id}", ['name' => 'Drafts', 'planned_cost_minor' => 12000], $token)->assertOk()->assertJson(['id' => $row->id, 'wbs_code' => '1.1', 'name' => 'Drafts']);
    expect($row->refresh()->only(['name', 'planned_minutes', 'planned_cost_minor', 'billable']))->toEqual(['name' => 'Drafts', 'planned_minutes' => 960, 'planned_cost_minor' => 12000, 'billable' => true]);

    // Costs one may not see are neither taken nor told.
    $lead = paToken(paLead($project), ['projects:read', 'projects:write', 'rates:write']);
    $this->putJson("{$url}/{$row->id}", ['planned_cost_minor' => 1], $lead)->assertForbidden();
    expect($this->putJson("{$url}/{$row->id}", ['name' => 'Sketches'], $lead)->assertOk()->getContent())->not->toContain('cost');
    // A package of another project, and a token that may only read.
    $other = paProject();
    $this->putJson("/api/v1/projects/{$other->id}/work-packages/{$row->id}", ['name' => 'X'], paToken($this->selma))->assertNotFound();
    $this->postJson("/api/v1/projects/{$other->id}/work-packages", ['name' => 'X', 'billable' => true, 'parent_id' => $design], paToken($this->selma))->assertNotFound();
    $this->postJson($url, ['name' => 'X', 'billable' => true], paToken($this->selma, ['projects:read']))->assertForbidden();
});

it('gives the plan as a file by API (S-1868)', function () {
    $project = paProject();
    $token = paToken($this->selma);
    $this->postJson("/api/v1/projects/{$project->id}/work-packages", ['name' => 'Design', 'billable' => true, 'start_date' => '2027-03-01', 'end_date' => '2027-03-05'], $token)->assertCreated();
    $file = $this->getJson("/api/v1/projects/{$project->id}/plan/export?paper=a4&landscape=1", $token)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($file->getContent())->toStartWith('%PDF')->and($file->headers->get('Content-Disposition'))->toContain('website.pdf');
    $this->getJson("/api/v1/projects/{$project->id}/plan/export?paper=a9&landscape=1", $token)->assertUnprocessable()->assertJsonValidationErrors('paper');
    $this->getJson("/api/v1/projects/{$project->id}/plan/export?paper=a4&landscape=1", paToken($this->selma, ['projects:write']))->assertForbidden();
});

it('refuses an end before the start of a work package also when only one of them is sent (reviews of 0.31)', function () {
    $project = paProject();
    $token = paToken($this->selma);
    $url = "/api/v1/projects/{$project->id}/work-packages";
    $id = $this->postJson($url, ['name' => 'Design', 'billable' => true, 'start_date' => '2027-03-01', 'end_date' => '2027-03-31'], $token)->assertCreated()->json('id');
    $this->putJson("{$url}/{$id}", ['end_date' => '2027-01-01'], $token)->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->putJson("{$url}/{$id}", ['start_date' => '2027-04-01'], $token)->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->putJson("{$url}/{$id}", ['end_date' => '2027-03-15'], $token)->assertOk();
    $this->putJson("{$url}/{$id}", ['end_date' => null], $token)->assertOk();
    $row = WorkPackage::query()->findOrFail($id);
    expect($row->start_date?->toDateString())->toBe('2027-03-01')->and($row->end_date)->toBeNull();
});

it('takes no account of a customer as a member of a project', function () {
    $project = paProject();
    $lena = User::factory()->create(['user_type' => 'portal']);
    $role = ProjectRole::query()->where('key', 'project_member')->firstOrFail();
    $this->postJson("/api/v1/projects/{$project->id}/members", ['user_id' => $lena->id, 'project_role_id' => $role->id], paToken($this->selma))
        ->assertUnprocessable()->assertJsonPath('errors.user_id.0', __('projects:errors.member_customer'));
    expect(ProjectMember::query()->where('user_id', $lena->id)->exists())->toBeFalse();
});
