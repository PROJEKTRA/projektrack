<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Doctor\CheckResults;
use App\Doctor\Finding;
use App\Doctor\FindingSource;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Crm\Domain\Company;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReportFindings;
use Modules\Projects\Domain\StatusReports;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Timesheets\Domain\TimeEntry;
use Tests\TestCase;

/*
 * BL-060: the project status report per period, without money figures.
 */

beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
});

function psrUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function psrProject(int $n = 1): Project
{
    return Project::query()->create(['number' => sprintf('P-%05d', $n), 'name' => "GG Operations {$n}", 'company_id' => test()->company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR', 'budget_minutes' => 18000, 'amber_percent' => 90]);
}

function psrLead(Project $project): User
{
    $lead = psrUser('project_lead');
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app()->forgetScopedInstances();

    return $lead;
}

/** @param array<string, mixed> $changes */
function psrInput(array $changes = []): array
{
    return ['period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'health' => 'amber', 'highlights' => 'Design signed off.', 'risks' => 'Supplier delay.', 'next_steps' => 'Start the build.', ...$changes];
}

/** The page as the data of the page, so that it needs no built assets. */
function psrPage(string $project): TestResponse
{
    return test()->getJson("/projects/{$project}/status-reports", ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
}

/** @param array<string, mixed> $changes */
function psrNew(Project $project, User $by, array $changes = []): StatusReport
{
    $report = new StatusReport(psrInput($changes));
    $report->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'created_by' => $by->id])->save();

    return $report;
}

/** @param array<string, mixed> $changes */
function psrDraft(Project $project, User $by, array $changes = []): StatusReport
{
    return psrNew($project, $by, $changes);
}

/** @param int $period the minutes of any period, whatever its days */
function psrBooked(int $minutes, int $period = 0): void
{
    app()->bind(BookedTime::class, fn () => new class($minutes, $period) implements BookedTime
    {
        public function __construct(private int $minutes, private int $period) {}

        public function minutesByProject(array $projectIds): array
        {
            return array_fill_keys($projectIds, $this->minutes);
        }

        public function minutesByWorkPackage(string $projectId): array
        {
            return [];
        }

        public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
        {
            return $this->period;
        }
    });
}

/** @param int $period the minutes of any period, whatever its days */
function psrApproved(int $minutes, int $period = 0): void
{
    app()->bind(ApprovedMinutes::class, fn () => new class($minutes, $period) implements ApprovedMinutes
    {
        public function __construct(private int $minutes, private int $period) {}

        public function byWorkPackage(string $projectId): array
        {
            return ['a' => ['minutes' => $this->minutes, 'billable_minutes' => $this->minutes, 'contracts' => []]];
        }

        public function approvedInPeriod(string $projectId, string $from, string $to): int
        {
            return $this->period;
        }
    });
}

/** A user whose only global role holds exactly these rights (and may make API tokens). @param list<string> $rights */
function psrRoleUser(array $rights): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    $role = Role::query()->create(['key' => 'sr_'.strtolower(Str::random(8)), 'name_string' => 'Reports', 'is_system' => false, 'is_portal' => false]);
    app(RoleManager::class)->grant($role, [...$rights, 'core.api_tokens.manage']);
    app(RoleManager::class)->assign($user, $role);
    app()->forgetScopedInstances();

    return $user;
}

function psrToken(User $user, string ...$scopes): string
{
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();

    return app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
}

/** A request of this token only: the guard keeps the user of the request before. */
function psrApi(string $token): TestCase
{
    app('auth')->forgetGuards();

    return test()->withToken($token);
}

it('creates, edits and deletes a draft', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin)->post("/projects/{$project->id}/status-reports", psrInput())->assertSessionHasNoErrors();

    $report = StatusReport::query()->sole();
    expect($report->status)->toBe('draft')->and($report->version)->toBe(1)->and($report->period_from->toDateString())->toBe('2026-11-01')
        ->and($report->health)->toBe('amber')->and($report->figures)->toBeNull()->and($report->created_by)->toBe($admin->id);

    $this->put("/projects/{$project->id}/status-reports/{$report->id}", ['health' => 'red', 'risks' => 'Supplier delay, budget at risk.', 'period_from' => '2026-01-01'])->assertSessionHasNoErrors();
    $report->refresh();
    expect($report->health)->toBe('red')->and($report->risks)->toBe('Supplier delay, budget at risk.')->and($report->highlights)->toBe('Design signed off.')
        ->and($report->period_from->toDateString())->toBe('2026-11-01');

    $this->delete("/projects/{$project->id}/status-reports/{$report->id}")->assertSessionHasNoErrors();
    expect(StatusReport::query()->count())->toBe(0)
        ->and(AuditEntry::query()->orderBy('seq')->pluck('action')->filter(fn (string $a): bool => str_starts_with($a, 'projects.status_report.'))->values()->all())
        ->toBe(['projects.status_report.created', 'projects.status_report.updated', 'projects.status_report.deleted']);
});

it('takes the health of the project list when none is given and refuses unknown values', function () {
    $project = psrProject();
    psrBooked(17000);
    $this->actingAs(psrUser('admin'))->post("/projects/{$project->id}/status-reports", psrInput(['health' => null]))->assertSessionHasNoErrors();
    expect(StatusReport::query()->sole()->health)->toBe('amber');

    $this->post("/projects/{$project->id}/status-reports", psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'health' => 'blue']))->assertSessionHasErrors('health');
});

it('refuses wrong periods, texts that are too long and a second report for the same period', function () {
    $project = psrProject();
    $this->actingAs(psrUser('admin'));
    $url = "/projects/{$project->id}/status-reports";

    $this->post($url, psrInput(['period_from' => '2026-11-30', 'period_to' => '2026-11-01']))->assertSessionHasErrors('period_to');
    $this->post($url, psrInput(['period_from' => '2026-13-01']))->assertSessionHasErrors('period_from');
    $this->post($url, psrInput(['period_from' => null]))->assertSessionHasErrors('period_from');
    $this->post($url, psrInput(['risks' => str_repeat('x', 4001)]))->assertSessionHasErrors('risks');
    // One day is a period.
    $this->post($url, psrInput(['period_from' => '2026-11-05', 'period_to' => '2026-11-05']))->assertSessionHasNoErrors();
    expect(StatusReport::query()->count())->toBe(1);

    $this->postJson($url, psrInput(['period_from' => '2026-11-05', 'period_to' => '2026-11-05']))->assertUnprocessable()->assertJsonValidationErrors('period_from');
    // The same days in another period are fine, text may stay empty.
    $this->post($url, psrInput(['period_from' => '2026-11-05', 'period_to' => '2026-11-06', 'highlights' => null, 'risks' => null, 'next_steps' => null]))->assertSessionHasNoErrors();
    expect(StatusReport::query()->count())->toBe(2);
});

it('shows live figures on a draft: time, plan and the milestones of the period or still open', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true, 'planned_minutes' => 6000], null);
    app(WorkBreakdown::class)->add($project, ['name' => 'Test', 'billable' => true, 'planned_minutes' => 600], null);
    psrBooked(4200);
    app()->bind(ApprovedMinutes::class, fn () => new class implements ApprovedMinutes
    {
        public function byWorkPackage(string $projectId): array
        {
            return ['a' => ['minutes' => 3000, 'billable_minutes' => 2900, 'contracts' => []], 'b' => ['minutes' => 600, 'billable_minutes' => 600, 'contracts' => []]];
        }

        public function approvedInPeriod(string $projectId, string $from, string $to): int
        {
            return 0;
        }
    });
    foreach ([['In period', '2026-11-15', 'reached'], ['Before, reached', '2026-10-31', 'reached'], ['Before, open', '2026-10-01', 'open'], ['After, open', '2027-01-15', 'open'], ['After, reached', '2027-02-01', 'reached'], ['Last day', '2026-11-30', 'reached']] as [$name, $day, $status]) {
        Milestone::query()->create(['project_id' => $project->id, 'name' => $name, 'due_date' => $day, 'status' => $status]);
    }
    // Another project of the tenant never shows up.
    Milestone::query()->create(['project_id' => psrProject(2)->id, 'name' => 'Other project', 'due_date' => '2026-11-15', 'status' => 'open']);
    $this->actingAs($admin);
    psrDraft($project, $admin);

    $page = psrPage($project->id)->assertOk();
    $report = $page->json('props.reports.0');
    expect($page->json('component'))->toBe('Projects::StatusReports')
        ->and($page->json('props.project.number'))->toBe('P-00001')
        ->and($page->json('props.can'))->toBe(['manage' => true, 'approve' => true])
        ->and($report['status'])->toBe('draft')
        ->and($report['figures']['booked_minutes'])->toBe(4200)->and($report['figures']['approved_minutes'])->toBe(3600)
        ->and($report['figures']['planned_minutes'])->toBe(6600)->and($report['figures']['budget_minutes'])->toBe(18000)->and($report['figures']['health'])->toBe('green')
        ->and(array_column($report['figures']['milestones'], 'name'))->toBe(['Before, open', 'In period', 'Last day', 'After, open'])
        ->and($report['figures']['milestones'][0])->toBe(['name' => 'Before, open', 'due_date' => '2026-10-01', 'status' => 'open'])
        ->and($report['figures']['milestones'][1]['status'])->toBe('reached');
    // Exactly these figures and no money.
    $keys = array_keys($report['figures']);
    sort($keys);
    expect($keys)->toBe(['approved_minutes', 'as_of', 'booked_minutes', 'budget_minutes', 'health', 'milestones', 'milestones_truncated', 'period_approved_minutes', 'period_booked_minutes', 'planned_minutes'])
        ->and($report['figures']['milestones_truncated'])->toBeFalse();
    $one = array_keys($report['figures']['milestones'][0]);
    sort($one);
    expect($one)->toBe(['due_date', 'name', 'status']);
});

it('keeps a plan that does not exist as null', function () {
    $project = psrProject();
    psrDraft($project, psrUser('admin'));

    expect(psrPage($project->id)->json('props.reports.0.figures.planned_minutes'))->toBeNull();
});

it('seals an approved report: no change, no deletion, no second approval', function () {
    $project = psrProject();
    $this->actingAs(psrUser('admin'));
    $report = psrDraft($project, auth()->user());
    $url = "/projects/{$project->id}/status-reports/{$report->id}";

    $this->post("{$url}/approve")->assertSessionHasNoErrors();
    $report->refresh();
    expect($report->status)->toBe('approved')->and($report->approved_by)->toBe(auth()->id())->and($report->approved_at)->not->toBeNull();

    $this->putJson($url, ['risks' => 'changed'])->assertUnprocessable()->assertJsonValidationErrors('report');
    $this->putJson($url, ['health' => 'red'])->assertUnprocessable();
    $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('report');
    $this->postJson("{$url}/approve")->assertUnprocessable();
    expect($report->refresh()->risks)->toBe('Supplier delay.')->and($report->health)->toBe('amber');

    // Not even the model changes or deletes it.
    expect(fn () => $report->update(['risks' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $report->delete())->toThrow(LogicException::class)
        ->and(StatusReport::query()->count())->toBe(1);
});

it('needs its own permission to approve', function () {
    $project = psrProject();
    $controller = psrUser('controller');
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['projects.reports.approve']);
    app()->forgetScopedInstances();
    $this->actingAs($controller);
    $report = psrDraft($project, $controller);

    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertForbidden();
    $this->put("/projects/{$project->id}/status-reports/{$report->id}", ['risks' => 'still ok'])->assertSessionHasNoErrors();
    expect($report->refresh()->status)->toBe('draft');

    // A person who only holds projects.view can neither manage nor approve.
    $viewer = psrRoleUser(['projects.view']);
    $this->actingAs($viewer);
    psrPage($project->id)->assertJsonPath('props.can', ['manage' => false, 'approve' => false]);
    $this->post("/projects/{$project->id}/status-reports", psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']))->assertForbidden();
    $this->delete("/projects/{$project->id}/status-reports/{$report->id}")->assertForbidden();
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertForbidden();
});

it('lets the project lead of the project manage and approve', function () {
    $project = psrProject();
    $lead = psrLead($project);
    $this->actingAs($lead)->post("/projects/{$project->id}/status-reports", psrInput())->assertSessionHasNoErrors();
    $report = StatusReport::query()->sole();
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();

    expect($report->refresh()->status)->toBe('approved')->and($report->approved_by)->toBe($lead->id);
});

it('makes a new version from an approved report and keeps the old one', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $url = "/projects/{$project->id}/status-reports";

    // A draft is edited, not versioned.
    $this->postJson("{$url}/{$report->id}/versions")->assertUnprocessable()->assertJsonValidationErrors('report');
    $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
    $this->post("{$url}/{$report->id}/versions")->assertSessionHasNoErrors();

    $next = StatusReport::query()->where('version', 2)->sole();
    expect($next->status)->toBe('draft')->and($next->project_id)->toBe($project->id)->and($next->period_from->toDateString())->toBe('2026-11-01')->and($next->period_to->toDateString())->toBe('2026-11-30')
        ->and([$next->highlights, $next->risks, $next->next_steps, $next->health])->toBe(['Design signed off.', 'Supplier delay.', 'Start the build.', 'amber'])
        ->and($next->figures)->toBeNull()->and($next->approved_at)->toBeNull();
    expect($report->refresh()->status)->toBe('approved')->and($report->version)->toBe(1);

    // Only the last version gets a next one, and only once.
    $this->postJson("{$url}/{$report->id}/versions")->assertUnprocessable();
    $this->put("{$url}/{$next->id}", ['highlights' => 'Version two.'])->assertSessionHasNoErrors();
    $this->post("{$url}/{$next->id}/approve")->assertSessionHasNoErrors();
    $this->postJson("{$url}/{$report->id}/versions")->assertUnprocessable();
    $this->post("{$url}/{$next->id}/versions")->assertSessionHasNoErrors();

    $rows = psrPage($project->id)->json('props.reports');
    expect(array_column($rows, 'version'))->toBe([3, 2, 1])->and(array_column($rows, 'status'))->toBe(['draft', 'approved', 'approved'])
        ->and($rows[2]['highlights'])->toBe('Design signed off.')->and($rows[1]['highlights'])->toBe('Version two.');
});

it('freezes the figures at approval', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    Milestone::query()->create(['project_id' => $project->id, 'name' => 'Go live', 'due_date' => '2026-11-20', 'status' => 'open']);
    app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true, 'planned_minutes' => 6000], null);
    $report = psrDraft($project, $admin);
    psrBooked(4200);
    psrApproved(3600);
    $token = psrToken($admin, 'projects:read', 'projects:write');
    $url = "/api/v1/projects/{$project->id}/status-reports";

    $this->travelTo('2026-12-01 10:00:00');
    $sealed = psrApi($token)->postJson("{$url}/{$report->id}/approve")->assertOk();
    $figures = $sealed->json('figures');
    expect($figures['booked_minutes'])->toBe(4200)->and($figures['approved_minutes'])->toBe(3600)->and($figures['planned_minutes'])->toBe(6000)->and($figures['budget_minutes'])->toBe(18000)
        ->and($figures['health'])->toBe('green')->and($figures['milestones'])->toHaveCount(1)->and($figures['milestones'][0]['status'])->toBe('open')
        ->and($figures['as_of'])->toBe('2026-12-01T10:00:00.000000Z')->and($report->refresh()->figures)->toBe($figures);

    // Later: more time is booked and approved, the plan and the budget change, the milestone is reached, the live health would be red.
    $this->travelTo('2026-12-05 12:00:00');
    psrBooked(20000);
    psrApproved(9999);
    app(WorkBreakdown::class)->add($project, ['name' => 'Test', 'billable' => true, 'planned_minutes' => 500], null);
    $project->update(['budget_minutes' => 1000]);
    Milestone::query()->sole()->update(['status' => 'reached']);
    expect($project->refresh()->health(20000))->toBe('red');

    foreach ([psrPage($project->id)->json('props.reports.0.figures'), psrApi($token)->getJson($url)->json('data.0.figures')] as $now) {
        expect($now['booked_minutes'])->toBe(4200)->and($now['approved_minutes'])->toBe(3600)->and($now['planned_minutes'])->toBe(6000)->and($now['budget_minutes'])->toBe(18000)
            ->and($now['health'])->toBe('green')->and($now['as_of'])->toBe($figures['as_of'])->and($now['milestones'][0]['status'])->toBe('open');
    }
    expect($report->refresh()->figures)->toBe($figures);

    // The next version shows the live figures again until it is approved.
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/versions")->assertSessionHasNoErrors();
    $live = psrPage($project->id)->json('props.reports.0.figures');
    expect($live['booked_minutes'])->toBe(20000)->and($live['approved_minutes'])->toBe(9999)->and($live['planned_minutes'])->toBe(6500)->and($live['budget_minutes'])->toBe(1000)->and($live['health'])->toBe('red');
    $this->travelBack();
});

it('writes the audit log with ids, period and version and never with the text', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $this->post($url, psrInput(['highlights' => 'Secret highlight', 'risks' => 'Secret risk', 'next_steps' => 'Secret step']))->assertSessionHasNoErrors();
    $report = StatusReport::query()->sole();
    $this->put("{$url}/{$report->id}", ['risks' => 'Secret risk 2'])->assertSessionHasNoErrors();
    $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
    $this->post("{$url}/{$report->id}/versions")->assertSessionHasNoErrors();
    $second = StatusReport::query()->where('version', 2)->sole();
    $this->delete("{$url}/{$second->id}")->assertSessionHasNoErrors();

    $entries = AuditEntry::query()->where('action', 'like', 'projects.status_report.%')->orderBy('seq')->get();
    expect($entries->pluck('action')->all())->toBe(['projects.status_report.created', 'projects.status_report.updated', 'projects.status_report.approved', 'projects.status_report.version_created', 'projects.status_report.deleted']);
    foreach ($entries as $entry) {
        expect($entry->actor_id)->toBe($admin->id)->and($entry->context)->not->toContain('Secret');
        $context = json_decode($entry->context, true);
        expect($context['project_id'])->toBe($project->id)->and($context['period_from'])->toBe('2026-11-01')->and($context['period_to'])->toBe('2026-11-30')->and($context)->toHaveKey('version');
    }
    expect(json_decode($entries[3]->context, true)['version'])->toBe(2)->and($entries[3]->subject_id)->toBe($second->id);
});

it('never opens a report under another project', function () {
    $one = psrProject(1);
    $two = psrProject(2);
    $this->actingAs(psrUser('admin'));
    $report = psrDraft($two, auth()->user());

    foreach ([['put', ''], ['delete', ''], ['post', '/approve'], ['post', '/versions']] as [$method, $tail]) {
        $this->{$method.'Json'}("/projects/{$one->id}/status-reports/{$report->id}{$tail}", ['risks' => 'x'])->assertNotFound();
        $this->{$method.'Json'}("/api/v1/projects/{$one->id}/status-reports/{$report->id}{$tail}", ['risks' => 'x'], ['Authorization' => 'Bearer '.psrToken(auth()->user(), 'projects:write')])->assertNotFound();
    }
    expect(psrPage($one->id)->json('props.reports'))->toBe([]);
    expect($report->refresh()->risks)->toBe('Supplier delay.')->and(StatusReport::query()->count())->toBe(1);
});

it('answers 404 for everything of another tenant', function () {
    $other = Tenant::factory()->create();
    [$foreign, $report] = app(TenantContext::class)->run($other, function () use ($other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Fremd GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        $user = User::factory()->for($other)->make()->forceFill(['tenant_id' => $other->id]);
        $user->save();

        $report = new StatusReport(psrInput());
        $report->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'created_by' => $user->id])->save();

        return [$project, $report];
    });
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $token = psrToken($admin, 'projects:read', 'projects:write');
    $api = fn (string $method, string $path, array $data = []) => psrApi($token)->json($method, "/api/v1/projects/{$foreign->id}/status-reports{$path}", $data);
    $web = fn (string $method, string $path, array $data = []) => test()->json($method, "/projects/{$foreign->id}/status-reports{$path}", $data);

    // A report of the other tenant under an own project is not found either.
    $own = psrProject();
    $this->putJson("/projects/{$own->id}/status-reports/{$report->id}", ['risks' => 'x'])->assertNotFound();

    foreach ([$web, $api] as $call) {
        $call('get', '')->assertNotFound();
        $call('post', '', psrInput())->assertNotFound();
        $call('put', "/{$report->id}", ['risks' => 'x'])->assertNotFound();
        $call('delete', "/{$report->id}")->assertNotFound();
        $call('post', "/{$report->id}/approve")->assertNotFound();
        $call('post', "/{$report->id}/versions")->assertNotFound();
    }
    expect(app(TenantContext::class)->run($other, fn () => [StatusReport::query()->sole()->risks, StatusReport::query()->count()]))->toBe(['Supplier delay.', 1])
        ->and(StatusReport::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('action', 'like', 'projects.status_report.%')->count())->toBe(0);
});

it('refuses a person without access to the project', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $report = psrDraft($project, $admin);
    // A project lead who is not a member of the project.
    $stranger = psrUser('project_lead');
    $this->actingAs($stranger);
    $url = "/projects/{$project->id}/status-reports";

    $this->getJson($url)->assertForbidden();
    $this->postJson($url, psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']))->assertForbidden();
    $this->putJson("{$url}/{$report->id}", ['risks' => 'x'])->assertForbidden();
    $this->deleteJson("{$url}/{$report->id}")->assertForbidden();
    $this->postJson("{$url}/{$report->id}/approve")->assertForbidden();
    $this->postJson("{$url}/{$report->id}/versions")->assertForbidden();
    expect($report->refresh()->risks)->toBe('Supplier delay.')->and(StatusReport::query()->count())->toBe(1);
});

it('serves the reports over the API with the scopes projects:read and projects:write', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $read = psrToken($admin, 'projects:read');
    $write = psrToken($admin, 'projects:write');
    $url = "/api/v1/projects/{$project->id}/status-reports";

    // A token without the scope can not write, and a write token does not read.
    psrApi($read)->postJson($url, psrInput())->assertForbidden();
    psrApi($write)->getJson($url)->assertForbidden();
    expect(StatusReport::query()->count())->toBe(0);

    $id = psrApi($write)->postJson($url, psrInput())->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('version', 1)->assertJsonPath('figures.booked_minutes', 0)->json('id');
    psrApi($read)->putJson("{$url}/{$id}", ['risks' => 'x'])->assertForbidden();
    psrApi($read)->deleteJson("{$url}/{$id}")->assertForbidden();
    psrApi($read)->postJson("{$url}/{$id}/approve")->assertForbidden();
    psrApi($read)->postJson("{$url}/{$id}/versions")->assertForbidden();

    psrApi($write)->putJson("{$url}/{$id}", ['next_steps' => 'Ship it.'])->assertOk()->assertJsonPath('next_steps', 'Ship it.');
    psrApi($write)->postJson("{$url}/{$id}/approve")->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('approved_by', $admin->id);
    psrApi($write)->putJson("{$url}/{$id}", ['next_steps' => 'Again.'])->assertUnprocessable();
    psrApi($write)->deleteJson("{$url}/{$id}")->assertUnprocessable();
    psrApi($write)->postJson("{$url}/{$id}/versions")->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('status', 'draft');
    psrApi($write)->postJson($url, psrInput(['period_from' => '2026-12-31', 'period_to' => '2026-12-01']))->assertUnprocessable();

    $list = psrApi($read)->getJson($url)->assertOk();
    expect(array_column($list->json('data'), 'version'))->toBe([2, 1])->and($list->json('data.1.figures.booked_minutes'))->toBe(0);
    psrApi($write)->deleteJson("{$url}/".$list->json('data.0.id'))->assertNoContent();
    expect(StatusReport::query()->count())->toBe(1);
});

it('sends the noindex header with every response', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);

    psrPage($project->id)->assertOk()->assertHeader('X-Robots-Tag');
    $token = psrToken($admin, 'projects:read');
    psrApi($token)->getJson("/api/v1/projects/{$project->id}/status-reports")->assertOk()->assertHeader('X-Robots-Tag');
});

it('grants both rights once to the system roles of tenants that had projects before, and keeps a later revoke', function () {
    $upgrade = fn () => (require base_path('modules/Projects/Database/Migrations/2026_12_18_100100_grant_project_status_report_permissions.php'))->up();
    $has = fn (string $key): array => [
        'admin' => app(Permissions::class)->allows(psrUser('admin'), $key),
        'controller' => app(Permissions::class)->allows(psrUser('controller'), $key),
        'lead' => DB::table('project_role_permissions')->where('project_role_id', ProjectRole::query()->where('key', 'project_lead')->value('id'))->where('permission_key', $key)->exists(),
    ];
    // As before the update: projects enabled, nobody holds the new rights; a custom role manages projects.
    $manager = app(RoleManager::class);
    foreach (['admin', 'controller'] as $key) {
        $manager->revokePermissions(Role::query()->where('key', $key)->firstOrFail(), ['projects.reports.manage', 'projects.reports.approve']);
    }
    $manager->revokeInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.reports.manage', 'projects.reports.approve']);
    $custom = Role::query()->create(['key' => 'office', 'name_string' => 'Office', 'is_system' => false]);
    $manager->grant($custom, ['projects.manage']);
    DB::table('tenant_upgrades')->delete();
    app()->forgetScopedInstances();
    expect($has('projects.reports.manage'))->toBe(['admin' => false, 'controller' => false, 'lead' => false]);

    $upgrade();
    app()->forgetScopedInstances();
    expect($has('projects.reports.manage'))->toBe(['admin' => true, 'controller' => true, 'lead' => true])
        ->and($has('projects.reports.approve'))->toBe(['admin' => true, 'controller' => true, 'lead' => true])
        ->and(DB::table('role_permissions')->where('role_id', $custom->id)->where('permission_key', 'like', 'projects.reports.%')->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'upgrade.applied')->sole()->contextData())->toMatchArray(['step' => 'projects.reports', 'by' => 'upgrade']);

    // A revoke after the update stays; the step never runs twice.
    $manager->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['projects.reports.approve']);
    $upgrade();
    app()->forgetScopedInstances();
    expect($has('projects.reports.approve')['controller'])->toBeFalse()->and(AuditEntry::query()->where('action', 'upgrade.applied')->count())->toBe(1);
});

it('asks for projects.view, manage and approve separately over the API', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $report = psrDraft($project, $admin);
    $url = "/api/v1/projects/{$project->id}/status-reports";
    $period = psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']);
    $calls = fn (string $token): array => [
        psrApi($token)->postJson($url, $period), psrApi($token)->putJson("{$url}/{$report->id}", ['risks' => 'x']), psrApi($token)->deleteJson("{$url}/{$report->id}"),
        psrApi($token)->postJson("{$url}/{$report->id}/approve"), psrApi($token)->postJson("{$url}/{$report->id}/versions"),
    ];
    $refused = function (array $responses, array $except = []): void {
        foreach ($responses as $i => $response) {
            if (! in_array($i, $except, true)) {
                $response->assertForbidden();
            }
        }
    };

    // Only to read: reads, writes nothing.
    $token = psrToken(psrRoleUser(['projects.view']), 'projects:read', 'projects:write');
    psrApi($token)->getJson($url)->assertOk();
    $refused($calls($token));

    // Manage and approve without view: reads nothing, writes nothing.
    $token = psrToken(psrRoleUser(['projects.reports.manage', 'projects.reports.approve']), 'projects:read', 'projects:write');
    psrApi($token)->getJson($url)->assertForbidden();
    $refused($calls($token));

    // The right to approve without the right to manage: only approves.
    $token = psrToken(psrRoleUser(['projects.view', 'projects.reports.approve']), 'projects:read', 'projects:write');
    $refused($calls($token), [3]);
    expect($report->refresh()->status)->toBe('approved');
    DB::table('project_status_reports')->update(['status' => 'draft', 'approved_at' => null, 'approved_by' => null, 'figures' => null]);
    $report->refresh();

    // The right to manage without the right to approve.
    $token = psrToken(psrRoleUser(['projects.view', 'projects.reports.manage']), 'projects:read', 'projects:write');
    psrApi($token)->postJson($url, $period)->assertCreated();
    psrApi($token)->postJson("{$url}/{$report->id}/approve")->assertForbidden();
    expect(StatusReport::query()->count())->toBe(2)->and($report->refresh()->status)->toBe('draft');
});

it('asks for projects.view on the web as well', function () {
    $project = psrProject();
    $report = psrDraft($project, psrUser('admin'));
    $this->actingAs(psrRoleUser(['projects.reports.manage', 'projects.reports.approve']));
    $url = "/projects/{$project->id}/status-reports";

    $this->postJson($url, psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']))->assertForbidden();
    $this->putJson("{$url}/{$report->id}", ['risks' => 'x'])->assertForbidden();
    $this->deleteJson("{$url}/{$report->id}")->assertForbidden();
    $this->postJson("{$url}/{$report->id}/approve")->assertForbidden();
    $this->postJson("{$url}/{$report->id}/versions")->assertForbidden();
    expect(StatusReport::query()->count())->toBe(1)->and($report->refresh()->status)->toBe('draft');
});

it('lets a request set no field but health and the texts, nor the period of a draft', function () {
    $project = psrProject();
    $other = psrProject(2);
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $extra = ['status' => 'approved', 'figures' => ['booked_minutes' => 1], 'approved_by' => $admin->id, 'approved_at' => '2026-01-01 00:00:00', 'version' => 9, 'project_id' => $other->id, 'tenant_id' => (string) Str::ulid(), 'created_by' => (string) Str::ulid(), 'id' => (string) Str::ulid()];

    $this->post($url, psrInput($extra))->assertSessionHasNoErrors();
    $report = StatusReport::query()->sole();
    expect($report->status)->toBe('draft')->and($report->figures)->toBeNull()->and($report->approved_by)->toBeNull()->and($report->approved_at)->toBeNull()->and($report->version)->toBe(1)
        ->and($report->project_id)->toBe($project->id)->and($report->tenant_id)->toBe($admin->tenant_id)->and($report->created_by)->toBe($admin->id)->and($report->id)->not->toBe($extra['id']);

    $this->put("{$url}/{$report->id}", ['risks' => 'New', 'period_from' => '2026-01-01', 'period_to' => '2026-01-02', ...$extra])->assertSessionHasNoErrors();
    $after = $report->fresh();
    expect($after?->risks)->toBe('New')->and($after->status)->toBe('draft')->and($after->figures)->toBeNull()->and($after->approved_by)->toBeNull()->and($after->version)->toBe(1)
        ->and($after->project_id)->toBe($project->id)->and($after->tenant_id)->toBe($admin->tenant_id)->and($after->created_by)->toBe($admin->id)->and($after->period_from->toDateString())->toBe('2026-11-01');
});

it('refuses to be made approved in any way but approving', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    // Mass assignment drops what is not the text, the health and the period.
    $new = new StatusReport(['status' => 'approved', 'version' => 5, 'figures' => ['x' => 1], 'approved_by' => 'a', 'created_by' => 'c', 'tenant_id' => 't', ...psrInput()]);
    expect(array_keys($new->getAttributes()))->toBe(['period_from', 'period_to', 'health', 'highlights', 'risks', 'next_steps']);

    // Born approved: refused.
    $born = (new StatusReport(psrInput()))->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'approved', 'created_by' => $admin->id]);
    expect(fn () => $born->save())->toThrow(LogicException::class)->and(StatusReport::query()->count())->toBe(0);
    $withFigures = (new StatusReport(psrInput()))->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'figures' => ['x' => 1], 'created_by' => $admin->id]);
    expect(fn () => $withFigures->save())->toThrow(LogicException::class);

    // A draft made approved by a save: refused; only seal() does it, once.
    $draft = psrDraft($project, $admin);
    expect(fn () => $draft->forceFill(['status' => 'approved'])->save())->toThrow(LogicException::class);
    $draft = $draft->fresh();
    expect($draft?->status)->toBe('draft');
    $draft->seal($admin->id, ['booked_minutes' => 1]);
    expect($draft->fresh()?->status)->toBe('approved')->and(fn () => $draft->seal($admin->id, ['booked_minutes' => 2]))->toThrow(LogicException::class);
});

it('is changed or deleted only inside StatusReports, never by a query that skips the model', function () {
    $own = ['Domain/StatusReports.php', 'Domain/StatusReport.php', 'tests/StatusReportTest.php', 'Database/Migrations'];
    $found = [];
    foreach ([base_path('app'), base_path('modules'), base_path('ee')] as $root) {
        if (! is_dir($root)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', (string) $file);
            if (! str_ends_with($path, '.php') || array_filter($own, fn (string $o): bool => str_contains($path, $o)) !== []) {
                continue;
            }
            $code = (string) file_get_contents($path);
            if (preg_match('/StatusReport::(query|where|whereKey|withoutGlobalScopes|destroy|truncate)\b[^;]*?->(update|delete|forceDelete|upsert|insert|increment|decrement)\(|StatusReport::destroy\(|project_status_reports/s', $code) === 1) {
                $found[] = $path;
            }
        }
    }

    expect($found)->toBe([]);
});

it('refuses an edit of the old version after a new one was made', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $url = "/projects/{$project->id}/status-reports";
    $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
    $this->post("{$url}/{$report->id}/versions")->assertSessionHasNoErrors();

    $this->putJson("{$url}/{$report->id}", ['risks' => 'Late edit'])->assertUnprocessable()->assertJsonValidationErrors('report');
    $this->deleteJson("{$url}/{$report->id}")->assertUnprocessable();
    $this->postJson("{$url}/{$report->id}/approve")->assertUnprocessable();
    expect($report->refresh()->risks)->toBe('Supplier delay.')->and(StatusReport::query()->count())->toBe(2)
        ->and(StatusReport::query()->where('version', 2)->sole()->risks)->toBe('Supplier delay.');
});

it('takes an uppercase id in the address', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $url = "/projects/{$project->id}/status-reports/".strtoupper($report->id);

    $this->put($url, ['risks' => 'Upper'])->assertSessionHasNoErrors();
    expect($report->refresh()->risks)->toBe('Upper');
    $this->post("{$url}/approve")->assertSessionHasNoErrors();
    $this->post("{$url}/versions")->assertSessionHasNoErrors();
    expect(StatusReport::query()->where('version', 2)->count())->toBe(1);
    $draft = StatusReport::query()->where('version', 2)->sole();
    $this->delete("/projects/{$project->id}/status-reports/".strtoupper($draft->id))->assertSessionHasNoErrors();
    expect(StatusReport::query()->count())->toBe(1);
});

it('keeps at most 20 open drafts in a project', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $approved = psrDraft($project, $admin, ['period_from' => '2025-01-01', 'period_to' => '2025-01-31']);
    $approved->seal($admin->id, []);
    foreach (range(1, 20) as $day) {
        psrDraft($project, $admin, ['period_from' => sprintf('2026-01-%02d', $day), 'period_to' => sprintf('2026-01-%02d', $day)]);
    }

    $this->postJson($url, psrInput())->assertUnprocessable()->assertJsonValidationErrors('period_from');
    $this->postJson("{$url}/{$approved->id}/versions")->assertUnprocessable()->assertJsonValidationErrors('report');
    expect(StatusReport::query()->count())->toBe(21);

    // Another project has its own count; a deleted draft frees a place.
    $other = psrProject(2);
    $this->post("/projects/{$other->id}/status-reports", psrInput())->assertSessionHasNoErrors();
    $this->delete("{$url}/".StatusReport::query()->where('status', 'draft')->where('project_id', $project->id)->firstOrFail()->id)->assertSessionHasNoErrors();
    $this->post($url, psrInput())->assertSessionHasNoErrors();
});

it('reads the time, the plan and the milestones once for all drafts of a list', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true, 'planned_minutes' => 600], null);
    foreach ([['2026-09-01', '2026-09-30', 'In September'], ['2026-10-01', '2026-10-31', 'In October'], ['2026-11-01', '2026-11-30', 'In November'], ['2026-12-01', '2026-12-31', 'Open one']] as $i => [$from, $to, $name]) {
        psrDraft($project, $admin, ['period_from' => $from, 'period_to' => $to]);
        Milestone::query()->create(['project_id' => $project->id, 'name' => $name, 'due_date' => $from, 'status' => $i === 3 ? 'open' : 'reached']);
    }
    $calls = 0;
    app()->bind(BookedTime::class, function () use (&$calls) {
        return new class($calls) implements BookedTime
        {
            public function __construct(private int &$calls) {}

            public function minutesByProject(array $projectIds): array
            {
                $this->calls++;

                return array_fill_keys($projectIds, 300);
            }

            public function minutesByWorkPackage(string $projectId): array
            {
                return [];
            }

            public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
            {
                return 0;
            }
        };
    });
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $rows = psrPage($project->id)->assertOk()->json('props.reports');
    $on = fn (string $table): int => count(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'select') && (str_contains($s, "\"{$table}\"") || str_contains($s, "`{$table}`"))));

    expect($rows)->toHaveCount(4)->and($calls)->toBe(1)->and($on('milestones'))->toBe(1)->and($on('work_packages'))->toBe(1);
    // Each draft still has its own milestones: its period and what is open.
    expect(array_column($rows[0]['figures']['milestones'], 'name'))->toBe(['Open one'])
        ->and(array_column($rows[1]['figures']['milestones'], 'name'))->toBe(['In November', 'Open one'])
        ->and(array_column($rows[3]['figures']['milestones'], 'name'))->toBe(['In September', 'Open one'])
        ->and($rows[2]['figures']['booked_minutes'])->toBe(300);
});

it('says when the milestones of a report are cut off', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    foreach (range(1, 201) as $n) {
        Milestone::query()->create(['project_id' => $project->id, 'name' => "M{$n}", 'due_date' => '2026-11-15', 'status' => 'open']);
    }
    $report = psrDraft($project, $admin);

    $figures = psrPage($project->id)->json('props.reports.0.figures');
    expect($figures['milestones'])->toHaveCount(200)->and($figures['milestones_truncated'])->toBeTrue();
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    expect($report->refresh()->figures['milestones_truncated'])->toBeTrue()->and($report->figures['milestones'])->toHaveCount(200);
});

it('refuses a text with a NUL byte', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";

    foreach (['highlights', 'risks', 'next_steps'] as $field) {
        $this->postJson($url, psrInput([$field => "a\0b"]))->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $report = psrDraft($project, $admin);
    $this->putJson("{$url}/{$report->id}", ['risks' => "a\0b"])->assertUnprocessable()->assertJsonValidationErrors('risks');
    expect($report->refresh()->risks)->toBe('Supplier delay.');
});

it('answers a race on the period or the version with the same 422 as the check', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $approved = psrDraft($project, $admin);
    $approved->seal($admin->id, []);

    // Another request commits the same period or version between the check and the insert.
    $armed = true;
    StatusReport::creating(function (StatusReport $report) use (&$armed): void {
        if ($armed) {
            $armed = false;
            DB::table('project_status_reports')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $report->tenant_id, 'project_id' => $report->project_id, 'period_from' => $report->getAttributes()['period_from'], 'period_to' => $report->getAttributes()['period_to'], 'version' => $report->version, 'health' => 'green', 'status' => 'draft', 'created_by' => $report->created_by, 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    $this->postJson($url, psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']))->assertUnprocessable()->assertJsonValidationErrors('period_from');

    $armed = true;
    $this->postJson("{$url}/{$approved->id}/versions")->assertUnprocessable()->assertJsonValidationErrors('report');
    $armed = false;
});

it('does not grant the new rights to a tenant without projects or to a role that lost projects.manage', function () {
    $upgrade = fn () => (require base_path('modules/Projects/Database/Migrations/2026_12_18_100100_grant_project_status_report_permissions.php'))->up();
    $holds = fn (string $role): bool => DB::table('role_permissions')->where('role_id', Role::query()->where('key', $role)->value('id'))->where('permission_key', 'projects.reports.manage')->exists();
    $manager = app(RoleManager::class);
    foreach (['admin', 'controller'] as $key) {
        $manager->revokePermissions(Role::query()->where('key', $key)->firstOrFail(), ['projects.reports.manage', 'projects.reports.approve']);
    }
    $manager->revokeInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['projects.reports.manage', 'projects.reports.approve']);

    // A tenant that never had projects: nothing is granted and nothing is written to the audit log.
    $module = TenantModule::query()->where('module_key', 'projects')->firstOrFail();
    $module->delete();
    DB::table('tenant_upgrades')->delete();
    $upgrade();
    expect($holds('admin'))->toBeFalse()->and($holds('controller'))->toBeFalse()->and(AuditEntry::query()->where('action', 'upgrade.applied')->count())->toBe(0);

    // A role that no longer manages projects is left as it is.
    TenantModule::query()->create($module->only(['module_key', 'enabled', 'enabled_at']));
    $manager->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['projects.manage']);
    DB::table('tenant_upgrades')->delete();
    $upgrade();
    expect($holds('admin'))->toBeTrue()->and($holds('controller'))->toBeFalse();
});

it('refuses a health that is not green, amber or red when a draft is changed', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $url = "/projects/{$project->id}/status-reports/{$report->id}";
    $api = "/api/v1/projects/{$project->id}/status-reports/{$report->id}";
    $token = psrToken($admin, 'projects:write');

    foreach (['blue', null, '', 'GREEN'] as $health) {
        $this->putJson($url, ['health' => $health])->assertUnprocessable()->assertJsonValidationErrors('health');
        psrApi($token)->putJson($api, ['health' => $health])->assertUnprocessable()->assertJsonValidationErrors('health');
    }
    expect($report->refresh()->health)->toBe('amber');
    $this->put($url, ['health' => 'green'])->assertSessionHasNoErrors();
    expect($report->refresh()->health)->toBe('green');
});

it('takes a text of exactly 4000 characters, also multibyte, and refuses 4001', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $text = str_repeat('č', 4000);

    $this->post($url, psrInput(['highlights' => $text, 'risks' => str_repeat('x', 4000), 'next_steps' => $text]))->assertSessionHasNoErrors();
    $report = StatusReport::query()->sole();
    expect(mb_strlen((string) $report->highlights))->toBe(4000)->and(mb_strlen((string) $report->next_steps))->toBe(4000)->and(strlen((string) $report->risks))->toBe(4000);
    $this->put("{$url}/{$report->id}", ['risks' => $text])->assertSessionHasNoErrors();
    expect(mb_strlen((string) $report->refresh()->risks))->toBe(4000);

    foreach (['highlights', 'risks', 'next_steps'] as $field) {
        $this->postJson($url, psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31', $field => $text.'č']))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->putJson("{$url}/{$report->id}", [$field => $text.'č'])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
});

it('does not grant the new rights to a project lead without projects.manage, to a custom role named like a system role, or across tenants', function () {
    $upgrade = fn () => (require base_path('modules/Projects/Database/Migrations/2026_12_18_100100_grant_project_status_report_permissions.php'))->up();
    $roleHolds = fn (Role $role): bool => DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'projects.reports.manage')->exists();
    $leadHolds = fn (): bool => DB::table('project_role_permissions')->where('project_role_id', ProjectRole::query()->where('key', 'project_lead')->value('id'))->where('permission_key', 'projects.reports.manage')->exists();
    $manager = app(RoleManager::class);
    $admin = Role::query()->where('key', 'admin')->firstOrFail();
    $manager->revokePermissions($admin, ['projects.reports.manage', 'projects.reports.approve']);
    $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    $manager->revokeInProject($lead, ['projects.reports.manage', 'projects.reports.approve', 'projects.manage']);
    // Not system roles, though they carry the template of one and may manage projects.
    $custom = [];
    foreach (['admin', 'controller'] as $template) {
        $custom[$template] = Role::query()->create(['key' => "own_{$template}", 'name_string' => 'Own', 'template_key' => $template, 'is_system' => false, 'is_portal' => false]);
        $manager->grant($custom[$template], ['projects.manage']);
    }
    // A second tenant has projects, but its administrator lost projects.manage.
    $other = Tenant::factory()->create();
    $otherAdmin = app(TenantContext::class)->run($other, function () use ($manager) {
        app(TenantModules::class)->enable('projects');
        $role = Role::query()->where('key', 'admin')->firstOrFail();
        $manager->revokePermissions($role, ['projects.reports.manage', 'projects.reports.approve', 'projects.manage']);

        return $role;
    });
    DB::table('tenant_upgrades')->delete();
    $upgrade();

    expect($leadHolds())->toBeFalse()->and($roleHolds($custom['admin']))->toBeFalse()->and($roleHolds($custom['controller']))->toBeFalse()
        ->and($roleHolds($admin))->toBeTrue()->and(Role::query()->where('key', 'controller')->get()->every($roleHolds))->toBeTrue()
        ->and(DB::table('role_permissions')->where('role_id', $otherAdmin->id)->where('permission_key', 'like', 'projects.reports.%')->exists())->toBeFalse()
        ->and(DB::table('tenant_upgrades')->where('step', 'projects.reports')->count())->toBe(2)
        ->and(app(TenantContext::class)->run($other, fn () => AuditEntry::query()->where('action', 'upgrade.applied')->count()))->toBe(1);
});

it('names what to do with the existing report of the period: edit a draft, make a version of an approved one', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $report = psrDraft($project, $admin);

    $draft = $this->postJson($url, psrInput())->assertUnprocessable()->json('errors.period_from.0');
    expect($draft)->toBe(__('projects:errors.report_period_draft'))->and($draft)->not->toBe(__('projects:errors.report_period'))->and(strtolower($draft))->not->toContain('new version');

    $report->seal($admin->id, []);
    $approved = $this->postJson($url, psrInput())->assertUnprocessable()->json('errors.period_from.0');
    expect($approved)->toBe(__('projects:errors.report_period'))->and(strtolower($approved))->toContain('new version');

    // The last version counts: a new draft version of an approved report is a draft again.
    $this->post("{$url}/{$report->id}/versions")->assertSessionHasNoErrors();
    expect($this->postJson($url, psrInput())->assertUnprocessable()->json('errors.period_from.0'))->toBe(__('projects:errors.report_period_draft'));
});

it('takes the dates of a period from 2000-01-01 to 2100-12-31 only', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $url = "/projects/{$project->id}/status-reports";
    $api = "/api/v1/projects/{$project->id}/status-reports";
    $token = psrToken($admin, 'projects:write');

    foreach ([['1999-12-31', '2000-01-02', 'period_from'], ['2100-12-30', '2101-01-01', 'period_to'], ['2101-01-01', '2101-01-02', 'period_from'], ['0001-01-01', '2026-01-01', 'period_from'], ['2026-01-01', '9999-12-31', 'period_to']] as [$from, $to, $field]) {
        $this->postJson($url, psrInput(['period_from' => $from, 'period_to' => $to]))->assertUnprocessable()->assertJsonValidationErrors($field);
        psrApi($token)->postJson($api, psrInput(['period_from' => $from, 'period_to' => $to]))->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    expect(StatusReport::query()->count())->toBe(0);

    $this->post($url, psrInput(['period_from' => '2000-01-01', 'period_to' => '2000-01-01']))->assertSessionHasNoErrors();
    $this->post($url, psrInput(['period_from' => '2100-12-31', 'period_to' => '2100-12-31']))->assertSessionHasNoErrors();
    psrApi($token)->postJson($api, psrInput(['period_from' => '2000-01-02', 'period_to' => '2100-12-30']))->assertCreated();
    expect(StatusReport::query()->count())->toBe(3);
});

it('lets a report be made, approved and versioned on a project that is on hold or closed, on purpose', function () {
    // The final report of a closed project is the typical one; a status never blocks the report.
    $admin = psrUser('admin');
    $this->actingAs($admin);
    foreach (['on_hold', 'closed'] as $n => $status) {
        $project = psrProject($n + 1);
        $project->update(['status' => $status]);
        $url = "/projects/{$project->id}/status-reports";

        $this->post($url, psrInput())->assertSessionHasNoErrors();
        $report = StatusReport::query()->where('project_id', $project->id)->sole();
        $this->post("{$url}/{$report->id}/approve")->assertSessionHasNoErrors();
        $this->post("{$url}/{$report->id}/versions")->assertSessionHasNoErrors();
        expect(StatusReport::query()->where('project_id', $project->id)->orderBy('version')->pluck('status')->all())->toBe(['approved', 'draft']);
    }
});

it('does not reach a project or a report of another tenant even when the domain class is called directly', function () {
    $other = Tenant::factory()->create();
    [$foreign, $foreignReport] = app(TenantContext::class)->run($other, function () use ($other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Fremd GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        $user = User::factory()->for($other)->make()->forceFill(['tenant_id' => $other->id]);
        $user->save();
        $report = new StatusReport(psrInput());
        $report->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'created_by' => $user->id])->save();

        return [$project, $report];
    });
    $admin = psrUser('admin');
    $own = psrProject();
    $reports = app(StatusReports::class);
    $notFound = ModelNotFoundException::class;

    // A project of another tenant.
    expect(fn () => $reports->create($foreign, psrInput(['period_from' => '2026-12-01', 'period_to' => '2026-12-31']), $admin))->toThrow($notFound)
        ->and(fn () => $reports->update($foreign, $foreignReport->id, ['risks' => 'x'], $admin))->toThrow($notFound)
        ->and(fn () => $reports->delete($foreign, $foreignReport->id, $admin))->toThrow($notFound)
        ->and(fn () => $reports->approve($foreign, $foreignReport->id, $admin))->toThrow($notFound)
        ->and(fn () => $reports->newVersion($foreign, $foreignReport->id, $admin))->toThrow($notFound)
        ->and($reports->rows($foreign))->toBe([]);
    // A report of another tenant under an own project.
    expect(fn () => $reports->update($own, $foreignReport->id, ['risks' => 'x'], $admin))->toThrow($notFound)
        ->and(fn () => $reports->delete($own, $foreignReport->id, $admin))->toThrow($notFound)
        ->and(fn () => $reports->approve($own, $foreignReport->id, $admin))->toThrow($notFound)
        ->and(fn () => $reports->newVersion($own, $foreignReport->id, $admin))->toThrow($notFound)
        ->and(StatusReport::query()->count())->toBe(0)
        ->and(app(TenantContext::class)->run($other, fn () => [StatusReport::query()->sole()->status, StatusReport::query()->sole()->risks]))->toBe(['draft', 'Supplier delay.']);
});

/**
 * The HTML the PDF is made of, with the data and helpers the PDF used.
 *
 * @return array{0: string, 1: array<string, mixed>, 2: string}
 */
function psrPdfHtml(StatusReport $report, string $url = ''): array
{
    $data = null;
    View::composer('projects::status_report', function ($view) use (&$data): void {
        $data ??= $view->getData();
    });
    $pdf = (string) test()->get($url !== '' ? $url : "/projects/{$report->project_id}/status-reports/{$report->id}/pdf")->assertOk()->getContent();
    expect($data)->toBeArray();

    return [view('projects::status_report', $data)->render(), $data, $pdf];
}

it('downloads an approved report as a PDF with a name from the number and the period', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $report->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 4200, 'approved_minutes' => 3600, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => false]);
    $token = psrToken($admin, 'projects:read');

    foreach ([$this->get("/projects/{$project->id}/status-reports/{$report->id}/pdf"), psrApi($token)->get("/api/v1/projects/{$project->id}/status-reports/{$report->id}/pdf")] as $response) {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Robots-Tag')->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename="status-report-P-00001-2026-11-01-2026-11-30.pdf"')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and((string) $response->getContent())->toStartWith('%PDF-');
    }

    // A later version has its number in the name, and no text of the project or the report.
    $this->actingAs($admin)->post("/projects/{$project->id}/status-reports/{$report->id}/versions")->assertSessionHasNoErrors();
    $next = StatusReport::query()->where('version', 2)->sole();
    $next->seal($admin->id, []);
    $name = (string) $this->get("/projects/{$project->id}/status-reports/{$next->id}/pdf")->assertOk()->headers->get('Content-Disposition');
    expect($name)->toBe('attachment; filename="status-report-P-00001-2026-11-01-2026-11-30-v2.pdf"')->and($name)->not->toContain('GG')->not->toContain('Supplier');
});

it('does not make a PDF of a draft', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $token = psrToken($admin, 'projects:read');

    $this->get("/projects/{$project->id}/status-reports/{$report->id}/pdf")->assertNotFound();
    psrApi($token)->get("/api/v1/projects/{$project->id}/status-reports/{$report->id}/pdf")->assertNotFound();
    expect(AuditEntry::query()->where('action', 'projects.status_report.exported')->count())->toBe(0);
});

it('lets whoever may view the project download the PDF, and nobody else', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $report = psrDraft($project, $admin);
    $report->seal($admin->id, []);
    $url = "/projects/{$project->id}/status-reports/{$report->id}/pdf";
    $api = "/api/v1/projects/{$project->id}/status-reports/{$report->id}/pdf";

    // To view is enough.
    $viewer = psrRoleUser(['projects.view']);
    $this->actingAs($viewer)->get($url)->assertOk();
    psrApi(psrToken($viewer, 'projects:read'))->get($api)->assertOk();
    // A token without projects:read does not read, whatever the user may.
    psrApi(psrToken($viewer, 'projects:write'))->get($api)->assertForbidden();
    psrApi(psrToken($admin, 'projects:write'))->get($api)->assertForbidden();
    // Rights to write without the right to view the project.
    $blind = psrRoleUser(['projects.reports.manage', 'projects.reports.approve']);
    $this->actingAs($blind)->get($url)->assertForbidden();
    psrApi(psrToken($blind, 'projects:read'))->get($api)->assertForbidden();
    // A project lead who is not a member of the project.
    $this->actingAs(psrUser('project_lead'))->get($url)->assertForbidden();
    // A person without any right.
    $this->actingAs(psrRoleUser([]))->get($url)->assertForbidden();
});

it('answers 404 for the PDF of another tenant or another project', function () {
    $other = Tenant::factory()->create();
    [$foreign, $foreignReport] = app(TenantContext::class)->run($other, function () use ($other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Fremd GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        $user = User::factory()->for($other)->make()->forceFill(['tenant_id' => $other->id]);
        $user->save();
        $report = new StatusReport(psrInput());
        $report->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'created_by' => $user->id])->save();
        $report->seal($user->id, []);

        return [$project, $report];
    });
    $one = psrProject(1);
    $two = psrProject(2);
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $mine = psrDraft($two, $admin);
    $mine->seal($admin->id, []);
    $token = psrToken($admin, 'projects:read');

    $this->get("/projects/{$foreign->id}/status-reports/{$foreignReport->id}/pdf")->assertNotFound();
    $this->get("/projects/{$one->id}/status-reports/{$foreignReport->id}/pdf")->assertNotFound();
    // A report of project two under project one.
    $this->get("/projects/{$one->id}/status-reports/{$mine->id}/pdf")->assertNotFound();
    psrApi($token)->get("/api/v1/projects/{$foreign->id}/status-reports/{$foreignReport->id}/pdf")->assertNotFound();
    psrApi($token)->get("/api/v1/projects/{$one->id}/status-reports/{$foreignReport->id}/pdf")->assertNotFound();
    psrApi($token)->get("/api/v1/projects/{$one->id}/status-reports/{$mine->id}/pdf")->assertNotFound();
    expect(AuditEntry::query()->where('action', 'projects.status_report.exported')->count())->toBe(0);
});

it('makes the PDF from the sealed figures and the escaped text', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    Milestone::query()->create(['project_id' => $project->id, 'name' => 'Go <b>live</b>', 'due_date' => '2026-11-20', 'status' => 'open']);
    Milestone::query()->create(['project_id' => $project->id, 'name' => 'Design', 'due_date' => '2026-11-05', 'status' => 'reached']);
    app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true, 'planned_minutes' => 6000], null);
    $report = psrDraft($project, $admin, ['highlights' => "Line one <script>alert(1)</script>\nLine two & three", 'risks' => '<img src=x onerror=alert(2)>', 'next_steps' => null, 'health' => 'red']);
    psrBooked(4200);
    psrApproved(3600);
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();

    // Later: more time is booked, the sealed hours stay.
    psrBooked(9000);
    psrApproved(8000);
    [$html, $data, $pdf] = psrPdfHtml($report->refresh());

    expect($pdf)->toStartWith('%PDF-')
        ->and($html)->toContain('Status report')->toContain($project->number)->toContain('GG Operations 1')->toContain('Version 1')->toContain('Over budget')
        ->toContain('70:00')->toContain('60:00')->toContain('100:00')->not->toContain('150:00')->not->toContain('133:20')
        ->toContain('Go &lt;b&gt;live&lt;/b&gt;')->toContain('Design')->toContain('Reached')->toContain('Open')
        ->toContain('Line one &lt;script&gt;alert(1)&lt;/script&gt;')->toContain('Line two &amp; three')->toContain('&lt;img src=x onerror=alert(2)&gt;')
        ->not->toContain('<script>')->not->toContain('<img src=x')->not->toContain('<b>live')
        ->and(strpos($html, 'Design'))->toBeLessThan(strpos($html, 'Go &lt;b&gt;'))
        ->and($html)->toContain('Sealed figures as of')->toContain($data['format']->dateTime($data['as_of']))->toContain('Line one')->toContain('<br')
        ->and($data['dir'])->toBe('ltr');
    // No money anywhere.
    expect(strtolower($html))->not->toContain('eur')->not->toContain('sales');
});

it('says when the milestones were cut off and shows a budget only when there is one', function () {
    $project = psrProject();
    $project->update(['budget_minutes' => null]);
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    $report->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 60, 'approved_minutes' => 30, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => true]);

    [$html] = psrPdfHtml($report->refresh());
    expect($html)->toContain('More milestones exist than are shown.')->not->toContain('Budget (hours)')->not->toContain('Planned');

    $with = psrDraft($project, $admin, ['period_from' => '2026-12-01', 'period_to' => '2026-12-31']);
    $with->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 60, 'approved_minutes' => 30, 'planned_minutes' => 120, 'budget_minutes' => 600, 'milestones' => [], 'milestones_truncated' => false]);
    [$html] = psrPdfHtml($with->refresh());
    expect($html)->toContain('Budget (hours)')->toContain('10:00')->toContain('Planned')->toContain('2:00')->not->toContain('More milestones exist');
});

it('writes the PDF in the language of the user', function () {
    $project = psrProject();
    $user = User::factory()->withTwoFactor()->create(['locale' => 'bs']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', 'admin')->firstOrFail());
    $this->actingAs($user);
    $report = psrDraft($project, $user);
    $report->seal($user->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'amber', 'booked_minutes' => 60, 'approved_minutes' => 30, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => false]);

    [$html, , $pdf] = psrPdfHtml($report->refresh());
    expect($pdf)->toStartWith('%PDF-')->and($html)->toContain('Izvještaj o stanju projekta')->and($html)->toContain('Budžet skoro potrošen')->not->toContain('Status report');
});

it('writes an audit entry for the export with ids, period and version and no text', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin, ['highlights' => 'Secret highlight', 'risks' => 'Secret risk']);
    $report->seal($admin->id, []);

    $this->get("/projects/{$project->id}/status-reports/{$report->id}/pdf")->assertOk();
    psrApi(psrToken($admin, 'projects:read'))->get("/api/v1/projects/{$project->id}/status-reports/{$report->id}/pdf")->assertOk();

    $entries = AuditEntry::query()->where('action', 'projects.status_report.exported')->orderBy('seq')->get();
    expect($entries)->toHaveCount(2);
    foreach ($entries as $entry) {
        $context = json_decode($entry->context, true);
        expect($entry->actor_id)->toBe($admin->id)->and($entry->subject_id)->toBe($report->id)->and($entry->context)->not->toContain('Secret')
            ->and($context['project_id'])->toBe($project->id)->and($context['period_from'])->toBe('2026-11-01')->and($context['period_to'])->toBe('2026-11-30')->and($context['version'])->toBe(1)->and($context['as'])->toBe('pdf');
    }
});

/** An approved report made by the approval, with its seal in the audit entry. */
function psrSealed(Project $project, User $by, array $changes = []): StatusReport
{
    $report = psrDraft($project, $by, $changes);
    app(StatusReports::class)->approve($project, $report->id, $by);

    return $report->refresh();
}

it('seals the content with a keyed hash in the audit entry of the approval, without text', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin, ['highlights' => 'Secret highlight']);
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();

    $entry = AuditEntry::query()->where('action', 'projects.status_report.approved')->sole();
    $context = $entry->contextData();
    $keys = app(ChainKeys::class);
    // The keys by hand: the chain key, and the key of the seal derived from it with its own purpose.
    $content = $report->refresh()->sealedContent();
    $chainKey = hash_hmac('sha256', 'projektrack.audit.chain.v1', base64_decode(substr(config()->string('app.key'), 7), true), true);
    $sealKey = hash_hmac('sha256', 'projektrack.status_report.seal.v1', $chainKey, true);
    expect($context['seal_hmac'])->toMatch('/^[0-9a-f]{64}$/')->and($context['seal_key'])->toBe($keys->currentId())->and($entry->context)->not->toContain('Secret')
        // Its own key: the seal is not what the chain key makes of the same data, nor what the anchor makes of it.
        ->and($context['seal_hmac'])->toBe(hash_hmac('sha256', $content, $sealKey))
        ->and($context['seal_hmac'])->not->toBe(hash_hmac('sha256', $content, $chainKey))
        ->and($context['seal_hmac'])->not->toBe(hash_hmac('sha256', 'anchor'.$content, $chainKey))
        ->and($context['seal_hmac'])->not->toBe($keys->hash($keys->currentId(), '', $content))
        ->and($context['seal_hmac'])->not->toBe($keys->hash($keys->currentId(), 'anchor', $content))
        ->and(app(StatusReports::class)->intact($report))->toBeTrue()
        ->and(Schema::hasColumn('project_status_reports', 'seal_hmac'))->toBeFalse();
});

it('sees a change made behind the model: text, figures, health, period, version, approver, time', function (string $column, mixed $value) {
    $project = psrProject();
    $admin = psrUser('admin');
    $other = psrUser('controller');
    $this->actingAs($admin);
    $report = psrSealed($project, $admin);
    $reports = app(StatusReports::class);
    expect($reports->intact($report))->toBeTrue();

    $value = $value === 'figures' ? json_encode([...$report->figures, 'booked_minutes' => 1]) : ($value === 'other' ? $other->id : $value);
    DB::table('project_status_reports')->where('id', $report->id)->update([$column => $value]);

    expect($reports->intact($report->refresh()))->toBeFalse();
    $finding = app(StatusReportFindings::class)->findings()[0];
    expect($finding->check)->toBe('status_reports')->and($finding->ok)->toBeFalse()->and($finding->severity)->toBe('critical')->and($finding->detail)->toBe("checked 1/1, verified 0, failed 1: {$report->id}");
})->with([
    'highlights' => ['highlights', 'Changed'],
    'risks' => ['risks', 'Changed'],
    'next steps' => ['next_steps', 'Changed'],
    'text removed' => ['highlights', null],
    'figures' => ['figures', 'figures'],
    'health' => ['health', 'red'],
    'period from' => ['period_from', '2026-10-01'],
    'period to' => ['period_to', '2026-12-31'],
    'version' => ['version', 7],
    'approver' => ['approved_by', 'other'],
    'author' => ['created_by', 'other'],
    'time of approval' => ['approved_at', '2026-01-01 00:00:00'],
]);

it('fails a report that is approved without any approval entry, and skips an entry made before the seal existed', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = app(StatusReports::class);
    // Sealed without any audit entry: nothing proves it was approved through the application.
    $bare = psrDraft($project, $admin);
    $bare->seal($admin->id, ['booked_minutes' => 1]);
    // Approved before the seal existed: the one entry has no seal.
    $old = psrDraft($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    $old->seal($admin->id, ['booked_minutes' => 1]);
    app(AuditLog::class)->record('projects.status_report.approved', $old, ['project_id' => $project->id, 'period_from' => '2026-10-01', 'period_to' => '2026-10-31', 'version' => 1], $admin);
    DB::table('project_status_reports')->whereIn('id', [$bare->id, $old->id])->update(['risks' => 'Changed later']);

    expect($reports->intact($bare->refresh()))->toBeFalse()->and($reports->intact($old->refresh()))->toBeNull();
    // And a draft has nothing to check.
    $draft = psrDraft($project, $admin, ['period_from' => '2026-09-01', 'period_to' => '2026-09-30']);
    expect($reports->intact($draft))->toBeNull();
});

it('fails a draft that was made approved behind the model, and a report whose id was changed', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = app(StatusReports::class);

    $draft = psrDraft($project, $admin);
    DB::table('project_status_reports')->where('id', $draft->id)->update(['status' => 'approved', 'approved_at' => '2026-11-30 10:00:00', 'approved_by' => $admin->id, 'figures' => json_encode(['booked_minutes' => 1])]);
    expect($reports->intact($draft->refresh()))->toBeFalse();

    $sealed = psrSealed($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    expect($reports->intact($sealed))->toBeTrue();
    $newId = strtolower((string) Str::ulid());
    DB::table('project_status_reports')->where('id', $sealed->id)->update(['id' => $newId]);
    $moved = StatusReport::withoutGlobalScopes()->findOrFail($newId);
    expect($reports->intact($moved))->toBeFalse();
});

it('does not accept the seal of a report for another id or another tenant, even with an entry written for it', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = app(StatusReports::class);
    $audit = app(AuditLog::class);

    // The row gets another id, and a copy of the seal is written as the entry of that id: only the id in the content tells.
    $moved = psrSealed($project, $admin);
    $context = AuditEntry::query()->where('subject_id', $moved->id)->sole()->contextData();
    $newId = strtolower((string) Str::ulid());
    DB::table('project_status_reports')->where('id', $moved->id)->update(['id' => $newId]);
    $copy = StatusReport::withoutGlobalScopes()->findOrFail($newId);
    $audit->record('projects.status_report.approved', $copy, $context, $admin);
    expect(DB::table('audit_log')->where('subject_id', $newId)->count())->toBe(1)->and($reports->intact($copy))->toBeFalse();

    // The row is seen in another tenant (a foreign key keeps a real move out of reach here), with a copy of the seal in
    // the chain of that tenant: only the tenant in the content tells.
    $other = Tenant::factory()->create();
    $carried = psrSealed($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    $context = AuditEntry::query()->where('subject_id', $carried->id)->sole()->contextData();
    $foreign = StatusReport::withoutGlobalScopes()->findOrFail($carried->id);
    $foreign->tenant_id = $other->id;
    $audit->record('projects.status_report.approved', $foreign, $context, $admin, $other->id);
    expect(DB::table('audit_log')->where('subject_id', $carried->id)->where('tenant_id', $other->id)->count())->toBe(1)
        ->and($foreign->sealedContent())->not->toBe($carried->sealedContent())->and($reports->intact($foreign))->toBeFalse();
});

it('fails a report with a second approval entry, whether made by a repeated approval or inserted', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = app(StatusReports::class);

    // Approved again after a direct change of its status.
    $again = psrSealed($project, $admin);
    expect($reports->intact($again))->toBeTrue();
    DB::table('project_status_reports')->where('id', $again->id)->update(['status' => 'draft', 'approved_at' => null, 'approved_by' => null, 'figures' => null]);
    $reports->approve($project, $again->id, $admin);
    expect(AuditEntry::query()->where('subject_id', $again->id)->where('action', 'projects.status_report.approved')->count())->toBe(2)
        ->and($reports->intact($again->refresh()))->toBeFalse();

    // An entry with the very same seal, written once more: the newest one must not win, and neither the older.
    $copy = psrSealed($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    $context = AuditEntry::query()->where('subject_id', $copy->id)->where('action', 'projects.status_report.approved')->sole()->contextData();
    app(AuditLog::class)->record('projects.status_report.approved', $copy, $context, $admin);
    expect($reports->intact($copy->refresh()))->toBeFalse();

    // An inserted entry without a seal beside the real one.
    $plain = psrSealed($project, $admin, ['period_from' => '2026-09-01', 'period_to' => '2026-09-30']);
    app(AuditLog::class)->record('projects.status_report.approved', $plain, ['project_id' => $project->id], $admin);
    expect($reports->intact($plain->refresh()))->toBeFalse();
});

it('fails a report whose entry holds a damaged seal, and skips only an entry with no seal at all', function (array $context, ?bool $expected) {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $bare = psrDraft($project, $admin);
    $bare->seal($admin->id, ['booked_minutes' => 1]);
    app(AuditLog::class)->record('projects.status_report.approved', $bare, $context, $admin);

    expect(app(StatusReports::class)->intact($bare->refresh()))->toBe($expected);
})->with([
    'no seal at all' => [['version' => 1], null],
    'a hash without its key' => [['seal_hmac' => str_repeat('a', 64)], false],
    'a key without its hash' => [['seal_key' => 'abcdabcdabcdabcd'], false],
    'a hash that is not text' => [['seal_hmac' => 1, 'seal_key' => 'abcdabcdabcdabcd'], false],
]);

it('does not accept an approval entry of another tenant with the same subject id', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = app(StatusReports::class);
    $bare = psrDraft($project, $admin);
    $bare->seal($admin->id, ['booked_minutes' => 1]);
    $bare->refresh();
    $other = Tenant::factory()->create();
    // A valid seal of exactly this content, but written in the chain of another tenant.
    $keys = app(ChainKeys::class);
    $context = ['seal_hmac' => $keys->sign('projektrack.status_report.seal.v1', $keys->currentId(), $bare->sealedContent()), 'seal_key' => $keys->currentId()];
    app(AuditLog::class)->record('projects.status_report.approved', $bare, $context, $admin, $other->id);
    expect(DB::table('audit_log')->where('subject_id', $bare->id)->where('tenant_id', $other->id)->count())->toBe(1)
        ->and($reports->intact($bare))->toBeFalse();

    // With its own entry the same content is intact; the foreign entry does not count as a second one.
    app(AuditLog::class)->record('projects.status_report.approved', $bare, $context, $admin);
    expect($reports->intact($bare))->toBeTrue();
});

it('verifies the figures whatever the order of their keys in the database', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrSealed($project, $admin);
    $figures = $report->figures;
    expect(count($figures))->toBeGreaterThan(1);

    DB::table('project_status_reports')->where('id', $report->id)->update(['figures' => json_encode(array_reverse($figures, true))]);

    expect(array_key_first($report->refresh()->figures))->toBe(array_key_last($figures))
        ->and(app(StatusReports::class)->intact($report))->toBeTrue();
});

it('names a report with unreadable stored data as failed, without ending the check of the others', function (string $column, string $value) {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $bad = psrSealed($project, $admin);
    psrSealed($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    try {
        DB::table('project_status_reports')->where('id', $bad->id)->update([$column => $value]);
    } catch (QueryException) {
        $this->markTestSkipped('This database does not take that value.');
    }

    $finding = psrFindings()->findings()[0];

    expect($finding->ok)->toBeFalse()->and($finding->detail)->toBe("checked 2/2, verified 1, failed 1: {$bad->id}");
})->with([
    'a float in the figures' => ['figures', '{"booked_minutes":120.0}'],
    'figures that are not an array' => ['figures', '"text"'],
    'figures that are not JSON' => ['figures', '[1,'],
    'text that is not valid UTF-8' => ['highlights', "\xB1\x31"],
]);

it('checks an old seal with the key of its time while that key is still known', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrSealed($project, $admin);
    $oldKey = config('app.key');
    $oldId = AuditEntry::query()->where('action', 'projects.status_report.approved')->sole()->contextData()['seal_key'];

    // The application key is rotated; the old one stays in APP_PREVIOUS_KEYS.
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$oldKey]]);
    app()->forgetInstance(ChainKeys::class);
    expect(app(ChainKeys::class)->currentId())->not->toBe($oldId)->and(app(StatusReports::class)->intact($report))->toBeTrue();
    DB::table('project_status_reports')->where('id', $report->id)->update(['health' => 'red']);
    expect(app(StatusReports::class)->intact($report->refresh()))->toBeFalse();

    // The old key is gone: the seal cannot be proven.
    DB::table('project_status_reports')->where('id', $report->id)->update(['health' => 'amber']);
    config(['app.previous_keys' => []]);
    app()->forgetInstance(ChainKeys::class);
    expect(app(StatusReports::class)->intact($report->refresh()))->toBeFalse();

    // A new approval after the rotation is sealed with the new key.
    config(['app.previous_keys' => [$oldKey]]);
    app()->forgetInstance(ChainKeys::class);
    app()->forgetInstance(AuditLog::class);
    $next = psrDraft($project, $admin, ['period_from' => '2026-12-01', 'period_to' => '2026-12-31']);
    app(StatusReports::class)->approve($project, $next->id, $admin);
    expect(AuditEntry::query()->where('subject_id', $next->id)->where('action', 'projects.status_report.approved')->sole()->contextData()['seal_key'])->toBe(app(ChainKeys::class)->currentId())
        ->and(app(StatusReports::class)->intact($next->refresh()))->toBeTrue();
});

it('checks the reports of every tenant in one run, each with its own audit entry', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $mine = psrSealed($project, $admin);
    $other = Tenant::factory()->create();
    $theirs = app(TenantContext::class)->run($other, function () use ($other) {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Fremd GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $foreign = Project::query()->create(['number' => 'P-00001', 'name' => 'Foreign', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'internal', 'currency' => 'EUR']);
        $user = User::factory()->for($other)->make()->forceFill(['tenant_id' => $other->id]);
        $user->save();
        $report = new StatusReport(psrInput());
        $report->forceFill(['project_id' => $foreign->id, 'version' => 1, 'status' => 'draft', 'created_by' => $user->id])->save();
        app(StatusReports::class)->approve($foreign, $report->id, $user);

        return $report->refresh();
    });
    $finding = fn (): Finding => app(StatusReportFindings::class)->findings()[0];

    expect($finding()->ok)->toBeTrue()->and(app(StatusReports::class)->intact($theirs))->toBeTrue();
    DB::table('project_status_reports')->where('id', $theirs->id)->update(['risks' => 'Changed']);
    expect($finding()->ok)->toBeFalse()->and($finding()->detail)->toContain("failed 1: {$theirs->id}")->and(app(StatusReports::class)->intact($mine->refresh()))->toBeTrue();
    DB::table('project_status_reports')->where('id', $mine->id)->update(['risks' => 'Changed']);
    expect($finding()->detail)->toContain('failed 2: ')->toContain($mine->id)->toContain($theirs->id);
});

/** The check of the seals, with its time budget and the size of a chunk in the hands of the test. */
function psrFindings(float $budget = 20.0, int $chunk = 200): StatusReportFindings
{
    return new StatusReportFindings(app(StatusReports::class), app(CheckResults::class), $budget, $chunk);
}

/** @return list<StatusReport> approved reports of one project, one per month of 2026 */
function psrMany(Project $project, User $by, int $count): array
{
    $reports = [];
    for ($month = 1; $month <= $count; $month++) {
        $reports[] = psrSealed($project, $by, ['period_from' => sprintf('2026-%02d-01', $month), 'period_to' => sprintf('2026-%02d-28', $month)]);
    }
    usort($reports, fn (StatusReport $a, StatusReport $b): int => strcmp($a->id, $b->id));

    return $reports;
}

it('tells nothing when no report is approved, and states how many were checked and verified', function () {
    expect(psrFindings()->findings())->toBe([]);

    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    psrMany($project, $admin, 2);
    $finding = psrFindings()->findings();

    expect($finding)->toHaveCount(1)->and($finding[0]->ok)->toBeTrue()->and($finding[0]->detail)->toBe('checked 2/2, verified 2');

    // A report approved before the seal existed is checked but cannot be verified: 0 verified is not "all fine".
    $old = psrDraft($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    $old->seal($admin->id, ['booked_minutes' => 1]);
    app(AuditLog::class)->record('projects.status_report.approved', $old, ['project_id' => $project->id], $admin);

    expect(psrFindings()->findings()[0]->detail)->toBe('checked 3/3, verified 2')->and(psrFindings()->findings()[0]->ok)->toBeTrue();
});

it('names a report whose key is unknown with the word key, and a changed one without it', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $oldKey = config('app.key');
    $first = psrSealed($project, $admin);

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$oldKey]]);
    app()->forgetInstance(ChainKeys::class);
    app()->forgetInstance(AuditLog::class);
    $second = psrSealed($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    expect(psrFindings()->findings()[0]->ok)->toBeTrue();

    // The old key is dropped, and the content of the second report is changed.
    config(['app.previous_keys' => []]);
    app()->forgetInstance(ChainKeys::class);
    DB::table('project_status_reports')->where('id', $second->id)->update(['risks' => 'Changed']);
    $detail = (string) psrFindings()->findings()[0]->detail;

    expect($detail)->toContain("{$first->id} key")->toContain($second->id)->not->toContain("{$second->id} key")->toStartWith('checked 2/2, verified 0, failed 2: ');
});

it('checks all approved reports, in chunks, oldest included', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = psrMany($project, $admin, 5);
    DB::table('project_status_reports')->where('id', $reports[0]->id)->update(['risks' => 'Changed']);

    $finding = psrFindings(20.0, 2)->findings()[0];

    expect($finding->ok)->toBeFalse()->and($finding->detail)->toBe("checked 5/5, verified 4, failed 1: {$reports[0]->id}");
});

it('stops at its time budget, goes on from where it stopped, and keeps a failure listed until its report is checked again', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $reports = psrMany($project, $admin, 3);
    $last = $reports[2];
    DB::table('project_status_reports')->where('id', $last->id)->update(['risks' => 'Changed']);
    // No time at all: one chunk of one report per run.
    $run = fn (): Finding => psrFindings(0.0, 1)->findings()[0];

    expect($run()->detail)->toBe('checked 1/3, verified 1')
        ->and($run()->detail)->toBe('checked 2/3, verified 2')
        ->and($run()->detail)->toBe("checked 3/3, verified 2, failed 1: {$last->id}");
    // The pass ends with the run that finds nothing more. The next pass has not reached the report yet: it stays listed.
    expect($run()->detail)->toBe("checked 3/3, verified 2, failed 1: {$last->id}");
    $next = $run();
    expect($next->ok)->toBeFalse()->and($next->detail)->toBe("checked 1/3, verified 1, failed 1: {$last->id}")
        ->and($run()->ok)->toBeFalse();

    // Repaired: gone as soon as the report is checked again, in a run with time.
    DB::table('project_status_reports')->where('id', $last->id)->update(['risks' => $last->risks]);
    $done = psrFindings()->findings()[0];
    expect($done->ok)->toBeTrue()->and($done->detail)->toBe('checked 3/3, verified 3');
});
it('does not look at the seals when a report is read', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    psrSealed($project, $admin);
    $token = psrToken($admin, 'projects:read');
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    psrPage($project->id)->assertOk();
    psrApi($token)->getJson("/api/v1/projects/{$project->id}/status-reports")->assertOk();

    expect(array_filter($sql, fn (string $s): bool => str_contains($s, 'audit_log') && str_starts_with($s, 'select')))->toBe([]);
});

it('is a source of findings of the doctor', function () {
    expect(array_map(fn (object $s): string => $s::class, iterator_to_array(app()->tagged(FindingSource::TAG))))->toContain(StatusReportFindings::class);
    foreach (['en', 'bs', 'de'] as $locale) {
        expect(__('core:doctor.status_reports.title', [], $locale))->not->toBe('core:doctor.status_reports.title');
    }
});

/** One time entry, written directly; a correction names the entry it corrects and has its day. */
function psrEntry(Project $project, WorkPackage $package, User $by, string $day, int $minutes, string $status = 'approved', ?string $corrects = null): TimeEntry
{
    return TimeEntry::query()->create(['user_id' => $by->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => $day, 'duration_minutes' => $minutes, 'billable_minutes' => $minutes, 'status' => $status, 'corrects_id' => $corrects]);
}

it('counts the hours of the period beside the totals to date and seals them', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $worker = psrUser('employee');
    $this->actingAs($admin);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true], null);
    // Before, first day, draft and submitted, last day, after; the draft and the submitted entry are booked, not approved.
    foreach ([['2026-10-31', 60, 'approved'], ['2026-11-01', 30, 'approved'], ['2026-11-10', 45, 'draft'], ['2026-11-12', 15, 'submitted'], ['2026-11-30', 20, 'approved'], ['2026-12-01', 50, 'approved']] as [$day, $minutes, $status]) {
        psrEntry($project, $package, $worker, $day, $minutes, $status);
    }
    // A correction has the day of the entry it corrects, so it counts in the period of that day.
    $original = psrEntry($project, $package, $worker, '2026-11-20', 120);
    psrEntry($project, $package, $worker, '2026-11-20', -20, 'approved', $original->id);
    // Another project of the tenant is not counted.
    $second = psrProject(2);
    psrEntry($second, app(WorkBreakdown::class)->add($second, ['name' => 'Other', 'billable' => true], null), $worker, '2026-11-10', 999);
    $report = psrDraft($project, $admin);

    $figures = psrPage($project->id)->assertOk()->json('props.reports.0.figures');
    expect($figures['booked_minutes'])->toBe(320)->and($figures['approved_minutes'])->toBe(260)
        ->and($figures['period_booked_minutes'])->toBe(210)->and($figures['period_approved_minutes'])->toBe(150);

    // Sealed at approval; later bookings change the totals of the next version, never the sealed figures.
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    psrEntry($project, $package, $worker, '2026-11-25', 100);
    psrEntry($project, $package, $worker, '2027-01-05', 7);
    $sealed = psrPage($project->id)->json('props.reports.0.figures');
    expect($sealed['booked_minutes'])->toBe(320)->and($sealed['approved_minutes'])->toBe(260)->and($sealed['period_booked_minutes'])->toBe(210)->and($sealed['period_approved_minutes'])->toBe(150)
        ->and($report->refresh()->figures['period_approved_minutes'])->toBe(150)->and(app(StatusReports::class)->intact($report))->toBeTrue();

    $this->post("/projects/{$project->id}/status-reports/{$report->id}/versions")->assertSessionHasNoErrors();
    $live = psrPage($project->id)->json('props.reports.0');
    expect($live['status'])->toBe('draft')->and($live['figures']['booked_minutes'])->toBe(427)->and($live['figures']['approved_minutes'])->toBe(367)
        ->and($live['figures']['period_booked_minutes'])->toBe(310)->and($live['figures']['period_approved_minutes'])->toBe(250);
});

it('gives a period without entries the hours 0, and the API the same figures', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true], null);
    psrEntry($project, $package, psrUser('employee'), '2026-10-31', 60);
    psrDraft($project, $admin);

    $figures = psrApi(psrToken($admin, 'projects:read'))->getJson("/api/v1/projects/{$project->id}/status-reports")->assertOk()->json('data.0.figures');
    expect($figures['booked_minutes'])->toBe(60)->and($figures['period_booked_minutes'])->toBe(0)->and($figures['period_approved_minutes'])->toBe(0);
});

it('reads the hours of the period with two sums per draft', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    foreach ([['2026-09-01', '2026-09-30'], ['2026-10-01', '2026-10-31'], ['2026-11-01', '2026-11-30'], ['2026-12-01', '2026-12-31']] as [$from, $to]) {
        psrDraft($project, $admin, ['period_from' => $from, 'period_to' => $to]);
    }
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $rows = psrPage($project->id)->assertOk()->json('props.reports');
    $entries = count(array_filter($sql, fn (string $s): bool => str_starts_with($s, 'select') && (str_contains($s, '"time_entries"') || str_contains($s, '`time_entries`'))));

    // The totals of the project once (booked, approved), then one sum of each kind per draft.
    expect($rows)->toHaveCount(4)->and($entries)->toBe(2 + 2 * 4)
        ->and($rows[0]['figures']['period_booked_minutes'])->toBe(0);
});

it('shows no period lines for a report sealed before the hours of the period existed', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $old = psrDraft($project, $admin);
    $old->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 4200, 'approved_minutes' => 3600, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => false]);
    $token = psrToken($admin, 'projects:read');

    // Neither the page nor the API invents a 0.
    $figures = psrPage($project->id)->assertOk()->json('props.reports.0.figures');
    expect($figures)->not->toHaveKey('period_booked_minutes')->and($figures)->not->toHaveKey('period_approved_minutes');
    psrApi($token)->getJson("/api/v1/projects/{$project->id}/status-reports")->assertOk()->assertJsonMissingPath('data.0.figures.period_booked_minutes');

    [$html, , $pdf] = psrPdfHtml($old->refresh());
    expect($pdf)->toStartWith('%PDF-')->and($html)->toContain('Booked up to the report date')->toContain('Approved up to the report date')->toContain('70:00')->toContain('60:00')
        ->not->toContain('days of the period');
});

it('writes the hours of the period in the PDF, labelled apart from the totals to date', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $report = psrDraft($project, $admin);
    psrBooked(4200, 1230);
    psrApproved(3600, 615);
    $this->post("/projects/{$project->id}/status-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    psrBooked(9000, 2000);
    psrApproved(8000, 1000);

    [$html] = psrPdfHtml($report->refresh());
    expect($html)->toContain('Booked on the days of the period')->toContain('20:30')->toContain('Approved on the days of the period')->toContain('10:15')
        ->toContain('Booked up to the report date')->toContain('70:00')->toContain('Approved up to the report date')->toContain('60:00')
        ->not->toContain('33:20')->not->toContain('16:40');
    // A period without hours is a 0, a figure that exists.
    $zero = psrDraft($project, $admin, ['period_from' => '2026-12-01', 'period_to' => '2026-12-31']);
    $zero->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 60, 'approved_minutes' => 30, 'period_booked_minutes' => 0, 'period_approved_minutes' => 0, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => false]);
    [$html] = psrPdfHtml($zero->refresh());
    expect($html)->toMatch('#Booked on the days of the period</td><td class="num">[^0-9<]*0:00[^0-9<]*</td>#u')
        ->and($html)->toMatch('#Approved on the days of the period</td><td class="num">[^0-9<]*0:00[^0-9<]*</td>#u');
});

it('names the hours of the period in every language', function () {
    foreach (['en', 'bs', 'de'] as $locale) {
        foreach (['booked_total', 'approved_total', 'booked_period', 'approved_period'] as $key) {
            expect(__("projects:reports.{$key}", [], $locale))->not->toBe("projects:reports.{$key}");
        }
        expect(__('projects:reports.booked_period', [], $locale))->not->toBe(__('projects:reports.booked_total', [], $locale));
    }
});

it('reads the hours of each draft from its own period', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $worker = psrUser('employee');
    $this->actingAs($admin);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Build', 'billable' => true], null);
    // Powers of two, so that a wrong pick shows in the sum; December is in no period.
    foreach ([['2026-10-15', 1, 'approved'], ['2026-10-16', 2, 'draft'], ['2026-11-15', 4, 'approved'], ['2026-11-16', 8, 'submitted'], ['2026-12-15', 16, 'approved']] as [$day, $minutes, $status]) {
        psrEntry($project, $package, $worker, $day, $minutes, $status);
    }
    psrDraft($project, $admin, ['period_from' => '2026-10-01', 'period_to' => '2026-10-31']);
    psrDraft($project, $admin, ['period_from' => '2026-11-01', 'period_to' => '2026-11-30']);

    $rows = collect(psrPage($project->id)->assertOk()->json('props.reports'))->keyBy('period_from');

    expect($rows['2026-10-01']['figures']['period_booked_minutes'])->toBe(3)->and($rows['2026-10-01']['figures']['period_approved_minutes'])->toBe(1)
        ->and($rows['2026-11-01']['figures']['period_booked_minutes'])->toBe(12)->and($rows['2026-11-01']['figures']['period_approved_minutes'])->toBe(4)
        // The totals to date are the same in both.
        ->and($rows['2026-10-01']['figures']['booked_minutes'])->toBe(31)->and($rows['2026-11-01']['figures']['booked_minutes'])->toBe(31);
});

it('writes a period without approved hours as the line 0:00 in the PDF', function () {
    $project = psrProject();
    $admin = psrUser('admin');
    $this->actingAs($admin);
    $zero = psrDraft($project, $admin);
    $zero->seal($admin->id, ['as_of' => '2026-12-01T10:00:00.000000Z', 'health' => 'green', 'booked_minutes' => 60, 'approved_minutes' => 30, 'period_booked_minutes' => 45, 'period_approved_minutes' => 0, 'planned_minutes' => null, 'budget_minutes' => null, 'milestones' => [], 'milestones_truncated' => false]);

    [$html] = psrPdfHtml($zero->refresh());

    // The label and its own figure in one row; "0:00" alone is also inside "10:00".
    expect($html)->toMatch('#Booked on the days of the period</td><td class="num">[^0-9<]*0:45[^0-9<]*</td>#u')
        ->and($html)->toMatch('#Approved on the days of the period</td><td class="num">[^0-9<]*0:00[^0-9<]*</td>#u');
});
