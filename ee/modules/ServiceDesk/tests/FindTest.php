<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Models\AuditEntry;
use App\Models\User;
use App\SavedViews\SavedView;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Http\RequestViews;

require_once __DIR__.'/desk.php';

/* S-1979: staff and customers find requests, and staff keep views of them. */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->emir = deskOnly('Emir Elsewhere', 'servicedesk.view_queues', 'servicedesk.agent');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster GmbH');
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->selma, $this->emir);
    [$this->other] = deskProject($this->muster, 'Support Muster', $this->selma);
    deskPlace($this->demo, $this->project->id);
    deskPlace($this->muster, $this->other->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->tarik = deskPerson(deskContact($this->muster, 'Tarik'));
    /** What the search of the program gives somebody, as code => group. */
    $this->search = function (User $who, string $term): array {
        app()->forgetScopedInstances();
        $found = [];
        foreach ($this->actingAs($who)->getJson('/search?q='.urlencode($term))->assertOk()->json('groups') as $group) {
            foreach ($group['key'] === 'requests' ? $group['hits'] : [] as $hit) {
                $found[] = $hit['code'];
            }
        }

        return $found;
    };
    /** Numbers of the list for an address. */
    $this->list = function (User $who, array $by): array {
        app()->forgetScopedInstances();

        return array_column($this->actingAs($who)->get('/service-desk?'.http_build_query($by))->assertOk()->inertiaProps('requests.rows'), 'number');
    };
});

it('leads by the number straight to the request', function () {
    $request = deskAsk($this->lena);
    $first = $this->actingAs($this->selma)->getJson('/search?q=R-1001')->assertOk()->json('groups.0.hits.0');
    expect($first['code'])->toBe('R-1001')->and($first['url'])->toBe("/service-desk/requests/{$request->id}");
    expect(($this->search)($this->selma, '1001'))->toBe(['R-1001'])
        ->and(($this->search)($this->selma, 'r1001'))->toBe(['R-1001'])
        ->and(($this->search)($this->selma, 'R-9999'))->toBe([]);
});

it('finds a word in an internal note and in a public message for staff, and neither for the wrong customer', function () {
    $noted = deskAsk($this->lena, 'Printer does not print');
    $told = deskAsk($this->tarik, 'Copier is loud', ['body' => 'Something is wrong']);
    $this->actingAs($this->selma)->post("/tasks/{$noted->issue_id}/comments", ['body' => 'The DRUM is worn out'])->assertSessionHasNoErrors();
    deskReply($this->selma, $told, 'We bring a new drum tomorrow')->assertSessionHasNoErrors();

    expect(($this->search)($this->selma, 'drum'))->toEqualCanonicalizing(['R-1001', 'R-1002'])
        ->and(($this->list)($this->selma, ['q' => 'drum']))->toEqualCanonicalizing(['R-1001', 'R-1002'])
        // The customer, the subject and who asked are words of a request too.
        ->and(($this->list)($this->selma, ['q' => 'Muster']))->toBe(['R-1002'])
        ->and(($this->list)($this->selma, ['q' => 'copier']))->toBe(['R-1002'])
        ->and(($this->list)($this->selma, ['q' => 'Lena']))->toBe(['R-1001'])
        ->and(($this->list)($this->selma, ['q' => '100%']))->toBe([]);

    $portal = fn (User $who, string $q): array => array_column($this->actingAs($who)->get('/portal?q='.urlencode($q))->assertOk()->inertiaProps('requests'), 'label');
    expect($portal($this->lena, 'drum'))->toBe([])
        ->and($portal($this->tarik, 'drum'))->toBe(['R-1002'])
        ->and($portal($this->tarik, 'R-1002'))->toBe(['R-1002'])
        ->and($portal($this->tarik, 'R-1001'))->toBe([])
        ->and($portal($this->lena, 'hums'))->toBe(['R-1001']);
});

it('keeps a view of the filters, which counts on the start page what the list shows', function () {
    deskAsk($this->lena, 'Old');
    deskAsk($this->tarik, 'Old too');
    $this->travel(8)->days();
    deskAsk($this->lena, 'New');
    $by = ['company_id' => $this->demo, 'older' => '7'];
    expect(($this->list)($this->selma, $by))->toBe(['R-1001']);

    $this->actingAs($this->selma)->post('/views', ['list' => 'requests', 'name' => 'Demo, old', 'shared' => false, 'address' => $by])->assertSessionHasNoErrors();
    $view = SavedView::query()->sole();
    expect($view->address)->toEqual($by);
    $this->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('saved.views.0.name', 'Demo, old')->where('saved.tiles', true));
    expect(app(RequestViews::class)->count($by, $this->selma))->toBe(1);
});

it('tells nobody of requests in a project they do not see, by no result, number, choice or file', function () {
    deskAsk($this->tarik, 'Secret of Muster');
    deskAsk($this->lena, 'Of Demo');
    expect(($this->search)($this->emir, 'Secret'))->toBe([])->and(($this->search)($this->emir, 'R-1001'))->toBe([])
        ->and(($this->list)($this->emir, ['company_id' => $this->muster]))->toBe([])
        ->and(($this->list)($this->emir, ['project_id' => $this->other->id]))->not->toContain('R-1001');
    $page = $this->actingAs($this->emir)->get('/service-desk')->assertOk();
    expect(array_column($page->inertiaProps('choices.companies'), 'name'))->toBe(['Demo d.o.o.'])
        ->and($page->getContent())->not->toContain('Muster');
    $file = (string) $this->get('/service-desk/export?queue=open&format=csv')->assertOk()->getContent();
    expect($file)->toContain('R-1002')->not->toContain('R-1001')->not->toContain('Muster');
    expect(app(RequestViews::class)->count(['company_id' => $this->muster], $this->emir))->toBe(0);
});

it('exports the rows and columns of the list and keeps in the audit log that it did, never what was searched for', function () {
    deskAsk($this->lena, '=Formula of Demo');
    deskAsk($this->lena, 'Second');
    deskAsk($this->tarik, 'Muster');
    $this->actingAs($this->selma);
    $lines = explode("\r\n", trim((string) $this->get('/service-desk/export?format=csv&sort=oldest&q=Demo')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent(), "\xEF\xBB\xBF\r\n"));
    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe('"Number";"Subject";"Kind of request";"Customer";"Requested by";"Priority";"Status for the customer";"Assignee";"Arrived (Europe/Sarajevo)";"How it came";"Next target (Europe/Sarajevo)";"What is due";"State"')
        ->and($lines[1])->toStartWith('"R-1001";"\'=Formula of Demo";"";"Demo d.o.o.";')->and($lines[1])->toEndWith('"2027-02-15 10:00";"portal";"";"";""')
        ->and($lines[2])->toStartWith('"R-1002"');
    $entry = AuditEntry::query()->where('action', 'servicedesk.exported')->sole();
    expect($entry->contextData())->toEqual(['format' => 'csv', 'count' => 2, 'filters' => ['q', 'sort']]);
    $this->get('/service-desk/export?format=xlsx&queue=open')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('walks from one found request to the next, and says when nothing was found', function () {
    foreach (['Drum one', 'Lamp', 'Drum two'] as $subject) {
        deskAsk($this->lena, $subject);
        $this->travel(1)->minutes();
    }
    $first = ServiceRequest::query()->where('number', 1001)->sole();
    $this->actingAs($this->selma)->get("/service-desk/requests/{$first->id}?q=Drum&sort=oldest")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('queue.total', 2)->where('queue.position', 1)->where('queue.previous', null)->where('queue.next', ServiceRequest::query()->where('number', 1003)->value('id'))->where('queue.address', ['q' => 'Drum', 'sort' => 'oldest']));
    $this->get('/service-desk?q=nothing+like+it')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.total', 0)->where('queue', null)->where('filters', ['q' => 'nothing like it'])->where('first', false));
    // What is no filter is left out of an address by hand.
    $this->get('/service-desk?company_id=nobody&older=x')->assertInertia(fn (AssertableInertia $p) => $p->where('filters', [])->where('queue', 'new'));
});

it('filters and exports by the API, and refuses there what is no filter', function () {
    deskAsk($this->lena, 'Drum');
    deskAsk($this->lena, 'Lamp');
    $with = ['Authorization' => 'Bearer '.app(ApiTokens::class)->create($this->amra, 'Script', ['servicedesk:read'], 30)['secret']];
    auth()->forgetGuards();
    $this->getJson('/api/v1/service-desk/requests?q=drum', $with)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.number', 'R-1001');
    $this->getJson('/api/v1/service-desk/requests?company_id=nobody', $with)->assertUnprocessable();
    expect((string) $this->get('/api/v1/service-desk/requests/export?q=lamp&format=csv', $with)->assertOk()->getContent())->toContain('R-1002')->not->toContain('R-1001');
});

it('says in the file what the next target is for, and whether it runs, stands still or is missed', function () {
    deskTargets(deskHours(), ['normal' => ['reply' => 60, 'solve' => 480]]);
    $requests = array_map(fn (string $s): ServiceRequest => deskAsk($this->lena, $s), ['Runs', 'Waits', 'Late', 'Answered']);
    deskReply($this->selma, $requests[1], 'Which one?', true);
    deskReply($this->selma, $requests[3], 'We come.');
    $this->travelTo('2027-02-15 09:30:00');
    $rows = fn (): array => array_map(fn (string $line): array => array_slice(str_getcsv($line, ';', '"', ''), 1, 1) + array_slice(str_getcsv($line, ';', '"', ''), -3, 3, true), array_slice(explode("\r\n", trim((string) $this->actingAs($this->selma)->get('/service-desk/export?format=csv&sort=oldest&status=received,in_work,waiting')->assertOk()->getContent())), 1));
    expect(array_map(array_values(...), $rows()))->toBe([
        ['Runs', '2027-02-15 11:00', 'First reply', 'Running'], ['Waits', '', 'Solution', 'Stands still'], ['Late', '2027-02-15 11:00', 'First reply', 'Running'], ['Answered', '2027-02-16 10:00', 'Solution', 'Running'],
    ]);
    $this->travelTo('2027-02-15 10:01:00');
    expect(array_values($rows()[2]))->toBe(['Late', '2027-02-15 11:00', 'First reply', 'Missed']);
});
