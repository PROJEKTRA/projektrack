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

function coUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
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
        ->and(AuditEntry::query()->where('action', 'absences.allowance.carried')->where('subject_id', $this->emir->id)->sole()->contextData())->toEqual(['year' => 2027, 'carried_halves' => 6, 'was' => 0, 'waiting_halves' => 4]);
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
    expect($row('data', $this->getJson('/api/v1/absences/carry-over?year=2027')))->toEqual(['id' => $this->emir->id, 'name' => $this->emir->name, 'carried' => 0, 'carries' => 6, 'waiting' => 4, 'done' => false])
        ->and(coCarried($this->emir))->toBeNull();
    $answer = $this->postJson('/api/v1/absences/carry-over', ['year' => 2027]);
    expect($row('data', $answer))->toMatchArray(['carried' => 6])->and($answer->json('waiting'))->toBe([['id' => $this->emir->id, 'name' => $this->emir->name, 'halves' => 4]]);
    $this->getJson('/api/v1/absences/carry-over?year=1999')->assertUnprocessable();
});

it('shows the carry-over only to who manages leave', function () {
    $this->actingAs($this->emir)->get('/absences/manage')->assertForbidden();
    $this->actingAs($this->emir)->post('/absences/carry-over', ['year' => 2027])->assertForbidden();
});
