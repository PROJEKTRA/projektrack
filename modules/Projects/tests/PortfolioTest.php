<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectField;
use Modules\Projects\Domain\ProjectFieldValue;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Http\PortfolioView;

/*
 * BL-053: the portfolio table of projects.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = ptCompany('Alpha GmbH');
});

function ptCompany(string $name): Company
{
    return Company::query()->create(['number' => 'C-'.sprintf('%05d', Company::query()->count() + 1), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function ptUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @param array<string, mixed> $attributes */
function ptProject(array $attributes = []): Project
{
    return Project::query()->create([
        'number' => sprintf('P-%05d', Project::query()->count() + 1), 'name' => 'Project', 'company_id' => test()->company->id,
        'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR', ...$attributes,
    ]);
}

function ptJoin(Project $project, User $user, string $role = 'project_lead'): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app()->forgetScopedInstances();
}

/** Work packages with these planned minutes (null: no plan). */
function ptPlan(Project $project, ?int ...$minutes): void
{
    foreach ($minutes as $planned) {
        $n = WorkPackage::query()->count() + 1;
        WorkPackage::query()->create(['project_id' => $project->id, 'name' => "Package {$n}", 'wbs_code' => (string) $n, 'path' => sprintf('%04d', $n), 'sort_order' => $n, 'status' => 'open', 'planned_minutes' => $planned]);
    }
}

/** @param array<string, int> $minutes booked minutes by project id */
function ptTime(array $minutes): void
{
    app()->bind(BookedTime::class, fn () => new class($minutes) implements BookedTime
    {
        /** @param array<string, int> $minutes */
        public function __construct(private array $minutes) {}

        public function minutesByProject(array $projectIds): array
        {
            return array_intersect_key($this->minutes, array_flip($projectIds));
        }

        public function minutesByWorkPackage(string $projectId): array
        {
            return [];
        }

        public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
        {
            return 0;
        }
    });
}

/** The props of the page, as the data of the page, so that it needs no built assets. */
function ptPage(string $url, ?User $as = null): array
{
    $request = $as === null ? test() : test()->actingAs($as);

    return $request->getJson($url, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk()->json('props');
}

/** @return array<string, mixed> */
function ptApi(string $url, User $user, string $role, array $scopes = ['projects:read']): array
{
    app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    $secret = app(ApiTokens::class)->create($user, 't'.Str::random(5), $scopes, 30)['secret'];
    app('auth')->forgetGuards();

    return test()->withToken($secret)->getJson($url)->assertOk()->json();
}

function ptMilestone(Project $project, string $name, string $due, string $status = 'open'): void
{
    Milestone::query()->create(['project_id' => $project->id, 'name' => $name, 'due_date' => $due, 'status' => $status]);
}

/** @param array<string, array<string, mixed>> $groups */
function ptNames(array $groups): array
{
    return array_map(fn (array $g): array => array_column($g['rows'], 'name'), $groups);
}

it('shows the figures of the project page', function () {
    $controller = ptUser('controller');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 18000]);
    $lead = ptUser('project_lead');
    ptJoin($project, $lead);
    ptTime([$project->id => 16560]);
    ptPlan($project, 6000, 3000, null);
    ptMilestone($project, 'Later', '2027-03-01');
    ptMilestone($project, 'Soon', '2027-01-15');
    ptMilestone($project, 'Done', '2026-12-01', 'reached');

    $page = ptPage("/projects/{$project->id}", $controller)['project'];
    $props = ptPage('/projects/portfolio');
    $row = $props['groups'][0]['rows'][0];

    expect($props['groups'])->toHaveCount(1)->and($props['groups'][0]['key'])->toBeNull()
        ->and($row['booked_minutes'])->toBe($page['booked_minutes'])->toBe(16560)
        // Planned is the plan of the work packages, as on the project page; the hour budget only gives the share used.
        ->and($row['planned_minutes'])->toBe(array_sum(array_column($page['work_packages'], 'planned_minutes')))->toBe(9000)
        ->and($row)->not->toHaveKey('budget_minutes')
        ->and($row['health'])->toBe($page['health'])->toBe('amber')
        ->and($row['number'])->toBe($page['number'])
        ->and($row['company'])->toBe($page['company'])
        ->and($row['lead'])->toBe(['id' => $lead->id, 'name' => $lead->name])
        ->and($row['budget_used'])->toBe(92)
        // The open milestone with the earliest day: not a later one, not a reached one.
        ->and($row['milestone'])->toBe(['name' => 'Soon', 'due_date' => '2027-01-15']);

    // The API answers the same.
    $api = ptApi('/api/v1/projects/portfolio', $controller, 'controller');
    expect($api['groups'])->toEqual($props['groups'])->and($api['truncated'])->toBeFalse();
});

it('groups by customer, project lead or status with a sum row each', function () {
    $controller = ptUser('controller');
    $beta = ptCompany('Beta GmbH');
    $anna = ptUser('project_lead');
    $one = ptProject(['name' => 'One', 'budget_minutes' => 6000]);
    $two = ptProject(['name' => 'Two']);
    $three = ptProject(['name' => 'Three', 'budget_minutes' => 12000, 'company_id' => $beta->id, 'status' => 'closed']);
    ptJoin($one, $anna);
    ptJoin($two, $anna);
    ptTime([$one->id => 3000, $two->id => 600, $three->id => 12600]);
    ptPlan($one, 4800);
    ptPlan($three, 9000);

    $by = fn (string $group): array => ptPage("/projects/portfolio?group={$group}", $controller)['groups'];

    $customers = $by('customer');
    expect(ptNames($customers))->toBe([['One', 'Two'], ['Three']])
        ->and(array_column($customers, 'label'))->toBe(['Alpha GmbH', 'Beta GmbH'])
        // Hours of every project; the share over the projects that have a budget.
        ->and($customers[0]['sum'])->toBe(['projects' => 2, 'planned_minutes' => 4800, 'booked_minutes' => 3600, 'budget_used' => 50])
        ->and($customers[1]['sum'])->toBe(['projects' => 1, 'planned_minutes' => 9000, 'booked_minutes' => 12600, 'budget_used' => 105]);

    $leads = $by('lead');
    expect(array_column($leads, 'key'))->toBe([$anna->id, null])
        ->and(ptNames($leads))->toBe([['One', 'Two'], ['Three']])
        ->and($leads[1]['sum']['projects'])->toBe(1);

    $statuses = $by('status');
    expect(array_column($statuses, 'key'))->toBe(['active', 'closed'])
        ->and(ptNames($statuses))->toBe([['One', 'Two'], ['Three']]);

    // Without a group: one group, with the sum of everything.
    expect(ptPage('/projects/portfolio?group=nonsense', $controller)['groups'][0]['sum'])->toBe(['projects' => 3, 'planned_minutes' => 13800, 'booked_minutes' => 16200, 'budget_used' => 87]);
});

it('filters by status, and shows all statuses without one', function () {
    $controller = ptUser('controller');
    ptProject(['name' => 'Open']);
    ptProject(['name' => 'Held', 'status' => 'on_hold']);
    ptProject(['name' => 'Over', 'status' => 'closed']);

    expect(ptNames(ptPage('/projects/portfolio', $controller)['groups']))->toBe([['Held', 'Open', 'Over']])
        ->and(ptNames(ptPage('/projects/portfolio?status=closed')['groups']))->toBe([['Over']])
        ->and(ptPage('/projects/portfolio?status=bogus')['status'])->toBeNull();
});

it('sorts by any column, empty values last, and ignores a column that is not offered', function () {
    $controller = ptUser('controller');
    $a = ptProject(['name' => 'Aaa', 'budget_minutes' => 1000]);
    $b = ptProject(['name' => 'Bbb', 'budget_minutes' => 1000]);
    $c = ptProject(['name' => 'Ccc']);
    $d = ptProject(['name' => 'Ddd', 'budget_minutes' => 1000]);
    ptTime([$a->id => 500, $b->id => 1500, $c->id => 900, $d->id => 990]);
    ptPlan($a, 700);
    ptPlan($b, 300);
    ptPlan($d, 500);
    ptMilestone($b, 'Late', '2027-05-01');
    ptMilestone($d, 'Early', '2027-02-01');
    $anna = ptUser('project_lead');
    $zoe = ptUser('project_lead');
    $anna->forceFill(['name' => 'Anna'])->save();
    $zoe->forceFill(['name' => 'Zoe'])->save();
    ptJoin($d, $anna);
    ptJoin($a, $zoe);

    $order = fn (string $query, ?User $as = null): array => array_column(ptPage("/projects/portfolio?{$query}", $as)['groups'][0]['rows'], 'name');

    expect($order('sort=name&dir=desc', $controller))->toBe(['Ddd', 'Ccc', 'Bbb', 'Aaa'])
        ->and($order('sort=booked&dir=asc'))->toBe(['Aaa', 'Ccc', 'Ddd', 'Bbb'])
        ->and($order('sort=booked&dir=desc'))->toBe(['Bbb', 'Ddd', 'Ccc', 'Aaa'])
        // Empty values stay last in both directions.
        ->and($order('sort=milestone&dir=asc'))->toBe(['Ddd', 'Bbb', 'Aaa', 'Ccc'])
        ->and($order('sort=milestone&dir=desc'))->toBe(['Bbb', 'Ddd', 'Aaa', 'Ccc'])
        ->and($order('sort=lead&dir=asc'))->toBe(['Ddd', 'Aaa', 'Bbb', 'Ccc'])
        ->and($order('sort=planned&dir=desc'))->toBe(['Aaa', 'Ddd', 'Bbb', 'Ccc'])
        ->and($order('sort=planned&dir=asc'))->toBe(['Bbb', 'Ddd', 'Aaa', 'Ccc'])
        // Red first, then amber (990 of 1000 with 90 %), then green.
        ->and($order('sort=health&dir=desc'))->toBe(['Bbb', 'Ddd', 'Aaa', 'Ccc'])
        ->and($order('sort=budget_used&dir=desc'))->toBe(['Bbb', 'Ddd', 'Aaa', 'Ccc'])
        // What is not a column is not sorted by.
        ->and($order('sort=password&dir=sideways'))->toBe(['Aaa', 'Bbb', 'Ccc', 'Ddd']);
    expect(ptPage('/projects/portfolio?sort=id')['sort'])->toBe('name')->and(ptPage('/projects/portfolio?sort=booked&dir=x')['dir'])->toBe('asc');
});

it('shows the own fields marked in list and sorts by them, never by a restricted one without the right', function () {
    $controller = ptUser('controller');
    $region = ProjectField::query()->create(['name' => 'Region', 'type' => 'select', 'options' => ['North', 'South'], 'sort_order' => 0, 'in_list' => true]);
    $rate = ProjectField::query()->create(['name' => 'Rate', 'type' => 'number', 'sort_order' => 1, 'in_list' => true, 'restricted' => true]);
    $hidden = ProjectField::query()->create(['name' => 'Cost centre', 'type' => 'text', 'sort_order' => 2]);
    $a = ptProject(['name' => 'Aaa']);
    $b = ptProject(['name' => 'Bbb']);
    foreach ([[$a, $region, 'South'], [$b, $region, 'North'], [$a, $rate, '9.5'], [$b, $rate, '10'], [$a, $hidden, 'x']] as [$project, $field, $value]) {
        ProjectFieldValue::query()->create(['project_id' => $project->id, 'project_field_id' => $field->id, 'value' => $value]);
    }

    $props = ptPage("/projects/portfolio?sort=field.{$region->id}", $controller);
    $names = fn (array $p): array => array_column($p['groups'][0]['rows'], 'name');
    expect(array_column($props['columns'], 'name'))->toBe(['Region', 'Rate'])
        ->and($names($props))->toBe(['Bbb', 'Aaa'])
        ->and($props['groups'][0]['rows'][1]['fields'])->toBe([$region->id => 'South', $rate->id => '9.5'])
        // Numbers sort as numbers: 9.5 before 10.
        ->and($names(ptPage("/projects/portfolio?sort=field.{$rate->id}")))->toBe(['Aaa', 'Bbb'])
        // A field that is not in the list is no column.
        ->and(ptPage("/projects/portfolio?sort=field.{$hidden->id}")['sort'])->toBe('name');

    // Exact-match filter of the list.
    expect($names(ptPage("/projects/portfolio?field[{$region->id}]=North")))->toBe(['Bbb']);

    // Whoever may not see the budget does not see the restricted field, its values or an order by it.
    $lead = ptUser('project_lead');
    ptJoin($a, $lead);
    ptJoin($b, $lead);
    $props = ptPage("/projects/portfolio?sort=field.{$rate->id}", $lead);
    expect($props['sort'])->toBe('name')->and(array_column($props['columns'], 'name'))->toBe(['Region'])
        ->and(json_encode($props))->not->toContain('9.5')->not->toContain('Rate')
        ->and(ptPage("/projects/portfolio?field[{$rate->id}]=10", $lead)['filters'])->toBe([]);
});

it('leaves the budget used out for those who may not see the budget, in the page and the API', function () {
    $controller = ptUser('controller');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 6000]);
    ptTime([$project->id => 3000]);
    ptPlan($project, 4000);
    $lead = ptUser('project_lead');
    ptJoin($project, $lead);

    expect(ptPage('/projects/portfolio', $controller)['groups'][0]['rows'][0]['budget_used'])->toBe(50);

    $page = ptPage('/projects/portfolio?group=customer', $lead);
    $row = $page['groups'][0]['rows'][0];
    // The hours stay, the share of the budget is missing (not blank).
    expect($row)->not->toHaveKey('budget_used')->and($row['planned_minutes'])->toBe(4000)->and($row['booked_minutes'])->toBe(3000)
        ->and($page['groups'][0]['sum'])->not->toHaveKey('budget_used')->and($page['groups'][0]['sum']['booked_minutes'])->toBe(3000);
    $api = ptApi('/api/v1/projects/portfolio?group=customer', $lead, 'project_lead');
    // Neither the share nor the hour budget it comes from (6000 minutes) is in the answer.
    expect(json_encode($api))->not->toContain('budget_used')->not->toContain('6000')->and(json_encode($page))->not->toContain('6000');
});

it('shows the budget of a group only when it is seen in every project with a budget', function () {
    $role = ProjectRole::query()->create(['key' => 'budget_viewer', 'is_system' => false]);
    app(RoleManager::class)->grantInProject($role, ['projects.view', 'projects.budget.view']);
    $user = ptUser('project_lead');
    $seen = ptProject(['name' => 'Seen', 'budget_minutes' => 1000]);
    $unseen = ptProject(['name' => 'Unseen', 'budget_minutes' => 1000]);
    $other = ptProject(['name' => 'Other', 'budget_minutes' => 1000]);
    ptJoin($seen, $user, 'budget_viewer');
    ptJoin($unseen, $user);
    ptTime([$seen->id => 250, $unseen->id => 750, $other->id => 1]);
    ptPlan($seen, 500);

    $props = ptPage('/projects/portfolio?group=customer', $user);
    $rows = array_column($props['groups'][0]['rows'], null, 'name');
    expect($rows)->toHaveCount(2)->and($rows['Seen'])->toHaveKey('budget_used', 25)->and($rows['Unseen'])->not->toHaveKey('budget_used')
        ->and($props['groups'][0]['sum'])->not->toHaveKey('budget_used');

    // Alone, the project that is seen gives the share.
    $solo = ptUser('project_lead');
    ptJoin($seen, $solo, 'budget_viewer');
    expect(ptPage('/projects/portfolio', $solo)['groups'][0]['sum'])->toBe(['projects' => 1, 'planned_minutes' => 500, 'booked_minutes' => 250, 'budget_used' => 25]);
});

it('lists only the projects the person may open', function () {
    $mine = ptProject(['name' => 'Mine']);
    ptProject(['name' => 'Not mine']);
    $lead = ptUser('project_lead');
    ptJoin($mine, $lead);

    expect(ptNames(ptPage('/projects/portfolio', $lead)['groups']))->toBe([['Mine']])
        ->and(ptNames(ptApi('/api/v1/projects/portfolio', $lead, 'project_lead')['groups']))->toBe([['Mine']]);
    // Whoever may see none, sees none.
    $nobody = ptUser('project_lead');
    expect(ptPage('/projects/portfolio', $nobody)['groups'])->toBe([]);
});

it('never shows the projects, leads or milestones of another company', function () {
    $controller = ptUser('controller');
    $ours = ptProject(['name' => 'Ours']);
    ptMilestone($ours, 'Our day', '2027-01-01');

    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, function () {
        $company = ptCompany('Fremd GmbH');
        $foreign = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR', 'budget_minutes' => 600]);
        $lead = User::factory()->create(['name' => 'Foreign Lead']);
        ProjectMember::query()->create(['project_id' => $foreign->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
        ptMilestone($foreign, 'Foreign day', '2026-12-20');
        $field = ProjectField::query()->create(['name' => 'Foreign field', 'type' => 'text', 'sort_order' => 0, 'in_list' => true]);
        ProjectFieldValue::query()->create(['project_id' => $foreign->id, 'project_field_id' => $field->id, 'value' => 'foreign value']);
    });

    $props = ptPage('/projects/portfolio?group=lead', $controller);
    expect(ptNames($props['groups']))->toBe([['Ours']])
        ->and($props['groups'][0]['key'])->toBeNull()
        ->and($props['groups'][0]['rows'][0]['milestone']['name'])->toBe('Our day')
        ->and(json_encode($props))->not->toContain('Foreign')->not->toContain('Fremd')->not->toContain('foreign');
    expect(json_encode(ptApi('/api/v1/projects/portfolio', $controller, 'controller')))->not->toContain('Foreign')->not->toContain('Fremd');
});

it('asks the database the same number of questions for 3 projects as for 30', function () {
    $controller = ptUser('controller');
    $field = ProjectField::query()->create(['name' => 'Region', 'type' => 'text', 'sort_order' => 0, 'in_list' => true]);
    $lead = ptUser('project_lead');
    $make = function (int $n) use ($lead, $field): void {
        for ($i = 0; $i < $n; $i++) {
            $project = ptProject(['name' => "Project {$i}", 'budget_minutes' => 600, 'company_id' => ptCompany("Customer {$i}")->id]);
            ptJoin($project, $lead);
            ptMilestone($project, "Day {$i}", '2027-01-01');
            ptPlan($project, 60);
            ProjectFieldValue::query()->create(['project_id' => $project->id, 'project_field_id' => $field->id, 'value' => (string) $i]);
        }
    };
    $count = function () use ($controller): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ptPage('/projects/portfolio?group=lead&sort=booked', $controller);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $make(3);
    ptPage('/projects/portfolio', $controller);
    $few = $count();
    $make(27);
    expect(Project::query()->count())->toBe(30)->and($count())->toBe($few);
});

it('shows at most the limit and says that there are more', function () {
    $controller = ptUser('controller');
    for ($i = 0; $i < PortfolioView::LIMIT + 1; $i++) {
        ptProject(['name' => sprintf('P %03d', $i)]);
    }

    $props = ptPage('/projects/portfolio', $controller);
    expect($props['truncated'])->toBeTrue()->and($props['limit'])->toBe(PortfolioView::LIMIT)->and($props['groups'][0]['rows'])->toHaveCount(PortfolioView::LIMIT)
        ->and($props['groups'][0]['sum']['projects'])->toBe(PortfolioView::LIMIT + 1);

    // The order decides which rows are shown, not the name: the last by name is first when sorted downwards.
    $down = ptPage('/projects/portfolio?sort=name&dir=desc', $controller);
    expect($down['groups'][0]['rows'][0]['name'])->toBe(sprintf('P %03d', PortfolioView::LIMIT));
});

it('sorts Bosnian letters next to their plain form and shows no deactivated lead', function () {
    $controller = ptUser('controller');
    $z = ptProject(['name' => 'Zenica']);
    ptProject(['name' => 'Čelik']);
    $gone = ptUser('project_lead');
    ptJoin($z, $gone);
    $gone->forceFill(['deactivated_at' => now()])->save();

    $rows = ptPage('/projects/portfolio?sort=name', $controller)['groups'][0]['rows'];
    expect(array_column($rows, 'name'))->toBe(['Čelik', 'Zenica'])->and($rows[1]['lead'])->toBeNull();
});

it('needs the scope projects:read over the API', function () {
    $controller = ptUser('controller');
    app(RoleManager::class)->grant(Role::query()->where('key', 'controller')->firstOrFail(), ['core.api_tokens.manage']);
    $secret = app(ApiTokens::class)->create($controller, 't', ['time:read'], 30)['secret'];
    app('auth')->forgetGuards();

    $this->withToken($secret)->getJson('/api/v1/projects/portfolio')->assertForbidden();
});

it('shows health and the hour budget only to those who may see the budget (BL-124)', function () {
    $controller = ptUser('controller');
    $lead = ptUser('project_lead');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 6000]);
    $other = ptProject(['name' => 'Beta', 'budget_minutes' => 6000]);
    ptJoin($project, $lead);
    ptJoin($other, $lead);
    ptTime([$other->id => 7000]);

    $list = ptPage('/projects', $lead)['projects']['data'];
    expect($list[0])->not->toHaveKey('health')->not->toHaveKey('budget_minutes');
    expect(ptPage("/projects/{$project->id}", $lead)['project'])->not->toHaveKey('health')->not->toHaveKey('budget_minutes');

    // Sorting by health must not give away what is hidden: the order stays the one of the names.
    $portfolio = ptPage('/projects/portfolio?sort=health&dir=desc', $lead);
    expect(array_column($portfolio['groups'][0]['rows'], 'name'))->toBe(['Alpha', 'Beta'])
        ->and($portfolio['groups'][0]['rows'][0])->not->toHaveKey('health');

    $api = ptApi('/api/v1/projects', $lead, 'project_lead');
    expect($api['data'][0])->not->toHaveKey('health')->not->toHaveKey('budget_minutes');
    expect(ptApi("/api/v1/projects/{$project->id}", $lead, 'project_lead'))->not->toHaveKey('health')->not->toHaveKey('budget_minutes');

    $seen = ptPage('/projects', $controller)['projects']['data'];
    expect($seen[1])->toHaveKey('health', 'red')->toHaveKey('budget_minutes', 6000);
});

it('keeps the hour budget of a project when a person without the permission saves it (BL-124)', function () {
    $lead = ptUser('project_lead');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 6000]);
    ptJoin($project, $lead);
    $input = ['name' => 'Renamed', 'company_id' => $project->company_id, 'billing_model' => $project->billing_model, 'currency' => $project->currency];

    test()->actingAs($lead)->put("/projects/{$project->id}", $input)->assertSessionHasNoErrors();
    expect($project->refresh()->budget_minutes)->toBe(6000)->and($project->name)->toBe('Renamed');

    test()->actingAs($lead)->put("/projects/{$project->id}", [...$input, 'budget_minutes' => 1])->assertForbidden();
    test()->actingAs($lead)->put("/projects/{$project->id}", [...$input, 'budget_minutes' => null])->assertForbidden();
    expect($project->refresh()->budget_minutes)->toBe(6000);
});

it('leaves the hour budget out of the history for those who may not see it (BL-124)', function () {
    $controller = ptUser('controller');
    $lead = ptUser('project_lead');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 6000]);
    ptJoin($project, $lead);
    test()->actingAs($controller)->put("/projects/{$project->id}", ['name' => 'Alpha', 'company_id' => $project->company_id, 'billing_model' => $project->billing_model, 'currency' => $project->currency, 'budget_minutes' => 9000])->assertSessionHasNoErrors();

    expect(json_encode(ptPage("/projects/{$project->id}/history", $controller)))->toContain('budget_minutes');
    expect(json_encode(ptPage("/projects/{$project->id}/history", $lead)))->not->toContain('budget_minutes')->not->toContain('9000');
});

it('shows health in the list only for the projects whose budget the person may see (BL-124)', function () {
    $role = ProjectRole::query()->create(['key' => 'budget_viewer', 'is_system' => false]);
    app(RoleManager::class)->grantInProject($role, ['projects.view', 'projects.budget.view']);
    $user = ptUser('project_lead');
    $seen = ptProject(['name' => 'Alpha', 'budget_minutes' => 1000]);
    // No hour budget here: the total of a group must still not say so (N3).
    $unseen = ptProject(['name' => 'Beta']);
    ptJoin($seen, $user, 'budget_viewer');
    ptJoin($unseen, $user);
    ptTime([$seen->id => 250]);

    $list = ptPage('/projects', $user)['projects']['data'];
    expect($list[0])->toHaveKey('health', 'green')->toHaveKey('budget_minutes', 1000)
        ->and($list[1])->not->toHaveKey('health')->not->toHaveKey('budget_minutes');
    expect(ptPage('/projects/portfolio', $user)['groups'][0]['sum'])->not->toHaveKey('budget_used');
});

it('does not let a person without the permission change when the health turns amber (BL-124)', function () {
    $lead = ptUser('project_lead');
    $project = ptProject(['name' => 'Alpha', 'budget_minutes' => 6000]);
    ptJoin($project, $lead);
    $input = ['name' => 'Alpha', 'company_id' => $project->company_id, 'billing_model' => $project->billing_model, 'currency' => $project->currency];
    $percent = $project->refresh()->amber_percent;

    // The form sends the value it was given: that is no change.
    test()->actingAs($lead)->put("/projects/{$project->id}", [...$input, 'amber_percent' => $percent])->assertSessionHasNoErrors();
    test()->actingAs($lead)->put("/projects/{$project->id}", [...$input, 'amber_percent' => 100])->assertForbidden();
    expect($project->refresh()->amber_percent)->toBe($percent);
});

it('asks the database as often for 200 projects as for 10 (S-2046)', function () {
    $reader = ptUser('admin');
    foreach (range(1, 10) as $i) {
        ptProject(['name' => "Project {$i}", 'budget_minutes' => 6_000]);
    }
    $questions = function () use ($reader): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(ptPage('/projects/portfolio', $reader)['groups'])->not->toBe([]);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $questions();
    $few = $questions();
    foreach (range(11, 200) as $i) {
        ptProject(['name' => "Project {$i}", 'budget_minutes' => 6_000]);
    }
    expect($questions())->toBe($few);
});
