<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\Preview;
use App\Models\AuditEntry;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Product\Domain\AnswerMail;
use Modules\Product\Domain\ContactIdeas;
use Modules\Product\Domain\Idea;
use Modules\Product\Domain\IdeaMail;
use Modules\Product\Domain\IdeaNotice;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\IdeaVote;
use Modules\Product\Domain\PersonalIdeas;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;

require_once __DIR__.'/world.php';
require_once __DIR__.'/../../ServiceDesk/tests/desk.php';

/*
 * S-2071: ideas of customers in the portal. Lena and Mia are contacts of Demo d.o.o., Tarik is one of Muster GmbH.
 */

beforeEach(function () {
    pdWorld();
    $this->amra = deskUser('admin', 'Amra Admin');
    config(['queue.default' => 'sync']);
    Notification::fake();
    // Each request starts anew, as on a server.
    Event::listen(RequestHandled::class, function (RequestHandled $event): void {
        $event->request->route()?->flushController();
        app()->forgetScopedInstances();
    });
    app(TenantModules::class)->enable('servicedesk');
    app()->forgetScopedInstances();
    $this->product = pdProduct();
    $this->product->update(['portal_open' => true]);
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster Handel GmbH', 'de');
    [$this->lenaCard, $this->tarikCard] = [deskContact($this->demo, 'Lena'), deskContact($this->muster, 'Tarik')];
    $this->lena = deskPerson($this->lenaCard);
    $this->mia = deskPerson(deskContact($this->demo, 'Mia'));
    $this->tarik = deskPerson($this->tarikCard);
    // Selma decides and may see customers, Emir may not.
    $this->selma = pdUser('Selma2', ['product.view', 'product.manage', 'product.ideas.submit', 'product.ideas.manage', 'crm.view']);
    $this->send = fn (User $who, string $title = 'Export of orders as a table', array $more = []): TestResponse => $this->actingAs($who)->post('/portal/ideas', ['product_id' => $this->product->id, 'title' => $title, 'description' => 'We type them off by hand.', ...$more]);
    $this->sent = function (User $who, string $title = 'Export of orders as a table'): Idea {
        ($this->send)($who, $title)->assertSessionHasNoErrors()->assertRedirect();

        return Idea::query()->where('title', $title)->sole();
    };
    $this->address = fn (Idea $idea): string => "/products/{$this->product->id}/ideas/{$idea->id}";
    $this->mark = fn (Idea $idea, string $title): TestResponse => $this->actingAs($this->selma)->put(($this->address)($idea).'/outside', ['outside' => true, 'title' => $title])->assertSessionHasNoErrors();
});

it('takes an idea of a customer: she and her colleague follow it, staff find it with the customer beside it', function () {
    $idea = ($this->sent)($this->lena);
    $this->get("/portal/ideas/{$idea->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Product::portal/Idea', false)
        ->where('idea.title', 'Export of orders as a table')->where('idea.description', 'We type them off by hand.')->where('idea.state', 'new')->where('idea.ours', true)->where('idea.voted', true)->where('idea.votes', null));
    $this->actingAs($this->mia)->get('/portal/ideas')->assertInertia(fn (AssertableInertia $p) => $p->component('Product::portal/Ideas', false)->has('ideas', 1)->where('ideas.0.title', 'Export of orders as a table')->where('ideas.0.voted', false));
    // Another customer finds nothing of it, and knows nothing of it either.
    $this->actingAs($this->tarik)->get('/portal/ideas')->assertInertia(fn (AssertableInertia $p) => $p->where('ideas', []));
    $this->get("/portal/ideas/{$idea->id}")->assertNotFound();
    $this->post("/portal/ideas/{$idea->id}/vote")->assertNotFound();

    $this->actingAs($this->selma)->get("/products/{$this->product->id}/ideas?state=new")->assertInertia(fn (AssertableInertia $p) => $p->where('ideas.0.id', $idea->id)->where('ideas.0.company', 'Demo d.o.o.')->where('ideas.0.from_customer', true)->where('ideas.0.customers', 1));
    $this->get(($this->address)($idea))->assertInertia(fn (AssertableInertia $p) => $p->where('asked.0.company', 'Demo d.o.o.')->where('asked.0.contact', $this->lena->name)->where('may.change', false));
    // The words are the customer's: nobody else changes them.
    $this->put(($this->address)($idea), ['title' => 'Something else'])->assertForbidden();
    // Who may not see customers reads neither the customer nor the person, nowhere in the answer.
    foreach (["/products/{$this->product->id}/ideas", ($this->address)($idea)] as $page) {
        expect($this->actingAs($this->emir)->get($page)->assertOk()->getContent())->toContain('Export of orders')->not->toContain('Demo d.o.o.')->not->toContain($this->lena->name);
    }
});

it('shows a marked idea of another customer by its title for outside, state and answer alone', function () {
    $idea = ($this->sent)($this->lena, 'Dark mode for the night shift in Travnik');
    $this->actingAs($this->selma)->put(($this->address)($idea).'/state', ['state' => 'planned', 'answer' => 'Comes in spring.', 'internal_note' => 'Demo pays for it']);
    $this->actingAs($this->selma)->post(($this->address)($idea).'/files', ['file' => UploadedFile::fake()->create('offer-demo.txt', 1, 'text/plain')]);
    ($this->mark)($idea, 'Dark mode');

    foreach (['/portal/ideas', "/portal/ideas/{$idea->id}"] as $page) {
        $content = $this->actingAs($this->tarik)->get($page)->assertOk()->getContent();
        expect($content)->toContain('Dark mode')->toContain('Comes in spring.');
        foreach (['Demo d.o.o.', 'night shift', 'We type them', 'Demo pays', $this->lena->name, $this->demo, $this->lena->id, 'offer-demo', 'Selma2', $this->product->key.'"'] as $inside) {
            expect($content)->not->toContain($inside);
        }
    }
    $this->post("/portal/ideas/{$idea->id}/vote")->assertRedirect();
    $this->post("/portal/ideas/{$idea->id}/vote")->assertRedirect();
    $this->get("/portal/ideas/{$idea->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('idea.voted', true)->where('idea.votes', null)->where('idea.ours', false)->missing('idea.description')->missing('idea.by')->missing('idea.at'));
    // The number only when the product shows it, and who voted never.
    $this->product->update(['portal_votes' => true]);
    $this->get("/portal/ideas/{$idea->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('idea.votes', 2));
    // Lena still reads her own words, and no internal note.
    expect($this->actingAs($this->lena)->get("/portal/ideas/{$idea->id}")->getContent())->toContain('night shift')->not->toContain('Demo pays')->not->toContain('offer-demo')->not->toContain('Muster');
    // Two customers want it now.
    $this->actingAs($this->selma)->get(($this->address)($idea))->assertInertia(fn (AssertableInertia $p) => $p->where('idea.customers', 2)->where('asked.1.company', 'Muster Handel GmbH')->where('asked.1.voted', true));
    $this->actingAs($this->tarik)->delete("/portal/ideas/{$idea->id}/vote")->assertRedirect();
    expect(IdeaVote::query()->where('idea_id', $idea->id)->count())->toBe(1);
});

it('answers 404 for an idea that is not marked, also where staff named the customer on it', function () {
    $idea = app(Ideas::class)->suggest($this->product, 'Raise the price for Demo', 'They will not notice', $this->demo, $this->lenaCard->id, $this->selma);
    expect($this->actingAs($this->lena)->get('/portal/ideas')->getContent())->not->toContain('Raise the price');
    $this->get("/portal/ideas/{$idea->id}")->assertNotFound();
    $this->post("/portal/ideas/{$idea->id}/vote")->assertNotFound();
    $this->get(($this->address)($idea))->assertNotFound();
    // Taken back it is gone at once, and a product that is closed for ideas shows those of others no more.
    ($this->mark)($idea, 'A new price list');
    $this->actingAs($this->lena)->get("/portal/ideas/{$idea->id}")->assertOk();
    $this->product->update(['portal_open' => false]);
    $this->get("/portal/ideas/{$idea->id}")->assertNotFound();
    $this->product->update(['portal_open' => true]);
    $this->actingAs($this->selma)->put(($this->address)($idea).'/outside', ['outside' => false])->assertSessionHasNoErrors();
    $this->actingAs($this->lena)->get("/portal/ideas/{$idea->id}")->assertNotFound();
    Sanctum::actingAs($this->lena, ['product:read']);
    $this->getJson("/api/v1/products/{$this->product->id}/ideas/{$idea->id}")->assertNotFound();
});

it('refuses the eleventh idea within an hour with a sentence at the form', function () {
    foreach (range(1, 10) as $n) {
        ($this->send)($this->lena, "Wish {$n}")->assertSessionHasNoErrors();
    }
    ($this->send)($this->lena, 'Wish 11')->assertRedirect()->assertSessionHasErrors('title');
    expect(session('errors')->first('title'))->toContain('10')->toContain('11:00')->and(Idea::query()->count())->toBe(10);
    // Her colleague and another customer are not held up, and she goes on an hour later.
    ($this->send)($this->mia, 'Wish of Mia')->assertSessionHasNoErrors();
    $this->travel(61)->minutes();
    ($this->send)($this->lena, 'Wish 11')->assertSessionHasNoErrors();
});

it('takes an idea only for an own customer and an open product', function () {
    $closed = pdProduct('Backoffice', 'BCK', []);
    ($this->send)($this->lena, 'One', ['product_id' => $closed->id])->assertSessionHasErrors('product_id');
    ($this->send)($this->lena, 'Two', ['company_id' => $this->muster])->assertSessionHasErrors('company_id');
    ($this->send)($this->lena, '')->assertSessionHasErrors('title');
    // With two customers she says for which one.
    deskPerson(deskContact($this->muster, 'Lena', $this->lena->email));
    ($this->send)($this->lena, 'Three')->assertSessionHasErrors('company_id');
    ($this->send)($this->lena, 'Three', ['company_id' => $this->muster])->assertSessionHasNoErrors();
    expect(Idea::query()->sole()->company_id)->toBe($this->muster);
    expect($this->actingAs($this->lena)->get('/portal/ideas')->getContent())->not->toContain('Backoffice');
});

it('keeps ideas and votes when the account ends, and mails the contact no more', function () {
    $idea = ($this->sent)($this->lena);
    $this->actingAs($this->selma)->getJson(($this->address)($idea).'/audience')->assertJsonPath('people', [])->assertJsonPath('contacts.0.reachable', true)->assertJsonPath('contacts.0.voted', false);
    app(PortalAccounts::class)->close(deskTie($this->lena), null, $this->amra);
    $this->getJson(($this->address)($idea).'/audience')->assertJsonPath('contacts.0.reachable', false)->assertJsonPath('contacts.0.ended', true);
    $this->put(($this->address)($idea).'/state', ['state' => 'planned', 'contacts' => [$this->lenaCard->id]])->assertSessionHasErrors('contacts');
    // An account the company closed counts like an access that ended.
    PortalAccount::query()->update(['closed_at' => null]);
    $this->lena->forceFill(['deactivated_at' => now()])->save();
    $this->getJson(($this->address)($idea).'/audience')->assertJsonPath('contacts.0.ended', true);
    $this->put(($this->address)($idea).'/state', ['state' => 'planned'])->assertSessionHasNoErrors();
    Notification::assertNotSentTo($this->lena, IdeaNotice::class);
    Notification::assertSentOnDemandTimes(AnswerMail::class, 0);
    $this->actingAs($this->mia)->get("/portal/ideas/{$idea->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('idea.state', 'planned'));
    expect(IdeaVote::query()->sole()->company_id)->toBe($this->demo);
});

it('offers a contact who voted for the mail without choosing them, and never mails them the words of another customer', function () {
    $idea = ($this->sent)($this->lena);
    ($this->mark)($idea, 'Export for everybody');
    $this->actingAs($this->tarik)->post("/portal/ideas/{$idea->id}/vote");
    $this->actingAs($this->selma)->getJson(($this->address)($idea).'/audience')->assertJsonCount(2, 'contacts')->assertJsonPath('contacts.1.id', $this->tarikCard->id)->assertJsonPath('contacts.1.voted', true);
    $this->put(($this->address)($idea).'/state', ['state' => 'planned', 'contacts' => [$this->tarikCard->id]])->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(AnswerMail::class, 1);
    Notification::assertSentOnDemand(AnswerMail::class, function (AnswerMail $mail, array $channels, AnonymousNotifiable $to): bool {
        $message = $mail->toMail($to);
        expect($to->routes['mail'])->toBe('tarik@example.com')->and($message->subject)->toContain('Export for everybody')->and($message->subject.implode(' ', $message->introLines))->not->toContain('orders as a table');

        return true;
    });
    // What he is handed out about himself does not hold them either, and Lena reads her own.
    $of = fn (string $tag, string $class) => collect(app()->tagged($tag))->sole(fn ($r): bool => $r instanceof $class);
    expect(json_encode([$of(PersonalRecords::TAG, PersonalIdeas::class)->export($this->tarik), $of(ContactRecords::TAG, ContactIdeas::class)->export('tarik@example.com')]))->toContain('Export for everybody')->not->toContain('orders as a table')
        ->and($of(ContactRecords::TAG, ContactIdeas::class)->export('lena@example.com')['asked_for'][0]['title'])->toBe('Export of orders as a table');
    // Not shown any more, he is not offered; named by the team, he cannot be written to without a title for him.
    $idea->refresh()->update(['outside' => false]);
    $this->getJson(($this->address)($idea).'/audience')->assertJsonCount(1, 'contacts');
    $idea->update(['outside_title' => null]);
    app(Ideas::class)->ask($idea, $this->muster, $this->tarikCard->id, $this->selma);
    $this->getJson(($this->address)($idea).'/audience')->assertJsonPath('contacts.1.reachable', false)->assertJsonPath('contacts.1.untitled', true);
    // An app says with a scope of its own what customers read.
    Sanctum::actingAs($this->selma, ['product:read', 'product:write', 'crm:read']);
    $this->putJson("/api/v1/products/{$this->product->id}/ideas/{$idea->id}/state", ['state' => 'done'])->assertForbidden();
});

it('lets who decides open a product and mark an idea, and nobody else', function () {
    $idea = ($this->sent)($this->lena);
    $portal = "/products/{$this->product->id}/portal";
    $this->actingAs($this->emir)->put($portal, ['open' => false, 'votes' => false])->assertForbidden();
    $this->put(($this->address)($idea).'/outside', ['outside' => true, 'title' => 'X'])->assertForbidden();
    $this->actingAs($this->selma)->put(($this->address)($idea).'/outside', ['outside' => true])->assertSessionHasErrors('title');
    $this->put($portal, ['open' => true, 'votes' => true])->assertSessionHasNoErrors();
    expect($this->product->refresh()->portal_votes)->toBeTrue();
    // Customers read the name of an open product: it is changed by who may show things outside.
    $this->put("/products/{$this->product->id}", ['name' => 'Another name', 'key' => 'ORD'])->assertSessionHasErrors('product');
    ($this->mark)($idea, 'Export');
    expect(AuditEntry::query()->where('action', 'product.idea_outside')->count())->toBe(1);
    // Taking back works without a license too, opening and marking do not.
    pdEndLicense();
    $this->actingAs($this->selma)->put(($this->address)($idea).'/outside', ['outside' => true, 'title' => 'Again'])->assertForbidden();
    $this->put(($this->address)($idea).'/outside', ['outside' => false])->assertSessionHasNoErrors();
    $this->put($portal, ['open' => true, 'votes' => false])->assertForbidden();
    $this->put($portal, ['open' => false, 'votes' => false])->assertSessionHasNoErrors();
    expect($this->product->refresh()->portal_open)->toBeFalse()->and($idea->refresh()->outside)->toBeFalse();
});

it('shows the entry in the portal only where there is something, and no page without the portal', function () {
    $entry = fn (User $who) => $this->actingAs($who)->get('/portal')->assertOk()->inertiaProps('portalEntries');
    expect($entry($this->lena))->toBe([['href' => '/portal/ideas', 'text' => 'Ideas']]);
    $this->get('/portal/ideas')->assertInertia(fn (AssertableInertia $p) => $p->where('ideas', [])->where('products', [['id' => $this->product->id, 'name' => 'Order App']]));
    ($this->sent)($this->lena);
    $this->product->update(['portal_open' => false]);
    // Her own idea stays to be read, and nothing new is taken.
    expect($entry($this->lena))->toHaveCount(1)->and($entry($this->tarik))->toBe([]);
    ($this->send)($this->lena, 'More')->assertSessionHasErrors('product_id');
    app(TenantModules::class)->disable('product');
    app()->forgetScopedInstances();
    expect($entry($this->lena))->toBe([]);
    $this->get('/portal/ideas')->assertNotFound();
    app(TenantModules::class)->enable('product');
    app(TenantModules::class)->disable('servicedesk');
    app()->forgetScopedInstances();
    $this->get('/portal/ideas')->assertNotFound();
    $this->actingAs($this->selma)->get("/products/{$this->product->id}/ideas")->assertInertia(fn (AssertableInertia $p) => $p->where('customer_portal.there', false));
});

it('gives the pages to nobody of the company, and lets who looks as a contact change nothing', function () {
    $idea = ($this->sent)($this->lena);
    $this->actingAs($this->emir)->get('/portal/ideas')->assertNotFound();
    $this->post("/portal/ideas/{$idea->id}/vote")->assertNotFound();
    // Amra looks as Mia: she reads, and does not vote for her.
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    app(Preview::class)->start(app('session')->driver(), $this->amra, $this->mia);
    $this->get("/portal/ideas/{$idea->id}")->assertOk();
    $this->post("/portal/ideas/{$idea->id}/vote")->assertForbidden();
    expect(IdeaVote::query()->where('user_id', $this->mia->id)->count())->toBe(0);
});

it('hands out and takes away the words of a person who is erased', function () {
    Storage::fake('local');
    $idea = ($this->sent)($this->lena, 'Call me, Lena, under 061');
    ($this->mark)($idea, 'Call back');
    $this->actingAs($this->mia)->post("/portal/ideas/{$idea->id}/vote");
    $contacts = array_column($this->actingAs($this->selma)->getJson(($this->address)($idea).'/audience')->json('contacts'), 'id');
    $this->put(($this->address)($idea).'/state', ['state' => 'planned', 'contacts' => $contacts])->assertSessionHasNoErrors();
    expect(IdeaMail::query()->pluck('title')->all())->toBe(['Call me, Lena, under 061', 'Call me, Lena, under 061']);
    $of = fn (string $tag, string $class) => collect(app()->tagged($tag))->sole(fn ($r): bool => $r instanceof $class);
    $person = $of(PersonalRecords::TAG, PersonalIdeas::class);
    expect($person->export($this->lena)['ideas'][0]['text'])->toBe('We type them off by hand.');
    $person->forget($this->lena, $this->lena->name);
    $of(ContactRecords::TAG, ContactIdeas::class)->forget('lena@example.com');
    $idea->refresh();
    expect($idea->description)->toBeNull()->and($idea->title)->toBe('Call back')->and($idea->company_id)->toBe($this->demo)->and(IdeaVote::query()->where('user_id', $this->lena->id)->sole()->contact_id)->toBeNull();
    // Nor do they stay in the log or with a mail to a colleague.
    expect(IdeaMail::query()->sole()->title)->toBe('Call back');
    $this->delete(($this->address)($idea))->assertSessionHasNoErrors();
    expect(AuditEntry::query()->where('action', 'product.idea_deleted')->count())->toBe(1)->and(AuditEntry::query()->get()->map(fn (AuditEntry $e): string => (string) json_encode($e->contextData()))->implode(' '))->not->toContain('Call me, Lena');
});
