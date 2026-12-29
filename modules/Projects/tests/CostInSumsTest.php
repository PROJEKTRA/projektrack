<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Projects\Domain\ProjectMember;
use Tests\Support\WebsiteExample;

/*
 * S-2038: cost in sums, never what one person costs.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->others = array_map(fn (int $i): User => WebsiteExample::person('employee', "Person {$i}"), [1, 2, 3]);
    // Selma leads "Website" and has the new right with that role.
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_lead')->firstOrFail(), ['rates.view_sales', 'rates.view_cost_sums']);
    WebsiteExample::fresh();
});

function csumSee(?User $as = null, string $project = ''): TestResponse
{
    WebsiteExample::fresh();
    WebsiteExample::api(($as ?? test()->site->selma)->fresh(), ['projects:read', 'rates:read', 'invoices:read']);

    return test()->getJson('/api/v1/projects/'.($project === '' ? test()->site->project->id : $project).'/figures');
}

/** @return array<string, mixed> */
function csumRow(TestResponse $figures, string $name): array
{
    return collect($figures->assertOk()->json('work_packages'))->firstWhere('name', $name);
}

/** Only Emir on "Design", three others on "Build". */
function csumWork(): void
{
    $site = test()->site;
    $site->time($site->design, '2027-03-08', 600);
    foreach (test()->others as $person) {
        $site->time($site->build, '2027-03-15', 480, person: $person);
    }
}

it('shows cost and margin of the project once enough people worked, and no list of entries', function () {
    csumWork();
    $figures = csumSee();
    // 34:00 hours at 40.00 cost and 100.00 value.
    expect($figures->assertOk()->json('project'))->toMatchArray(['cost_minor' => 136_000, 'margin_minor' => 340_000 - 136_000])->not->toHaveKey('few_people');
    $this->getJson('/api/v1/rates/margin?from=2027-03-01&to=2027-03-31')->assertForbidden();
});

it('says few people where one person worked, and hides a second package so that it cannot be worked out', function () {
    csumWork();
    $figures = csumSee();
    foreach (['Design', 'Build'] as $name) {
        expect(csumRow($figures, $name))->toHaveKey('few_people', 1)->toHaveKey('approved_minutes')->toHaveKey('sales_minor')
            ->not->toHaveKey('cost_minor')->not->toHaveKey('margin_minor')->not->toHaveKey('margin_percent')->not->toHaveKey('cost_total_minor')->not->toHaveKey('planned_cost_minor')->not->toHaveKey('without_cost');
    }
    // A contract shares the same time in another way: nothing of cost is said there.
    foreach ($figures->json('contracts') as $contract) {
        expect($contract['totals'])->toHaveKey('approved_minutes')->not->toHaveKey('cost_minor')->not->toHaveKey('margin_minor')->not->toHaveKey('cost_total_minor');
    }
    // With three people on "Design" as well both are there.
    foreach ([$this->others[0], $this->others[1]] as $person) {
        $this->site->time($this->site->design, '2027-03-09', 60, person: $person);
    }
    expect(csumRow(csumSee(), 'Design'))->toHaveKey('cost_minor', 12 * 4_000)->not->toHaveKey('few_people');
});

it('hides the sum of the project while too few people worked in it', function () {
    $this->site->time($this->site->design, '2027-03-08', 600);
    $this->site->time($this->site->build, '2027-03-15', 600, person: $this->others[0]);
    expect(csumSee()->assertOk()->json('project'))->toHaveKey('few_people', 1)->toHaveKey('sales_minor')->toHaveKey('purchased_minor')
        ->not->toHaveKey('cost_minor')->not->toHaveKey('cost_total_minor')->not->toHaveKey('margin_minor')->not->toHaveKey('deviation_cost_minor');
});

it('hides a package with its sub-packages when one of them is hidden', function () {
    csumWork();
    $this->site->design->forceFill(['parent_id' => $this->site->build->id])->save();
    $page = $this->actingAs($this->site->selma->fresh())->get("/projects/{$this->site->project->id}")->assertOk();
    // 1,360.00 is the cost of the branch as well as of the project; the project may say it, the branch not.
    foreach (collect($page->inertiaProps('project.work_packages'))->whereIn('name', ['Design', 'Build']) as $package) {
        expect($package)->toHaveKey('few_people', 1)->not->toHaveKey('cost_minor')->and($package['including_children'] ?? ['few_people' => 1])->toHaveKey('few_people', 1)->not->toHaveKey('cost_minor')->not->toHaveKey('planned_cost_minor');
    }
});

it('changes nothing for who sees all cost, and gives nothing in another project', function () {
    csumWork();
    expect(csumRow(csumSee($this->site->lejla), 'Design'))->toHaveKey('cost_minor', 40_000)->not->toHaveKey('few_people');
    $shop = $this->site->project('P-00077', 'Shop');
    // There she is no lead.
    ProjectMember::query()->where('project_id', $shop->id)->where('user_id', $this->site->selma->id)->delete();
    WebsiteExample::member($shop, $this->site->selma);
    expect(csumSee(null, $shop->id)->json('project') ?? [])->not->toHaveKey('cost_minor')->not->toHaveKey('few_people');
    // The list of figures has no cost for her: by month a single person could be found.
    WebsiteExample::api($this->site->selma->fresh(), ['projects:read', 'rates:read', 'invoices:read']);
    $this->getJson('/api/v1/figures/values?figures=margin&by=project&from=2027-03-01&to=2027-03-31')->assertForbidden();
    // No role has the right from the start.
    expect(DB::table('role_permissions')->where('permission_key', 'rates.view_cost_sums')->count())->toBe(0);
});
