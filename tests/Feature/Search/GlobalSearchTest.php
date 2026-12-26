<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Search\GlobalSearch;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Invoices\Domain\Invoice;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Quotes\Domain\Quote;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;

/*
 * PRD-CORE-08, S-0914: one search for customers, projects and tasks, for the command palette.
 */

beforeEach(function () {
    foreach (['crm', 'projects', 'work'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->company = searchCompany('C-00001', 'Alfa Gradnja');
    $this->project = searchProject('P-00001', 'Alfa Portal');
    $this->admin = searchUser('admin', 'Adem Admin');
    $this->lead = searchUser('project_lead', 'Lea Lead', $this->project);
    $this->stranger = searchUser('employee', 'Sven Stranger');
});

function searchCompany(string $number, string $name): Company
{
    return Company::query()->create(['number' => $number, 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function searchProject(string $number, string $name): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

function searchUser(string $role, string $name, ?Project $in = null, string $projectRole = 'project_lead'): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    if ($in !== null) {
        ProjectMember::query()->create(['project_id' => $in->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $projectRole)->firstOrFail()->id]);
    }
    app()->forgetScopedInstances();

    return $user;
}

function searchIssue(string $title, ?Project $project = null, ?User $by = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $project ??= test()->project;
    test()->actingAs($by ?? test()->lead)->post('/tasks/projects/'.$project->id, ['title' => $title, 'issue_type_id' => $type])->assertSessionHasNoErrors();

    return Issue::query()->where('title', $title)->firstOrFail();
}

/** @return array<string, list<array<string, mixed>>> hits by group key */
function searchGroups(User $user, string $q): array
{
    $json = test()->actingAs($user)->getJson('/search?q='.urlencode($q))->assertOk()->json('groups');

    return collect($json)->mapWithKeys(fn (array $g): array => [$g['key'] => $g['hits']])->all();
}

it('finds customers, projects and tasks in groups, with the address of each', function () {
    $issue = searchIssue('Alfa montaža');

    $groups = searchGroups($this->admin, 'alfa');

    expect(array_keys($groups))->toBe(['companies', 'projects', 'tasks'])
        ->and($groups['companies'][0])->toMatchArray(['title' => 'Alfa Gradnja', 'code' => 'C-00001', 'url' => '/crm/companies/'.$this->company->id])
        ->and($groups['projects'][0])->toMatchArray(['title' => 'Alfa Portal', 'code' => 'P-00001', 'url' => '/projects/'.$this->project->id])
        ->and($groups['tasks'][0])->toMatchArray(['title' => 'Alfa montaža', 'url' => '/tasks/'.$issue->id])
        ->and($groups['tasks'][0]['code'])->toEndWith('-1');

    $labels = collect($this->actingAs($this->admin)->getJson('/search?q=alfa')->json('groups'))->pluck('label')->all();
    expect($labels)->toBe(['Customers', 'Projects', 'Tasks']);
});

it('finds a task by its key and a project by its number', function () {
    $issue = searchIssue('Bez imena');
    $key = searchGroups($this->admin, 'alfa')['projects'][0]['code'];
    $taskKey = app(IssueReader::class)->key($issue);

    expect(searchGroups($this->admin, $taskKey)['tasks'][0]['title'])->toBe('Bez imena')
        ->and(searchGroups($this->admin, $key)['projects'][0]['title'])->toBe('Alfa Portal');
});

it('gives nothing to somebody without rights', function () {
    searchIssue('Alfa montaža');

    $this->actingAs($this->stranger)->getJson('/search?q=alfa')->assertOk()->assertExactJson(['groups' => []]);
});

it('shows a member only the projects and tasks of the projects they belong to', function () {
    searchIssue('Alfa montaža');
    searchProject('P-00002', 'Alfa Tajni');
    $employee = searchUser('employee', 'Mia Member', $this->project, 'project_member');

    $groups = searchGroups($this->lead, 'alfa');
    $mine = searchGroups($employee, 'alfa');

    expect(array_column($groups['projects'], 'title'))->toBe(['Alfa Portal'])
        ->and(array_keys($mine))->toBe(['tasks']);
});

it('does not find the tasks of a project that is no longer active, whoever asks', function () {
    $kept = searchProject('P-00002', 'Alfa Drugi');
    searchIssue('Alfa montaža');
    searchIssue('Alfa ostaje', $kept, $this->admin);
    $employee = searchUser('employee', 'Mia Member', $this->project, 'project_member');
    expect(array_column(searchGroups($this->admin, 'alfa')['tasks'], 'title'))->toEqualCanonicalizing(['Alfa montaža', 'Alfa ostaje']);

    // The project is closed after the tasks were made.
    $this->project->update(['status' => 'closed']);
    app()->forgetScopedInstances();

    // Somebody who sees every project, a member of the project, and the key of the task.
    expect(array_column(searchGroups($this->admin, 'alfa')['tasks'], 'title'))->toBe(['Alfa ostaje'])
        ->and(searchGroups($this->lead, 'alfa'))->not->toHaveKey('tasks')
        ->and(searchGroups($employee, 'montaža'))->toBe([])
        ->and(searchGroups($this->admin, app(IssueReader::class)->key(Issue::query()->where('title', 'Alfa montaža')->firstOrFail())))->not->toHaveKey('tasks');
});

it('never reaches into another company', function () {
    $foreign = Tenant::factory()->create();
    app(TenantContext::class)->run($foreign, function () {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Alfa Tuđa', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        Project::query()->create(['number' => 'P-00001', 'name' => 'Alfa Tuđi', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    });

    $groups = searchGroups($this->admin, 'alfa');

    expect(array_column($groups['companies'], 'title'))->toBe(['Alfa Gradnja'])
        ->and(array_column($groups['projects'], 'title'))->toBe(['Alfa Portal']);
});

it('never shows a task of another company, by title or by key, in the page or over the API', function () {
    $own = searchIssue('Alfa montaža');
    $foreign = Tenant::factory()->create();
    // The types and workflows are read once per request: the other company gets its own.
    app()->forgetScopedInstances();
    $foreignKey = app(TenantContext::class)->run($foreign, function () use ($foreign) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beta Tuđa', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Beta Tuđi', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
        $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
        $issue = app(Issues::class)->create($project->id, ['title' => 'Alfa tuđi zadatak', 'issue_type_id' => $type], [], User::factory()->create(['tenant_id' => $foreign->id]));

        return app(IssueReader::class)->key($issue);
    });
    app()->forgetScopedInstances();
    // The task exists, in the other company.
    expect(Issue::query()->withoutGlobalScopes()->where('title', 'Alfa tuđi zadatak')->where('tenant_id', $foreign->id)->count())->toBe(1);

    $byTitle = searchGroups($this->admin, 'alfa');
    expect(array_column($byTitle['tasks'], 'title'))->toBe(['Alfa montaža'])
        ->and($byTitle['tasks'][0]['url'])->toBe('/tasks/'.$own->id);

    // The key of the foreign task is a valid key there, and finds nothing here.
    expect(searchGroups($this->admin, $foreignKey))->not->toHaveKey('tasks');

    Sanctum::actingAs($this->admin, ['core:read', 'work:read']);
    $api = collect($this->getJson('/api/v1/search?q='.urlencode('tuđi'))->assertOk()->json('groups'))->flatMap(fn (array $g): array => array_column($g['hits'], 'title'))->all();
    expect($api)->toBe([]);
});

it('asks for two characters and does not run a search for less', function () {
    $this->actingAs($this->admin)->getJson('/search?q=a')->assertOk()->assertExactJson(['groups' => []]);
    $this->getJson('/search?q=+a+')->assertOk()->assertExactJson(['groups' => []]);
    $this->getJson('/search')->assertOk()->assertExactJson(['groups' => []]);
    $this->getJson('/search?q[]=alfa')->assertOk()->assertExactJson(['groups' => []]);
    expect(searchGroups($this->admin, 'al'))->toHaveKey('companies');
});

it('returns at most eight results in a group', function () {
    foreach (range(2, 10) as $n) {
        searchCompany(sprintf('C-%05d', $n), "Alfa Kupac {$n}");
    }

    $companies = searchGroups($this->admin, 'alfa')['companies'];

    expect($companies)->toHaveCount(8);
});

it('takes percent and underscore as plain characters', function () {
    expect($this->actingAs($this->admin)->getJson('/search?q=%25%25')->assertOk()->json('groups'))->toBe([])
        ->and($this->getJson('/search?q=al_a')->json('groups'))->toBe([]);
});

it('leaves out the group of a module that is switched off for the company', function () {
    searchIssue('Alfa montaža');
    app(TenantModules::class)->disable('work');

    $groups = searchGroups($this->admin, 'alfa');

    expect(array_keys($groups))->toBe(['companies', 'projects']);
});

it('is for signed-in people only', function () {
    $this->getJson('/search?q=alfa')->assertUnauthorized();
});

it('limits how often a person may search', function () {
    $this->actingAs($this->admin);
    foreach (range(1, 120) as $ignored) {
        $this->getJson('/search?q=alfa')->assertOk();
    }

    $this->getJson('/search?q=alfa')->assertStatus(429);
});

it('serves the same over the API, only within the scopes of the token', function () {
    searchIssue('Alfa montaža');

    Sanctum::actingAs($this->admin, ['core:read', 'crm:read']);
    $groups = collect($this->getJson('/api/v1/search?q=alfa')->assertOk()->json('groups'))->pluck('key')->all();
    expect($groups)->toBe(['companies']);

    Sanctum::actingAs($this->admin, ['core:read', 'crm:read', 'projects:read', 'work:read']);
    $groups = collect($this->getJson('/api/v1/search?q=alfa')->assertOk()->json('groups'))->pluck('key')->all();
    expect($groups)->toBe(['companies', 'projects', 'tasks']);

    Sanctum::actingAs($this->admin, ['crm:read']);
    $this->getJson('/api/v1/search?q=alfa')->assertForbidden();
});

it('is in the OpenAPI document', function () {
    expect(Artisan::call('projektrack:api:openapi', ['--check' => true]))->toBe(0)
        ->and(file_get_contents(base_path('docs/api/openapi.json')))->toContain('"/api/v1/search"');
});

it('logs a failing source without the typed term or its bindings', function () {
    $source = new class implements SearchSource
    {
        public function key(): string
        {
            return 'broken';
        }

        public function module(): string
        {
            return 'crm';
        }

        public function scope(): string
        {
            return 'crm.read';
        }

        public function label(): string
        {
            return 'core:nav.dashboard';
        }

        public function search(User $user, string $term, int $limit): array
        {
            throw new QueryException('mysql', 'select * from companies where name like ?', [$term], new PDOException('SQLSTATE[42S02]: Base table not found', 0));
        }
    };
    app()->instance('search.broken', $source);
    app()->tag(['search.broken'], SearchSource::TAG);
    Log::spy();

    expect(app(GlobalSearch::class)->run($this->admin, 'geheim-suchwort'))->toBeArray();

    Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context): bool {
        $dump = $message.json_encode($context);

        return ! str_contains($dump, 'geheim-suchwort') && $context['exception'] === QueryException::class && array_key_exists('code', $context);
    });
});

/** An invoice and a quote of a client, as short as the lists need them (S-1792). */
function searchDocuments(): array
{
    foreach (['invoices', 'quotes'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $invoice = Invoice::query()->forceCreate(['company_id' => test()->company->id, 'kind' => 'invoice', 'status' => 'draft', 'currency' => 'EUR', 'locale' => 'en', 'service_from' => '2026-11-01', 'service_to' => '2026-11-30']);
    test()->actingAs(test()->admin)->post('/quotes', ['company_id' => test()->company->id, 'title' => 'Krovna konstrukcija', 'valid_until' => now()->addMonth()->toDateString()])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return [$invoice, Quote::query()->sole()];
}

it('finds an invoice and a quote by number, title or client, with their state', function () {
    [$invoice, $quote] = searchDocuments();

    $groups = searchGroups($this->admin, 'alfa');
    expect($groups['invoices'][0])->toMatchArray(['title' => 'Alfa Gradnja, Draft', 'url' => '/invoices/'.$invoice->id])
        ->and($groups['quotes'][0])->toMatchArray(['title' => 'Krovna konstrukcija, Alfa Gradnja, Draft', 'code' => $quote->number, 'url' => '/quotes/'.$quote->id])
        ->and(array_keys(searchGroups($this->admin, 'krovna')))->toBe(['quotes'])
        ->and(searchGroups($this->admin, $quote->number)['quotes'][0]['id'])->toBe($quote->id);

    // An issued one, also by a part of its number.
    Invoice::query()->whereKey($invoice->id)->toBase()->update(['number' => 'INV-2026-0417', 'status' => 'finalized']);
    foreach (['INV-2026-0417', '0417'] as $term) {
        expect(searchGroups($this->admin, $term)['invoices'][0] ?? null)->toMatchArray(['id' => $invoice->id, 'code' => 'INV-2026-0417']);
    }
});

it('finds a contact by name and address, and opens the client', function () {
    Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Zlata', 'last_name' => 'Mirić', 'email_normalized' => 'zlata@example.test', 'invoice_recipient' => false]);

    foreach (['zlata mir', 'mirić zlata', 'zlata@example'] as $term) {
        expect(searchGroups($this->admin, $term)['contacts'][0] ?? null)->toMatchArray(['title' => 'Zlata Mirić, Alfa Gradnja', 'url' => '/crm/companies/'.$this->company->id]);
    }
    expect(searchGroups($this->stranger, 'zlata'))->toBe([]);
    $this->company->update(['status' => 'archived']);
    expect(searchGroups($this->admin, 'zlata'))->toBe([]);
});

it('shows no invoice, quote or contact without the right, the module or the scope', function () {
    searchDocuments();
    expect(searchGroups($this->stranger, 'alfa'))->toBe([])
        ->and(array_keys(searchGroups($this->lead, 'krovna')))->toBe(app(Permissions::class)->allows($this->lead->fresh(), 'quotes.view') ? ['quotes'] : []);

    Sanctum::actingAs($this->admin, ['core:read', 'crm:read', 'quotes:read']);
    expect(array_column($this->getJson('/api/v1/search?q=alfa')->assertOk()->json('groups'), 'key'))->toBe(['companies', 'quotes']);

    app(TenantModules::class)->disable('quotes');
    app()->forgetScopedInstances();
    expect(array_keys(searchGroups($this->admin, 'alfa')))->not->toContain('quotes');
});
