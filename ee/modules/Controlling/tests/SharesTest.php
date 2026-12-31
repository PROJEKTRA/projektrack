<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\PersonalRecords;
use App\Tenancy\TenantContext;
use App\Users\Department;
use App\Users\Departments;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Modules\Controlling\Domain\Dashboards;
use Modules\Controlling\Domain\DashboardShare;
use Modules\Controlling\Domain\OwnDashboard;
use Modules\Controlling\Domain\PersonalDashboards;
use Modules\Controlling\Domain\ReportSchedule;
use Tests\Support\BusinessLicense;
use Tests\Support\WebsiteExample;

/*
 * S-1922: a shared dashboard is its layout. Each one sees it with the own rights, and nobody outside the company.
 */

beforeEach(function () {
    $this->site = (new WebsiteExample($this->tenant))->worked();
    $this->amra = WebsiteExample::person('admin', 'Amra');
    $this->file = BusinessLicense::install();
    app(TenantModules::class)->enable('controlling');
    $card = ['form' => 'number', 'size' => 'small', 'by' => null, 'of' => null, 'period' => 'last_12_months'];
    $this->margin = ['id' => null, 'figure' => 'margin', ...$card];
    $this->booked = ['id' => null, 'figure' => 'booked_minutes', ...$card];
    $this->monday = app(Dashboards::class)->save($this->amra, null, 'Monday', [$this->margin, $this->booked], null);
});

afterEach(fn () => @unlink($this->file));

/** @param array<string, mixed> $values */
function shAsk(User $user, string $method, string $path, array $values = []): TestResponse
{
    WebsiteExample::fresh();

    return test()->actingAs($user)->json($method, "/controlling/dashboards/{$path}", $values);
}

/** @param array<string, mixed> $with */
function shShare(array $with): TestResponse
{
    return shAsk(test()->amra, 'PUT', test()->monday->id.'/shares', ['everybody' => false, 'departments' => [], 'people' => [], ...$with]);
}

/** @return TestResponse the page as a browser opens it */
function shOpen(User $user, string $path): TestResponse
{
    WebsiteExample::fresh();

    return test()->actingAs($user)->get($path);
}

it('shows the same page with other numbers, and only its owner learns that somebody sees less', function () {
    shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertNotFound();
    shShare(['people' => [$this->site->selma->id]])->assertRedirect();

    $page = shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertOk();
    expect(array_column($page->inertiaProps('cards'), 'figure'))->toBe(['booked_minutes'])
        ->and(json_encode($page->inertiaProps()))->not->toContain('margin');
    WebsiteExample::api($this->site->selma, ['controlling:read', 'projects:read', 'rates:read']);
    expect($this->getJson("/api/v1/controlling/dashboards/{$this->monday->id}")->assertOk()->content())->not->toContain('margin');

    shOpen($this->amra, "/controlling/dashboards/{$this->monday->id}/shares")->assertInertia(fn (AssertableInertia $p) => $p->where('without', ['people' => 1, 'counted' => 1, 'cards' => [['name' => 'Margin', 'without' => 1]]]));
    // Looking is not changing, and not sharing on.
    shAsk($this->site->selma, 'PUT', $this->monday->id, ['name' => 'Mine', 'cards' => []])->assertNotFound();
    shAsk($this->site->selma, 'PUT', "{$this->monday->id}/shares", ['everybody' => true, 'departments' => [], 'people' => []])->assertForbidden();
});

it('has no card of people for who may not see the figures of others, also not of the own alone', function () {
    app(Dashboards::class)->save($this->amra, $this->monday->id, 'Monday', [['id' => null, ...$this->booked, 'form' => 'table', 'by' => 'person'], $this->booked], null);
    shShare(['everybody' => true]);
    expect(shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertOk()->inertiaProps('cards'))->toHaveCount(1);
});

it('follows what the owner changes, and leaves a copy as it is', function () {
    shShare(['everybody' => true]);
    shAsk($this->site->lejla, 'POST', "{$this->monday->id}/copy")->assertRedirect();
    $copy = OwnDashboard::query()->where('owner_id', $this->site->lejla->id)->sole();
    app(Dashboards::class)->save($this->amra, $this->monday->id, 'Monday', [$this->booked], null);
    expect(array_column(shOpen($this->site->lejla, "/controlling/dashboards/{$this->monday->id}")->inertiaProps('cards'), 'figure'))->toBe(['booked_minutes'])
        ->and(array_column(shOpen($this->site->lejla, "/controlling/dashboards/{$copy->id}")->inertiaProps('cards'), 'figure'))->toBe(['margin', 'booked_minutes']);
});

it('ends at once: with the sharing, and with the department somebody leaves', function () {
    $team = Department::query()->create(['name' => 'Leads']);
    DB::transaction(fn () => app(Departments::class)->move([$this->site->selma->id], $team->id));
    shShare(['departments' => [$team->id]]);
    shAsk($this->site->selma, 'PUT', "{$this->monday->id}/beside", ['beside' => true, 'first' => true])->assertRedirect();
    shOpen($this->site->selma, '/dashboard')->assertRedirect("/controlling/dashboards/{$this->monday->id}");

    DB::transaction(fn () => app(Departments::class)->move([$this->site->selma->id], null));
    shOpen($this->site->selma, '/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('boards.boards', [])->where('boards.shared', null));
    DB::transaction(fn () => app(Departments::class)->move([$this->site->selma->id], $team->id));
    shShare([]);
    shOpen($this->site->selma, '/dashboard')->assertOk();
    shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertNotFound();
});

it('stays when its owner leaves, for who manages the settings to take over or remove', function () {
    shShare(['everybody' => true]);
    shAsk($this->amra, 'POST', "left/{$this->monday->id}")->assertNotFound();
    $this->amra->forceFill(['deactivated_at' => now()])->save();
    collect(app()->tagged(PersonalRecords::TAG))->first(fn ($r): bool => $r instanceof PersonalDashboards)->forget($this->amra, 'Former employee 1');
    shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertOk();

    shAsk($this->site->lejla, 'POST', "left/{$this->monday->id}")->assertForbidden();
    $boss = WebsiteExample::person('admin', 'Tarik');
    shOpen($boss, '/controlling/dashboards/shared')->assertInertia(fn (AssertableInertia $p) => $p->where('left.0.name', 'Monday'));
    shAsk($boss, 'POST', "left/{$this->monday->id}")->assertRedirect();
    expect($this->monday->refresh()->owner_id)->toBe($boss->id);
    shOpen($this->site->selma, "/controlling/dashboards/{$this->monday->id}")->assertOk();
});

it('goes to nobody outside: no portal account, no service account, no other company', function () {
    $portal = User::factory()->create(['user_type' => UserType::Portal]);
    $stranger = app(TenantContext::class)->run(Tenant::factory()->create(), fn (): User => User::factory()->create());
    foreach ([$portal, $stranger] as $one) {
        shShare(['people' => [$one->id]])->assertUnprocessable()->assertJsonValidationErrors('people');
    }
    expect(DashboardShare::query()->count())->toBe(0);
    shShare(['everybody' => true]);
    foreach ([$portal, $stranger] as $one) {
        expect(shOpen($one, "/controlling/dashboards/{$this->monday->id}")->status())->not->toBe(200);
    }
});

it('is not offered to who may see no card of it', function () {
    app(Dashboards::class)->save($this->amra, $this->monday->id, 'Monday', [$this->margin], null);
    shShare(['everybody' => true]);
    shOpen($this->site->emir, '/controlling/dashboards/shared')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('offers', [])->where('boards.shared', null));
    shOpen($this->site->emir, "/controlling/dashboards/{$this->monday->id}")->assertNotFound();
    shOpen($this->site->lejla, '/controlling/dashboards/shared')->assertInertia(fn (AssertableInertia $p) => $p
        // A page named "Shared" is one of a public link and has another frame.
        ->component('Controlling::Offered', false)->where('offers.0.owner', 'Amra'));
});

it('lets its owner end sharing after the right to share is gone, and not share again', function () {
    shShare(['everybody' => true])->assertRedirect();
    app(RoleManager::class)->revokePermissions($this->amra->roles()->firstOrFail(), ['controlling.share']);
    shOpen($this->amra, "/controlling/dashboards/{$this->monday->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('mayShare', false)->where('mayEnd', true));
    shShare([])->assertRedirect();
    expect(DashboardShare::query()->exists())->toBeFalse();
    shShare(['everybody' => true])->assertForbidden();
});

it('can be ended and removed without a license, and the removal is written down', function () {
    shShare(['everybody' => true])->assertRedirect();
    BusinessLicense::gone();
    shShare(['people' => [$this->site->selma->id]])->assertForbidden();
    shShare([])->assertRedirect();
    expect(DashboardShare::query()->exists())->toBeFalse();
    DashboardShare::query()->create(['dashboard_id' => $this->monday->id]);
    shAsk($this->amra, 'DELETE', $this->monday->id)->assertRedirect();
    expect(OwnDashboard::query()->exists())->toBeFalse()
        ->and(AuditEntry::query()->where('action', 'controlling.dashboard_shared')->orderByDesc('seq')->first()?->contextData())->toMatchArray(['everybody' => false, 'removed' => true]);
});

it('knows nothing of another company', function (string $method, string $path, array $values = []) {
    [$dashboard, $schedule] = app(TenantContext::class)->run(Tenant::factory()->create(), function (): array {
        $owner = User::factory()->create(['deactivated_at' => now()]);
        $theirs = OwnDashboard::query()->create(['owner_id' => $owner->id, 'name' => 'Theirs', 'cards' => []]);
        DashboardShare::query()->create(['dashboard_id' => $theirs->id]);

        return [$theirs->id, ReportSchedule::query()->create(['owner_id' => $owner->id, 'report' => 'hours_by_project', 'period' => 'last_week', 'file_format' => 'pdf', 'every' => 'week', 'weekday' => 1, 'at_time' => '07:00', 'send_empty' => true])->id];
    });
    if (isset($values['people'][0])) {
        $values['people'] = [$this->amra->id];
    }
    WebsiteExample::fresh();
    $this->actingAs($this->amra)->json($method, '/controlling/'.strtr($path, ['{d}' => $dashboard, '{s}' => $schedule]), $values)->assertNotFound();
    app(TenantContext::class)->run(User::query()->withoutGlobalScopes()->findOrFail(OwnDashboard::query()->withoutGlobalScopes()->findOrFail($dashboard)->owner_id)->tenant()->firstOrFail(), fn () => expect([OwnDashboard::query()->count(), ReportSchedule::query()->count()])->toBe([1, 1]));
})->with([
    'change' => ['PUT', 'dashboards/{d}', ['name' => 'Mine', 'cards' => []]], 'remove' => ['DELETE', 'dashboards/{d}'],
    'sharing' => ['PUT', 'dashboards/{d}/shares', ['everybody' => false, 'departments' => [], 'people' => []]], 'who has it' => ['GET', 'dashboards/{d}/shares'],
    'beside' => ['PUT', 'dashboards/{d}/beside', ['beside' => true, 'first' => false]], 'copy' => ['POST', 'dashboards/{d}/copy'],
    'take over' => ['POST', 'dashboards/left/{d}'], 'remove one left' => ['DELETE', 'dashboards/left/{d}'],
    'change a schedule' => ['PUT', 'schedules/{s}', ['report' => 'hours_by_project', 'period' => 'last_week', 'file_format' => 'pdf', 'every' => 'week', 'weekday' => 1, 'at_time' => '07:00', 'send_empty' => true, 'people' => ['{me}']]],
    'remove a schedule' => ['DELETE', 'schedules/{s}'], 'take over a schedule' => ['POST', 'schedules/{s}/take-over'],
]);
