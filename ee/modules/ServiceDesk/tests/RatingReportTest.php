<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\ServiceDesk\Domain\RatingReport;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceRating;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/*
 * S-2005: how satisfied customers are, by month, customer and kind. The numbers are counted by hand. All times are those
 * of Sarajevo; the clocks change on 28 March 2027.
 */
beforeEach(function () {
    $this->travelTo(deskAt('2027-04-10 09:00'));
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->mirza = deskUser('project_lead', 'Mirza Lead');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->other = deskCustomer('Uzorak d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support', $this->mirza, $this->amra);
    [$second] = deskProject($this->other, 'Second', $this->amra);
    deskPlace($this->demo, $this->project->id);
    deskPlace($this->other, $second->id);
    $this->fault = deskKind('Fault');
    $this->like = deskAsk(deskPerson(deskContact($this->demo, 'Lena')), 'Printer', ['request_type_id' => $this->fault->id]);
    $this->likeOther = deskAsk(deskPerson(deskContact($this->other, 'Emir')), 'Screen', ['request_type_id' => $this->fault->id]);
    $this->reads = function ($who, string $query = 'from=2027-03-01&to=2027-03-31'): array {
        app()->forgetScopedInstances();

        return $this->actingAs($who)->get("/service-desk/reports/satisfaction?{$query}")->assertOk()->inertiaProps();
    };
});

/** @param list<int|null> $scores one question each; null for no answer */
function rrRatings(ServiceRequest $like, array $scores, string $at = '2027-03-10 10:00', array $more = []): void
{
    foreach ($scores as $score) {
        $request = $like->replicate(['number', 'sent_key'])->fill(['number' => 5000 + ServiceRequest::query()->count()]);
        $request->save();
        ServiceRating::query()->create(['service_request_id' => $request->id, 'email' => 'x@example.com', 'closed_at' => deskAt($at)->utc(), 'asked_at' => deskAt($at)->addDay()->utc(), 'score' => $score, 'comment' => $score === null ? null : "C{$score}", 'answered_at' => $score === null ? null : now(), ...$more]);
    }
}

it('says 85 % satisfied and 20 of 50 answered, and lists the three others first', function () {
    // 9 times 5 and 8 times 4 are 17 of 20; 30 did not answer.
    rrRatings($this->like, [...array_fill(0, 9, 5), 3, ...array_fill(0, 8, 4), 1, 2, ...array_fill(0, 30, null)]);
    $page = ($this->reads)($this->amra);
    $all = ['satisfied' => 17, 'answers' => 20, 'questions' => 50, 'percent' => 85];
    expect($page['total'])->toBe($all)
        ->and($page['customers'])->toBe([['id' => $this->demo, 'name' => 'Demo d.o.o.', ...$all]])
        ->and($page['kinds'])->toBe([['id' => $this->fault->id, 'name' => 'Fault', ...$all]])
        ->and($page['months'])->toBe([['id' => '2027-03', 'name' => '2027-03', ...$all]])
        ->and(array_column($page['answers'], 'score'))->toBe([1, 2, 3, ...array_fill(0, 8, 4), ...array_fill(0, 9, 5)])->and($page['answers'][0]['comment'])->toBe('C1');
});

it('rounds half up, is never full or empty when it is not, and says nothing of few', function (int $satisfied, int $answers, ?int $percent) {
    expect(RatingReport::percent($satisfied, $answers))->toBe($percent);
})->with([
    'two of two' => [2, 2, null], 'nine' => [9, 9, null], 'ten' => [10, 10, 100], '10 of 11 is 90.9' => [10, 11, 91], '9 of 16 is 56.25' => [9, 16, 56],
    '1 of 8 more: 17 of 40 is 42.5' => [17, 40, 43], '199 of 200 is 99.5' => [199, 200, 99], '1 of 300 is 0.3' => [1, 300, 1], 'none' => [0, 12, 0],
]);

it('counts in the month the request was closed, by the clock of the company, and no question that did not arrive', function () {
    // 23:30 on 31 March is 21:30 in UTC; half past midnight on 1 April is still 31 March in UTC.
    rrRatings($this->like, [5], '2027-03-31 23:30');
    rrRatings($this->like, [4], '2027-04-01 00:30');
    // Asked in March about February.
    rrRatings($this->like, [2], '2027-02-28 23:59');
    $mail = ServiceMail::query()->create(['service_request_id' => $this->like->id, 'kind' => 'rating', 'recipient' => 'x@example.com', 'locale' => 'en', 'status' => 'bounced']);
    rrRatings($this->like, [null], more: ['service_mail_id' => $mail->id]);
    rrRatings($this->like, [null], more: ['asked_at' => null, 'reason' => 'recent']);
    expect(($this->reads)($this->amra)['total'])->toBe(['satisfied' => 1, 'answers' => 1, 'questions' => 1, 'percent' => null])
        ->and(array_column(($this->reads)($this->amra, 'from=2027-02-01&to=2027-04-30')['months'], 'answers', 'id'))->toBe(['2027-02' => 1, '2027-03' => 1, '2027-04' => 1])
        // Without days it is this month.
        ->and(($this->reads)($this->amra, '')['total']['answers'])->toBe(1);
});

it('counts only the last answer, in the month of the closing', function () {
    rrRatings($this->like, [null], '2027-03-31 10:00');
    $rating = ServiceRating::query()->sole();
    foreach ([1, 5] as $score) {
        app(Ratings::class)->answer($rating->refresh(), $score, null, null);
    }
    expect(($this->reads)($this->amra)['total'])->toBe(['satisfied' => 1, 'answers' => 1, 'questions' => 1, 'percent' => null])
        ->and(($this->reads)($this->amra, 'from=2027-04-01&to=2027-04-30')['total']['questions'])->toBe(0);
});

it('shows a project lead only the own customers, and nobody without the right', function () {
    rrRatings($this->like, [5, 2]);
    rrRatings($this->likeOther, [1]);
    expect(($this->reads)($this->amra)['total']['answers'])->toBe(3)->and(array_column(($this->reads)($this->amra, "from=2027-03-01&to=2027-03-31&company_id={$this->other}")['answers'], 'score'))->toBe([1]);
    $page = ($this->reads)($this->mirza);
    expect(array_column($page['customers'], 'name'))->toBe(['Demo d.o.o.'])->and(array_column($page['answers'], 'score'))->toBe([2, 5])
        ->and(($this->reads)($this->mirza, "from=2027-03-01&to=2027-03-31&company_id={$this->other}")['answers'])->toBe([]);
    $tarik = deskUser('service_agent', 'Tarik Service');
    $this->actingAs($tarik)->get('/service-desk/reports/satisfaction')->assertForbidden();
    $this->actingAs($tarik)->get('/service-desk/reports/satisfaction/export')->assertForbidden();
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(ServiceRating::query()->count())->toBe(0));
});

it('has no person on the page, in the file or in the API', function () {
    rrRatings($this->like, [5, 2]);
    $query = '?from=2027-03-01&to=2027-03-31';
    $page = ($this->reads)($this->amra);
    $file = $this->get("/service-desk/reports/satisfaction/export{$query}&format=csv")->assertOk()->getContent();
    expect($file)->toContain('Demo d.o.o.')->not->toContain('Lena')->not->toContain('Mirza')->not->toContain('C2')->and(AuditEntry::query()->where('action', 'servicedesk.exported')->count())->toBe(1);
    Sanctum::actingAs($this->amra->fresh(), ['servicedesk:read']);
    $api = $this->getJson("/api/v1/service-desk/reports/satisfaction{$query}")->assertOk()->json();
    expect($api['answers'])->toBe($page['answers'])->and($api['total'])->toBe($page['total'])
        ->and(array_keys($api['answers'][0]))->toBe(['id', 'number', 'company', 'kind', 'closed_at', 'score', 'comment'])
        ->and(json_encode($api))->not->toContain('Lena')->not->toContain('Mirza')->not->toContain('Printer');
    $this->get("/api/v1/service-desk/reports/satisfaction/export{$query}&format=csv")->assertOk();
    // A right of the program is not enough without that of the person, and a customer has neither.
    foreach ([deskUser('service_agent', 'Tarik Service')->fresh(), User::query()->findOrFail($this->like->requester_id)] as $no) {
        Sanctum::actingAs($no, ['servicedesk:read']);
        expect($this->getJson("/api/v1/service-desk/reports/satisfaction{$query}")->status())->toBeIn([403, 404]);
    }
});

it('says that nobody was asked yet, and leads to the setting who may change it', function () {
    $this->actingAs($this->amra)->get('/service-desk/reports/satisfaction')->assertInertia(fn (AssertableInertia $p) => $p->where('any', false)->where('may.settings', true));
    $this->actingAs($this->mirza)->get('/service-desk/reports/satisfaction')->assertInertia(fn (AssertableInertia $p) => $p->where('any', false)->where('may.settings', false));
});
