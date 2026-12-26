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
use App\Privacy\AccountRecords;
use App\SavedViews\SavedView;
use App\SavedViews\SavedViews;
use App\SavedViews\SavedViewTile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectMember;

// S-1808, S-1809: a list or a board under a name, for oneself or for everybody.

beforeEach(function () {
    foreach (['work', 'invoices', 'quotes'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Demo', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->admin = svUser('admin');
});

function svUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function svProject(string $name, string $status = 'active'): Project
{
    return Project::query()->create(['number' => 'P-'.Str::random(5), 'name' => $name, 'company_id' => test()->company->id, 'status' => $status, 'billing_model' => 'time_material', 'currency' => 'EUR', 'warn_percent' => 80]);
}

/** @param array<string, mixed> $address */
function svSave(string $list, array $address, string $name = 'Monday', bool $shared = false): SavedView
{
    test()->post('/views', ['list' => $list, 'name' => $name, 'address' => $address, 'shared' => $shared])->assertSessionHasNoErrors()->assertRedirect();

    return SavedView::query()->where('name', $name)->where('list', $list)->sole();
}

function svToken(User $user, array $scopes): string
{
    app('auth')->forgetGuards();

    return app(ApiTokens::class)->create($user, 'Views', $scopes, 30)['secret'];
}

it('brings a list back with its filters, order and groups', function (string $list, string $path, array $address, string $page) {
    svProject('Alpha');
    $this->actingAs($this->admin);
    $view = svSave($list, $address);
    $target = $this->get("/views/{$view->id}")->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    expect(parse_url($target, PHP_URL_PATH))->toBe($path)->and($query)->toEqual([...$address, 'saved' => $view->id]);
    $this->get($target)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component($page, false)
        ->where('saved.opened', $view->id)->where('saved.views.0.name', 'Monday')->where('saved.views.0.own', true)->where('saved.views.0.address', $address));
})->with([
    'invoices' => ['invoices', '/invoices', ['status' => 'overdue', 'sort' => 'due_date', 'dir' => 'asc'], 'Invoices::Invoices'],
    'quotes' => ['quotes', '/quotes', ['status' => 'sent', 'q' => 'web'], 'Quotes::Quotes'],
    'portfolio' => ['portfolio', '/projects/portfolio', ['status' => 'active', 'group' => 'customer', 'sort' => 'booked', 'dir' => 'desc'], 'Projects::Portfolio'],
]);

it('brings a board back with rows, colour, width and cards, and an address nobody saved works the same (S-1808)', function () {
    $project = svProject('Alpha');
    $address = ['lanes' => 'assignee', 'colour' => 'priority', 'wide' => '1', 'compact' => '0', 'fields' => 'due,labels', 'text' => 'pay'];
    $this->actingAs($this->admin);
    $view = svSave("board:{$project->id}", $address);
    $this->followingRedirects()->get("/views/{$view->id}")->assertInertia(fn (AssertableInertia $p) => $p->component('Work::Board', false)->where('asked', $address)->where('saved.opened', $view->id)->where('saved.tiles', false));
    // As until now without one, and never in the board of another project.
    $this->get("/tasks/projects/{$project->id}/board")->assertInertia(fn (AssertableInertia $p) => $p->where('asked', null)->has('saved.views', 1));
    $this->get('/tasks/projects/'.svProject('Beta')->id.'/board')->assertInertia(fn (AssertableInertia $p) => $p->has('saved.views', 0));
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasErrors('tile');
});

it('shares a view, not what it shows', function () {
    $mine = svProject('Mine');
    svProject('Hidden');
    $member = svUser('employee');
    ProjectMember::query()->create(['project_id' => $mine->id, 'user_id' => $member->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->sole()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($member);
    $field = ProjectField::query()->create(['name' => 'Margin', 'type' => 'text', 'required' => false, 'in_list' => true, 'restricted' => true, 'options' => [], 'sort_order' => 1]);

    $this->actingAs($this->admin);
    $shared = svSave('portfolio', ['status' => 'active', 'field' => [$field->id => 'secret']], 'Shared', true);
    $plain = svSave('portfolio', ['status' => 'active'], 'Plain', true);
    svSave('portfolio', ['status' => 'closed'], 'Private');
    $invoices = svSave('invoices', ['status' => 'overdue'], 'Overdue', true);

    // Not told that there is something they may not see, and no number that would count something else (review of 0.26).
    $this->actingAs($member)->get("/views/{$shared->id}")->assertRedirect();
    expect(session('inertia.flash_data'))->toBeNull();
    $this->put("/views/{$shared->id}/tile", ['tile' => true])->assertRedirect()->assertSessionHasNoErrors();
    expect(app(SavedViews::class)->cards($member))->toBe([]);

    $this->actingAs($member)->get('/projects/portfolio')->assertInertia(fn (AssertableInertia $p) => $p->has('saved.views', 2)
        ->where('saved.views.0.name', 'Plain')->where('saved.views.0.own', false)
        // What others must not see is not in the address they get either.
        ->where('saved.views.1.address', ['status' => 'active']));
    $this->put("/views/{$plain->id}/tile", ['tile' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('cards', fn ($cards) => collect($cards)->firstWhere('name', 'Plain')['value'] === '1'));
    $this->actingAs($this->admin)->put("/views/{$plain->id}/tile", ['tile' => true])->assertRedirect();
    $this->get('/dashboard')->assertInertia(fn (AssertableInertia $p) => $p->where('cards', fn ($cards) => collect($cards)->firstWhere('name', 'Plain')['value'] === '2'));

    // Only who made it changes it, and a list one may not open is not there.
    $this->actingAs($member)->put("/views/{$plain->id}", ['name' => 'Mine now', 'shared' => false, 'address' => ['status' => 'closed']])->assertNotFound();
    $this->delete("/views/{$plain->id}")->assertNotFound();
    $this->get("/views/{$invoices->id}")->assertNotFound();
    $this->put("/views/{$invoices->id}/tile", ['tile' => true])->assertNotFound();
    $this->post('/views', ['list' => 'invoices', 'name' => 'X', 'shared' => false, 'address' => ['status' => 'open']])->assertNotFound();
    expect($plain->refresh()->name)->toBe('Plain');
    $shared->delete();
});

it('says that a filter was left out when its client is gone', function () {
    $this->actingAs($this->admin);
    $view = SavedView::query()->create(['owner_id' => $this->admin->id, 'list' => 'invoices', 'name' => 'Old', 'address' => ['status' => 'open', 'company_id' => strtolower((string) Str::ulid())], 'shared' => false]);
    $this->get("/views/{$view->id}")->assertRedirect("/invoices?status=open&saved={$view->id}");
    expect(session('inertia.flash_data')['toast']['message'])->toContain('left out');
    $kept = svSave('invoices', ['status' => 'open', 'company_id' => $this->company->id], 'Kept');
    session()->forget('inertia.flash_data');
    $this->get("/views/{$kept->id}")->assertRedirect();
    expect(session('inertia.flash_data'))->toBeNull();
});

it('refuses an empty view, a name twice and too many tiles, and changes an own one', function () {
    $this->actingAs($this->admin);
    $this->post('/views', ['list' => 'invoices', 'name' => 'X', 'shared' => false, 'address' => ['nonsense' => '1', 'status' => 'nothing']])->assertSessionHasErrors('address');
    $view = svSave('invoices', ['status' => 'open']);
    $this->post('/views', ['list' => 'invoices', 'name' => 'Monday', 'shared' => false, 'address' => ['status' => 'paid']])->assertSessionHasErrors('name');
    svSave('quotes', ['status' => 'sent']);
    $this->put("/views/{$view->id}", ['name' => 'Tuesday', 'shared' => true, 'address' => ['status' => 'paid']])->assertRedirect("/views/{$view->id}");
    expect($view->refresh()->only(['name', 'shared', 'address', 'list']))->toEqual(['name' => 'Tuesday', 'shared' => true, 'address' => ['status' => 'paid'], 'list' => 'invoices']);
    foreach (range(1, 13) as $n) {
        $answer = $this->put('/views/'.svSave('invoices', ['q' => "n{$n}"], "N{$n}")->id.'/tile', ['tile' => true]);
        $n <= 12 ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors('tile');
    }
    $this->delete("/views/{$view->id}")->assertRedirect();
    expect(SavedView::query()->find($view->id))->toBeNull();
});

it('gives the place of a tile back that nobody sees, and lets it be taken away (review of 0.26)', function () {
    $this->actingAs($this->admin);
    $views = array_map(fn (int $n): SavedView => svSave('invoices', ['q' => "n{$n}"], "N{$n}", true), range(1, 13));
    $colleague = svUser('admin');
    $this->actingAs($colleague);
    foreach (array_slice($views, 0, 12) as $view) {
        $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
    }
    $views[0]->update(['shared' => false]);
    $this->put("/views/{$views[12]->id}/tile", ['tile' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->put("/views/{$views[0]->id}/tile", ['tile' => false])->assertRedirect()->assertSessionHasNoErrors();
    expect(SavedViewTile::query()->where('user_id', $colleague->id)->pluck('view_id')->all())->not->toContain($views[0]->id)->toHaveCount(12);
});

it('shows no number once the client of the filter is gone (review of 0.26)', function () {
    $this->actingAs($this->admin);
    $view = SavedView::query()->create(['owner_id' => $this->admin->id, 'list' => 'invoices', 'name' => 'Old', 'address' => ['status' => 'open', 'company_id' => strtolower((string) Str::ulid())], 'shared' => false]);
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertSessionHasNoErrors();
    expect(app(SavedViews::class)->cards($this->admin))->toBe([]);
});

it('lets who manages the settings remove a shared view of somebody who left, and nobody else (review of 0.26)', function () {
    $owner = svUser('admin');
    $this->actingAs($owner);
    $shared = svSave('invoices', ['q' => 'Somebody'], 'About somebody', true);
    $private = svSave('invoices', ['q' => 'x'], 'Private');
    $owner->forceFill(['deactivated_at' => now()])->save();
    $this->actingAs(svUser('controller'))->delete("/views/{$shared->id}")->assertNotFound();
    $this->get('/invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('saved.views.0.removable', false));
    $this->actingAs($this->admin)->get('/invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('saved.views.0.removable', true)->where('saved.views.0.own', false));
    $this->delete("/views/{$private->id}")->assertNotFound();
    $this->delete("/views/{$shared->id}")->assertRedirect();
    expect(SavedView::query()->find($shared->id))->toBeNull()
        ->and(AuditEntry::query()->where('action', 'views.removed')->sole()->contextData())->toEqual(['list' => 'invoices', 'name' => 'About somebody']);
});

it('hides views and tiles while the module is off', function () {
    $this->actingAs($this->admin);
    $view = svSave('quotes', ['status' => 'sent']);
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertRedirect();
    expect(app(SavedViews::class)->cards($this->admin))->toHaveCount(1);
    app(TenantModules::class)->disable('quotes');
    app()->forgetScopedInstances();
    expect(app(SavedViews::class)->cards($this->admin))->toBe([]);
    $this->get("/views/{$view->id}")->assertNotFound();
});

it('does the same by the API, with the read scope of the module', function () {
    $token = svToken($this->admin, ['core:read', 'core:write', 'invoices:read']);
    $id = $this->withToken($token)->postJson('/api/v1/views', ['list' => 'invoices', 'name' => 'By API', 'shared' => true, 'address' => ['status' => 'open']])->assertCreated()->json('id');
    $this->getJson('/api/v1/views?list=invoices')->assertOk()->assertJsonPath('views.0.address.status', 'open');
    $this->putJson("/api/v1/views/{$id}/tile", ['tile' => true])->assertNoContent();
    $this->putJson("/api/v1/views/{$id}", ['name' => 'Changed', 'shared' => false, 'address' => ['status' => 'paid']])->assertOk();
    $this->getJson('/api/v1/views?list=quotes')->assertNotFound();
    $this->postJson('/api/v1/views', ['list' => 'portfolio', 'name' => 'No', 'shared' => false, 'address' => ['status' => 'active']])->assertNotFound();
    $this->deleteJson("/api/v1/views/{$id}")->assertNoContent();
    expect(SavedView::query()->count())->toBe(0);
});

it('hands a person the filters of their views and what is on their dashboard (review of 0.26)', function () {
    $this->actingAs($this->admin);
    $view = svSave('invoices', ['q' => 'lipa'], 'Mine');
    $this->put("/views/{$view->id}/tile", ['tile' => true])->assertRedirect();
    $data = app(AccountRecords::class)->export($this->admin);
    expect($data['saved_views'][0])->toEqual(['list' => 'invoices', 'name' => 'Mine', 'shared' => false, 'filters' => ['q' => 'lipa']])
        ->and($data['dashboard_views'])->toBe([['list' => 'invoices', 'name' => 'Mine']]);
});
