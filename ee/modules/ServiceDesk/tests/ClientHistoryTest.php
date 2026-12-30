<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\ServiceDesk\Domain\RequestsInHistory;
use Modules\ServiceDesk\Domain\ServiceRequest;

require_once __DIR__.'/desk.php';

/* Requests in the history of a customer (S-1916). Times are those of Sarajevo. */

beforeEach(function () {
    $this->travelTo('2027-01-04 07:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $this->package] = deskProject($this->demo, 'Support', $this->amra);
    deskPlace($this->demo, $this->project->id, $this->package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    // She may see customers and lists of requests, and works in one project only.
    deskJoin($this->lejla = deskOnly('Lejla Office', 'crm.view', 'servicedesk.view_queues'), $this->project);
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
    };
});

/** @return array{data: list<array<string, mixed>>, pages: int, kinds: list<string>, years: list<string>} */
function rhPage(User $user, string $query = ''): array
{
    app()->forgetScopedInstances();

    return test()->actingAs($user)->get('/crm/companies/'.test()->demo."/history{$query}")->assertOk()->inertiaProps('history');
}

/** @return list<string> */
function rhLines(User $user, string $query = '?kind=servicedesk'): array
{
    return array_map(fn (array $e): string => $e['day'].' '.__($e['text'], $e['args'], 'en'), rhPage($user, $query)['data']);
}

it('S-1916 says when a request was opened, closed and opened again, with a link and without any text of it', function () {
    ($this->at)('2027-03-02 09:00');
    $item = deskAsk($this->lena, 'Printer does not print', ['body' => 'The secret word is heron.']);
    ($this->at)('2027-03-04 09:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$item->number}/solved")->assertSessionHasNoErrors();
    $this->post("/portal/requests/{$item->number}/again", ['body' => 'It hums, says the heron.', 'key' => null])->assertSessionHasNoErrors();
    // Half past midnight here is the day before by the clock of the server.
    ($this->at)('2027-03-06 00:30');
    $this->actingAs($this->lena)->post("/portal/requests/{$item->number}/solved")->assertSessionHasNoErrors();

    $name = $item->label();
    expect(rhLines($this->lejla))->toBe([
        "2027-03-06 Request {$name} closed: Printer does not print", "2027-03-04 Request {$name} opened again: Printer does not print",
        "2027-03-04 Request {$name} closed: Printer does not print", "2027-03-02 Request {$name} opened: Printer does not print",
    ]);
    $page = rhPage($this->lejla);
    expect($page['kinds'])->toBe(['servicedesk'])->and($page['data'][0]['href'])->toBe("/service-desk/requests/{$item->id}")
        ->and(json_encode($page))->not->toContain('heron')
        ->and(rhPage($this->lejla, '?kind=servicedesk&year=2026')['data'])->toBe([]);
    $this->get($page['data'][0]['href'])->assertOk();
});

it('S-1916 shows only requests the person may see, a private one by its number, and does not say that there are more', function () {
    // Nothing yet: the kind is not offered, not even to the administrator.
    expect(rhPage($this->amra)['kinds'])->not->toContain('servicedesk');

    [$closed, $package] = deskProject($this->demo, 'Not for Lejla', $this->amra);
    $fault = ['request_type_id' => deskKind('Fault')->id];
    $mine = deskAsk($this->lena, 'Printer', $fault);
    $private = deskAsk($this->lena, 'My salary', ['request_type_id' => deskKind('Staff', [], ['only_requester' => true])->id]);
    deskPlace($this->demo, $closed->id, $package->id);
    $hidden = deskAsk($this->lena, 'Server room', $fault);
    deskPlace($this->demo, null);
    $waiting = deskAsk($this->lena, 'Nobody placed this', $fault);

    expect($hidden->project_id)->toBe($closed->id)->and($waiting->unplaced())->toBeTrue();
    $seen = json_encode(rhPage($this->lejla));
    expect(rhLines($this->lejla))->toHaveCount(2)->toContain("2027-01-04 Request {$private->label()} opened")
        ->and($seen)->toContain($mine->label())->not->toContain('salary')->not->toContain($hidden->label())->not->toContain('Server room')->not->toContain($waiting->label())
        ->and(rhPage($this->lejla)['pages'])->toBe(1)
        ->and(rhLines($this->amra))->toHaveCount(4);

    // Its words were erased, and its project has tasks that begin as solved.
    $mine->update(['subject' => $mine->neutral(), 'public_status' => 'solved', 'solved_at' => now()->addDay()]);
    expect(rhLines($this->lejla))->toContain("2027-01-04 Request {$mine->label()} opened", "2027-01-05 Request {$mine->label()} closed");

    // Without the right to lists of requests, or with that right and nothing one may see, it is as if there were none.
    foreach ([['crm.view'], ['crm.view', 'servicedesk.view_queues']] as $rights) {
        $other = deskOnly('Tarik Other', ...$rights);
        count($rights) === 1 && deskJoin($other, $this->project);
        expect(rhPage($other)['kinds'])->not->toContain('servicedesk')->and(json_encode(rhPage($other)))->not->toContain('servicedesk:client_event');
    }
});

it('S-1916 gives nothing to another company, and over the API only to a token that reads requests', function () {
    deskAsk($this->lena, 'Printer');
    $url = "/api/v1/crm/companies/{$this->demo}/history";
    Sanctum::actingAs($this->amra->fresh(), ['crm:read']);
    expect($this->getJson($url)->assertOk()->json('kinds'))->not->toContain('servicedesk');
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->amra->fresh(), ['crm:read', 'servicedesk:read']);
    $this->getJson($url)->assertOk()->assertJsonPath('kinds', ['servicedesk'])->assertJsonPath('data.0.text', 'servicedesk:client_event.opened')->assertJsonPath('data.0.args.title', 'Printer');

    app(TenantContext::class)->run(Tenant::factory()->create(), function (): void {
        app()->forgetScopedInstances();
        app(TenantModules::class)->enable('work');
        app(TenantModules::class)->enable('servicedesk');
        $stranger = deskUser('admin', 'Selma Stranger');
        expect($stranger->can('servicedesk.view_queues'))->toBeTrue()->and(app(RequestsInHistory::class)->of($this->demo, $stranger))->toBeNull();
    });
});

it('S-1916 shows the first page of 5,000 requests without a query for each', function () {
    $item = deskAsk($this->lena, 'Printer');
    $row = DB::table('service_requests')->where('id', $item->id)->first();
    foreach (array_chunk(range(1, 5_000), 100) as $chunk) {
        $ids = array_map(fn (): string => (string) Str::ulid(), $chunk);
        DB::table('service_requests')->insert(array_map(fn (int $n, string $id): array => [...(array) $row, 'id' => $id, 'number' => 100_000 + $n, 'sent_key' => null, 'issue_id' => $id], $chunk, $ids));
        DB::table('service_events')->insert(array_map(fn (string $id): array => ['id' => (string) Str::ulid(), 'tenant_id' => $row->tenant_id, 'service_request_id' => $id, 'kind' => 'public_status', 'data' => '{"to":"solved"}', 'happened_at' => '2027-01-05 10:00:00'], $ids));
    }
    rhPage($this->lejla);
    DB::enableQueryLog();
    $page = rhPage($this->lejla);
    expect(ServiceRequest::query()->count())->toBe(5_001)->and($page['pages'])->toBe(201)->and($page['data'])->toHaveCount(50)
        ->and(count(DB::getQueryLog()))->toBeLessThan(60);
});
