<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Models\AuditEntry;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Product\Domain\AnswerMail;
use Modules\Product\Domain\IdeaMail;
use Modules\Product\Domain\IdeaNotice;
use Modules\Product\Domain\Ideas;
use Modules\Product\Domain\SendIdeaMail;

require_once __DIR__.'/world.php';

/*
 * S-2072: one answer for everybody who asked for an idea.
 */

beforeEach(function () {
    pdWorld();
    app(TenantContext::class)->current()->update(['default_locale' => 'bs']);
    $this->product = pdProduct();
    // Selma leads the product; Lena does the same and may see customers too.
    $this->lena = pdUser('Lena', ['product.view', 'product.ideas.submit', 'product.ideas.manage', 'crm.view']);
    $this->weber = Contact::query()->create(['company_id' => $this->company->id, 'first_name' => 'Eva', 'last_name' => 'Weber', 'email_normalized' => 'weber@muster.example']);
    $ideas = app(Ideas::class);
    $this->idea = $ideas->suggest($this->product, 'Scan *the* barcode', null, null, null, $this->emir);
    $ideas->vote($this->idea, $this->selma);
    $ideas->ask($this->idea, $this->company->id, $this->weber->id, $this->lena);
    $this->url = "/api/v1/products/{$this->product->id}/ideas/{$this->idea->id}";
    $this->as = fn (User $user, array $scopes = ['product:read', 'product:write', 'product:share', 'crm:read']) => Sanctum::actingAs($user, $scopes);
    // Mails go out at once, also where the environment has a queue.
    config(['queue.default' => 'sync']);
    Notification::fake();
});

it('shows who is told and tells each of them once, in their language', function () {
    ($this->as)($this->lena);
    $this->getJson("{$this->url}/audience")->assertOk()->assertExactJson(['people' => ['Emir', 'Selma'], 'contacts' => [['id' => $this->weber->id, 'name' => 'Eva Weber', 'company' => 'Muster GmbH', 'reachable' => true, 'voted' => false, 'ended' => false, 'untitled' => false]]]);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => "Comes in the *second* quarter\nWe tell you", 'contacts' => [$this->weber->id]])->assertOk()->assertJson(['people' => 2, 'mails' => 1]);
    Notification::assertSentTo($this->emir, IdeaNotice::class);
    Notification::assertSentTo($this->selma, IdeaNotice::class);
    Notification::assertNotSentTo($this->lena, IdeaNotice::class);
    Notification::assertSentOnDemandTimes(AnswerMail::class, 1);
    Notification::assertSentOnDemand(AnswerMail::class, function (AnswerMail $mail, array $channels, AnonymousNotifiable $to): bool {
        $message = $mail->toMail($to);
        $text = implode("\n", $message->introLines);
        // The language of the customer around it, and the answer as it was written, with its signs as signs.
        expect($to->routes['mail'])->toBe('weber@muster.example')->and($message->subject)->toContain('Scan *the* barcode')->and($text)->toContain('is planned')->toContain('Comes in the \*second\* quarter')->toContain('We tell you')
            ->not->toContain('Emir')->not->toContain('Selma');

        return true;
    });
    expect(IdeaMail::query()->sole()->status)->toBe('sent')->and(AuditEntry::query()->where('action', 'product.idea_changed')->sole()->contextData())->toMatchArray(['state' => 'planned', 'mails' => '1']);
    // The same once more is no news.
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => "Comes in the *second* quarter\nWe tell you"])->assertJson(['people' => 0, 'mails' => 0]);
});

it('mails nobody who was not chosen', function () {
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'considered'])->assertOk()->assertJson(['people' => 2, 'mails' => 0]);
    Notification::assertSentOnDemandTimes(AnswerMail::class, 0);
});

it('asks for an answer when an idea is declined', function () {
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'declined', 'internal_note' => 'No'])->assertUnprocessable()->assertJsonValidationErrors(['answer' => 'Those who asked will read it: write an answer.']);
    expect($this->idea->refresh()->state)->toBe('new');
});

it('keeps the internal note with those who decide', function () {
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'declined', 'answer' => 'Not in this product', 'internal_note' => 'Too expensive for one customer', 'contacts' => [$this->weber->id]])->assertOk();
    $this->getJson($this->url)->assertJsonPath('inside.internal_note', 'Too expensive for one customer')->assertJsonPath('idea.answer', 'Not in this product');
    Notification::assertSentOnDemand(AnswerMail::class, fn (AnswerMail $mail): bool => ! str_contains(serialize($mail), 'Too expensive'));
    Notification::assertSentTo($this->emir, IdeaNotice::class, fn (IdeaNotice $n): bool => ! str_contains(serialize($n), 'Too expensive'));
    ($this->as)($this->emir);
    $text = $this->getJson($this->url)->assertOk()->getContent().$this->getJson("/api/v1/products/{$this->product->id}/ideas")->getContent();
    expect($text)->toContain('Not in this product')->not->toContain('Too expensive')
        ->and((string) $this->actingAs($this->emir)->get("/products/{$this->product->id}/ideas/{$this->idea->id}")->getContent())->not->toContain('Too expensive');
});

it('says when a contact cannot be reached, and sends nothing at all then', function () {
    $this->weber->update(['email_normalized' => null]);
    ($this->as)($this->lena);
    $this->getJson("{$this->url}/audience")->assertJsonPath('contacts.0.reachable', false);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$this->weber->id]])->assertUnprocessable()->assertJsonValidationErrors('contacts');
    expect($this->idea->refresh()->state)->toBe('new');
    Notification::assertNothingSent();
});

it('mails only contacts who asked, and only to addresses the company allows', function () {
    $other = Company::query()->create(['number' => 'C-00002', 'name' => 'Demo d.o.o.', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'bs', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
    $stranger = Contact::query()->create(['company_id' => $other->id, 'last_name' => 'Other', 'email_normalized' => 'other@demo.example']);
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$stranger->id]])->assertUnprocessable()->assertJsonValidationErrors('contacts');
    app(Settings::class)->save('core', [...app(Settings::class)->values('core'), 'external_share_domains' => 'demo.example'], $this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$this->weber->id]])->assertUnprocessable()->assertJsonValidationErrors('contacts');
    expect(IdeaMail::query()->count())->toBe(0);
});

it('lets nobody without the right answer, and no app without the scope for outside', function () {
    ($this->as)($this->emir);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => 'Soon'])->assertForbidden();
    $this->getJson("{$this->url}/audience")->assertForbidden();
    // Selma may decide and may not see customers: she tells the team and reaches nobody outside.
    ($this->as)($this->selma);
    $this->getJson("{$this->url}/audience")->assertJsonPath('contacts', []);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$this->weber->id]])->assertForbidden();
    ($this->as)($this->lena, ['product:read', 'product:write']);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$this->weber->id]])->assertForbidden();
    Notification::assertNothingSent();
    $this->putJson("{$this->url}/state", ['state' => 'planned'])->assertOk();
});

it('forgets the mails to a contact with the contact', function () {
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => 'Soon', 'contacts' => [$this->weber->id]])->assertOk();
    $area = collect(app()->tagged(ContactRecords::TAG))->first(fn (ContactRecords $r): bool => $r->area() === 'product');
    expect($area->export('weber@muster.example')['answers'][0])->toMatchArray(['title' => 'Scan *the* barcode', 'answer' => 'Soon']);
    $area->forget('weber@muster.example');
    expect(IdeaMail::query()->count())->toBe(0);
});

it('mails the same answer once, however often it is sent, and a new one again', function () {
    ($this->as)($this->lena);
    $say = fn (string $state, string $answer): int => $this->putJson("{$this->url}/state", ['state' => $state, 'answer' => $answer, 'contacts' => [$this->weber->id]])->assertOk()->json('mails');
    expect([$say('planned', 'Soon'), $say('planned', 'Soon'), $say('planned', 'In spring'), $say('done', 'In spring'), $say('done', 'In spring')])->toBe([1, 0, 1, 1, 0]);
    Notification::assertSentOnDemandTimes(AnswerMail::class, 3);
    // One that did not arrive may be sent again.
    IdeaMail::query()->latest('id')->firstOrFail()->update(['status' => 'failed']);
    expect($say('done', 'In spring'))->toBe(1);
});

it('lets nobody send answers without an end', function () {
    ($this->as)($this->lena);
    foreach (range(1, 20) as $n) {
        $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => "Answer {$n}"])->assertOk();
    }
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => 'One more'])->assertTooManyRequests();
});

it('names no customer to an app that may not read customers', function () {
    ($this->as)($this->lena, ['product:read', 'product:write', 'product:share']);
    $this->getJson($this->url)->assertOk()->assertJsonPath('asked', [])->assertJsonPath('idea.customers', 1);
    $this->getJson("{$this->url}/audience")->assertJsonPath('contacts', []);
    $this->getJson("/api/v1/products/{$this->product->id}/ideas/contacts?company_id={$this->company->id}")->assertForbidden();
    $this->postJson("{$this->url}/customers", ['company_id' => $this->company->id])->assertForbidden();
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'contacts' => [$this->weber->id]])->assertForbidden();
    ($this->as)($this->lena, ['product:read', 'crm:read']);
    $this->getJson($this->url)->assertJsonPath('asked.0.company', 'Muster GmbH');
});

it('sends no mail that waited while the policy changed, and none to a contact that was forgotten', function () {
    Queue::fake();
    ($this->as)($this->lena);
    $this->putJson("{$this->url}/state", ['state' => 'planned', 'answer' => 'Soon', 'contacts' => [$this->weber->id]])->assertOk();
    $mail = IdeaMail::query()->sole();
    $job = new SendIdeaMail($this->tenant->id, $mail->id);
    app(Settings::class)->save('core', [...app(Settings::class)->values('core'), 'external_share_domains' => 'demo.example'], $this->lena);
    app()->call([$job, 'handle']);
    expect($mail->refresh()->status)->toBe('failed');

    app(Settings::class)->save('core', [...app(Settings::class)->values('core'), 'external_share_domains' => ''], $this->lena);
    $mail->update(['status' => 'queued']);
    collect(app()->tagged(ContactRecords::TAG))->first(fn (ContactRecords $r): bool => $r->area() === 'product')->forget('weber@muster.example');
    app()->call([$job, 'handle']);
    Notification::assertNothingSent();
    expect(IdeaMail::query()->count())->toBe(0);
});
