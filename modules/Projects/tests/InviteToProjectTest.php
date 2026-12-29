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
use App\Notifications\InvitationLink;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;

/*
 * S-1789: an invitation brings the projects of the new person along. S-1793: the people of the company by the API.
 */

beforeEach(function () {
    Notification::fake();
    app(TenantModules::class)->enable('projects');
    $this->admin = invitePerson('admin');
    $company = Company::query()->create(['number' => 'C-1', 'name' => 'Customer', 'status' => 'active', 'kind' => 'customer', 'currency' => 'EUR', 'payment_days' => 14, 'document_locale' => 'en', 'einvoice_format' => 'pdf']);
    [$this->one, $this->two, $this->closed] = array_map(fn (int $n): Project => Project::query()->create(['number' => "P-0000{$n}", 'name' => "Project {$n}", 'company_id' => $company->id, 'status' => $n === 3 ? 'closed' : 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']), [1, 2, 3]);
    $this->member = ProjectRole::query()->where('key', 'project_member')->firstOrFail();
    $this->lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($this->admin);
});

function invitePerson(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => ucfirst($role).' Person']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user->fresh();
}

/** @param  list<array{id: string, role: string}>|null  $projects */
function inviteData(?array $projects = null, string $role = 'employee'): array
{
    return ['name' => 'New Person', 'email' => 'new@example.test', 'roles' => [Role::query()->where('key', $role)->firstOrFail()->id], ...($projects === null ? [] : ['projects' => $projects])];
}

/** Somebody who may invite people, but manages the members of one project only. */
function inviteLead(Project $project): User
{
    $role = Role::query()->create(['key' => 'office', 'name' => 'Office'])->refresh();
    app(RoleManager::class)->grant($role, ['core.users.manage', 'projects.view'], test()->admin);
    $lead = invitePerson('employee');
    app(RoleManager::class)->assign($lead, $role);
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => test()->lead->id]);
    app(RoleManager::class)->refreshUserType($lead);

    return $lead->fresh();
}

it('invites a person with projects, and the mail names them', function () {
    $this->post('/admin/users', inviteData([['id' => $this->one->id, 'role' => $this->member->id], ['id' => $this->two->id, 'role' => $this->lead->id]]))->assertSessionHasNoErrors()->assertRedirect();

    $person = User::query()->where('email', 'new@example.test')->sole();
    expect(ProjectMember::query()->where('user_id', $person->id)->orderBy('project_id')->pluck('project_role_id', 'project_id')->all())->toEqual([$this->one->id => $this->member->id, $this->two->id => $this->lead->id])
        ->and(AuditEntry::query()->where('action', 'projects.member.added')->count())->toBe(2)
        // A lead counts as a full person for the license.
        ->and($person->user_type->value)->toBe('full');
    Notification::assertSentTo($person, InvitationLink::class, fn (InvitationLink $mail): bool => str_contains(implode(' ', $mail->toMail($person)->introLines), 'Project 1, Project 2'));
});

/** What the window of the invitation asks for when it opens; the list itself comes without it. */
function inviteChoices(): array
{
    $page = test()->get('/admin/users')->assertOk()->inertiaPage();
    expect($page['props'])->not->toHaveKey('choices');

    return test()->get('/admin/users', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page['version'], 'X-Inertia-Partial-Component' => 'admin/Users', 'X-Inertia-Partial-Data' => 'choices'])->assertOk()->json('props.choices');
}

it('offers open projects with the roles the person may give there', function () {
    $offer = inviteChoices()['projects'];
    expect(array_column($offer['items'], 'value'))->toBe([$this->one->id, $this->two->id])
        ->and(array_column($offer['items'][0]['options'], 'value'))->toContain($this->lead->id, $this->member->id);

    $lead = inviteLead($this->two);
    auth()->logout();
    $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($lead);
    $offer = inviteChoices()['projects'];
    expect(array_column($offer['items'], 'value'))->toBe([$this->two->id]);

    app(TenantModules::class)->disable('projects');
    app()->forgetScopedInstances();
    expect(inviteChoices())->toBe([]);
});

it('invites nobody when one project is refused', function (Closure $projects) {
    $lead = inviteLead($this->two);
    auth()->logout();
    $before = User::query()->count();
    $response = $this->flushSession()->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->actingAs($lead)->post('/admin/users', inviteData($projects()));

    $response->status() === 403 || $response->assertSessionHasErrors('projects');
    expect(User::query()->count())->toBe($before)->and(ProjectMember::query()->count())->toBe(1);
    Notification::assertNothingSent();
})->with([
    'a project of somebody else' => [fn () => [['id' => test()->two->id, 'role' => test()->member->id], ['id' => test()->one->id, 'role' => test()->member->id]]],
    'a closed one' => [fn () => [['id' => test()->closed->id, 'role' => test()->member->id]]],
    'a role with more rights than their own' => [function () {
        $role = ProjectRole::query()->create(['key' => 'strong', 'name_string' => 'core:roles.admin'])->refresh();
        DB::table('project_role_permissions')->insert(['tenant_id' => $role->tenant_id, 'project_role_id' => $role->id, 'permission_key' => 'core.settings.manage']);

        return [['id' => test()->two->id, 'role' => $role->id]];
    }],
]);

it('refuses the same project twice, also written another way, and a shape that is none', function (Closure $projects) {
    $this->post('/admin/users', inviteData($projects()))->assertSessionHasErrors();
    expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();
})->with([
    [fn () => [['id' => test()->one->id, 'role' => test()->member->id], ['id' => strtoupper(test()->one->id), 'role' => test()->member->id]]],
    [fn () => [['id' => test()->one->id]]],
    [fn () => ['x' => 'y']],
]);

/** @param  list<string>  $scopes */
function inviteToken(User $user, array $scopes = ['core:people']): array
{
    $secret = app(ApiTokens::class)->create($user, 'Test', $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return ['Authorization' => "Bearer {$secret}"];
}

it('lists, invites and changes people by the API, without anything secret', function () {
    $headers = inviteToken($this->admin);
    $list = $this->getJson('/api/v1/users', $headers)->assertOk()->json();
    expect($list['total'])->toBe(1)->and(array_keys($list['data'][0]))->toEqualCanonicalizing(['id', 'name', 'email', 'type', 'active', 'invitation_open', 'two_factor', 'roles', 'skills', 'languages', 'department_id', 'first_day', 'last_day']);

    $id = $this->postJson('/api/v1/users', inviteData([['id' => $this->one->id, 'role' => $this->member->id]]), $headers)->assertCreated()->assertJson(['sent' => true])->assertJsonMissingPath('token')->json('id');
    app(TenantContext::class)->set($this->tenant);
    expect(ProjectMember::query()->where('user_id', $id)->count())->toBe(1);
    $this->getJson("/api/v1/users/{$id}", $headers)->assertOk()->assertJson(['invitation_open' => true, 'active' => true]);

    // Only the name: the roles stay.
    $roles = [Role::query()->where('key', 'employee')->firstOrFail()->id];
    $this->patchJson("/api/v1/users/{$id}", ['name' => 'Other Name'], $headers)->assertOk()->assertJson(['name' => 'Other Name', 'roles' => $roles]);
    $lead = Role::query()->where('key', 'project_lead')->firstOrFail()->id;
    $this->patchJson("/api/v1/users/{$id}", ['roles' => [$lead]], $headers)->assertOk()->assertJson(['roles' => [$lead]]);

    $this->postJson("/api/v1/users/{$id}/deactivate", [], $headers)->assertOk()->assertJson(['active' => false]);
    $this->postJson("/api/v1/users/{$id}/invite", [], $headers)->assertForbidden();
    $this->postJson("/api/v1/users/{$id}/reactivate", [], $headers)->assertOk()->assertJson(['active' => true]);
});

it('keeps the limits of the page by the API', function () {
    $headers = inviteToken($this->admin);
    // The own account, and the last administrator.
    $this->patchJson("/api/v1/users/{$this->admin->id}", ['name' => 'Me'], $headers)->assertForbidden();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate", [], $headers)->assertForbidden();
    $this->getJson('/api/v1/users', inviteToken($this->admin, ['core:admin']))->assertForbidden();

    $lead = inviteLead($this->two);
    $token = Role::query()->where('key', 'office')->firstOrFail();
    app(RoleManager::class)->grant($token, ['core.api_tokens.manage'], $this->admin);
    $headers = inviteToken($lead->fresh());
    $before = User::query()->count();
    $this->postJson('/api/v1/users', inviteData(role: 'admin'), $headers)->assertForbidden();
    $this->patchJson("/api/v1/users/{$this->admin->id}", ['name' => 'Taken'], $headers)->assertForbidden();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate", [], $headers)->assertForbidden();
    app(TenantContext::class)->set($this->tenant);
    expect(User::query()->count())->toBe($before)->and($this->admin->fresh()->deactivated_at)->toBeNull();
});

it('reaches nobody of another company by the API', function () {
    $other = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): User => User::factory()->create());
    $headers = inviteToken($this->admin);

    $this->getJson("/api/v1/users/{$other->id}", $headers)->assertNotFound();
    $this->patchJson("/api/v1/users/{$other->id}", ['name' => 'X'], $headers)->assertNotFound();
    $this->postJson("/api/v1/users/{$other->id}/deactivate", [], $headers)->assertNotFound();
});
