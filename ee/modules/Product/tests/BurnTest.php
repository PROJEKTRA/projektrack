<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\Burn;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Contracts\Figures;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Sprints;

require_once __DIR__.'/world.php';

/*
 * S-1943: burnup and burndown of a release, rebuilt from the history. Sarajevo is one hour ahead of UTC in winter and
 * two in summer; the clocks change on 28.3.2027.
 */

beforeEach(function () {
    pdWorld('2027-03-01 08:00:00');
    $this->product = pdProduct();
    $this->actingAs($this->selma);
    $this->release = pdRelease('1.4', ['starts_on' => '2027-03-01', 'planned_on' => '2027-04-30']);
    $this->put = fn (string $title, string $points, array $more = []): Issue => pdTask($this->app_, $title, ['points' => $points, 'release_id' => $this->release->id, ...$more]);
    $this->on = fn (string $at) => $this->travelTo(CarbonImmutable::parse($at, 'Europe/Sarajevo'));
    $this->days = function ($user = null): array {
        $burn = app(Burn::class)->read($this->product, $this->release->refresh(), $user ?? $this->selma);

        return array_map(fn (array $d): array => [$d['all'], $d['done']], array_column($burn['days'], null, 'day'));
    };
});

it('raises all work on the day new work comes and leaves the days before', function () {
    ($this->put)('Login', '40');
    ($this->on)('2027-03-15 10:00');
    ($this->put)('Search', '10');
    ($this->on)('2027-03-17 10:00');
    $days = ($this->days)();
    expect(count($days))->toBe(17)->and($days['2027-03-01'])->toBe(['40', '0'])->and($days['2027-03-14'])->toBe(['40', '0'])->and($days['2027-03-15'])->toBe(['50', '0']);
});

it('counts a task that was opened again only on the days it was done', function () {
    $task = ($this->put)('Login', '5');
    ($this->on)('2027-03-10 12:00');
    pdDone($task);
    ($this->on)('2027-03-12 12:00');
    app(Issues::class)->move($task->id, 'todo', true, null, $this->selma);
    ($this->on)('2027-03-13 12:00');
    $days = ($this->days)();
    expect($days['2027-03-09'][1])->toBe('0')->and($days['2027-03-10'][1])->toBe('5')->and($days['2027-03-11'][1])->toBe('5')->and($days['2027-03-12'][1])->toBe('0');
});

it('takes the day of the company as the border, also when the clocks change', function () {
    [$a, $b] = [($this->put)('Late', '1'), ($this->put)('Early', '2')];
    // 23:30 and 00:30 in Sarajevo on both sides of the night in which the clocks change.
    ($this->on)('2027-03-27 23:30');
    pdDone($a);
    ($this->on)('2027-03-29 00:30');
    pdDone($b);
    ($this->on)('2027-03-30 08:00');
    $days = ($this->days)();
    expect(array_map(fn (array $d): string => $d[1], array_slice($days, -5)))->toBe(['2027-03-26' => '0', '2027-03-27' => '1', '2027-03-28' => '1', '2027-03-29' => '3', '2027-03-30' => '3']);
});

it('lets a deleted task leave on its day', function () {
    $task = ($this->put)('Login', '5');
    ($this->put)('Search', '3');
    ($this->on)('2027-03-20 10:00');
    app(Issues::class)->delete($task->id, $this->selma);
    ($this->on)('2027-03-22 10:00');
    app(Issues::class)->restore(Issue::query()->withTrashed()->findOrFail($task->id), $this->selma);
    ($this->on)('2027-03-23 10:00');
    $days = ($this->days)();
    expect($days['2027-03-19'][0])->toBe('8')->and($days['2027-03-20'][0])->toBe('3')->and($days['2027-03-21'][0])->toBe('3')->and($days['2027-03-22'][0])->toBe('8');
});

it('follows the epic: its tasks come and go with it', function () {
    $epic = pdTask($this->app_, 'Offline mode', [], 'epic');
    pdTask($this->app_, 'Cache', ['parent_id' => $epic->id, 'points' => '2.5']);
    ($this->on)('2027-03-05 10:00');
    app(Issues::class)->change($epic->id, ['release_id' => $this->release->id], null, null, $this->selma);
    ($this->on)('2027-03-08 10:00');
    app(Issues::class)->change($epic->id, ['release_id' => null], null, null, $this->selma);
    ($this->on)('2027-03-09 10:00');
    $days = ($this->days)();
    expect($days['2027-03-04'][0])->toBe('0')->and($days['2027-03-05'][0])->toBe('2.5')->and($days['2027-03-07'][0])->toBe('2.5')->and($days['2027-03-08'][0])->toBe('0');
});

it('counts as a sprint with the same tasks does', function () {
    $sprint = app(Sprints::class)->save($this->app_->id, null, ['name' => 'Sprint 1', 'goal' => null, 'start_date' => '2027-03-01', 'end_date' => '2027-03-14'], $this->selma);
    $tasks = array_map(fn (string $p): Issue => ($this->put)("Task {$p}", $p, ['sprint_id' => $sprint->id]), ['3', '0.5', '8']);
    app(Sprints::class)->start($sprint->id, $this->selma);
    ($this->on)('2027-03-04 10:00');
    pdDone($tasks[0]);
    ($this->on)('2027-03-06 10:00');
    app(Issues::class)->change($tasks[1]->id, ['points' => '1.5'], null, null, $this->selma);
    pdDone($tasks[2]);
    ($this->on)('2027-03-08 10:00');
    $left = array_map(fn (array $d): float => (float) $d[0] - (float) $d[1], ($this->days)());
    $figures = array_column(app(Sprints::class)->burndown($sprint->refresh()), 'points', 'day');
    expect(array_map(floatval(...), $figures))->toBe($left)->and($left['2027-03-08'])->toBe(1.5);
});

it('estimates an end from the pace of four weeks, and says why when it does not', function () {
    $read = fn (): array => app(Burn::class)->read($this->product, $this->release->refresh(), $this->selma);
    $tasks = array_map(fn (int $n): Issue => ($this->put)("Task {$n}", '10'), range(1, 6));
    ($this->on)('2027-03-02 10:00');
    pdDone($tasks[0]);
    ($this->on)('2027-03-10 10:00');
    expect($read())->toMatchArray(['end' => null, 'why' => 'early']);
    ($this->on)('2027-03-20 10:00');
    pdDone($tasks[1]);
    ($this->on)('2027-04-05 10:00');
    // 10 points in the last 28 days and 40 are left: 112 days.
    expect($read())->toMatchArray(['end' => '2027-07-26', 'why' => null]);
    ($this->on)('2027-05-05 10:00');
    expect($read())->toMatchArray(['end' => null, 'why' => 'still']);
});

it('stays as it was on the day the release went out', function () {
    $task = ($this->put)('Login', '5');
    ($this->put)('Search', '3');
    pdDone($task);
    ($this->on)('2027-03-04 10:00');
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-03-04', null, $this->selma);
    $before = ($this->days)();
    ($this->on)('2027-05-04 10:00');
    app(Issues::class)->change($task->id, ['points' => '50'], null, null, $this->selma);
    expect(($this->days)())->toBe($before)->and(array_key_last($before))->toBe('2027-03-04')->and(array_last($before))->toBe(['8', '5']);
});

it('answers 403 to who may not see products, and counts only open projects', function () {
    ($this->put)('Login', '5');
    pdTask($this->backend, 'Secret plan', ['points' => '7', 'release_id' => $this->release->id]);
    $url = "/api/v1/products/{$this->product->id}/releases/{$this->release->id}/progress";
    Sanctum::actingAs(pdUser('Nobody', []), ['product:read']);
    $this->getJson($url)->assertForbidden();
    Sanctum::actingAs(pdUser('Lena', ['product.view'], [$this->app_]), ['product:read']);
    $this->getJson($url)->assertOk()->assertJsonPath('days.0.all', '5')->assertJsonPath('unit', 'points');
});

it('gives for each day what was counted on that day, whatever happens to tasks and epics', function () {
    $other = pdRelease('1.5');
    $issues = app(Issues::class);
    $epics = [pdTask($this->app_, 'Epic 1', ['release_id' => $this->release->id], 'epic'), pdTask($this->app_, 'Epic 2', [], 'epic')];
    $tasks = array_map(fn (int $n): Issue => pdTask($n % 2 === 0 ? $this->app_ : $this->backend, "Task {$n}", ['points' => (string) $n]), range(1, 8));
    $seen = [];
    mt_srand(2027);
    for ($day = CarbonImmutable::parse('2027-03-01', 'Europe/Sarajevo'); $day->toDateString() <= '2027-03-30'; $day = $day->addDay()) {
        foreach ([9, 11, 13, 15, 17] as $hour) {
            $this->travelTo($day->setTime($hour, 0));
            $task = Issue::query()->withTrashed()->findOrFail($tasks[mt_rand(0, 7)]->id);
            $one = Issue::query()->findOrFail($epics[mt_rand(0, 1)]->id);
            $target = [$this->release->id, $other->id, null][mt_rand(0, 2)];
            match (true) {
                $task->trashed() => $issues->restore($task, $this->selma),
                mt_rand(1, 10) === 1 => $issues->delete($task->id, $this->selma),
                mt_rand(1, 4) === 1 => $issues->change($one->id, ['release_id' => $target], null, null, $this->selma),
                mt_rand(1, 3) === 1 => $issues->move($task->id, $task->status_category === 'done' ? 'todo' : 'done', true, null, $this->selma),
                mt_rand(1, 2) === 1 && $task->project_id === $this->app_->id => $issues->change($task->id, ['parent_id' => $task->parent_id === null ? $one->id : null], null, null, $this->selma),
                mt_rand(1, 2) === 1 => $issues->change($task->id, ['points' => (string) mt_rand(1, 20), 'due_date' => '2027-04-'.mt_rand(10, 30)], null, null, $this->selma),
                default => $issues->change($task->id, ['release_id' => $target], null, null, $this->selma),
            };
        }
        $seen[$day->toDateString()] = app(Figures::class)->releases([$this->release->id])[$this->release->id] ?? [];
    }
    $this->travelTo(CarbonImmutable::parse('2027-03-30 20:00', 'Europe/Sarajevo'));
    // The days of the tasks have no history: they are those of today on every day.
    $plain = fn (array $by): array => array_map(fn (array $f): array => ['all' => $f['all'], 'done' => $f['done']], $by);
    $days = app(Figures::class)->days($this->release->id, CarbonImmutable::now('Europe/Sarajevo'), '2027-03-01');
    expect(array_map($plain, $days))->toEqual(array_map($plain, $seen))->and(array_last($days))->toEqual(array_last($seen))->and(count(array_unique(array_map(serialize(...), array_map($plain, $seen)))))->toBeGreaterThan(12);
});

it('goes back 400 days and no further', function () {
    ($this->put)('Login', '3');
    $this->release->update(['starts_on' => '2027-03-01']);
    ($this->on)('2028-08-01 10:00');
    $days = ($this->days)();
    expect(count($days))->toBe(400)->and(array_key_last($days))->toBe('2028-08-01');
});

it('draws a big release in time, and says so where it is too big', function () {
    $task = ($this->put)('Login', '3');
    $event = (array) DB::table('issue_events')->where('issue_id', $task->id)->first();
    $many = function (int $from, int $to) use ($task, $event): void {
        pdCopies($task, $from, $to);
        foreach (array_chunk(range($from, $to), 25) as $some) {
            DB::table('issue_events')->insert(array_map(fn (int $n): array => [...$event, 'id' => sprintf('01JD8QA2H6W4C8E0G3%08d', $n), 'issue_id' => sprintf('01JD8QA2H6W4C8E0G2%08d', $n), 'field' => 'points', 'old_value' => '1', 'new_value' => '3', 'occurred_at' => CarbonImmutable::parse('2027-03-02')->addDays($n % 390)->toDateTimeString()], $some));
        }
    };
    $many(1, 2999);
    ($this->on)('2028-04-01 10:00');
    // The time of the processor: other work on the machine does not count.
    $time = function (): int {
        $used = (array) getrusage();

        return (int) $used['ru_utime.tv_sec'] * 1000 + intdiv((int) $used['ru_utime.tv_usec'], 1000);
    };
    $began = $time();
    $burn = app(Burn::class)->read($this->product, $this->release->refresh(), $this->selma);
    expect($time() - $began)->toBeLessThan(4000)->and(count($burn['days']))->toBe(398)->and(array_last($burn['days'])['all'])->toBe('9000')->and($burn['days'][0]['all'])->toBe('3002');
    $many(3000, 5000);
    expect(app(Burn::class)->read($this->product, $this->release, $this->selma))->toMatchArray(['days' => [], 'end' => null, 'why' => 'big']);
    // It can go out all the same, and says the same after.
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2028-04-01', null, $this->selma);
    expect(app(Burn::class)->read($this->product, $this->release->refresh(), $this->selma))->toMatchArray(['days' => [], 'why' => 'big']);
});

it('does not read the days of releases for a list of them', function () {
    ($this->put)('Login', '3');
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-03-01', null, $this->selma);
    DB::enableQueryLog();
    $this->get("/products/{$this->product->id}/releases")->assertOk();
    $this->get('/products/roadmap')->assertOk();
    $asked = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => preg_match('/^select \* from .product_releases/', $q) === 1);
    expect(array_values($asked))->toBe([]);
});

it('counts a sprint and a release with the same tasks alike on every day', function () {
    $sprint = app(Sprints::class)->save($this->app_->id, null, ['name' => 'S1', 'goal' => null, 'start_date' => '2027-03-01', 'end_date' => '2027-03-31'], $this->selma);
    $issues = app(Issues::class);
    $in = ['sprint_id' => $sprint->id];
    [$a, $b, $c] = [($this->put)('A', '3', $in), ($this->put)('B', '5', $in), ($this->put)('C', '2', $in)];
    app(Sprints::class)->start($sprint->id, $this->selma);
    $steps = [
        '03' => fn () => $issues->delete($b->id, $this->selma), '05' => fn () => ($this->put)('D', '8', $in), '06' => fn () => pdDone($a), '08' => fn () => $issues->restore(Issue::query()->withTrashed()->findOrFail($b->id), $this->selma),
        '10' => fn () => $issues->move($a->id, 'todo', true, null, $this->selma), '12' => fn () => $issues->change($c->id, ['sprint_id' => null, 'release_id' => null], null, null, $this->selma), '14' => fn () => $issues->change($b->id, ['points' => '1.5'], null, null, $this->selma),
    ];
    foreach ($steps as $day => $step) {
        ($this->on)("2027-03-{$day} 10:00");
        $step();
    }
    ($this->on)('2027-03-15 10:00');
    $release = array_map(fn (array $d): float => (float) $d[0] - (float) $d[1], ($this->days)());
    $points = array_column(app(Sprints::class)->burndown($sprint->refresh()), 'points', 'day');
    expect(array_map(floatval(...), $points))->toBe($release)
        ->and(array_values($release))->toBe([10.0, 10.0, 5.0, 5.0, 13.0, 10.0, 10.0, 15.0, 15.0, 18.0, 18.0, 16.0, 16.0, 12.5, 12.5]);
});

it('keeps the days that are over when a task becomes a sub-task or an epic', function (string $type) {
    $a = ($this->put)('Login', '3');
    ($this->on)('2027-03-05 10:00');
    $b = ($this->put)('Search', '8');
    ($this->on)('2027-03-07 10:00');
    $kind = array_find(app(IssueTypes::class)->all(), fn ($t): bool => $t->standard === $type)->id;
    app(Issues::class)->change($b->id, ['issue_type_id' => $kind, ...($type === 'subtask' ? ['parent_id' => $a->id] : [])], null, null, $this->selma);
    $days = array_column(array_map(fn (array $d, string $day): array => [$day, $d[0]], ($this->days)(), array_keys(($this->days)())), 1, 0);
    expect($days)->toBe(['2027-03-01' => '3', '2027-03-02' => '3', '2027-03-03' => '3', '2027-03-04' => '3', '2027-03-05' => '11', '2027-03-06' => '11', '2027-03-07' => '3']);
})->with(['subtask', 'epic']);

it('says that all is done also in the first days, and when nothing open has an estimate', function () {
    $why = fn (): ?string => app(Burn::class)->read($this->product, $this->release->refresh(), $this->selma)['why'];
    $a = pdTask($this->app_, 'No estimate', ['release_id' => $this->release->id]);
    ($this->on)('2027-03-03 10:00');
    expect($why())->toBe('bare');
    app(Issues::class)->change($a->id, ['points' => '3'], null, null, $this->selma);
    expect($why())->toBe('early');
    ($this->on)('2027-03-05 10:00');
    pdDone($a);
    expect($why())->toBe('done');
    // All points are done and a task is open: not all is done.
    pdTask($this->app_, 'Open', ['release_id' => $this->release->id]);
    expect($why())->toBe('bare');
});

it('takes the pace only from what was finished in the window', function () {
    $end = fn (): ?string => app(Burn::class)->read($this->product, $this->release->refresh(), $this->selma)['end'];
    $old = pdTask($this->app_, 'Finished long ago', ['points' => '100']);
    pdDone($old);
    $tasks = array_map(fn (int $n): Issue => ($this->put)("Task {$n}", '10'), range(1, 6));
    ($this->on)('2027-03-02 10:00');
    pdDone($tasks[0]);
    ($this->on)('2027-03-20 10:00');
    pdDone($tasks[1]);
    ($this->on)('2027-04-05 10:00');
    expect($end())->toBe('2027-07-26');
    app(Issues::class)->change($old->id, ['release_id' => $this->release->id], null, null, $this->selma);
    expect($end())->toBe('2027-07-26');
    app(Issues::class)->change($tasks[0]->id, ['release_id' => null], null, null, $this->selma);
    expect($end())->toBe('2027-07-26');
});

it('ends the picture on the earlier day a release went out', function () {
    $a = ($this->put)('Login', '5');
    pdDone($a);
    ($this->on)('2027-03-06 10:00');
    pdDone(($this->put)('Too late', '20'));
    ($this->on)('2027-03-07 10:00');
    app(ReleasePlan::class)->release($this->product, $this->release->id, '2027-03-04', null, $this->selma);
    expect(array_keys($days = ($this->days)()))->toBe(['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04'])->and(array_last($days))->toBe(['5', '5'])
        ->and(app(ReleasePlan::class)->read($this->product, [$this->release->refresh()], $this->selma)[0]['progress'])->toMatchArray(['all' => '5', 'done' => '5', 'percent' => 100]);
});

it('draws nothing for a release without tasks', function () {
    ($this->on)('2027-03-03 10:00');
    expect(app(Burn::class)->read($this->product, $this->release, $this->selma))->toMatchArray(['end' => null, 'why' => 'early'])->and(array_unique(array_column(($this->days)(), 0)))->toBe(['0']);
});

it('keeps the earlier days of a task that comes back without its release', function () {
    $task = ($this->put)('Login', '5');
    ($this->on)('2027-03-03 10:00');
    app(Issues::class)->delete($task->id, $this->selma);
    app(ReleasePlan::class)->drop($this->product, $this->release->id, null, $this->selma);
    ($this->on)('2027-03-05 10:00');
    app(Issues::class)->restore(Issue::query()->withTrashed()->findOrFail($task->id), $this->selma);
    expect(IssueEvent::query()->where('issue_id', $task->id)->where('field', 'release_id')->latest('id')->first()?->only('old_value', 'new_value'))->toBe(['old_value' => $this->release->id, 'new_value' => null])
        ->and(array_column(array_values(($this->days)()), 0))->toBe(['5', '5', '0', '0', '0']);
});
