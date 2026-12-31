<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Absences\Domain\CompanyDay;
use Modules\Crm\Domain\Company;
use Modules\Expenses\Domain\Expense;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Tests\Support\WebsiteExample;

/*
 * S-1918: earned value and the forecast of a project, with the example of the story worked out by hand.
 */

beforeEach(function () {
    $this->site = new WebsiteExample($this->tenant);
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    WebsiteExample::business();
    app(TenantModules::class)->enable('controlling');
});

afterEach(fn () => @unlink($this->file));

/** @param list<string> $scopes */
function evAsk(?User $user = null, array $scopes = ['controlling:read', 'rates:read', 'invoices:read'], ?string $project = null): TestResponse
{
    WebsiteExample::fresh();
    WebsiteExample::api($user ?? test()->site->lejla, $scopes);

    return test()->getJson('/api/v1/controlling/projects/'.($project ?? test()->site->project->id).'/earned-value');
}

function evBuild(): void
{
    test()->site->worked();
}

it('works out the example in money', function () {
    evBuild();
    expect(evAsk()->assertOk()->json('cost'))->toBe([
        'currency' => 'BAM', 'planned_minor' => 640_000, 'planned_value_minor' => 420_000, 'earned_minor' => 360_000, 'actual_minor' => 446_000, 'outside_minor' => 0, 'without_cost' => 0, 'expenses_other' => 0,
        'cost_index' => 81, 'time_index' => 86, 'at_completion_minor' => 792_889, 'difference_minor' => 152_889,
    ]);
});

it('shows hours and no amount to who may not see cost, or whose token has no rates', function () {
    evBuild();
    foreach ([[$this->site->selma, ['controlling:read', 'rates:read', 'invoices:read']], [$this->site->lejla, ['controlling:read']]] as [$user, $scopes]) {
        $forecast = evAsk($user, $scopes)->assertOk()->json();
        expect($forecast)->not->toHaveKey('cost')->not->toHaveKey('without_planned_cost')
            ->and($forecast['hours'])->toBe(['planned_minutes' => 9_600, 'earned_minutes' => 5_400, 'approved_minutes' => 6_240, 'outside_minutes' => 0, 'at_completion_minutes' => 11_093, 'difference_minutes' => 1_493]);
    }
});

it('shows the hours of the example to a member who was given the right, and no amount', function () {
    evBuild();
    app(RoleManager::class)->grantInProject(ProjectRole::query()->where('key', 'project_member')->firstOrFail(), ['projects.view', 'controlling.view']);
    $forecast = evAsk($this->site->emir)->assertOk()->json();
    expect($forecast['hours'])->toMatchArray(['earned_minutes' => 90 * 60, 'approved_minutes' => 104 * 60, 'at_completion_minutes' => 184 * 60 + 53])->and($forecast)->not->toHaveKey('cost');
});

it('knows no index while nothing is earned', function () {
    $this->site->time($this->site->design, '2027-03-08', 600);
    WorkPackage::query()->update(['percent_complete' => 0]);
    expect(evAsk()->json('cost'))->toMatchArray(['earned_minor' => 0, 'cost_index' => null, 'time_index' => null, 'at_completion_minor' => null, 'difference_minor' => null])
        ->and(evAsk()->json('hours'))->toMatchArray(['earned_minutes' => 0, 'at_completion_minutes' => null])
        ->and(evAsk()->json('percent_complete'))->toBe(0);
});

it('keeps packages without a planned cost apart', function () {
    evBuild();
    $support = $this->site->package('Support', null, null);
    $this->site->time($support, '2027-03-30', 300);
    $forecast = evAsk()->json();
    expect($forecast['cost'])->toMatchArray(['outside_minor' => 20_000, 'actual_minor' => 446_000, 'cost_index' => 81, 'at_completion_minor' => 792_889])
        ->and($forecast['without_planned_cost'])->toBe(['Support'])->and($forecast['without_planned_hours'])->toBe(['Support'])
        ->and($forecast['hours'])->toMatchArray(['outside_minutes' => 300, 'approved_minutes' => 6_240, 'at_completion_minutes' => 11_093]);
});

it('ends at the cost so far once everything is done, to the cent', function () {
    evBuild();
    $this->site->time($this->site->launch, '2027-03-31', 7);
    WorkPackage::query()->update(['percent_complete' => 100]);
    $cost = evAsk()->json('cost');
    // Seven minutes at 40.00 are 4.67.
    expect($cost['at_completion_minor'])->toBe(446_467)->toBe($cost['actual_minor'])
        ->and(evAsk()->json('hours.at_completion_minutes'))->toBe(6_247);
});

it('knows no planned value when a package has no days, and names it', function () {
    evBuild();
    $this->site->launch->update(['start_date' => null, 'end_date' => null]);
    $forecast = evAsk()->json();
    expect($forecast['cost'])->toMatchArray(['planned_value_minor' => null, 'time_index' => null, 'cost_index' => 81])->and($forecast['without_days'])->toBe(['Launch']);
});

it('counts working days without the days off of the company', function () {
    evBuild();
    // One of the thirteen days that are over: 12 of 19 are left of the 20.
    CompanyDay::query()->create(['day' => '2027-03-16', 'name' => 'Company day']);
    expect(evAsk()->json('cost.planned_value_minor'))->toBe(160_000 + 252_632);
    // With the absences switched off nobody keeps days off: Monday to Friday, 13 of 20.
    app(TenantModules::class)->disable('absences');
    expect(evAsk()->json('cost.planned_value_minor'))->toBe(420_000);
});

it('does not know the cost while an entry has none', function () {
    evBuild();
    // Before the first rate of the company.
    $this->site->time($this->site->build, '2025-12-30', 60);
    expect(evAsk()->json('cost'))->toMatchArray(['actual_minor' => null, 'cost_index' => null, 'at_completion_minor' => null, 'without_cost' => 1]);
});

it('is not there for who may not open the project, for another company and without the module', function () {
    // Nobody without the right gets in, whatever the project; who has it in another project does not find this one.
    evAsk($this->site->emir)->assertForbidden();
    $this->actingAs($this->site->emir->fresh())->get("/controlling/projects/{$this->site->project->id}/earned-value")->assertForbidden();
    $shop = $this->site->project('P-00077', 'Shop');
    ProjectMember::query()->where('project_id', $shop->id)->where('user_id', $this->site->emir->id)->delete();
    WebsiteExample::member($shop, $this->site->emir, 'project_lead');
    evAsk($this->site->emir)->assertNotFound();
    evAsk($this->site->emir, ['controlling:read'], $shop->id)->assertOk();
    WebsiteExample::fresh();
    $this->actingAs($this->site->emir->fresh())->get("/controlling/projects/{$this->site->project->id}/earned-value")->assertNotFound();
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), function (): string {
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Example d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);

        return Project::query()->create(['number' => 'P-00001', 'name' => 'Theirs', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM'])->id;
    });
    evAsk(null, ['controlling:read'], $foreign)->assertNotFound();
    evAsk(null, ['projects:read'])->assertForbidden();
    expect($this->actingAs($this->site->lejla->fresh())->get("/controlling/projects/{$this->site->project->id}/earned-value")->assertOk()->inertiaProps('project.name'))->toBe('Website');
    app(TenantModules::class)->disable('controlling');
    $this->get("/controlling/projects/{$this->site->project->id}/earned-value")->assertNotFound();
});

it('can still be read once the license has ended', function () {
    evBuild();
    DB::table('instance_licenses')->delete();
    app()->forgetInstance(InstanceLicense::class);
    expect(evAsk()->assertOk()->json('cost.cost_index'))->toBe(81);
    $this->actingAs($this->site->lejla->fresh())->get("/controlling/projects/{$this->site->project->id}/earned-value")->assertOk();
});

it('counts no days over centuries because of one wrong year, and names the work package', function () {
    evBuild();
    $this->site->launch->forceFill(['start_date' => '0207-03-01'])->save();
    $forecast = evAsk()->assertOk()->json();
    expect($forecast['cost'])->toMatchArray(['planned_value_minor' => null, 'time_index' => null, 'cost_index' => 81])->and($forecast['without_days'])->toBe(['Launch']);
    // Such a day is refused where it is typed.
    WebsiteExample::api($this->site->lejla, ['projects:read', 'projects:write', 'rates:read']);
    $url = "/api/v1/projects/{$this->site->project->id}/work-packages/{$this->site->launch->id}";
    $this->putJson($url, ['name' => 'Launch', 'billable' => true, 'start_date' => '0207-03-01', 'end_date' => '2027-04-14'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
    $this->putJson($url, ['name' => 'Launch', 'billable' => true, 'start_date' => '2027-04-12', 'end_date' => '9999-12-31'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
});

/** An approved expense of an employee that nobody passes on, counted as cost since January. */
function evExpense(int $minor, string $currency = 'BAM'): void
{
    app(Settings::class)->save('projects', ['expenses_in_cost_from' => '2027-01-01'], test()->site->lejla, only: true);
    Expense::query()->create(['user_id' => test()->site->emir->id, 'project_id' => test()->site->project->id, 'type' => 'other', 'spent_on' => '2027-03-09', 'description' => 'Ticket', 'amount_minor' => $minor, 'tax_minor' => 0, 'currency' => $currency, 'rebillable' => false, 'status' => 'approved']);
}

it('counts expenses that count as cost in the forecast, and knows no cost while one is in another currency', function () {
    evBuild();
    evExpense(20_000);
    expect(evAsk()->json('cost'))->toMatchArray(['actual_minor' => 466_000, 'expenses_other' => 0, 'cost_index' => 77, 'at_completion_minor' => 828_444]);
    evExpense(10_000, 'EUR');
    expect(evAsk()->json('cost'))->toMatchArray(['actual_minor' => null, 'expenses_other' => 1, 'cost_index' => null, 'at_completion_minor' => null, 'earned_minor' => 360_000]);
});

it('plans a package on a weekend once the weekend is over, and a parent beside its children once', function () {
    WorkPackage::query()->update(['planned_cost_minor' => null]);
    $this->site->package('Move', 60, 50_000, '2027-03-27', '2027-03-28');
    $value = function (string $day): ?int {
        $this->travelTo("{$day} 09:00:00");

        return evAsk()->json('cost.planned_value_minor');
    };
    expect([$value('2027-03-27'), $value('2027-03-28')])->toBe([0, 50_000]);
    $parent = $this->site->package('Phase', null, 10_000, '2027-03-01', '2027-03-05');
    $this->site->package('One', 60, 5_000, '2027-03-01', '2027-03-05', 100, parent: $parent);
    $this->site->package('Two', 60, 5_000, '2027-03-01', '2027-03-05', parent: $parent);
    // The parent is half done, as its children are: 5,000 of its own and 5,000 of the first.
    expect(evAsk()->json('cost'))->toMatchArray(['planned_minor' => 70_000, 'planned_value_minor' => 70_000, 'earned_minor' => 10_000]);
});

it('keeps the percent of a package that is closed below 100', function () {
    WorkPackage::query()->update(['planned_cost_minor' => null]);
    $package = $this->site->package('Work', 60, 10_000, '2027-03-01', '2027-03-05', 80);
    $this->site->time($package, '2027-03-02', 60);
    $package->update(['status' => 'closed']);
    expect(evAsk()->json('cost'))->toMatchArray(['planned_value_minor' => 10_000, 'earned_minor' => 8_000, 'actual_minor' => 4_000, 'at_completion_minor' => 5_000]);
});

it('turns the light of a project by its cost at completion, only while the module is on (S-1921)', function () {
    evBuild();
    $amra = WebsiteExample::person('admin', 'Amra');
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['rates.view_cost']);
    $light = function (): array {
        WebsiteExample::fresh();

        return app(HealthRules::class)->lights([$this->site->project], [], $this->site->lejla)[$this->site->project->id];
    };
    // 7,928.89 instead of 6,400.00: 23.9 percent above the plan.
    app(HealthRules::class)->save(null, [['rule' => 'completion', 'mode' => 'on', 'amber' => 23, 'red' => 24]], $amra);
    expect($light())->toBe(['health' => 'amber', 'reasons' => [['rule' => 'completion', 'percent' => 24, 'limit' => 23, 'side' => 'above']], 'unknown' => []]);
    // 3,000.00 on a work package without a planned cost are beside the plan, so they do not count here.
    $beside = $this->site->package('Beside');
    foreach (range(1, 5) as $day) {
        $this->site->time($beside, "2027-03-0{$day}", 900);
    }
    expect($light()['reasons'])->toBe([['rule' => 'completion', 'percent' => 24, 'limit' => 23, 'side' => 'above']]);
    // Who may see cost, but not the earned value, reads no reason; a token needs its scope too.
    $lena = WebsiteExample::person('employee', 'Lena');
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['projects.view', 'projects.budget.view', 'rates.view_cost']);
    WebsiteExample::fresh();
    expect(app(HealthRules::class)->lights([$this->site->project], [], $lena->refresh())[$this->site->project->id]['reasons'])->toBe([['rule' => null]]);
    WebsiteExample::api($this->site->lejla, ['projects:read', 'rates:read']);
    expect($this->getJson("/api/v1/projects/{$this->site->project->id}")->assertOk()->json('health_reasons'))->toBe([['rule' => null]]);
    WebsiteExample::api($this->site->lejla, ['projects:read', 'rates:read', 'controlling:read']);
    expect($this->getJson("/api/v1/projects/{$this->site->project->id}")->assertOk()->json('health_reasons.0.rule'))->toBe('completion');
    app(TenantModules::class)->disable('controlling');
    expect($light()['health'])->toBe('green');
});
