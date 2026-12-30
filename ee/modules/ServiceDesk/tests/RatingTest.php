<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AppNotification;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\CustomerWords;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\History;
use Modules\ServiceDesk\Domain\MailStop;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\PersonalRequests;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceRating;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Symfony\Component\Mime\Email;

require_once __DIR__.'/desk.php';

/*
 * S-1906: a contact is asked how satisfied they are, a day after a request was closed. 2 March 2027 is a Tuesday. All
 * times are those of Sarajevo.
 */
beforeEach(function () {
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
    ($this->at)('2027-03-01 09:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    deskRealNotices();
    config(['mail.default' => 'array', 'mail.from.address' => 'desk@our.example']);
    $this->sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e): void {
        $this->sent[] = $e->message;
    });
    $this->tarik = deskUser('service_agent', 'Tarik Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project] = deskProject($this->demo, 'Support', $this->tarik, $this->amra);
    deskPlace($this->demo, $this->project->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->on = fn (array $kinds = []) => app(Desk::class)->save(['ratings_since' => now(), 'rating_kinds' => $kinds ?: null], $this->amra);
    $this->move = function (ServiceRequest $request, string $to): void {
        $this->actingAs($this->tarik)->post("/tasks/{$request->issue_id}/move", ['status' => $to])->assertSessionHasNoErrors();
        app()->forgetScopedInstances();
    };
    /** Asked, taken by Tarik and closed at this time. */
    $this->closed = function (string $at, string $subject = 'Printer in the hall', $by = null, array $more = []): ServiceRequest {
        ($this->at)($at);
        $request = deskAsk($by ?? $this->lena, $subject, $more);
        $this->actingAs($this->tarik)->post("/service-desk/requests/{$request->id}/take");
        ($this->move)($request, 'doing');
        ($this->move)($request, 'done');

        return $request->refresh();
    };
    $this->scan = function (string $at): void {
        ($this->at)($at);
        $this->artisan('projektrack:servicedesk:ratings')->assertSuccessful();
        app()->forgetScopedInstances();
    };
    $this->asked = fn (): array => array_values(array_filter($this->sent, fn (Email $m): bool => str_contains((string) $m->getHtmlBody(), '/service-desk/ratings/')));
    $this->link = fn (?ServiceRating $rating = null): string => '/service-desk/ratings/'.($rating ??= ServiceRating::query()->whereNotNull('asked_at')->latest('id')->firstOrFail())->id.'/'.Ratings::key($rating);
});

it('asks a day after the closing, counts only the pressed button, and shows the answer at the request', function () {
    ($this->on)();
    $request = ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 09:59');
    expect(($this->asked)())->toBe([]);
    ($this->scan)('2027-03-03 10:00');
    ($this->scan)('2027-03-03 10:15');
    expect(($this->asked)())->toHaveCount(1)->and(($this->asked)()[0]->getTo()[0]->getAddress())->toBe('lena@example.com')->and((string) $this->asked->call($this)[0]->getHtmlBody())->toContain(($this->link)());

    auth()->logout();
    // The scanner of the customer opens it, again and again.
    foreach ([1, 2, 3] as $i) {
        $this->get(($this->link)())->assertOk()->assertHeader('X-Robots-Tag');
    }
    expect(ServiceRating::query()->sole()->score)->toBeNull();

    $this->post(($this->link)(), ['score' => 4, 'comment' => 'Fast Q4711r'])->assertRedirect(($this->link)());
    $page = $this->get(($this->link)())->assertInertia(fn (AssertableInertia $p) => $p->where('rating.state', 'thanks')->where('rating.number', $request->label())->where('rating.subject', 'Printer in the hall')
        // Each score has its own words: a shifted list would store 4 for "5 of 5".
        ->where('words.score1', fn (string $w): bool => str_starts_with($w, '1 '))->where('words.score5', fn (string $w): bool => str_starts_with($w, '5 ')));
    $page->assertDontSee('Q4711r')->assertDontSee('It hums and stops')->assertDontSee('Tarik');
    $this->actingAs($this->tarik)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('request.ratings', 1)->where('request.ratings.0.score', 4)->where('request.ratings.0.comment', 'Fast Q4711r')->where('request.ratings.0.answered_at', deskAt('2027-03-03 10:15')->toIso8601String()));
    expect(AppNotification::query()->where('user_id', $this->tarik->id)->get()->filter(fn (AppNotification $n): bool => $n->data['message'] === 'servicedesk:notice.rated'))->toHaveCount(1)
        ->and(collect(app(History::class)->of($request))->firstWhere('kind', 'rated')['data'])->toEqual(['score' => 4]);
});

it('takes another answer for 14 days, and only 1 to 5', function () {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    auth()->logout();
    foreach ([0, 6, '4.5', null] as $score) {
        $this->post(($this->link)(), ['score' => $score])->assertSessionHasErrors('score');
    }
    $this->post(($this->link)(), ['score' => 2, 'comment' => 'Slow']);
    ($this->at)('2027-03-17 09:59');
    $this->post(($this->link)(), ['score' => 5])->assertSessionHasNoErrors();
    expect(ServiceRating::query()->sole()->only(['score', 'comment']))->toBe(['score' => 5, 'comment' => null]);
    ($this->at)('2027-03-17 10:00');
    $this->get(($this->link)())->assertInertia(fn (AssertableInertia $p) => $p->where('rating.state', 'over'));
    $this->post(($this->link)(), ['score' => 1]);
    expect(ServiceRating::query()->sole()->score)->toBe(5);
});

it('takes ten changes an hour, then none and tells nobody', function () {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    auth()->logout();
    $told = fn (): int => AppNotification::query()->where('user_id', $this->tarik->id)->get()->filter(fn (AppNotification $n): bool => $n->data['message'] === 'servicedesk:notice.rated')->count();
    foreach (range(1, 10) as $i) {
        $this->post(($this->link)(), ['score' => 1 + $i % 2])->assertRedirect();
    }
    $before = $told();
    $this->post(($this->link)(), ['score' => 5]);
    $this->get(($this->link)())->assertInertia(fn (AssertableInertia $p) => $p->where('rating.state', 'many')->where('words.many', __('servicedesk:portal.rating.many', [], 'en')));
    expect(ServiceRating::query()->sole()->score)->toBe(1)->and($told())->toBe($before);
    $this->actingAs($this->lena)->post('/portal/requests/1001/rating', ['score' => 5])->assertSessionHasErrors('score');
    $this->travel(61)->minutes();
    $this->post('/portal/requests/1001/rating', ['score' => 5])->assertSessionHasNoErrors();
    expect(ServiceRating::query()->sole()->score)->toBe(5);
});

it('asks again soon when the first question did not arrive', function (string $status, int $asked) {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    ServiceRating::query()->sole()->update(['user_id' => null]);
    ServiceMail::query()->where('kind', 'rating')->sole()->update(['status' => $status]);
    ($this->closed)('2027-03-05 10:00', 'Screen');
    ($this->scan)('2027-03-06 10:00');
    expect(ServiceRating::query()->whereNotNull('asked_at')->count())->toBe($asked);
})->with(['failed' => ['failed', 2], 'bounced' => ['bounced', 2], 'sent' => ['sent', 1]]);

it('asks nothing about a request that was opened again, and a day after it closed the next time', function () {
    ($this->on)();
    $request = ($this->closed)('2027-03-02 10:00');
    ($this->at)('2027-03-03 09:00');
    ($this->move)($request, 'doing');
    ($this->scan)('2027-03-03 10:00');
    expect(ServiceRating::query()->exists())->toBeFalse();
    ($this->at)('2027-03-04 12:00');
    ($this->move)($request, 'done');
    ($this->scan)('2027-03-05 11:59');
    expect(ServiceRating::query()->exists())->toBeFalse();
    ($this->scan)('2027-03-05 12:00');
    expect(($this->asked)())->toHaveCount(1);
});

it('asks one person once in 30 days, and the request says why it did not', function () {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    $second = ($this->closed)('2027-03-20 10:00', 'Screen');
    ($this->scan)('2027-03-21 10:00');
    $this->actingAs($this->tarik)->get("/service-desk/requests/{$second->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.ratings.0.state', 'recent')->where('request.ratings.0.score', null));
    ($this->closed)('2027-03-31 10:00', 'Mouse');
    ($this->scan)('2027-04-01 23:55');
    expect(($this->asked)())->toHaveCount(1);
    ($this->closed)('2027-04-01 23:56', 'Lamp');
    ($this->scan)('2027-04-02 23:56');
    expect(($this->asked)())->toHaveCount(2);
});

it('lets only the person who was asked rate in the portal, and gives nothing for a changed link', function () {
    ($this->on)();
    $emir = deskPerson(deskContact($this->demo, 'Emir'), seesAll: true);
    $request = ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    $this->actingAs($emir)->get("/portal/requests/{$request->number}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('request.rating', null));
    $this->post("/portal/requests/{$request->number}/rating", ['score' => 1])->assertNotFound();
    $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.rating.score', null));
    $this->post("/portal/requests/{$request->number}/rating", ['score' => 3, 'comment' => 'So so'])->assertSessionHasNoErrors();
    $this->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.rating.score', 3)->where('request.rating.comment', 'So so'));
    $this->actingAs($emir)->get("/portal/requests/{$request->number}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.rating', null));

    auth()->logout();
    $link = ($this->link)();
    $changed = substr($link, 0, -1).($link[-1] === '0' ? '1' : '0');
    $this->get($changed)->assertNotFound();
    $this->post($changed, ['score' => 1])->assertNotFound();
    $this->post("{$changed}/stop")->assertNotFound();
    // Another company does not know it either.
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => expect(ServiceRating::query()->exists())->toBeFalse());
    // The access of Lena ended: her link ends as well.
    $this->actingAs($this->amra)->delete("/service-desk/customers/{$this->demo}/accounts/".deskTie($this->lena)->id)->assertSessionHasNoErrors();
    auth()->logout();
    $this->get($link)->assertNotFound();
    expect(ServiceRating::query()->sole()->score)->toBe(3);
});

it('asks nobody while it is off, and only for what was closed since and for the kinds that were chosen', function () {
    $fault = deskKind('Fault');
    $order = deskKind('Order');
    $early = ($this->closed)('2027-03-02 10:00', 'Early', more: ['request_type_id' => $fault->id]);
    ($this->scan)('2027-03-03 10:00');
    expect(ServiceRating::query()->exists())->toBeFalse()->and(($this->asked)())->toBe([]);
    $this->actingAs($this->tarik)->get("/service-desk/requests/{$early->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.ratings', []));

    $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => 'team', 'welcome' => [], 'two_factor' => false, 'ratings' => true, 'rating_kinds' => [$fault->id]])->assertSessionHasNoErrors()->assertRedirect('/service-desk/settings');
    $this->get('/service-desk/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('settings.ratings', true)->where('settings.rating_kinds', [$fault->id]));
    ($this->closed)('2027-03-03 11:00', 'Order', more: ['request_type_id' => $order->id]);
    $late = ($this->closed)('2027-03-03 11:00', 'Late', more: ['request_type_id' => $fault->id]);
    ($this->scan)('2027-03-04 11:00');
    expect(ServiceRating::query()->sole()->service_request_id)->toBe($late->id);
});

it('asks nobody about a sample, or without a contact, and says so', function () {
    ($this->on)();
    $sample = ($this->closed)('2027-03-02 10:00', 'Sample');
    DB::table('sample_records')->insert(['tenant_id' => app(TenantContext::class)->id(), 'kind' => 'service_requests', 'record_id' => $sample->id, ...(DB::getSchemaBuilder()->hasColumn('sample_records', 'id') ? ['id' => strtolower((string) str()->ulid())] : [])]);
    $nobody = ($this->closed)('2027-03-02 10:00', 'Nobody');
    ServiceRequest::query()->whereKey($nobody->id)->update(['contact_id' => null, 'requester_id' => null]);
    ($this->scan)('2027-03-03 10:00');
    expect(ServiceRating::query()->sole()->only(['service_request_id', 'reason', 'asked_at']))->toBe(['service_request_id' => $nobody->id, 'reason' => 'nobody', 'asked_at' => null])->and(($this->asked)())->toBe([]);
});

it('stops only the questions when asked to, also after the person changes their mails', function () {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    auth()->logout();
    $this->post(($this->link)().'/stop')->assertRedirect(($this->link)());
    $this->get(($this->link)())->assertInertia(fn (AssertableInertia $p) => $p->where('rating.state', 'stopped'));
    $this->actingAs($this->lena)->put('/portal/settings', ['name' => 'Lena', 'locale' => 'en', 'mails' => ['receipt', 'answer', 'solved']]);
    expect(MailStop::query()->sole()->kind)->toBe('rating')->and(MailStops::wanted('lena@example.com'))->toBe(MailStops::KINDS);
    $before = count($this->sent);
    $request = ($this->closed)('2027-04-10 10:00', 'Later');
    expect(count($this->sent))->toBeGreaterThan($before);
    ($this->scan)('2027-04-11 10:00');
    expect(($this->asked)())->toHaveCount(1)->and(ServiceRating::query()->where('service_request_id', $request->id)->sole()->reason)->toBe('unwanted');
});

it('hands out and erases what somebody rated, and the number stays', function () {
    ($this->on)();
    ($this->closed)('2027-03-02 10:00');
    ($this->scan)('2027-03-03 10:00');
    auth()->logout();
    $this->post($link = ($this->link)(), ['score' => 2, 'comment' => 'Q4711s from Lena']);
    $words = app(CustomerWords::class);
    $given = ['request' => 'R-1001', 'score' => 2, 'comment' => 'Q4711s from Lena'];
    // Once, under the account; also after the account has another address, and then still for the old one.
    $file = app(PersonalRequests::class)->export($this->lena);
    expect($file['ratings'])->toHaveCount(1)->and($file['ratings'][0])->toMatchArray($given)->and($file['ratings_by_mail'])->toBe([]);
    $this->lena->forceFill(['email' => 'lena.new@example.com'])->save();
    expect(app(PersonalRequests::class)->export($this->lena->refresh())['ratings'][0] ?? [])->toMatchArray($given)
        ->and($words->mailsTo('LENA@example.com')['ratings_by_mail'][0])->toMatchArray($given);
    DB::transaction(fn () => $words->forget($this->lena));
    expect(ServiceRating::query()->sole()->only(['score', 'comment', 'email', 'user_id', 'contact_id']))->toBe(['score' => 2, 'comment' => null, 'email' => '', 'user_id' => null, 'contact_id' => null]);
    $this->get($link)->assertNotFound();
});
