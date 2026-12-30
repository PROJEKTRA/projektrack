<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Modules\Crm\Domain\Company;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\Visitor;

require_once __DIR__.'/desk.php';

/* The same steps for programs, and the border between the companies of an installation. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support Demo', $this->amra);
    $this->contact = deskContact($this->demo, 'Lena');
    $this->token = function (User $user, array $scopes = ['servicedesk:read', 'servicedesk:write', 'timesheets:write']): array {
        app()->forgetScopedInstances();
        $secret = app(ApiTokens::class)->create($user, 'Script', $scopes, 30)['secret'];
        auth()->forgetGuards();

        return ['Authorization' => "Bearer {$secret}"];
    };
});

it('answers, places and removes a text by the API as on the pages', function () {
    $request = deskAsk(deskPerson($this->contact));
    $with = ($this->token)($this->amra);

    $this->getJson('/api/v1/service-desk/requests?queue=unplaced', $with)->assertOk()->assertJsonPath('data.0.id', $request->id);
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/place", ['project_id' => $this->project->id, 'work_package_id' => $this->package->id], $with)->assertOk();
    $seen = $this->getJson("/api/v1/service-desk/requests/{$request->id}", $with)->assertOk()->json('messages.0.id');
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/messages", ['body' => 'Hello', 'seen' => 'other'], $with)->assertUnprocessable();
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/messages", ['body' => 'We come at 10:00', 'seen' => $seen], $with)->assertSuccessful();
    $message = ServiceMessage::query()->where('side', 'staff')->sole();
    $this->deleteJson("/api/v1/service-desk/requests/{$request->id}/messages/{$message->id}", [], $with)->assertSuccessful();
    expect($message->refresh()->body)->toBeNull();
});

it('gives the queues with their numbers, adds one and takes a request by the API', function () {
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk(deskPerson($this->contact));
    $with = ($this->token)($this->amra);
    $id = $this->postJson('/api/v1/service-desk/queues', ['name' => 'Demo', 'filter' => ['company_id' => $this->demo], 'sort' => 'oldest'], $with)->assertCreated()->json('id');
    $queues = collect($this->getJson('/api/v1/service-desk/queues', $with)->assertOk()->json('data'))->keyBy('key');
    expect($queues[$id]['count'])->toBe(1)->and($queues['new']['count'])->toBe(1)->and($queues[$id]['name'])->toBe('Demo');
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/take", [], $with)->assertOk();
    $this->getJson('/api/v1/service-desk/requests?queue=mine', $with)->assertOk()->assertJsonPath('data.0.id', $request->id)->assertJsonPath('data.0.task.assignee', 'Amra Admin');
    $this->putJson("/api/v1/service-desk/queues/{$id}", ['name' => 'Demo', 'filter' => ['priority' => 'none'], 'sort' => 'oldest'], $with)->assertUnprocessable();
    $this->deleteJson("/api/v1/service-desk/queues/{$id}", [], $with)->assertOk();
    $this->getJson("/api/v1/service-desk/requests?queue={$id}", $with)->assertNotFound();
});

it('asks a token for all it changes: the sample of customers, and the place of a request that gets time (F-5)', function () {
    app(TenantModules::class)->enable('timesheets');
    $desk = ($this->token)($this->amra);
    $this->postJson('/api/v1/service-desk/start/sample', [], $desk)->assertForbidden();
    expect(Company::query()->count())->toBe(1);
    $both = ($this->token)($this->amra, ['servicedesk:write', 'crm:write']);
    $this->postJson('/api/v1/service-desk/start/sample', [], $both)->assertCreated();
    $this->deleteJson('/api/v1/service-desk/start/sample', [], ($this->token)($this->amra))->assertForbidden();
    expect(Company::query()->count())->toBe(2);
    $this->deleteJson('/api/v1/service-desk/start/sample', [], ($this->token)($this->amra, ['servicedesk:write', 'crm:write']))->assertOk();

    $request = deskAsk(deskPerson($this->contact));
    $time = ['date' => now()->toDateString(), 'minutes' => 45, 'project_id' => $this->project->id, 'work_package_id' => $this->package->id];
    $only = ($this->token)($this->amra, ['timesheets:write']);
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/time", $time, $only)->assertForbidden();
    expect($request->refresh()->issue_id)->toBeNull();
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/time", $time, ($this->token)($this->amra))->assertOk();
    // It has its place now: time alone is enough.
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/time", $time, ($this->token)($this->amra, ['timesheets:write']))->assertOk();
});

it('books time by the API and shows the sum of it', function () {
    app(TenantModules::class)->enable('timesheets');
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $request = deskAsk(deskPerson($this->contact));
    deskJoin($selma = deskOnly('Selma Script', 'servicedesk.view_queues', 'servicedesk.agent', 'timesheets.book', 'core.api_tokens.manage'), $this->project);
    $with = ($this->token)($selma);
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/time", ['date' => now()->toDateString(), 'minutes' => 45], $with)->assertOk();
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/time", ['date' => now()->toDateString(), 'minutes' => 0], $with)->assertUnprocessable();
    $this->getJson("/api/v1/service-desk/requests/{$request->id}", $with)->assertOk()->assertJsonPath('time.minutes', 45);
});

it('keeps who may only read from writing, and a token without the scope from both', function () {
    $request = deskAsk(deskPerson($this->contact));
    $this->postJson("/api/v1/service-desk/requests/{$request->id}/messages", ['body' => 'Hello'], ($this->token)($this->amra, ['servicedesk:read']))->assertForbidden();
    $this->getJson('/api/v1/service-desk/requests', ($this->token)($this->amra, ['work:read']))->assertForbidden();
});

it('knows nothing of a request, a kind, a contact or an account of another company of the installation', function () {
    $foreign = app(TenantContext::class)->run(Tenant::factory()->create(), function (): array {
        $company = Company::query()->create(['number' => 'C-1', 'name' => 'Elsewhere GmbH', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $contact = deskContact($company->id, 'Tarik');
        $user = User::factory()->create(['user_type' => 'portal', 'locale' => 'en']);
        $request = ServiceRequest::query()->create(['number' => 1001, 'company_id' => $company->id, 'contact_id' => $contact->id, 'requester_id' => $user->id, 'subject' => 'Foreign', 'channel' => 'portal', 'public_status' => 'received', 'arrived_at' => now()]);
        $message = ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => 'customer', 'author_id' => $user->id, 'body' => 'Foreign text', 'written_at' => now()]);
        $tie = PortalAccount::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'contact_id' => $contact->id, 'invited_at' => now(), 'confirmed_at' => now()]);
        $kind = RequestType::query()->create(['name' => ['en' => 'Foreign kind'], 'description' => [], 'icon' => 'wrench', 'priority' => 'normal', 'questions' => [], 'only_requester' => false, 'active' => true, 'sort_order' => 0]);

        $queue = ServiceQueue::query()->create(['name' => 'Foreign queue', 'filter' => [], 'sort' => 'oldest']);

        return ['queue' => $queue->id, 'request' => $request->id, 'message' => $message->id, 'company' => $company->id, 'contact' => $contact->id, 'tie' => $tie->id, 'kind' => $kind->id];
    });
    app()->forgetScopedInstances();
    $calls = [
        ['get', "requests/{$foreign['request']}", []],
        ['post', "requests/{$foreign['request']}/messages", ['body' => 'Hello', 'seen' => $foreign['message']]],
        ['post', "requests/{$foreign['request']}/take", []],
        ['put', "requests/{$foreign['request']}/contact", ['contact_id' => $this->contact->id]],
        ['put', "queues/{$foreign['queue']}", ['name' => 'x', 'filter' => [], 'sort' => 'oldest']],
        ['delete', "queues/{$foreign['queue']}", []],
        ['post', "requests/{$foreign['request']}/place", ['project_id' => $this->project->id]],
        ['delete', "requests/{$foreign['request']}/messages/{$foreign['message']}", []],
        ['put', "settings/kinds/{$foreign['kind']}", ['name' => ['en' => 'x'], 'description' => [], 'icon' => 'wrench', 'priority' => 'normal', 'questions' => [], 'only_requester' => false, 'active' => true]],
        ['post', "customers/{$foreign['company']}/contacts/{$foreign['contact']}", []],
        ['post', "customers/{$this->demo}/contacts/{$foreign['contact']}", []],
        ['patch', "customers/{$this->demo}/accounts/{$foreign['tie']}", ['sees_all' => true]],
        ['delete', "customers/{$foreign['company']}/accounts/{$foreign['tie']}", []],
        ['put', "customers/{$foreign['company']}/place", ['project_id' => $this->project->id]],
    ];
    foreach ($calls as [$method, $path, $data]) {
        expect($this->actingAs($this->amra)->{$method}("/service-desk/{$path}", $data)->getStatusCode())->toBe(404, "{$method} {$path}");
    }
    $with = ($this->token)($this->amra);
    foreach ($calls as [$method, $path, $data]) {
        expect($this->json($method, "/api/v1/service-desk/{$path}", $data, $with)->getStatusCode())->toBe(404, "api {$method} {$path}");
    }
    $this->getJson('/api/v1/service-desk/requests', $with)->assertOk()->assertJsonPath('data', []);
    app(TenantModules::class)->enable('timesheets');
    $selma = deskOnly('Selma Script', 'servicedesk.view_queues', 'servicedesk.agent', 'timesheets.book', 'core.api_tokens.manage');
    $time = ['date' => '2027-02-15', 'minutes' => 10];
    $this->actingAs($selma)->post("/service-desk/requests/{$foreign['request']}/time", $time)->assertNotFound();
    $this->postJson("/api/v1/service-desk/requests/{$foreign['request']}/time", $time, ($this->token)($selma))->assertNotFound();
    auth()->forgetGuards();

    // The number is counted in each company: 1001 of the other one is not mine.
    $lena = deskPerson($this->contact);
    $this->actingAs($lena)->get('/portal/requests/1001')->assertNotFound();
    expect(deskAsk($lena)->number)->toBe(1001);
});

it('gives no token to an account of the portal', function () {
    $lena = deskPerson($this->contact);
    $this->actingAs($lena)->post('/settings/api-tokens', ['name' => 'x', 'scopes' => ['servicedesk:read'], 'days' => 30])->assertNotFound();
    $this->actingAs($lena)->getJson('/api/v1/service-desk/requests')->assertUnauthorized();
    expect(Role::query()->where('key', 'customer')->sole()->permissionKeys())->toBe([Visitor::PERMISSION]);
});
