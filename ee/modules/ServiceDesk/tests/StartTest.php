<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Dashboard\Dashboard;
use App\Models\AppNotification;
use App\Samples\Samples;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceClock;
use Modules\ServiceDesk\Domain\ServiceMail;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/* S-1988: a service desk is started in five steps, with a sample to look at and help for customers. */

beforeEach(function () {
    $this->withoutVite();
    deskOn();
    $this->amra = deskUser('admin', 'Amra');
    $this->start = fn (): ?array => $this->actingAs($this->amra)->get('/service-desk')->assertOk()->inertiaProps('start');
    $this->open = fn (): array => array_column(array_filter(($this->start)()['steps'], fn (array $s): bool => ! $s['done'] && ! $s['skipped']), 'key');
});

it('leads in five steps to the right pages, and knows what is done', function () {
    $steps = ($this->start)()['steps'];
    expect(array_column($steps, 'href', 'key'))->toBe([
        'project' => '/crm/companies', 'kinds' => '/service-desk/settings/kinds', 'mailbox' => '/service-desk/settings/mailboxes', 'targets' => '/service-desk/settings/targets', 'contact' => '/crm/companies',
    ])->and(array_filter(array_column($steps, 'done')))->toBe([])
        // They are steps of this page, not of the start page.
        ->and(array_filter(app(Dashboard::class)->steps(), fn (array $s): bool => str_starts_with($s['label'], 'servicedesk:')))->toBe([]);

    $company = deskCustomer('Uzorak d.o.o.');
    [$project] = deskProject($company, 'Requests');
    deskPlace($company, $project->id);
    deskKind('Problem');
    deskTargets(deskHours());
    deskPerson(deskContact($company, 'Lena'));
    expect(($this->open)())->toBe(['mailbox']);
});

it('skips a step for the company and opens it again, and says both in the log', function () {
    $this->actingAs($this->amra)->put('/service-desk/start/steps/mailbox', ['skipped' => true])->assertRedirect();
    expect(($this->open)())->toBe(['project', 'kinds', 'targets', 'contact']);
    $this->put('/service-desk/start/steps/mailbox', ['skipped' => false])->assertRedirect();
    expect(($this->open)())->toContain('mailbox');
    $this->put('/service-desk/start/steps/nothing', ['skipped' => true])->assertNotFound();
    $this->assertDatabaseHas('audit_log', ['action' => 'settings.changed', 'actor_id' => $this->amra->id]);
});

it('adds four marked requests of three kinds under one customer, tells nobody and stands in no figure', function () {
    Mail::fake();
    Queue::fake();
    $this->actingAs($this->amra)->post('/service-desk/start/sample')->assertSessionHasNoErrors()->assertRedirect('/service-desk?queue=open');

    expect([ServiceRequest::query()->count(), RequestType::query()->count(), Company::query()->count()])->toBe([4, 3, 1])
        ->and(Samples::without(ServiceRequest::query())->count())->toBe(0)->and(Samples::without(Company::query())->count())->toBe(0)
        ->and(ServiceMail::query()->count())->toBe(0)->and(ServiceClock::query()->count())->toBe(0)->and(AppNotification::query()->count())->toBe(0)
        // No customer finds a kind of the sample in the portal.
        ->and(RequestType::query()->where('active', true)->count())->toBe(0);
    Mail::assertNothingOutgoing();
    Queue::assertNothingPushed();
    $rows = fn (string $queue): array => $this->get("/service-desk?queue={$queue}")->assertOk()->inertiaProps('requests.rows');
    expect([...$rows('open'), ...$rows('solved')])->toHaveCount(4)->each(fn ($row) => $row->sample->toBeTrue());

    // It is no step of the company, and there is one sample at a time.
    expect(($this->start)()['sample'])->toBe('there')->and(($this->open)())->toContain('kinds', 'contact');
    $this->post('/service-desk/start/sample')->assertSessionHasErrors('sample');
    // An answer goes to nobody.
    $request = ServiceRequest::query()->where('public_status', 'received')->firstOrFail();
    deskReply($this->amra, $request, 'We are on it.')->assertSessionHasNoErrors();
    expect(ServiceMail::query()->count())->toBe(0);
});

it('takes the sample away and leaves what somebody wrote or uses', function () {
    $selma = deskUser('service_agent', 'Selma');
    $this->actingAs($this->amra)->post('/service-desk/start/sample');
    $kind = RequestType::query()->orderBy('sort_order')->firstOrFail();
    $kind->update(['active' => true]);
    $company = Company::query()->sole();
    $this->actingAs($selma)->post('/service-desk/requests', ['company_id' => $company->id, 'contact_id' => null, 'requester_name' => 'Lena', 'request_type_id' => $kind->id, 'subject' => 'My own', 'body' => 'Written by me.', 'channel' => 'phone', 'called_at' => now()->subHour()->setTimezone('Europe/Sarajevo')->format('Y-m-d\TH:i'), 'receipt' => false, 'key' => null])->assertSessionHasNoErrors();

    $this->actingAs($this->amra)->delete('/service-desk/start/sample')->assertRedirect();
    // The kind she used and the customer it is about stay, as the company's own.
    expect(ServiceRequest::query()->pluck('subject')->all())->toBe(['My own'])
        ->and(RequestType::query()->pluck('id')->all())->toBe([$kind->id])->and(Company::query()->pluck('id')->all())->toBe([$company->id])
        ->and(($this->start)()['sample'])->toBe('offered')->and(Samples::without(Company::query())->count())->toBe(1);

    // Without anything of her own, all of it goes.
    ServiceRequest::query()->toBase()->delete();
    $kind->delete();
    $company->contacts()->delete();
    $company->delete();
    $this->post('/service-desk/start/sample');
    $this->delete('/service-desk/start/sample')->assertRedirect();
    expect([ServiceRequest::query()->count(), RequestType::query()->count(), Company::query()->count()])->toBe([0, 0, 0]);
});

it('shows no steps and gives no sample to who may not set up the service desk', function () {
    $selma = deskUser('service_agent', 'Selma');
    expect($this->actingAs($selma)->get('/service-desk')->assertOk()->inertiaProps('start'))->toBeNull();
    $this->post('/service-desk/start/sample')->assertForbidden();
    $this->delete('/service-desk/start/sample')->assertForbidden();
    $this->put('/service-desk/start/steps/mailbox', ['skipped' => true])->assertForbidden();
    // The sample makes a customer and kinds: nobody gets more by it than they may do otherwise.
    $damir = deskOnly('Damir', 'servicedesk.view_queues', 'servicedesk.portal.manage');
    $start = $this->actingAs($damir)->get('/service-desk')->assertOk()->inertiaProps('start');
    expect($start['sample'])->toBe('no')->and($start['steps'])->toBe([]);
    $this->post('/service-desk/start/sample')->assertForbidden();
});

it('explains the portal to a customer, and nothing of how staff work', function () {
    $company = deskCustomer('Uzorak d.o.o.');
    $lena = deskPerson(deskContact($company, 'Lena'));
    $this->actingAs($lena)->get('/portal/help')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::portal/Help', false));
    foreach (['en', 'bs', 'de', 'fr', 'es', 'ar', 'fa'] as $locale) {
        $texts = array_filter(json_decode((string) file_get_contents(__DIR__."/../lang/{$locale}/servicedesk.json"), true), fn (string $key): bool => str_starts_with($key, 'portal.help.'), ARRAY_FILTER_USE_KEY);
        expect(count($texts))->toBeGreaterThan(10);
    }
});

it('offers the steps and the sample by the API as well', function () {
    Sanctum::actingAs($this->amra, ['servicedesk:read', 'servicedesk:write', 'crm:write']);
    $this->getJson('/api/v1/service-desk/start')->assertOk()->assertJsonPath('sample', 'offered')->assertJsonCount(5, 'steps');
    $this->putJson('/api/v1/service-desk/start/steps/mailbox', ['skipped' => true])->assertOk()->assertJsonPath('steps.2.skipped', true);
    $this->postJson('/api/v1/service-desk/start/sample')->assertCreated()->assertJsonPath('sample', 'there');
    $this->deleteJson('/api/v1/service-desk/start/sample')->assertOk()->assertJsonPath('sample', 'offered')->assertJsonPath('kept', []);
});
