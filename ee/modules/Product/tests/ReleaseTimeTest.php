<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\ProjectRole;
use App\Models\User;
use App\Modules\TenantModules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\CompanyDay;
use Modules\Product\Domain\Release;
use Modules\Projects\Domain\ProjectMember;
use Modules\Work\Domain\Sprint;

require_once __DIR__.'/world.php';

/*
 * S-1942: Amra and Emir have 20 working days until the planned day, 160 hours each.
 */

beforeEach(function () {
    pdWorld();
    app(TenantModules::class)->enable('absences');
    app()->forgetScopedInstances();
    $this->join = fn (User $user) => ProjectMember::query()->create(['project_id' => $this->app_->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    ($this->join)($this->amra);
    $this->start = function (string $measure = 'minutes'): Release {
        $this->product = pdProduct(measure: $measure);
        $this->release = pdRelease('1.4', ['starts_on' => null, 'planned_on' => '2027-01-29']);
        $this->url = "/products/{$this->product->id}/releases/{$this->release->id}/time";

        return $this->release;
    };
    $this->work = fn (array $more, int $n = 1) => array_map(fn (int $i) => pdTask($this->app_, "Part {$i}", ['release_id' => $this->release->id, ...$more]), range(1, $n));
    // Five half days are 20 hours.
    $this->away = function (User $user, int $halves): void {
        $request = AbsenceRequest::query()->create(['user_id' => $user->id, 'type' => 'vacation', 'start_date' => '2027-01-11', 'end_date' => '2027-01-15', 'half_start' => false, 'half_end' => false, 'halves' => $halves, 'status' => 'approved']);
        for ($i = 0; $i < $halves; $i += 2) {
            AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $user->id, 'day' => '2027-01-'.(11 + intdiv($i, 2)), 'halves' => min(2, $halves - $i)]);
        }
    };
    $this->read = fn (?User $user = null): array => $this->actingAs($user ?? $this->selma)->getJson($this->url)->assertOk()->json();
    $this->share = fn (User $user, int $percent) => $this->actingAs($this->selma)->put($this->url, ['shares' => [['id' => $user->id, 'percent' => $percent]]]);
});

it('says how many hours of work are too much', function () {
    ($this->start)();
    ($this->work)(['estimate_minutes' => 350 * 60]);
    ($this->away)($this->amra, 5);
    ($this->away)($this->emir, 5);
    expect(($this->read)())->toMatchArray(['way' => 'hours', 'time' => 280 * 60, 'open' => (string) (350 * 60), 'over' => 70 * 60, 'people' => 2, 'missing' => 0, 'fits' => false, 'absences' => true]);

    ($this->share)($this->emir, 50)->assertSessionHasNoErrors();
    expect(($this->read)())->toMatchArray(['time' => 210 * 60, 'over' => 140 * 60])->and(array_column(($this->read)()['shares'], 'percent', 'name'))->toEqual(['Amra' => 100, 'Emir' => 50]);
});

it('says that the figure is without tasks that have no estimate, and gives no green sign', function () {
    ($this->start)();
    ($this->work)(['estimate_minutes' => 60], 15);
    ($this->work)([], 5);
    pdDone(($this->work)(['estimate_minutes' => 6000])[0]);
    expect(($this->read)())->toMatchArray(['open' => '900', 'open_count' => 20, 'missing' => 5, 'fits' => null]);
});

it('compares points with the pace of the last sprints', function () {
    ($this->start)('points');
    ($this->work)(['points' => '30'], 2);
    // The fourth from the end is not looked at.
    foreach ([['2026-10-26', '99'], ['2026-11-09', '15'], ['2026-11-23', '20.5'], ['2026-12-07', '24.5']] as [$from, $done]) {
        $day = CarbonImmutable::parse($from);
        Sprint::query()->create(['project_id' => $this->app_->id, 'name' => $from, 'state' => 'closed', 'start_date' => $from, 'end_date' => $day->addDays(13)->toDateString(), 'completed_at' => $day->addDays(14)->setTime(8, 0), 'result' => ['done' => ['points' => (float) $done, 'count' => 5], 'left' => ['points' => 0.0, 'count' => 0], 'days' => []]]);
    }
    // 28 days from 4.1. to 31.1.
    $this->release->update(['planned_on' => '2027-01-31']);
    expect(($this->read)())->toMatchArray(['way' => 'sprints', 'average' => '20', 'needed' => 3, 'left' => 2, 'fits' => false, 'time' => null])->not->toHaveKey('shares');
    $this->release->update(['planned_on' => '2027-02-13']);
    expect(($this->read)()['left'])->toBe(2);
    $this->release->update(['planned_on' => '2027-02-14']);
    expect(($this->read)())->toMatchArray(['left' => 3, 'fits' => true]);
});

it('tells nobody who is away', function () {
    ($this->start)();
    // Away is one of the two; whichever it is, no share that somebody sets tells which.
    $figures = function (User $who): array {
        AbsenceDay::query()->delete();
        AbsenceRequest::query()->delete();
        ($this->away)($who, 10);
        $seen = [];
        foreach ([100, 50, 1] as $percent) {
            ($this->share)($this->emir, $percent)->assertSessionHasNoErrors();
            $seen[] = ($this->read)();
        }

        return $seen;
    };
    expect($figures($this->emir))->toEqual($figures($this->amra));

    // One person alone is no team, and neither are two when one of them reads.
    ($this->share)($this->emir, 0);
    expect(($this->read)())->toMatchArray(['way' => null, 'why' => 'few', 'time' => null, 'over' => null]);
    ($this->share)($this->emir, 100);
    expect(($this->read)($this->emir))->toMatchArray(['why' => 'few', 'time' => null])->not->toHaveKey('shares');
});

it('counts nobody after the last day, and tells a last day to come only to who manages people', function (bool $absences) {
    ($this->start)();
    if (! $absences) {
        app(TenantModules::class)->disable('absences');
        app()->forgetScopedInstances();
    }
    // Emir is there for one of the four weeks.
    $this->emir->forceFill(['last_day' => '2027-01-08'])->save();
    expect(($this->read)()['time'])->toBe(320 * 60)
        ->and(($this->read)(pdUser('Boss', ['projects.view', 'work.view', 'product.view', 'product.manage', 'core.users.manage']))['time'])->toBe(200 * 60);
})->with([true, false]);

it('shows no figure when only one is left after another has gone, so that nobody reads their absence', function () {
    ($this->start)();
    $this->emir->forceFill(['last_day' => '2026-12-31'])->save();
    ($this->away)($this->amra, 5);
    expect(($this->read)())->toMatchArray(['way' => null, 'why' => 'few', 'time' => null, 'over' => null]);
});

it('does not count who has gone among the people of a figure', function () {
    ($this->start)();
    $this->emir->forceFill(['last_day' => '2026-12-31'])->save();
    ($this->join)(User::factory()->create(['name' => 'Tarik']));
    expect(($this->read)())->toMatchArray(['way' => 'hours', 'people' => 2, 'time' => 320 * 60]);
});

it('does not count customers and programs', function () {
    ($this->start)();
    foreach (['portal', 'service'] as $type) {
        $other = User::factory()->create(['name' => $type]);
        DB::table('users')->where('id', $other->id)->update(['user_type' => $type]);
        ($this->join)($other);
    }
    expect(($this->read)())->toMatchArray(['people' => 2, 'time' => 320 * 60])->and(array_column(($this->read)()['shares'], 'name'))->toBe(['Amra', 'Emir']);
    ($this->share)($other, 50)->assertSessionHasErrors('shares');
});

it('counts working times and holidays when the company keeps no absences, and says so', function () {
    ($this->start)();
    ($this->away)($this->amra, 10);
    CompanyDay::query()->create(['day' => '2027-01-15', 'name' => 'Company day']);
    app(TenantModules::class)->disable('absences');
    app()->forgetScopedInstances();
    expect(($this->read)())->toMatchArray(['time' => 304 * 60, 'absences' => false]);
});

it('says why nothing can be compared', function () {
    ($this->start)();
    $this->release->update(['planned_on' => null]);
    expect(($this->read)()['why'])->toBe('no_day');
    $this->release->update(['planned_on' => '2027-01-03']);
    expect(($this->read)()['why'])->toBe('past');
});

it('lets only who manages the product set the time, also by API', function () {
    ($this->start)();
    $this->actingAs($this->emir)->put($this->url, ['shares' => [['id' => $this->emir->id, 'percent' => 50]]])->assertForbidden();
    Sanctum::actingAs($this->selma, ['product:read']);
    $this->putJson("/api/v1{$this->url}", ['shares' => [['id' => $this->emir->id, 'percent' => 50]]])->assertForbidden();
    Sanctum::actingAs($this->selma, ['product:read', 'product:write']);
    $this->putJson("/api/v1{$this->url}", ['shares' => [['id' => $this->emir->id, 'percent' => 101]]])->assertJsonValidationErrors('shares.0.percent');
    $this->putJson("/api/v1{$this->url}", ['shares' => [['id' => $this->emir->id, 'percent' => 50]]])->assertOk();
    expect($this->release->refresh()->shares)->toEqual([$this->emir->id => 50]);
    $this->release->update(['state' => 'dropped']);
    $this->putJson("/api/v1{$this->url}", ['shares' => [['id' => $this->emir->id, 'percent' => 60]]])->assertJsonValidationErrors('shares');
    $other = pdProduct('Shop', 'SHO', []);
    $this->getJson("/api/v1/products/{$other->id}/releases/{$this->release->id}/time")->assertNotFound();
});
