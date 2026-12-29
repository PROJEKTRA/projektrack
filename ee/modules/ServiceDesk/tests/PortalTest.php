<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Files\MalwareScan;
use App\I18n\Locales;
use App\Models\AuditEntry;
use App\Models\StoredFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\IssueFile;

require_once __DIR__.'/desk.php';

/*
 * S-1895, S-1971, S-1973 and S-1975: what a contact of a customer sees and does in the portal, and everything that
 * must never reach them.
 */

beforeEach(function () {
    $this->travelTo('2027-02-15 09:00:00');
    Storage::fake('local');
    config(['i18n.locales' => ['bs', 'en', 'de']]);
    app()->forgetInstance(Locales::class);
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster GmbH', 'de');
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->mia = deskPerson(deskContact($this->demo, 'Mia'));
    $this->tarik = deskPerson(deskContact($this->muster, 'Tarik'));
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->selma);
    deskPlace($this->demo, $this->project->id);
    $this->png = fn (string $name = 'fault.png'): UploadedFile => UploadedFile::fake()->image($name, 40, 40);
});

it('gives a request its number at once, and staff find it in the list', function () {
    $this->actingAs($this->lena)->get('/portal')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::portal/Home', false)->where('requests', [])->where('hasCompany', true));
    $request = deskAsk($this->lena);
    expect($request->number)->toBe(1001)->and($request->label())->toBe('R-1001');
    $this->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceDesk::portal/Request', false)->where('request.label', 'R-1001')->where('request.status', 'received')->where('request.messages.0.body', 'It hums and stops.'));
    $this->actingAs($this->selma)->get('/service-desk')->assertInertia(fn (AssertableInertia $p) => $p->where('requests.rows.0.id', $request->id)->where('requests.rows.0.requester', $this->lena->name));
});

it('puts an answer under the question and takes the request back into work', function () {
    $request = deskAsk($this->lena);
    deskReply($this->selma, $request, 'Which printer?', true)->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'It is the printer in room 2'])->assertSessionHasNoErrors()->assertRedirect('/portal/requests/1001');
    $this->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p->where('request.status', 'in_work')->where('request.messages.2.body', 'It is the printer in room 2')->where('request.messages.2.side', 'customer'));
});

it('hands out no note, no estimate, no title and no name of staff, and nothing of the program', function () {
    $request = deskAsk($this->lena);
    $this->actingAs($this->selma);
    foreach (['Note one', 'Note two', 'Note three'] as $note) {
        $this->post("/tasks/{$request->issue_id}/comments", ['body' => $note])->assertSessionHasNoErrors();
    }
    $this->actingAs($this->amra)->patch("/tasks/{$request->issue_id}", ['title' => 'Inside title', 'estimate_minutes' => 120, 'assignee_id' => $this->selma->id])->assertSessionHasNoErrors();
    deskReply($this->selma, $request, 'We are on it')->assertSessionHasNoErrors();

    $this->actingAs($this->lena);
    foreach (['/portal', '/portal/new', '/portal/requests/1001', '/portal/settings'] as $page) {
        $content = $this->get($page)->assertOk()->getContent();
        foreach (['Note one', 'Note two', 'Note three', 'Inside title', 'estimate', 'Selma', 'Support Demo', 'assignee', $request->id, $this->project->id, 'servicedesk.', config('app.version')] as $inside) {
            expect($content)->not->toContain((string) $inside);
        }
    }
    $this->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.1.author', fn (string $name): bool => str_starts_with($name, 'Team ')));
});

it('shows the first name or the whole name of staff only when the settings say so', function (string $setting, string $name) {
    $request = deskAsk($this->lena);
    $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => $setting, 'welcome' => [], 'two_factor' => false])->assertSessionHasNoErrors();
    deskReply($this->selma, $request, 'We are on it')->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get('/portal/requests/1001')->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.1.author', $name));
})->with([['first', 'Selma'], ['full', 'Selma Service']]);

it('answers 404 for a request of another customer, of a colleague and for a number that does not exist', function () {
    deskAsk($this->lena);
    deskAsk($this->tarik, 'Of Muster');
    foreach ([$this->mia, $this->tarik] as $other) {
        $this->actingAs($other)->get('/portal/requests/1001')->assertNotFound();
        $this->post('/portal/requests/1001/messages', ['body' => 'Hello'])->assertNotFound();
    }
    $this->actingAs($this->lena)->get('/portal/requests/1002')->assertNotFound();
    $this->get('/portal/requests/999')->assertNotFound();
    expect(ServiceMessage::query()->count())->toBe(2);
});

it('makes one request and one message of a form that was sent twice', function () {
    foreach ([1, 2] as $ignored) {
        deskAsk($this->lena, 'Twice', ['key' => 'same-key']);
        $this->post('/portal/requests/1001/messages', ['body' => 'Once', 'key' => 'same-answer'])->assertSessionHasNoErrors();
    }
    expect(ServiceRequest::query()->count())->toBe(1)->and(ServiceMessage::query()->where('body', 'Once')->count())->toBe(1);
});

it('lets who sees all requests read, filter and answer those of a colleague, without what only the requester sees', function () {
    $private = deskKind('Matters of staff', [], ['only_requester' => true]);
    $open = deskKind('Fault');
    $mine = deskAsk($this->lena, 'Mine', ['request_type_id' => $open->id]);
    $hers = deskAsk($this->mia, 'Hers', ['request_type_id' => $open->id]);
    $secret = deskAsk($this->mia, 'Private', ['request_type_id' => $private->id]);
    $tie = deskTie($this->lena);
    $set = fn (bool $all) => $this->actingAs($this->amra)->patch("/service-desk/customers/{$this->demo}/accounts/{$tie->id}", ['sees_all' => $all])->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 1)->where('show', null));

    $set(true);
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 2)->where('show', 'all'));
    $this->get('/portal?show=mine')->assertInertia(fn (AssertableInertia $p) => $p->has('requests', 1)->where('requests.0.number', $mine->number));
    $this->get("/portal/requests/{$hers->number}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('request.requester', $this->mia->name));
    $this->post("/portal/requests/{$hers->number}/messages", ['body' => 'It is urgent'])->assertSessionHasNoErrors();
    $this->get("/portal/requests/{$secret->number}")->assertNotFound();

    $set(false);
    $this->actingAs($this->lena)->get("/portal/requests/{$hers->number}")->assertNotFound();
    expect(AuditEntry::query()->where('action', 'servicedesk.portal_sees_changed')->where('actor_id', $this->amra->id)->count())->toBe(2);
});

it('keeps the choice of each customer and names the customer in a mixed list', function () {
    $lena = deskPerson(deskContact($this->muster, 'Lena'));
    $this->actingAs($this->amra)->patch("/service-desk/customers/{$this->demo}/accounts/".deskTie($lena, $this->demo)->id, ['sees_all' => true])->assertSessionHasNoErrors();
    deskAsk($this->mia, 'Of Mia');
    deskAsk($this->tarik, 'Of Tarik');
    deskAsk($lena, 'Of Lena', ['company_id' => $this->muster]);

    $this->actingAs($lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('severalCompanies', true)->has('requests', 2)
        ->where('requests', fn ($rows): bool => collect($rows)->pluck('company', 'subject')->all() === ['Of Lena' => 'Muster GmbH', 'Of Mia' => 'Demo d.o.o.']));
    // Nobody writes for a customer they do not belong to.
    $this->actingAs($this->mia)->post('/portal/requests', ['subject' => 'x', 'body' => 'x', 'company_id' => $this->muster])->assertSessionHasErrors('company_id');
});

it('takes a picture with a message, and staff add it to the task', function () {
    $request = deskAsk($this->lena, 'Fault', ['files' => [($this->png)()]]);
    $file = ServiceMessage::query()->sole()->files()->sole();
    $this->actingAs($this->selma)->get("/service-desk/requests/{$request->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('request.messages.0.files.0.name', 'fault.png')->where('request.messages.0.files.0.scanned', false));
    $this->get("/service-desk/requests/{$request->id}/files/{$file->id}")->assertOk();
    $this->post("/service-desk/requests/{$request->id}/files/{$file->id}/task")->assertSessionHasNoErrors();
    expect(IssueFile::query()->where('issue_id', $request->issue_id)->count())->toBe(1);
});

it('refuses a program called picture.png and an eleventh file, and sends nothing', function () {
    $this->actingAs($this->lena)->post('/portal/requests', ['subject' => 'Fault', 'body' => 'See file', 'files' => [UploadedFile::fake()->createWithContent('picture.png', "MZ\x90\x00\x03".str_repeat("\x00", 200))]])->assertSessionHasErrors('files');
    $this->post('/portal/requests', ['subject' => 'Fault', 'body' => 'See files', 'files' => array_map(fn (int $n): UploadedFile => ($this->png)("{$n}.png"), range(1, 11))])->assertSessionHasErrors('files');
    expect(ServiceRequest::query()->exists())->toBeFalse()->and(StoredFile::query()->exists())->toBeFalse();
});

it('stops files at 100 MB a day, says when it goes on, and still takes the text', function () {
    deskAsk($this->lena, 'Fault', ['files' => [($this->png)()]]);
    StoredFile::query()->update(['size_bytes' => 100 * 1024 * 1024]);
    $this->post('/portal/requests/1001/messages', ['body' => 'One more', 'files' => [($this->png)()]])->assertSessionHasErrors(['files' => __('servicedesk:portal.files_today', ['mb' => 100, 'time' => '10:00'])]);
    $this->post('/portal/requests/1001/messages', ['body' => 'One more'])->assertSessionHasNoErrors();
    $this->travel(25)->hours();
    $this->post('/portal/requests/1001/messages', ['files' => [($this->png)()]])->assertSessionHasNoErrors();
});

it('never opens a file of the task, a file of another customer or an address that was passed on', function () {
    $request = deskAsk($this->lena, 'Fault', ['files' => [($this->png)()]]);
    $file = ServiceMessage::query()->sole()->files()->sole();
    $this->actingAs($this->selma)->post("/tasks/{$request->issue_id}/files", ['file' => UploadedFile::fake()->image('costs.png')])->assertSessionHasNoErrors();
    $inside = IssueFile::query()->sole()->file_id;

    $this->actingAs($this->lena)->get("/portal/requests/1001/files/{$inside}")->assertNotFound();
    $this->get("/files/{$inside}")->assertNotFound();
    expect($this->get('/portal/requests/1001')->getContent())->not->toContain('costs.png');
    $address = $this->get("/portal/requests/1001/files/{$file->id}")->assertRedirect()->headers->get('Location');
    $this->get($address)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($this->tarik)->get($address)->assertNotFound();
    $this->actingAs($this->mia)->get($address)->assertNotFound();
    $this->travel(6)->minutes();
    $this->actingAs($this->lena)->get($address)->assertNotFound();
});

it('speaks the language of the customer until the person chooses another one', function () {
    $this->actingAs($this->tarik)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('strings.locale', 'de'));
    $this->put('/portal/settings', ['locale' => 'en', 'mails' => ['answer']])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->actingAs($this->tarik->refresh())->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('strings.locale', 'en'));
    expect($this->mia->refresh()->preferredLocale())->toBe('en');
    $this->put('/portal/settings', ['locale' => 'ar', 'mails' => []]);
});

it('greets with the text of the company in the language of the person, with a usual one when there is none', function () {
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('welcome', ''));
    $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => 'team', 'welcome' => ['en' => 'Welcome to Demo IT', 'de' => 'Willkommen bei Demo IT'], 'two_factor' => false])->assertSessionHasNoErrors();
    $this->actingAs($this->tarik)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->where('welcome', 'Willkommen bei Demo IT'));
});

it('asks for a second step when the company wants it', function () {
    $this->actingAs($this->amra)->put('/service-desk/settings', ['staff_names' => 'team', 'welcome' => [], 'two_factor' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->actingAs($this->lena)->get('/portal')->assertRedirect('/settings/security');
});

it('shows a person without a customer an empty portal and takes nothing', function () {
    deskAsk($this->lena);
    deskTie($this->lena)->update(['closed_at' => now()]);
    $this->actingAs($this->lena)->get('/portal')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('requests', [])->where('hasCompany', false));
    $this->post('/portal/requests', ['subject' => 'x', 'body' => 'x'])->assertSessionHasErrors();
    $this->get('/portal/requests/1001')->assertNotFound();
});

it('answers 404 for every page of staff in this module, also when it stands in an address', function () {
    $request = deskAsk($this->lena);
    $pages = collect(Route::getRoutes()->getRoutes())->filter(fn ($r): bool => str_starts_with($r->uri(), 'service-desk') && ! str_contains($r->uri(), 'mails/'));
    expect($pages->count())->toBeGreaterThan(12);
    foreach ($pages as $page) {
        $address = strtr($page->uri(), ['{item}' => $request->id, '{company}' => $this->demo, '{contact}' => $request->contact_id, '{account}' => deskTie($this->lena)->id, '{message}' => ServiceMessage::query()->sole()->id]);
        $address = (string) preg_replace('/\{\w+\}/', $request->id, $address);
        expect($this->actingAs($this->lena)->call($page->methods()[0], "/{$address}")->getStatusCode())->toBe(404, $address);
    }
});

it('keeps in the audit log that a file with malware came from the portal, though nothing of the message is kept', function () {
    $request = deskAsk($this->lena);
    [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($theirs, "stream: Win.Test.Synthetic FOUND\0");
    stream_socket_shutdown($theirs, STREAM_SHUT_WR);
    app()->bind(MalwareScan::class, fn (): MalwareScan => new MalwareScan('unix:///fake', 5, fn () => $ours));
    $this->actingAs($this->lena)->post('/portal/requests/1001/messages', ['body' => 'See picture', 'files' => [($this->png)('fault.png')]])
        ->assertSessionHasErrors(['files' => 'fault.png: '.__('core:files.error_infected')]);

    $entry = AuditEntry::query()->where('action', 'files.refused')->sole();
    expect($entry->actor_id)->toBe($this->lena->id)->and((string) json_encode($entry->context))->toContain('infected')->not->toContain('fault')
        ->and($request->messages()->count())->toBe(1)->and(StoredFile::query()->exists())->toBeFalse();
});

it('shows staff the name of a file without marks that disguise it', function () {
    $kind = deskKind('Fault', [deskQuestion('file', 'Picture')]);
    $question = $kind->questions[0]['id'];
    $request = deskAsk($this->lena, 'Fault', ['request_type_id' => $kind->id, 'answer_files' => [$question => [($this->png)("fault\u{202E}gpj.png")]]]);
    expect($request->answers[0]['value'])->toBe('faultgpj.png');

    $refused = $this->actingAs($this->lena)->postJson("/portal/requests/{$request->number}/messages", ['files' => [UploadedFile::fake()->createWithContent("picture\u{202E}gnp.png", 'not a picture')]])->assertUnprocessable();
    expect($refused->json('errors.files.0'))->toStartWith('picturegnp.png: ');
});
