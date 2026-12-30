<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Automation\Happened;
use App\Integrations\Webhook;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\ServiceEvent;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\Issues;

require_once __DIR__.'/desk.php';

/* Requests from programs, and what other systems are told of requests (S-1991). */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support Demo', $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->contact = deskContact($this->demo, 'Lena');
    $this->token = function (User $user, array $scopes = ['servicedesk:read', 'servicedesk:write']): array {
        app()->forgetScopedInstances();
        $secret = app(ApiTokens::class)->create($user, 'Monitoring', $scopes, 30)['secret'];
        auth()->forgetGuards();

        return ['Authorization' => "Bearer {$secret}"];
    };
    $this->hook = function (): Webhook {
        $this->app->instance(PublicAddress::class, new class extends PublicAddress
        {
            protected function addresses(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        Http::preventStrayRequests();
        Http::fake(['hook.example.com/*' => Http::response('', 204)]);
        $webhooks = app(Webhooks::class);
        $events = array_values(array_filter(array_column($webhooks->events(), 'value'), fn (string $e): bool => str_starts_with($e, 'servicedesk.')));
        expect($events)->toBe(['servicedesk.arrived', 'servicedesk.replied', 'servicedesk.solved', 'servicedesk.target_missed']);

        return $webhooks->create('Hub', 'https://hook.example.com/in', $events, $this->amra)['webhook'];
    };
    $this->told = fn (): array => Http::recorded()->map(fn (array $pair): array => json_decode($pair[0]->body(), true))->values()->all();
});

it('takes a request from a program with customer, kind, subject and text, once for the same key', function () {
    $kind = deskKind('Fault', [deskQuestion('text', 'Which device?', true)]);
    $with = ($this->token)($this->amra);
    $question = $this->getJson('/api/v1/service-desk/kinds', $with)->assertOk()->assertJsonPath('data.0.id', $kind->id)->json('data.0.questions.0.id');
    $given = ['request_type_id' => $kind->id, 'company_id' => $this->demo, 'subject' => 'Server down', 'body' => 'No answer since 08:55.', 'key' => 'alarm-77'];

    $this->postJson('/api/v1/service-desk/requests', $given, $with)->assertUnprocessable()->assertJsonValidationErrors("answers.{$question}");
    expect(ServiceRequest::query()->count())->toBe(0);

    $first = $this->postJson('/api/v1/service-desk/requests', [...$given, 'answers' => [$question => 'srv-01']], $with)->assertCreated()->json();
    $request = ServiceRequest::query()->sole();
    expect($first)->toBe(['id' => $request->id, 'number' => $request->label()])
        ->and($request->only(['channel', 'requester_name', 'contact_id', 'entered_by', 'project_id']))->toBe(['channel' => 'api', 'requester_name' => __('servicedesk:by_program', [], app(TenantContext::class)->current()->default_locale), 'contact_id' => null, 'entered_by' => $this->amra->id, 'project_id' => $this->project->id])
        ->and($request->answers[0]['value'])->toBe('srv-01');
    $this->travel(23)->hours();
    expect($this->postJson('/api/v1/service-desk/requests', [...$given, 'answers' => [$question => 'srv-01']], $with)->assertSuccessful()->json())->toBe($first)
        ->and(ServiceRequest::query()->count())->toBe(1);
    $this->getJson('/api/v1/service-desk/requests?channel=api', $with)->assertOk()->assertJsonPath('data.0.channel', 'api');
});

it('takes the file a kind asks for, and keeps nothing without it', function () {
    Storage::fake('local');
    $kind = deskKind('Fault', [deskQuestion('file', 'The log', true)]);
    $with = ($this->token)($this->amra);
    $given = ['request_type_id' => $kind->id, 'company_id' => $this->demo, 'subject' => 'Server down', 'body' => 'See the log.'];
    $question = $kind->questions[0]['id'];
    $this->postJson('/api/v1/service-desk/requests', $given, $with)->assertUnprocessable()->assertJsonValidationErrors("answers.{$question}");
    expect(ServiceRequest::query()->count())->toBe(0);
    $this->post('/api/v1/service-desk/requests', [...$given, 'answer_files' => [$question => [UploadedFile::fake()->createWithContent('log.txt', 'down')]]], [...$with, 'Accept' => 'application/json'])->assertCreated();
    expect(ServiceMessage::query()->sole()->files()->sole()->original_name)->toBe('log.txt');
});

it('leaves the way "API" to programs, and asks them for a name after a call', function () {
    $given = ['company_id' => $this->demo, 'subject' => 'Server down', 'body' => 'No answer.'];
    $this->actingAs($this->amra)->post('/service-desk/requests', [...$given, 'requester_name' => 'Lena', 'channel' => 'api'])->assertSessionHasErrors('channel');
    $with = ($this->token)($this->amra);
    $this->postJson('/api/v1/service-desk/requests', [...$given, 'channel' => 'phone'], $with)->assertUnprocessable()->assertJsonValidationErrors('requester_name');
    $this->postJson('/api/v1/service-desk/requests', [...$given, 'channel' => 'portal'], $with)->assertUnprocessable()->assertJsonValidationErrors('channel');
    expect(ServiceRequest::query()->count())->toBe(0);
});

it('gives nothing to a token without the scope, and no request of a project its owner does not see', function () {
    $request = deskAsk(deskPerson($this->contact));
    $selma = deskOnly('Selma Script', 'servicedesk.view_queues', 'servicedesk.agent', 'core.api_tokens.manage');
    $this->getJson("/api/v1/service-desk/requests/{$request->id}", ($this->token)($this->amra, ['work:read']))->assertForbidden();
    $this->getJson('/api/v1/service-desk/kinds', ($this->token)($this->amra, ['work:read']))->assertForbidden();

    $with = ($this->token)($selma);
    $this->getJson("/api/v1/service-desk/requests/{$request->id}", $with)->assertNotFound();
    $this->getJson("/api/v1/service-desk/requests?q={$request->label()}", $with)->assertOk()->assertJsonPath('total', 0);
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/messages", ['body' => 'Hello'], $with)->assertForbidden();

    deskJoin($selma, $this->project);
    $this->getJson("/api/v1/service-desk/requests/{$request->id}", ($this->token)($selma))->assertOk();
});

it('tells other systems of a new request, of a public answer with its text and of the solution, and never of a note', function () {
    $lena = deskPerson($this->contact);
    ($this->hook)();
    $request = deskAsk($lena, 'Subject stays inside');
    app(Issues::class)->comment(Issue::query()->findOrFail($request->issue_id), 'Only for us: the customer is late with paying', $this->amra);
    deskReply($this->amra, $request, 'We come at 10:00')->assertSessionHasNoErrors();
    app(Requests::class)->solvedBy($request->refresh(), $lena);

    $told = ($this->told)();
    expect(array_column($told, 'event'))->toBe(['servicedesk.arrived', 'servicedesk.replied', 'servicedesk.solved'])
        ->and($told[0]['item'])->toBe(['id' => $request->id, 'url' => route('service_desk.show', $request->id)])
        ->and($told[0]['details'])->toBe(['number' => $request->label(), 'channel' => 'portal'])
        ->and($told[1]['details'])->toBe(['number' => $request->label(), 'message' => ServiceMessage::query()->where('side', 'staff')->sole()->id, 'text' => 'We come at 10:00'])
        ->and(json_encode($told))->not->toContain('Only for us')->not->toContain('stays inside')->not->toContain('hums');
});

it('tells of a missed target, and nothing at all of a private request', function (bool $private) {
    $lena = deskPerson($this->contact);
    $kind = deskKind('Salary', [], ['only_requester' => $private]);
    ($this->hook)();
    deskTargets(deskHours());
    $request = deskAsk($lena, 'Ask', ['request_type_id' => $kind->id]);
    deskReply($this->amra, $request, 'Text of the answer')->assertSessionHasNoErrors();
    $this->travel(3)->days();
    app(Clocks::class)->scan();
    app(Requests::class)->solvedBy($request->refresh(), $lena);

    // The history has it in both cases; only the open one goes out.
    expect($request->only_requester)->toBe($private)->and(ServiceMessage::query()->where('side', 'staff')->count())->toBe(1)->and($request->refresh()->public_status)->toBe('solved')
        ->and(ServiceEvent::query()->where('kind', 'target_missed')->count())->toBeGreaterThan(0);
    $events = array_unique(array_column(($this->told)(), 'event'));
    sort($events);
    expect($events)->toBe($private ? [] : ['servicedesk.arrived', 'servicedesk.replied', 'servicedesk.solved', 'servicedesk.target_missed'])
        ->and(WebhookCall::query()->count() === 0)->toBe($private);
})->with(['open' => false, 'private' => true]);

it('tells other systems of no missed target while the license has ended (R-3)', function () {
    ($this->hook)();
    deskTargets(deskHours());
    deskAsk(deskPerson($this->contact), more: ['request_type_id' => deskKind('Fault')->id]);
    config(['license-keys.keys' => []]);
    app()->forgetScopedInstances();
    $this->travel(3)->days();
    app(Clocks::class)->scan();
    expect(ServiceEvent::query()->where('kind', 'target_missed')->count())->toBeGreaterThan(0)
        ->and(WebhookCall::query()->pluck('event')->all())->toBe(['servicedesk.arrived']);
});

it('sends no webhook for what only its rules start on', function () {
    ($this->hook)();
    event(new Happened('servicedesk.target_missed', 'task', 'project', null, ['target' => 'reply']));
    expect(WebhookCall::query()->count())->toBe(0);
});

it('keeps what a call says encrypted, also of calls from before, and sends it signed (F-6)', function () {
    $lena = deskPerson($this->contact);
    $webhook = ($this->hook)();
    deskReply($this->amra, deskAsk($lena), 'We come at 10:00')->assertSessionHasNoErrors();
    $raw = fn (): string => (string) DB::table('webhook_calls')->where('event', 'servicedesk.replied')->value('body');
    $body = WebhookCall::query()->where('event', 'servicedesk.replied')->sole()->body;
    expect($raw())->not->toContain('10:00')->and($body)->toContain('We come at 10:00');

    $sent = Http::recorded(fn ($request): bool => $request->hasHeader('X-Event', 'servicedesk.replied'))->sole()[0];
    preg_match('/^t=(\d+),v1=(\w+)$/', $sent->header('X-Signature')[0], $signed);
    expect($sent->body())->toBe($body)->and($signed[2])->toBe(hash_hmac('sha256', "{$signed[1]}.{$body}", $webhook->secret));

    foreach ([['down', true], ['up', false], ['up', false]] as [$way, $plain]) {
        (require base_path('database/migrations/2027_03_10_090000_encrypt_webhook_calls.php'))->{$way}();
        expect($raw() === $body)->toBe($plain);
    }
    expect(WebhookCall::query()->where('event', 'servicedesk.replied')->sole()->body)->toBe($body);
});

it('takes a removed text out of the calls that are kept, and leaves those of another company alone', function () {
    $lena = deskPerson($this->contact);
    ($this->hook)();
    $request = deskAsk($lena);
    deskReply($this->amra, $request, 'Password by mistake')->assertSessionHasNoErrors();
    $message = ServiceMessage::query()->where('side', 'staff')->sole();
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($message): string {
        $webhook = Webhook::query()->create(['name' => 'Other', 'url' => 'https://hook.example.com/other', 'secret' => 'x', 'events' => ['servicedesk.arrived', 'servicedesk.replied'], 'active' => true, 'failures' => 0]);

        return WebhookCall::query()->create(['webhook_id' => $webhook->id, 'event' => 'servicedesk.replied', 'body' => "{\"message\":\"{$message->id}\"}", 'status' => 'waiting', 'attempts' => 0])->id;
    });
    // One that no key opens any more does not stand in the way, and goes.
    $lost = WebhookCall::query()->create([...WebhookCall::query()->where('event', 'servicedesk.replied')->sole()->only(['webhook_id', 'event', 'status', 'attempts']), 'body' => '{}'])->id;
    DB::table('webhook_calls')->where('id', $lost)->update(['body' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('{}')]);
    $this->actingAs($this->amra)->delete("/service-desk/requests/{$request->id}/messages/{$message->id}")->assertSessionHasNoErrors()->assertRedirect();
    expect(WebhookCall::query()->pluck('event')->all())->toBe(['servicedesk.arrived'])
        ->and(WebhookCall::withoutGlobalScopes()->whereKey($foreign)->exists())->toBeTrue()
        ->and(collect(($this->told)())->pluck('event')->all())->toBe(['servicedesk.arrived', 'servicedesk.replied']);
});
