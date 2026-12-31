<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Branding\Brand;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Notification;
use Modules\Automation\Domain\Run;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRating;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\StaffNotice;
use Modules\Work\Domain\Issue;

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

// S-1998: requests stay readable when the license ends, and nothing is lost while the module is off.
beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$project, $package] = deskProject($this->demo, 'Support Demo', $this->amra, $this->selma);
    deskPlace($this->demo, $project->id, $package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $keys = config('license-keys.keys');
    $this->license = function (bool $there) use ($keys): void {
        config(['license-keys.keys' => $there ? $keys : []]);
        app()->forgetScopedInstances();
    };
    $this->old = fn (): int => Notification::sent($this->selma, StaffNotice::class, fn (StaffNotice $n): bool => str_starts_with($n->message(), 'servicedesk:notice.target_'))->count();
});

it('lets staff and contacts read after the license has ended, and says why nothing new can be sent', function () {
    $request = deskAsk($this->lena);
    app(Brand::class)->save(['help_address' => 'support@demo.example'], $this->amra);
    ($this->license)(false);
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('request.closed', true)->where('request.may.reply', false)->where('request.may.take', false)->where('request.time.book', false)->has('request.messages', 1));
    $this->get('/service-desk')->assertInertia(fn ($page) => $page->where('closed', true)->where('may.take', false)->where('requests.total', 1));
    $this->get('/service-desk/requests/new')->assertRedirect('/service-desk');
    $this->post("/service-desk/requests/{$request->id}/messages", ['body' => 'Text'])->assertForbidden();

    $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('closed', true)->has('request.messages', 1)->where('request.can', ['solved' => false, 'again' => false, 'new' => false])->where('help', 'support@demo.example'));
    $this->get('/portal/new')->assertInertia(fn ($page) => $page->where('closed', true)->where('kinds', []));
    $this->post('/portal/requests', ['subject' => 'New', 'body' => 'Text'])->assertForbidden();
    $this->post("/portal/requests/{$request->number}/messages", ['body' => 'Text'])->assertForbidden();
    foreach (['en', 'bs', 'de', 'fr', 'es', 'ar', 'fa'] as $locale) {
        expect(mb_strtolower(__('servicedesk:portal.closed', [], $locale)))->not->toMatch('/licen|lizenz|رخص|مجوز/u');
    }
    // Work goes on without mails to the customer.
    $sent = ServiceMail::query()->count();
    $this->actingAs($this->amra)->post("/tasks/{$request->issue_id}/move", ['status' => 'doing']);
    $this->post("/tasks/{$request->issue_id}/move", ['status' => 'done'])->assertSessionHasNoErrors();
    expect($request->refresh()->public_status)->toBe('solved')->and(ServiceMail::query()->count())->toBe($sent);
    ($this->license)(true);
    $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertInertia(fn ($page) => $page->where('closed', false)->where('request.can.again', true));
});

it('takes access and texts back without a license, and gives no more (F-2)', function () {
    $request = deskAsk($this->lena);
    deskReply($this->amra, $request, 'Sent by mistake')->assertSessionHasNoErrors();
    $tie = PortalAccount::query()->sole();
    $tie->update(['sees_all' => true]);
    $mia = deskContact($this->demo, 'Mia');
    $mail = ServiceMail::query()->firstOrFail();
    $account = "/service-desk/customers/{$this->demo}/accounts/{$tie->id}";
    ($this->license)(false);

    $this->actingAs($this->amra)->get("/crm/companies/{$this->demo}")->assertInertia(fn ($page) => $page->where('panel.may', ['invite' => false, 'close' => true, 'place' => false]));
    $this->get("/service-desk/requests/{$request->id}")->assertInertia(fn ($page) => $page->where('request.may.remove', true)->where('request.may.reply', false));
    $this->post("/service-desk/customers/{$this->demo}/contacts/{$mia->id}")->assertForbidden();
    $this->patch($account, ['sees_all' => false])->assertSessionHasNoErrors()->assertRedirect();
    $this->patch($account, ['sees_all' => true])->assertForbidden();
    expect($tie->refresh()->sees_all)->toBeFalse();

    $text = ServiceMessage::query()->where('side', 'staff')->sole();
    $this->delete("/service-desk/requests/{$request->id}/messages/{$text->id}")->assertSessionHasNoErrors()->assertRedirect();
    expect($text->refresh()->body)->toBeNull();
    $this->post("/service-desk/requests/{$request->id}/messages", ['body' => 'Text'])->assertForbidden();
    $this->flushSession()->post("/service-desk/mails/{$mail->id}/".MailStops::key($mail), ['what' => 'all'])->assertRedirect();
    expect(MailStops::silent('lena@example.com', $request->id))->toBeTrue();

    // The same by the API.
    app()->forgetScopedInstances();
    $tie->update(['sees_all' => true]);
    $secret = app(ApiTokens::class)->create($this->amra, 'Script', ['servicedesk:write'], 30)['secret'];
    auth()->forgetGuards();
    $with = ['Authorization' => "Bearer {$secret}"];
    $this->patchJson("/api/v1{$account}", ['sees_all' => false], $with)->assertOk();
    $this->patchJson("/api/v1{$account}", ['sees_all' => true], $with)->assertForbidden();
    $this->deleteJson("/api/v1/service-desk/requests/{$request->id}/messages/{$text->id}", [], $with)->assertOk();
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/messages", ['body' => 'Text'], $with)->assertForbidden();
    auth()->forgetGuards();

    $this->actingAs($this->amra)->delete($account, ['contact_id' => $mia->id])->assertForbidden();
    $this->delete($account)->assertSessionHasNoErrors()->assertRedirect();
    expect($tie->refresh()->closed_at)->not->toBeNull();
    app()->forgetScopedInstances();
    $this->flushSession()->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertNotFound();
});

it('lets no rule write or close without a license, asks nobody, and stops questions all the same', function () {
    app(TenantModules::class)->enable('automation');
    deskHours();
    app(Desk::class)->save(['ratings_since' => now()], $this->amra);
    $rule = deskRule($this->amra, 'servicedesk.waiting', [['do' => 'servicedesk.wait', 'settings' => ['days' => '1']], ['do' => 'servicedesk.remind', 'settings' => ['text_bs' => 'Molimo odgovor.', 'text_en' => 'Please answer.']]]);
    $request = deskAsk($this->lena);
    deskReply($this->amra, $request, 'Which model?', true)->assertSessionHasNoErrors();
    $rating = ServiceRating::query()->create(['service_request_id' => $request->id, 'email' => 'lena@example.com', 'user_id' => $this->lena->id, 'closed_at' => now(), 'asked_at' => now()]);
    $link = "/service-desk/ratings/{$rating->id}/".Ratings::key($rating);
    ($this->license)(false);
    $this->travel(3)->days();
    $this->artisan('projektrack:automation:due')->assertSuccessful();
    $run = Run::query()->where('automation_rule_id', $rule->id)->sole();
    expect(ServiceMessage::query()->whereNotNull('rule')->exists())->toBeFalse()->and($run->status)->toBe('failed')->and(json_encode($run->log))->toContain('license');
    app()->forgetScopedInstances();
    $this->flushSession()->get($link)->assertInertia(fn ($page) => $page->where('rating.state', 'over'));
    $this->post($link, ['score' => 5])->assertForbidden();
    $this->post("{$link}/stop")->assertRedirect();
    expect(MailStops::declined('lena@example.com', Ratings::KIND))->toBeTrue();
});

it('leaves mails in the mailbox while the license has ended, and reads them later with the time they arrived', function () {
    mbBox();
    ($this->license)(false);
    mbServer('');
    $command = fn () => $this->artisan('projektrack:service-desk:mails', ['--tenant' => $this->amra->tenant->slug])->assertSuccessful();
    $command();
    expect(ServiceMailbox::query()->sole()->last_uid)->toBe(4)->and(InboundMail::query()->exists())->toBeFalse();
    $this->travel(6)->days();
    ($this->license)(true);
    mbServer(mbTalk(array_combine(range(5, 9), array_map(fn (int $n): array => [mbMail("Text {$n}"), "1{$n}-Feb-2027 10:00:00 +0000"], range(5, 9)))));
    $command();
    expect(ServiceRequest::query()->orderBy('number')->get()->map(fn (ServiceRequest $r): string => $r->arrived_at->format('Y-m-d H:i'))->all())->toBe(['2027-02-15 10:00', '2027-02-16 10:00', '2027-02-17 10:00', '2027-02-18 10:00', '2027-02-19 10:00']);
});

it('shows a target that ended meanwhile as missed, and sends no notice for each old one', function (string $how) {
    deskTargets(deskHours());
    $kind = deskKind('Fault');
    $request = deskAsk($this->lena, more: ['request_type_id' => $kind->id]);
    $this->actingAs($this->selma)->post("/service-desk/requests/{$request->id}/take")->assertSessionHasNoErrors();
    $scan = fn () => $this->artisan('projektrack:servicedesk:clocks')->assertSuccessful();
    $how === 'license' ? ($this->license)(false) : app(TenantModules::class)->disable('servicedesk', $this->amra);
    $this->travel(5)->days();
    $scan();
    $how === 'license' ? ($this->license)(true) : app(TenantModules::class)->enable('servicedesk', $this->amra);
    app()->forgetScopedInstances();
    $scan();
    expect(ServiceClock::query()->where('service_request_id', $request->id)->where('kind', 'reply')->sole()->missed_at?->format('Y-m-d H:i'))->toBe('2027-02-15 10:00')
        // Switched on again, one summary says that there is something to look at.
        ->and(($this->old)())->toBe($how === 'license' ? 0 : 1)
        ->and(Notification::sent($this->selma, StaffNotice::class, fn (StaffNotice $n): bool => $n->message() === 'servicedesk:notice.target_many')->count())->toBe($how === 'license' ? 0 : 1);
})->with(['license', 'module']);

it('says what it concerns before the module is switched off, keeps contacts out, and brings everything back', function () {
    $request = deskAsk($this->lena);
    deskAsk($this->lena, 'Second');
    $this->boss = fn () => $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    ($this->boss)()->get('/admin/modules')->assertInertia(fn ($page) => $page->where('modules', fn ($all): bool => collect($all)->firstWhere('key', 'servicedesk')['leaving'] === [__('servicedesk:leaving', ['requests' => 2, 'accounts' => 1])]));
    ($this->boss)()->post('/admin/modules/servicedesk/disable')->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get('/portal')->assertNotFound();
    $this->get("/portal/requests/{$request->number}")->assertNotFound();
    $this->actingAs($this->selma)->get("/tasks/{$request->issue_id}")->assertOk();
    // The data of a person is complete all the same, and goes (PRD-PRV-01).
    $data = ($this->boss)()->post('/admin/outside-people/data', ['email' => 'lena@example.com'])->assertOk()->getContent();
    expect(strlen((string) $data))->toBeGreaterThan(100);
    ($this->boss)()->post('/admin/modules/servicedesk/enable')->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn ($page) => $page->has('requests', 2));

    ($this->boss)()->post('/admin/modules/servicedesk/disable')->assertSessionHasNoErrors();
    ($this->boss)()->post('/admin/outside-people/remove', ['email' => 'lena@example.com'])->assertSessionHasNoErrors();
    expect(ServiceMessage::query()->whereNotNull('body')->exists())->toBeFalse()->and(Issue::query()->count())->toBe(2);
});
