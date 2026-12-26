<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\Allowance;

/*
 * S-1846: carry leave over with open requests in view.
 */
beforeEach(function () {
    app(TenantModules::class)->enable('absences');
    $this->travelTo('2027-01-11 09:00:00');
    $this->manager = coUser('admin');
    app(Settings::class)->save('absences', ['region' => 'none', 'vacation_days' => 5], $this->manager, only: true);
    app()->forgetScopedInstances();
    $this->emir = coUser('employee');
    // 5 days a year, none taken, 2 of them asked for in December.
    $this->open = coRequest($this->emir, ['2026-12-28', '2026-12-29']);
    $this->actingAs($this->manager);
});

function coUser(string $role, string $since = '2025-06-02 08:00:00'): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'created_at' => $since]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

/** @param list<string> $days */
function coRequest(User $user, array $days, string $status = 'requested', string $type = 'vacation'): AbsenceRequest
{
    $request = AbsenceRequest::query()->create(['user_id' => $user->id, 'type' => $type, 'start_date' => $days[0], 'end_date' => end($days), 'half_start' => false, 'half_end' => false, 'halves' => 2 * count($days), 'status' => $status]);
    foreach ($days as $day) {
        AbsenceDay::query()->create(['request_id' => $request->id, 'user_id' => $user->id, 'day' => $day, 'halves' => 2]);
    }

    return $request;
}

/** @return array<string, mixed>|null what the page says about a person */
function coShown(User $user, int $year = 2027): ?array
{
    app()->forgetScopedInstances();
    $rows = test()->get("/absences/manage?year={$year}")->assertOk()->inertiaProps('carryOver');

    return collect($rows)->firstWhere('id', $user->id);
}

/** @param array<string, mixed> $more */
function coCarry(array $more = []): void
{
    app()->forgetScopedInstances();
    test()->post('/absences/carry-over', ['year' => 2027, ...$more])->assertSessionHasNoErrors()->assertRedirect('/absences/manage?year=2027');
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
}

function coCarried(User $user): ?int
{
    return Allowance::query()->where('user_id', $user->id)->where('year', 2027)->first()?->carried_halves;
}

it('says before the carry-over who has days in an open request, and names them afterwards', function () {
    expect(coShown($this->emir))->toMatchArray(['name' => $this->emir->name, 'carried' => 0, 'carries' => 6, 'waiting' => 4, 'done' => false])
        ->and(coShown($this->manager))->toMatchArray(['carries' => 10, 'waiting' => 0]);
    coCarry();
    expect(coCarried($this->emir))->toBe(6)
        ->and(coShown($this->emir))->toMatchArray(['carried' => 6, 'carries' => 6, 'waiting' => 4, 'done' => true])
        ->and(AuditEntry::query()->where('action', 'absences.allowance.carried')->where('subject_id', $this->emir->id)->sole()->contextData())->toEqual(['year' => 2027, 'carried_halves' => 6, 'was' => 0, 'waiting_halves' => 4, 'last_halves' => 10]);
});

it('offers the days of a request refused later, and takes them only when a person says so', function () {
    coCarry();
    $this->open->update(['status' => 'rejected']);
    expect(coCarried($this->emir))->toBe(6)->and(coShown($this->emir))->toMatchArray(['carried' => 6, 'carries' => 10, 'waiting' => 0, 'done' => true]);
    // Somebody else's row, changed by hand meanwhile, is not touched by taking up the offer.
    Allowance::query()->where('user_id', $this->manager->id)->where('year', 2027)->update(['carried_halves' => 2]);
    coCarry(['people' => [$this->emir->id]]);
    expect(coCarried($this->emir))->toBe(10)->and(coCarried($this->manager))->toBe(2)->and(coShown($this->emir)['carries'])->toBe(10);
});

it('stays within the limit of the company when it offers more', function () {
    app(Settings::class)->save('absences', ['carry_cap' => 4], $this->manager, only: true);
    coCarry();
    expect(coCarried($this->emir))->toBe(6);
    $this->open->update(['status' => 'rejected']);
    expect(coShown($this->emir)['carries'])->toBe(8);
    coCarry(['people' => [$this->emir->id]]);
    expect(coCarried($this->emir))->toBe(8);
});

it('takes nothing back when the limit is lowered after the run, and offers more when it is raised (QA of 0.28, M3)', function () {
    $this->open->update(['status' => 'rejected']);
    $limit = function (?int $days): void {
        app(Settings::class)->save('absences', ['carry_cap' => $days], $this->manager, only: true);
    };
    $limit(4);
    coCarry();
    expect(coCarried($this->emir))->toBe(8);
    $limit(2);
    expect(coShown($this->emir))->toMatchArray(['carried' => 8, 'carries' => 8]);
    coCarry(['people' => [$this->emir->id]]);
    expect(coCarried($this->emir))->toBe(8);
    // Who was not in the run yet gets the limit of today.
    $lena = coUser('employee');
    expect(coShown($lena)['carries'])->toBe(4);
    $limit(5);
    expect(coShown($this->emir)['carries'])->toBe(10);
    // Days that are really gone are still said, whatever the limit.
    $limit(2);
    coRequest($this->emir, ['2026-12-21', '2026-12-22'], 'approved');
    expect(coShown($this->emir))->toMatchArray(['carried' => 8, 'carries' => 6]);
});

it('gives back only the days of the old year of a request over New Year that is refused after the run', function () {
    $lena = coUser('employee');
    $over = coRequest($lena, ['2026-12-30', '2026-12-31', '2027-01-04']);
    coCarry();
    expect(coCarried($lena))->toBe(6);
    $over->update(['status' => 'rejected']);
    expect(coShown($lena))->toMatchArray(['carried' => 6, 'carries' => 10, 'waiting' => 0]);
});

it('changes nothing when the request is approved later, and nothing by a second carry-over', function () {
    coCarry();
    $this->open->update(['status' => 'approved']);
    expect(coShown($this->emir))->toMatchArray(['carried' => 6, 'carries' => 6, 'waiting' => 0]);
    $entries = AuditEntry::query()->where('action', 'absences.allowance.carried')->count();
    coCarry();
    coCarry();
    expect(coCarried($this->emir))->toBe(6)->and(AuditEntry::query()->where('action', 'absences.allowance.carried')->count())->toBe($entries);
});

it('counts only vacation of the year before, half days and people who are there', function () {
    $lena = coUser('employee');
    $half = coRequest($lena, ['2026-12-30']);
    AbsenceDay::query()->where('request_id', $half->id)->update(['halves' => 1]);
    coRequest($lena, ['2026-12-28'], type: 'sick');
    coRequest($lena, ['2027-01-04']);
    $gone = coUser('employee');
    $gone->forceFill(['deactivated_at' => now()])->save();
    expect(coShown($lena))->toMatchArray(['carries' => 9, 'waiting' => 1])->and(coShown($gone))->toBeNull();
    $this->post('/absences/carry-over', ['year' => 2027, 'people' => [$gone->id]])->assertSessionHasErrors('people');
    $this->post('/absences/carry-over', ['year' => 2027, 'people' => []])->assertSessionHasErrors('people');
});

it('shows a preview over the API and names the open requests in the answer', function () {
    $token = fn (User $user, array $scopes): string => app(ApiTokens::class)->create($user, 't', $scopes, 30)['secret'];
    $secret = $token($this->manager, ['absences:read', 'absences:write']);
    app('auth')->forgetGuards();
    $this->withToken($secret);
    $row = fn (string $key, $answer) => collect($answer->assertOk()->json($key))->firstWhere('id', $this->emir->id);
    expect($row('data', $this->getJson('/api/v1/absences/carry-over?year=2027')))->toEqual(['id' => $this->emir->id, 'name' => $this->emir->name, 'carried' => 0, 'carries' => 6, 'waiting' => 4, 'done' => false, 'known' => true, 'by_hand' => false, 'came' => null, 'overdrawn' => 0])
        ->and(coCarried($this->emir))->toBeNull();
    $answer = $this->postJson('/api/v1/absences/carry-over', ['year' => 2027]);
    expect($row('data', $answer))->toMatchArray(['carried' => 6])->and($answer->json('waiting'))->toBe([['id' => $this->emir->id, 'name' => $this->emir->name, 'halves' => 4, 'minutes' => 0]]);
    $this->getJson('/api/v1/absences/carry-over?year=1999')->assertUnprocessable();
});

it('shows the carry-over only to who manages leave', function () {
    $this->actingAs($this->emir)->get('/absences/manage')->assertForbidden();
    $this->actingAs($this->emir)->post('/absences/carry-over', ['year' => 2027])->assertForbidden();
});

it('names a person of whom less is left than went over, and corrects it for them (review H1)', function () {
    coCarry();
    // Entered in January, taken in December.
    coRequest($this->emir, ['2026-12-30', '2026-12-31'], 'approved');
    expect(coShown($this->emir))->toMatchArray(['carried' => 6, 'carries' => 2, 'done' => true]);
    coCarry(['people' => [$this->emir->id]]);
    expect(coCarried($this->emir))->toBe(2);
});

it('offers days that come back to somebody of whom nothing was left (review H2)', function () {
    $this->open->update(['status' => 'approved']);
    $rest = coRequest($this->emir, ['2026-12-21', '2026-12-22', '2026-12-23'], 'approved');
    coCarry();
    expect(coCarried($this->emir))->toBe(0);
    $rest->update(['status' => 'cancelled']);
    expect(coShown($this->emir))->toMatchArray(['carried' => 0, 'carries' => 6, 'done' => true]);
});

it('carries nothing for who came this year, and says who came in the year before without an own number (review H3)', function () {
    $new = coUser('employee', '2027-01-04 08:00:00');
    $late = coUser('employee', '2026-12-16 08:00:00');
    expect(coShown($new))->toMatchArray(['known' => false, 'carries' => 0])
        ->and(coShown($late))->toMatchArray(['known' => true, 'carries' => 10, 'came' => '2026-12-16'])
        ->and(coShown($this->emir))->toMatchArray(['came' => null]);
    Allowance::query()->create(['user_id' => $new->id, 'year' => 2027, 'halves' => 40, 'carried_halves' => 3]);
    Allowance::query()->create(['user_id' => $late->id, 'year' => 2026, 'halves' => 2, 'carried_halves' => 0]);
    expect(coShown($late))->toMatchArray(['carries' => 2, 'came' => null]);
    coCarry();
    // What somebody entered for a new person stays.
    expect(coCarried($new))->toBe(3)->and(coCarried($late))->toBe(2);
    $this->post('/absences/carry-over', ['year' => 2027, 'people' => [$new->id]])->assertSessionHasErrors('people');
});

it('keeps the vacation of the old year when the company changes its number, and gives the new number to the new year (review M1)', function () {
    coCarry();
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());
    app(Settings::class)->save('absences', ['vacation_days' => 8], $this->manager, only: true);
    expect(coShown($this->emir))->toMatchArray(['carried' => 6, 'carries' => 6]);
    $people = $this->get('/absences/manage?year=2027')->inertiaProps('people');
    expect(collect($people)->firstWhere('id', $this->emir->id))->toMatchArray(['entitled' => 16, 'carried' => 6]);
});

it('says whose number entered by hand a carry-over for everybody would replace (review M2)', function () {
    coCarry();
    $this->put("/absences/people/{$this->emir->id}", ['year' => 2027, 'halves' => 10, 'carried_halves' => 4])->assertSessionHasNoErrors();
    expect(coShown($this->emir))->toMatchArray(['carried' => 4, 'carries' => 6, 'done' => false, 'by_hand' => true]);
    // An offer that is out of date replaces nothing.
    $this->post('/absences/carry-over', ['year' => 2027, 'people' => [$this->emir->id]])->assertSessionHasErrors('people');
    expect(coCarried($this->emir))->toBe(4);
});

it('carries only days that were earned when the earning stops at a limit (review M3)', function () {
    app(Settings::class)->save('absences', ['accrual' => 'monthly', 'accrual_cap' => 2], $this->manager, only: true);
    // 5 days a year, earned up to 2; the 2 days of December in the open request are off, and half a day of December came after.
    expect(coShown($this->manager)['carries'])->toBe(4)->and(coShown($this->emir)['carries'])->toBe(1);
    app(Settings::class)->save('absences', ['accrual_cap' => null], $this->manager, only: true);
    expect(coShown($this->manager)['carries'])->toBe(10);
});

it('says who took more than there was', function () {
    coRequest($this->emir, ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'], 'approved');
    expect(coShown($this->emir))->toMatchArray(['carries' => 0, 'overdrawn' => 4]);
});

it('carries into a year to come only in December before it', function () {
    $this->post('/absences/carry-over', ['year' => 2028])->assertSessionHasErrors('year');
    $this->travelTo('2027-12-20 09:00:00');
    $this->flushSession();
    $this->actingAs($this->manager)->post('/absences/carry-over', ['year' => 2028])->assertSessionHasNoErrors();
    $this->post('/absences/carry-over', ['year' => 2029])->assertSessionHasErrors('year');
});

it('lets nobody carry over days for themself alone while somebody else can', function () {
    coCarry(['people' => [$this->manager->id]]);
    expect(coCarried($this->manager))->toBe(10);
    coUser('admin');
    $this->post('/absences/carry-over', ['year' => 2027, 'people' => [$this->emir->id, strtoupper($this->manager->id)]])->assertSessionHasErrors('people');
    expect(coCarried($this->emir))->toBeNull();
});

it('counts the first day of a person as the company does (review of the carry-over)', function () {
    $this->tenant->update(['timezone' => 'Europe/Berlin']);
    // Half past midnight on 1 January 2027 in Berlin.
    $late = coUser('employee', '2026-12-31 23:30:00');
    expect(coShown($late))->toMatchArray(['known' => false, 'carries' => 0]);
});
