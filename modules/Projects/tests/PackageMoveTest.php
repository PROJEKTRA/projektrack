<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

/*
 * S-1851: a work package is moved over the order a person sees, and never over that of somebody else.
 */
beforeEach(function () {
    app(TenantModules::class)->enable('projects');
    $this->lead = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($this->lead, Role::query()->where('key', 'admin')->firstOrFail());
    $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Beispiel GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Operations', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $wbs = app(WorkBreakdown::class);
    $design = $wbs->add($this->project, ['name' => 'Design', 'billable' => true], null);
    foreach (['Draft', 'Review', 'Print'] as $name) {
        $wbs->add($this->project, ['name' => $name, 'billable' => true], $design->id);
    }
    $wbs->add($this->project, ['name' => 'Build', 'billable' => true], null);
    $this->actingAs($this->lead);
});

/** @return array<string, string> name => code, in the order of the tree */
function pmCodes(): array
{
    return WorkPackage::query()->orderBy('path')->pluck('wbs_code', 'name')->all();
}

function pmId(string $name): string
{
    return WorkPackage::query()->where('name', $name)->sole()->id;
}

function pmSeen(): string
{
    return test()->get('/projects/'.test()->project->id)->assertOk()->inertiaProps('project.wbs_seen');
}

function pmMove(string $name, ?string $below, int $place, ?string $seen)
{
    return test()->post('/projects/'.test()->project->id.'/work-packages/'.pmId($name).'/move', ['parent_id' => $below === null ? null : pmId($below), 'place' => $place, 'seen' => $seen]);
}

it('moves a package with all below it, and back again', function () {
    pmMove('Print', 'Design', 0, pmSeen())->assertSessionHasNoErrors()->assertRedirect();
    expect(pmCodes())->toBe(['Design' => '1', 'Print' => '1.1', 'Draft' => '1.2', 'Review' => '1.3', 'Build' => '2']);
    pmMove('Design', 'Build', 0, pmSeen())->assertSessionHasNoErrors()->assertRedirect();
    expect(pmCodes())->toBe(['Build' => '1', 'Design' => '1.1', 'Print' => '1.1.1', 'Draft' => '1.1.2', 'Review' => '1.1.3']);
    // Back to where it stood: first at the top.
    pmMove('Design', null, 0, pmSeen())->assertSessionHasNoErrors()->assertRedirect();
    expect(pmCodes())->toBe(['Design' => '1', 'Print' => '1.1', 'Draft' => '1.2', 'Review' => '1.3', 'Build' => '2']);
});

it('moves nothing when somebody else changed the order meanwhile', function (Closure $meanwhile) {
    $seen = pmSeen();
    $meanwhile();
    $now = pmCodes();
    pmMove('Print', 'Build', 0, $seen)->assertSessionHasErrors(['seen' => __('projects:errors.wbs_moved', [], 'en')]);
    expect(pmCodes())->toBe($now);
    // With the order of now it goes.
    pmMove('Print', 'Build', 0, pmSeen())->assertSessionHasNoErrors()->assertRedirect();
    expect(pmCodes()['Print'])->toBe('2.1');
})->with([
    'another one was moved' => [fn () => pmMove('Review', 'Design', 0, null)],
    'one was added' => [fn () => app(WorkBreakdown::class)->add(test()->project, ['name' => 'New', 'billable' => true], pmId('Design'))],
]);

it('moves over the API with the order it read, and answers the new one', function () {
    $token = app(ApiTokens::class)->create($this->lead, 't', ['projects:read', 'projects:write'], 30)['secret'];
    auth()->logout();
    $base = "/api/v1/projects/{$this->project->id}";
    $seen = $this->withToken($token)->getJson($base)->assertOk()->json('wbs_seen');
    $answer = $this->postJson("{$base}/work-packages/".pmId('Print').'/move', ['parent_id' => null, 'place' => 0, 'seen' => $seen])->assertOk()
        ->assertJsonPath('wbs_code', '1')->assertJsonPath('work_packages.1.name', 'Design')->assertJsonPath('work_packages.1.wbs_code', '2')->json('wbs_seen');
    expect($answer)->not->toBe($seen)->and($this->getJson($base)->json('wbs_seen'))->toBe($answer);
    $this->postJson("{$base}/work-packages/".pmId('Build').'/move', ['place' => 0, 'seen' => $seen])->assertUnprocessable()->assertJsonValidationErrors('seen');
    $this->postJson("{$base}/work-packages/".pmId('Print').'/move', ['parent_id' => pmId('Print'), 'place' => 0])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $this->postJson("{$base}/work-packages/".strtolower((string) Str::ulid()).'/move', ['place' => 0])->assertNotFound();
    // The answer names every package: writing alone is not enough (second security review of 0.28, L2).
    app(TenantContext::class)->set($this->tenant);
    $write = app(ApiTokens::class)->create($this->lead, 't', ['projects:write'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($write)->postJson("{$base}/work-packages/".pmId('Print').'/move', ['parent_id' => null, 'place' => 1])->assertForbidden();
});

it('writes down who moved a package, from where to where', function () {
    pmMove('Print', 'Design', 0, pmSeen())->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'projects.work_package.moved')->sole()->contextData())->toEqual(['from' => ['parent_id' => pmId('Design'), 'code' => '1.3'], 'to' => ['parent_id' => pmId('Design'), 'code' => '1.1']]);
});

it('starts from where a package stands now, also when it was read before somebody else moved it (security review of 0.28, L6)', function () {
    $read = WorkPackage::query()->findOrFail(pmId('Print'));
    pmMove('Print', 'Build', 0, pmSeen())->assertSessionHasNoErrors();
    app(WorkBreakdown::class)->move($this->project, $read, pmId('Design'), 0);
    expect(pmCodes()['Print'])->toBe('1.1')
        ->and(AuditEntry::query()->where('action', 'projects.work_package.moved')->orderByDesc('seq')->firstOrFail()->contextData()['from'])->toEqual(['parent_id' => pmId('Build'), 'code' => '2.1']);
});
