<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Ai\Answer;
use App\Ai\Gateway;
use App\Authorization\RoleManager;
use App\Automation\Happened;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\SharedLink;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactData;
use App\Privacy\ContactRecords;
use App\Privacy\PeopleData;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use App\Users\PersonLeft;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\RuleNotice;
use Modules\Automation\Domain\Run;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\ApprovalNotice;
use Modules\AutomationPro\Domain\AsksInPortal;
use Modules\AutomationPro\Domain\ContactQuestions;
use Modules\AutomationPro\Domain\PersonalVotes;
use Modules\AutomationPro\Domain\ProSteps;
use Modules\AutomationPro\Domain\Question;
use Modules\AutomationPro\Domain\QueuedQuestions;
use Modules\AutomationPro\Domain\SendQuestion;
use Modules\AutomationPro\Domain\StepMail;
use Modules\Crm\Contracts\ProspectErased;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Projects\Domain\ProjectMember;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTypes;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../ServiceDesk/tests/desk.php';

/*
 * S-2000: a contact of the customer approves in the portal or by a link.
 */

const ASKED = 'May we restart the server on Friday 5 March 2027 at 18:00?';

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    foreach (['automation', 'automation_pro'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    app()->forgetScopedInstances();
    $this->selma = deskUser('service_agent', 'Selma Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    $this->muster = deskCustomer('Muster GmbH', 'de');
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->mia = deskContact($this->demo, 'Mia');
    $this->tarik = deskPerson(deskContact($this->muster, 'Tarik'));
    [$this->project] = deskProject($this->demo, 'Support Demo', $this->selma);
    deskPlace($this->demo, $this->project->id);
});

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function custStep(array $more = []): array
{
    return ['step' => '', 'asks' => 'customer', 'who' => [], 'contacts' => '', 'question' => ASKED, 'mode' => 'one', 'days' => '3', ...$more];
}

/** @param  array<string, mixed>  ...$steps */
function custRule(array ...$steps): Rule
{
    $say = fn (string $text): array => ['do' => 'work.comment', 'settings' => ['text' => $text]];
    $settings = [...$steps[0], 'more' => array_slice($steps, 1), 'subject' => 'Internal: {{task.title}}', 'then' => [$say('Yes')], 'else' => [$say('No')]];

    return custSave(['do' => 'automation_pro.approve', 'settings' => $settings]);
}

/** @param  array<string, mixed>  ...$steps */
function custSave(array ...$steps): Rule
{
    $name = 'Rule '.(Rule::query()->count() + 1);
    test()->flushSession()->actingAs(test()->amra)->post('/automation', ['name' => $name, 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors()->assertRedirect();
    $rule = Rule::query()->where('name', $name)->sole();
    test()->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    return $rule->refresh();
}

/** @return list<array{to: string, url: string, text: string}> questions that were mailed */
function custMails(): array
{
    $mails = [];
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $kinds) {
        foreach ($kinds[StepMail::class] ?? [] as $sent) {
            $mail = $sent['notification']->toMail($sent['notifiable']);
            $mails[] = ['to' => $sent['notifiable']->routes['mail'], 'url' => (string) $mail->actionUrl, 'text' => implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines])];
        }
    }

    return $mails;
}

/** Somebody who is not signed in. */
function custGuest(): void
{
    auth()->forgetGuards();
    app()->forgetScopedInstances();
    test()->flushSession();
}

/** @param array<string, mixed> $data */
function custSays(string $url, string $what, array $data = []): TestResponse
{
    custGuest();

    return test()->post("{$url}/{$what}", ['name' => 'Lena Weber', 'comment' => '', 'seen' => Question::query()->latest('id')->firstOrFail()->shown_hash, ...$data]);
}

it('asks who sent the request by a link of their own, and goes on with the yes', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $mail = custMails()[0];
    expect(custMails())->toHaveCount(1)->and($mail['to'])->toBe($this->lena->email)->and($mail['text'])->toContain('restart the server');
    custGuest();
    // Opening it, also by a program that checks mails, decides nothing.
    $this->withHeader('User-Agent', 'curl/8')->get($mail['url']);
    $this->withHeader('User-Agent', 'Mozilla/5.0 Firefox/130.0')->get($mail['url'])->assertOk()->assertHeader('X-Robots-Tag')->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertInertia(fn (AssertableInertia $p) => $p->component('AutomationPro::Shared', false)->where('text', ASKED)->where('open', true)->where('state', '')
            ->where('note', fn (string $note): bool => str_contains($note, 'cannot check who you are'))
            // Nothing else of the approval: no subject, no step, nobody of the company.
            ->missing('subject')->missing('steps')->missing('asked_by'));
    // As for every shared link, only a sent form changes something.
    $this->get($mail['url'].'/approve')->assertNotFound();
    expect(Question::query()->sole()->approved)->toBeNull();

    custSays($mail['url'], 'approve', ['comment' => 'Go ahead'])->assertSessionHasNoErrors()->assertRedirect($mail['url']);
    $question = Question::query()->sole();
    expect($question->approved)->toBeTrue()->and($question->name)->toBe('Lena Weber')->and($question->comment)->toBe('Go ahead')->and($question->via)->toBe('link')
        ->and($question->decided_at?->toIso8601ZuluString())->toBe('2027-03-01T09:00:00Z')->and($question->shown['text'])->toBe(ASKED)->and($question->shown_hash)->toBe(Question::hash($question->shown))
        ->and($question->ip_prefix)->toBe('127.0.0.0')->and($question->shared_link_id)->not->toBeNull()
        ->and(DB::table('automation_questions')->value('shown'))->not->toContain('restart')->and(DB::table('automation_questions')->value('comment'))->not->toContain('ahead')
        ->and(Approval::query()->sole()->status)->toBe('approved')->and(IssueComment::query()->pluck('body')->all())->toBe(['Yes']);
    $entry = AuditEntry::query()->where('action', 'automation_pro.customer_approved')->sole();
    expect($entry->context)->toContain($question->shown_hash);
    // It shows the decision and takes no other one.
    $this->get($mail['url'])->assertInertia(fn (AssertableInertia $p) => $p->where('open', false)->where('state', fn (string $s): bool => str_contains($s, 'Lena Weber'))->etc());
    custSays($mail['url'], 'refuse', ['comment' => 'No'])->assertSessionHasErrors('question');
    expect(Question::query()->sole()->approved)->toBeTrue();
    expect(fn () => $question->refresh()->update(['name' => 'Somebody else']))->toThrow(LogicException::class);
});

it('shows the question in the portal, and an answer there closes the link', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    $question = Question::query()->sole();
    custGuest();
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('questions', 1)->where('questions.0.text', ASKED)->where('questions.0.note', fn (string $n): bool => ! str_contains($n, 'link'))->etc());
    // Not for a contact of somebody else.
    custGuest();
    $this->actingAs($this->tarik)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('questions', 0)->etc());
    $this->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash])->assertNotFound();
    custGuest();
    $this->actingAs($this->lena)->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => str_repeat('a', 64)])->assertSessionHasErrors('question');
    $this->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash])->assertSessionHasNoErrors()->assertRedirect('/portal');
    expect($question->refresh()->via)->toBe('portal')->and($question->name)->toBe($this->lena->name)->and(IssueComment::query()->pluck('body')->all())->toBe(['Yes']);
    custSays($url, 'refuse', ['comment' => 'Too late'])->assertSessionHasErrors('question');
    // Staff cannot use the address of the portal.
    custGuest();
    $this->actingAs($this->selma)->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash]);
    expect(Question::query()->sole()->via)->toBe('portal');
});

it('asks for a reason with a no, and who asked reads it', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    custSays($url, 'refuse')->assertSessionHasErrors('comment');
    custSays($url, 'refuse', ['comment' => 'Not before the audit'])->assertSessionHasNoErrors();
    expect(IssueComment::query()->pluck('body')->all())->toBe(['No']);
    custGuest();
    $this->actingAs($this->amra)->get('/approvals/'.Approval::query()->sole()->id)->assertInertia(fn (AssertableInertia $p) => $p->where('approval.steps.0.customer', true)->where('approval.steps.0.state', 'refused')
        ->where('approval.steps.0.people.0.comment', 'Not before the audit')->where('approval.steps.0.people.0.by', 'Lena Weber')->etc());
});

it('lets nobody of the company answer through the link', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    custGuest();
    $this->actingAs($this->amra)->post("{$url}/approve", ['name' => 'Lena', 'seen' => Question::query()->sole()->shown_hash])->assertSessionHasErrors('question');
    expect(Question::query()->sole()->approved)->toBeNull();
});

it('asks nobody but contacts of this customer, and keeps the refusal', function (string $address, string $action) {
    deskContact($this->demo, 'Colleague', $this->selma->email);
    if ($action === 'external_sharing.refused') {
        app(Settings::class)->save('core', ['external_share_domains' => 'other.example'], $this->amra, only: true);
    }
    custRule(custStep(['contacts' => str_replace('{selma}', $this->selma->email, $address)]));
    deskAsk($this->lena);
    expect(custMails())->toBe([])->and(Question::query()->count())->toBe(0)->and(Approval::query()->count())->toBe(0)->and(Run::query()->sole()->status)->toBe('failed')
        ->and(AuditEntry::query()->where('action', $action)->count())->toBe(1);
})->with([
    'a stranger' => ['stranger@example.com', 'automation_pro.question_refused'],
    'a contact of another customer' => ['mia@example.com, tarik@example.com', 'automation_pro.question_refused'],
    'a colleague kept as contact' => ['{selma}', 'automation_pro.question_refused'],
    'an address the policy refuses' => ['mia@example.com', 'external_sharing.refused'],
]);

it('counts silence as no, and the link says that the question is closed', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    $this->travelTo('2027-03-04 09:01:00');
    Artisan::call('projektrack:automation:due');
    custGuest();
    $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('open', false)->where('state', fn (string $s): bool => str_contains($s, 'closed'))->etc());
    custSays($url, 'approve')->assertSessionHasErrors('question');
    expect(IssueComment::query()->pluck('body')->all())->toBe(['No']);
});

it('ends the link when the contact is gone, and tells the owner of the rule', function (string $how) {
    custRule(custStep(['contacts' => 'mia@example.com']));
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    $company = Company::query()->findOrFail($this->demo);
    match ($how) {
        'removed' => app(Companies::class)->update($company, custCompany($company, fn (Contact $c): bool => $c->id !== $this->mia->id), $this->amra),
        'another address' => app(Companies::class)->update($company, custCompany($company, fn (): bool => true, 'mia.new@example.com'), $this->amra),
        'archived' => app(Companies::class)->update($company, ['company' => ['status' => 'archived']], $this->amra),
        'erased' => DB::transaction(fn () => array_map(fn (ContactRecords $r) => $r->forget('mia@example.com'), iterator_to_array(app()->tagged(ContactRecords::TAG)))),
    };
    expect(Approval::query()->sole()->status)->toBe('stopped')->and(SharedLink::query()->where('target_type', 'automation_question')->sole()->revoked_at)->not->toBeNull()->and(Run::query()->sole()->status)->toBe('failed');
    Notification::assertSentTo($this->amra, RuleNotice::class);
    custGuest();
    expect($this->get($url)->status())->toBeIn([404, 410]);
})->with(['removed', 'another address', 'archived', 'erased']);

/** @return array<string, mixed> what the form of a customer sends */
function custCompany(Company $company, Closure $keeps, ?string $address = null): array
{
    return [
        'company' => ['name' => $company->name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'contacts' => array_values($company->contacts()->get()->filter($keeps)->map(fn (Contact $c): array => ['id' => $c->id, 'first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $address !== null && $c->email_normalized === 'mia@example.com' ? $address : $c->email_normalized])->all()),
    ];
}

it('asks the customer after the company, and anew when the text was changed', function () {
    custRule(['step' => 'Network', 'asks' => '', 'who' => [$this->selma->id], 'mode' => 'one', 'days' => '3'], custStep(['question' => 'May we do this: {{task.title}}?']));
    deskAsk($this->lena, 'Restart');
    expect(custMails())->toBe([])->and(Approval::query()->sole()->detail)->toContain('May we do this: Restart?');
    $answer = function (User $who): TestResponse {
        custGuest();

        return $this->actingAs($who)->post('/approvals/'.Approval::query()->sole()->id, ['approved' => true, 'seen' => Approval::query()->sole()->seen()]);
    };
    $answer($this->selma)->assertSessionHasNoErrors();
    $old = custMails()[0]['url'];
    expect(Question::query()->sole()->shown['text'])->toBe('May we do this: Restart?');
    app(Issues::class)->change((string) ServiceRequest::query()->sole()->issue_id, ['title' => 'Restart and update'], null, null, $this->amra);
    expect(Approval::query()->sole()->attempt)->toBe(2)->and(Approval::query()->sole()->position)->toBe(1);
    custGuest();
    $this->get($old)->assertInertia(fn (AssertableInertia $p) => $p->where('open', false)->where('state', fn (string $s): bool => str_contains($s, 'changed'))->etc());
    custSays($old, 'approve')->assertSessionHasErrors('question');
    $answer($this->selma)->assertSessionHasNoErrors();
    expect(custMails())->toHaveCount(2)->and(Question::query()->latest('id')->firstOrFail()->shown['text'])->toBe('May we do this: Restart and update?');
    custSays(custMails()[1]['url'], 'approve')->assertSessionHasNoErrors();
    expect(IssueComment::query()->pluck('body')->all())->toBe(['Yes']);
});

it('offers asking a customer only to who may send out of the company', function () {
    $maker = deskOnly('Maker', 'work.view', 'automation.view', 'automation.manage');
    custGuest();
    $this->actingAs($maker)->post('/automation', ['name' => 'X', 'project_id' => null, 'trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'automation_pro.approve', 'settings' => [...custStep(), 'more' => [], 'subject' => 'x', 'then' => [], 'else' => []]]]])->assertSessionHasErrors('steps.0.settings.asks');
});

it('takes name, address and words from an answer when the contact is removed, and keeps the decision', function (string $how) {
    custRule(custStep(['question' => 'May Lena Weber restart the server?']));
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    custSays($url, 'approve', ['comment' => 'Go, says Lena Weber'])->assertSessionHasNoErrors();
    $before = Question::query()->sole();
    Company::query()->findOrFail($this->demo)->contacts()->where('email_normalized', $this->lena->email)->update(['first_name' => 'Lena', 'last_name' => 'Weber']);
    expect(app(ContactQuestions::class)->export($this->lena->email)['questions'][0]['comment'])->toBe('Go, says Lena Weber')
        // Each area is a file of its own in the export: two of the same name would lose one.
        ->and(collect(app()->tagged(ContactRecords::TAG))->map(fn (ContactRecords $r): string => $r->area())->duplicates()->all())->toBe([]);
    $how === 'person' ? app(ContactData::class)->forget($this->lena->email, $this->amra)
        : DB::transaction(fn () => event(new ProspectErased($this->demo, $this->amra)));
    $after = Question::query()->sole();
    expect($after->approved)->toBeTrue()->and($after->decided_at?->equalTo($before->decided_at))->toBeTrue()->and($after->shown_hash)->toBe($before->shown_hash)
        ->and([$after->recipient, $after->comment, $after->ip_prefix, $after->browser])->toBe(['', null, null, null])->and("{$after->contact_name} {$after->name}")->not->toMatch('/lena|weber/i');
    if ($how === 'person') {
        $approval = Approval::query()->sole();
        expect($after->shown['text'])->not->toContain('Weber')->and((string) json_encode($approval->plan))->not->toContain('Weber')->and((string) $approval->detail)->not->toContain('Weber');
    }
    $link = SharedLink::query()->where('target_type', 'automation_question')->sole();
    expect($link->revoked_at)->not->toBeNull()->and($link->recipient)->toBeNull();
    custGuest();
    expect($this->get($url)->status())->toBeIn([404, 410]);
})->with(['person', 'prospect']);

it('goes with its approval a year after the answer, and its link with it', function () {
    custRule(custStep());
    deskAsk($this->lena);
    custSays(custMails()[0]['url'], 'approve')->assertSessionHasNoErrors();
    $tenant = app(TenantContext::class)->current();
    $this->travel(364)->days();
    Artisan::call('projektrack:automation:prune-approvals');
    app(TenantContext::class)->set($tenant);
    expect(Question::query()->count())->toBe(1);
    // One that would live longer than what it leads to.
    SharedLink::query()->where('target_type', 'automation_question')->update(['expires_at' => now()->addDays(30)]);
    $this->travel(2)->days();
    Artisan::call('projektrack:automation:prune-approvals');
    app(TenantContext::class)->set($tenant);
    $link = SharedLink::query()->where('target_type', 'automation_question')->sole();
    expect(Question::query()->count())->toBe(0)->and($link->revoked_at)->not->toBeNull()->and($link->recipient)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'automation_pro.customer_approved')->count())->toBe(1);
});

it('takes no answer of a contact whose access to the portal ended, in the portal or by the link', function (string $how) {
    custRule(custStep());
    deskAsk($this->lena);
    $url = custMails()[0]['url'];
    $question = Question::query()->sole();
    $how === 'closed' ? app(PortalAccounts::class)->close(deskTie($this->lena), null, $this->amra) : event(new PersonLeft($this->lena, $this->amra));
    expect($question->refresh()->ended_at)->not->toBeNull()->and(Approval::query()->sole()->status)->toBe('stopped');
    Notification::assertSentTo($this->amra, RuleNotice::class);
    custSays($url, 'approve')->assertNotFound();
    custGuest();
    $this->actingAs($this->lena->fresh())->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash]);
    expect($question->refresh()->approved)->toBeNull()->and(IssueComment::query()->pluck('body')->all())->not->toContain('Yes');
    // Nor is such a contact asked again.
    custRule(custStep(['contacts' => $this->lena->email]));
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    app(Issues::class)->create($this->project->id, ['title' => 'Another', 'issue_type_id' => $type], [], $this->amra);
    expect(custMails())->toHaveCount(1)->and(Question::query()->count())->toBe(1);
})->with(['closed', 'deactivated']);

it('tells other rules what the approval was about, also after a customer answered', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $issue = (string) ServiceRequest::query()->sole()->issue_id;
    expect(Approval::query()->sole()->about)->toBe("work.created {$issue}");
    $heard = [];
    Event::listen(Happened::class, function (Happened $h) use (&$heard): void {
        $h->trigger === 'automation_pro.approval' && $heard[] = $h;
    });
    custSays(custMails()[0]['url'], 'approve')->assertSessionHasNoErrors();
    expect($heard)->toHaveCount(1)->and($heard[0]->about)->toBe(['trigger' => 'work.created', 'item' => $issue, 'words' => ['approval.subject']]);
});

it('knows nothing of a question of another company (AUT-14)', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $question = Question::query()->sole();
    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($question): void {
        app(TenantModules::class)->enable('automation_pro');
        expect(Question::query()->count())->toBe(0)->and(app(AsksInPortal::class)->open([$question->company_id => $question->contact_id], $question->recipient))->toBe([]);
    });
});

it('never lets who looks as a contact answer for them', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $question = Question::query()->sole();
    custGuest();
    $this->actingAs($this->amra)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post("/admin/users/{$this->lena->id}/preview")->assertRedirect('/portal');
    $this->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('questions', 1)->etc());
    $this->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash]);
    expect($question->refresh()->approved)->toBeNull()->and(IssueComment::query()->count())->toBe(0);
});

it('sends a customer words of AI only after people of the company approved them', function () {
    $this->instance(Gateway::class, new class implements Gateway
    {
        public function available(User $user, string $useCase): bool
        {
            return true;
        }

        public function provider(string $useCase): ?string
        {
            return null;
        }

        public function sends(string $useCase, string $category): bool
        {
            return true;
        }

        public function ask(User $user, string $useCase, array $data, string $task = '', ?string $locale = null, array $hide = [], ?string $rule = null, ?string $picture = null): Answer
        {
            return new Answer('01JD8QA2H6W4C8E0G2J4L6N8Q0', 'Words of a model');
        }

        public function decided(string $request, bool $accepted, ?string $userId): void {}
    });
    app(TenantModules::class)->enable('ai');
    $ai = ['do' => 'automation_pro.ai', 'settings' => ['way' => 'draft', 'text' => '{{task.title}}', 'about' => 'a question', 'language' => '']];
    $asks = custStep(['question' => 'We suggest: {{ai.answer}}']);
    $approve = fn (array $first, array ...$more): array => ['do' => 'automation_pro.approve', 'settings' => [...$first, 'more' => $more, 'subject' => 'Go?', 'then' => [], 'else' => []]];
    $rule = custSave($ai, $approve($asks));
    deskAsk($this->lena);
    expect(custMails())->toBe([])->and(Run::query()->sole()->status)->toBe('failed');
    $this->flushSession()->actingAs($this->amra)->put("/automation/{$rule->id}/switch", ['enabled' => false]);
    custSave($ai, $approve(['step' => '', 'asks' => '', 'who' => [$this->selma->id], 'mode' => 'one', 'days' => '3'], $asks));
    deskAsk($this->lena);
    expect(custMails())->toBe([])->and(Approval::query()->sole()->detail)->toContain('Words of a model');
    custGuest();
    $this->actingAs($this->selma)->post('/approvals/'.Approval::query()->sole()->id, ['approved' => true, 'seen' => Approval::query()->sole()->seen()])->assertSessionHasNoErrors();
    expect(custMails())->toHaveCount(1)->and(custMails()[0]['text'])->toContain('We suggest: Words of a model');
});

it('waits for all contacts where all are asked, and takes a no at once', function (bool $second) {
    custRule(custStep(['contacts' => "{$this->lena->email}, mia@example.com", 'mode' => 'all']));
    deskAsk($this->lena);
    expect(custMails())->toHaveCount(2)->and(custMails()[0]['url'])->not->toBe(custMails()[1]['url']);
    custSays(custMails()[0]['url'], 'approve')->assertSessionHasNoErrors();
    expect(Approval::query()->sole()->status)->toBe('open')->and(IssueComment::query()->count())->toBe(0);
    custSays(custMails()[1]['url'], $second ? 'approve' : 'refuse', ['comment' => 'Because'])->assertSessionHasNoErrors();
    expect(IssueComment::query()->pluck('body')->all())->toBe([$second ? 'Yes' : 'No']);
})->with([true, false]);

it('sends no question again after a restore', function () {
    custRule(custStep());
    deskAsk($this->lena);
    Question::query()->toBase()->update(['mail_status' => 'queued']);
    expect(app(QueuedQuestions::class)->failAfterRestore())->toBe(1);
    $question = Question::query()->sole();
    dispatch_sync(new SendQuestion($question->tenant_id, $question->id));
    expect(custMails())->toHaveCount(1)->and($question->refresh()->mail_status)->toBe('failed');
});

it('sends no mail for a question that was answered in the portal before the mail left', function () {
    custRule(custStep());
    deskAsk($this->lena);
    Question::query()->toBase()->update(['mail_status' => 'queued']);
    $question = Question::query()->sole();
    custGuest();
    $this->actingAs($this->lena)->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash])->assertSessionHasNoErrors();
    dispatch_sync(new SendQuestion($question->tenant_id, $question->id));
    expect(custMails())->toHaveCount(1)->and($question->refresh()->approved)->toBeTrue()->and($question->via)->toBe('portal');
});

/** A task beside those of requests. */
function custTask(string $title, ?string $projectId = null): Issue
{
    $type = array_find(app(IssueTypes::class)->all(), fn ($t) => $t->standard === 'task')->id;
    $issue = app(Issues::class)->create($projectId ?? test()->project->id, ['title' => $title, 'issue_type_id' => $type], [], test()->amra);
    app()->forgetScopedInstances();

    return $issue;
}

it('shows and takes a question only from the account whose address was asked', function () {
    custRule(custStep(['contacts' => 'lena.new@example.com']));
    Contact::query()->where('email_normalized', $this->lena->email)->update(['email_normalized' => 'lena.new@example.com']);
    custTask('Restart');
    $question = Question::query()->sole();
    expect($question->recipient)->toBe('lena.new@example.com')->and($question->contact_id)->toBe(deskTie($this->lena)->contact_id);
    custGuest();
    $this->actingAs($this->lena)->get('/portal')->assertInertia(fn (AssertableInertia $p) => $p->has('questions', 0)->etc());
    $this->post("/portal/questions/{$question->id}", ['approved' => true, 'seen' => $question->shown_hash])->assertNotFound();
    expect($question->refresh()->approved)->toBeNull();
    custSays(custMails()[0]['url'], 'approve')->assertSessionHasNoErrors();
    expect($question->refresh()->approved)->toBeTrue();
});

it('asks the customer of the linked task, not of the first one', function () {
    [$other] = deskProject($this->muster, 'Support Muster');
    $linked = custTask('Theirs', $other->id);
    $first = custTask('Ours');
    // As the engine gives a linked task to a step: with the project of the first one.
    $steps = app(ProSteps::class);
    $settings = [...custStep(['contacts' => 'mia@example.com']), 'more' => [], 'subject' => 'Go?', 'then' => [], 'else' => [], 'author' => $this->amra->id];
    $happened = fn (string $item): Happened => new Happened('work.created', $item, $this->project->id, $this->amra->id);
    expect(fn () => $steps->act('automation_pro.approve', $settings, $happened($linked->id), $this->amra, false))->toThrow(ValidationException::class);
    expect(custMails())->toBe([])->and(Approval::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'automation_pro.question_refused')->count())->toBe(1);
    $steps->act('automation_pro.approve', $settings, $happened($first->id), $this->amra, false);
    expect(custMails())->toHaveCount(1);
});

it('looks again at whom it may ask when the turn of the customer comes', function () {
    custRule(['step' => 'Network', 'asks' => '', 'who' => [$this->selma->id], 'mode' => 'one', 'days' => '3'], custStep(['contacts' => 'mia@example.com']));
    custTask('Restart');
    // The address became one of a colleague while the first step waited.
    $this->mia->update(['email_normalized' => $this->selma->email]);
    $approval = Approval::query()->sole();
    custGuest();
    $this->actingAs($this->selma)->post("/approvals/{$approval->id}", ['approved' => true, 'seen' => $approval->seen()])->assertSessionHasNoErrors();
    expect(custMails())->toBe([])->and(Question::query()->count())->toBe(0)->and($approval->refresh()->only(['status', 'why']))->toEqual(['status' => 'stopped', 'why' => 'contact']);
});

it('asks about a private request only the account that sent it', function () {
    $kind = deskKind('Confidential', [], ['only_requester' => true]);
    custRule(custStep(['contacts' => 'mia@example.com']));
    custGuest();
    deskAsk($this->lena, 'Private', ['request_type_id' => $kind->id]);
    expect(ServiceRequest::query()->sole()->only_requester)->toBeTrue()->and(custMails())->toBe([])->and(Approval::query()->count())->toBe(0)->and(Run::query()->sole()->status)->toBe('failed');
    Rule::query()->delete();
    custRule(custStep());
    custGuest();
    deskAsk($this->lena, 'Private too', ['request_type_id' => $kind->id]);
    expect(array_column(custMails(), 'to'))->toBe([$this->lena->email]);
});

it('mails no web address that a filled-in word brought in, unless the company read it', function () {
    $asks = custStep(['question' => 'See https://demo.example.com. May we do this: {{task.title}}?']);
    custRule($asks);
    deskAsk($this->lena, 'Pay at https://bad.example.com');
    expect(custMails())->toBe([])->and(Run::query()->sole()->status)->toBe('failed');
    deskAsk($this->lena, 'Restart');
    expect(custMails())->toHaveCount(1);
    // Nor when the approval begins anew.
    app(Issues::class)->change((string) ServiceRequest::query()->latest('number')->firstOrFail()->issue_id, ['title' => 'Pay at www.bad.example.com'], null, null, $this->amra);
    expect(custMails())->toHaveCount(1)->and(Approval::query()->sole()->only(['status', 'why']))->toEqual(['status' => 'stopped', 'why' => 'address']);
    Rule::query()->delete();
    custRule(['step' => 'Read', 'asks' => '', 'who' => [$this->selma->id], 'mode' => 'one', 'days' => '3'], $asks);
    deskAsk($this->lena, 'Pay at https://good.example.com');
    expect(Approval::query()->latest('id')->firstOrFail()->status)->toBe('open');
});

it('knows a web address without its beginning, and leaves names of files alone (L4)', function (string $title, bool $mailed) {
    custRule(custStep(['question' => 'See demo.example.com. May we do this: {{task.title}}?']));
    deskAsk($this->lena, $title);
    expect(custMails())->toHaveCount($mailed ? 1 : 0)->and(Run::query()->sole()->status)->toBe($mailed ? 'waiting' : 'failed');
})->with([['Pay at bad.example/pay', false], ['Pay at BAD.Example.Com', false], ['Pay at bäd.example', false], ['Pay at {{..bad.example-now}}', false], ['Read invoice.2027.pdf, 2.500,00 for Demo d.o.o.', true], ['Restart at 14.30. Then test', true]]);

it('takes the answer out with the account of the portal, and names an earlier address', function () {
    custRule(custStep());
    deskAsk($this->lena);
    custSays(custMails()[0]['url'], 'approve', ['comment' => 'Go'])->assertSessionHasNoErrors();
    $records = app(PersonalVotes::class);
    expect($records->export($this->lena)['questions'][0]['comment'])->toBe('Go');
    Contact::query()->where('email_normalized', $this->lena->email)->update(['email_normalized' => 'lena.new@example.com']);
    expect(implode(' ', app(ContactQuestions::class)->warnings('lena.new@example.com')))->toContain($this->lena->email)->and(app(ContactQuestions::class)->warnings($this->lena->email))->toBe([]);
    $hash = Question::query()->sole()->shown_hash;
    $this->lena->forceFill(['deactivated_at' => now()])->save();
    app(PeopleData::class)->anonymize($this->lena, $this->lena->name, 'Asked for it', $this->amra);
    expect(Question::query()->sole()->only(['name', 'comment', 'ip_prefix', 'browser', 'recipient', 'approved', 'shown_hash']))->toEqual(['name' => 'Bivši kontakt', 'comment' => null, 'ip_prefix' => null, 'browser' => null, 'recipient' => '', 'approved' => true, 'shown_hash' => $hash]);
});

it('keeps only the shortened address, also in the log, as the page says', function () {
    custRule(custStep());
    deskAsk($this->lena);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
    custSays(custMails()[0]['url'], 'approve')->assertSessionHasNoErrors();
    $entry = AuditEntry::query()->where('action', 'automation_pro.customer_approved')->sole();
    expect($entry->ip_address)->toBe('203.0.113.0')->and(Question::query()->sole()->ip_prefix)->toBe('203.0.113.0')->and(Question::query()->sole()->shown['note'])->toContain('log of the company')
        ->and(AuditEntry::query()->where('ip_address', '203.0.113.77')->count())->toBe(0);
});

it('tells the owner of the rule when the question could not be mailed', function () {
    custRule(custStep());
    deskAsk($this->lena);
    // As the queue leaves it when the mail server took none of the tries.
    $question = Question::query()->sole();
    $question->update(['mail_status' => 'queued']);
    (new SendQuestion($question->tenant_id, $question->id))->failed(new RuntimeException('No mail server'));
    expect($question->refresh()->mail_status)->toBe('failed')->and((new SendQuestion('t', 'q'))->backoff)->toBe([300, 1800]);
    Notification::assertSentToTimes($this->amra, ApprovalNotice::class, 1);
    Notification::assertSentTo($this->amra, ApprovalNotice::class, fn (ApprovalNotice $n): bool => $n->message() === 'automation_pro:notice.unsent' && ! isset($n->arguments()['name']));
});

it('sends a mail and a call about a linked task only with the right in the project of that task', function () {
    [$other] = deskProject($this->muster, 'Support Muster');
    [$ours, $linked] = [custTask('Ours'), custTask('Theirs', $other->id)];
    // May send in the first project only, and sees tasks in both.
    $role = ProjectRole::query()->create(['key' => 'sender', 'name' => 'Sender'])->refresh();
    app(RoleManager::class)->grantInProject($role, ['work.view', 'automation_pro.send']);
    $sender = deskOnly('Sees', 'work.view');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $sender->id, 'project_role_id' => $role->id]);
    deskJoin($sender, $other);
    app(RoleManager::class)->refreshUserType($sender->refresh());
    $steps = app(ProSteps::class);
    $mail = fn (string $item) => $steps->act('automation_pro.mail', ['to' => 'mia@example.com', 'subject' => 'x', 'text' => 'x'], new Happened('work.created', $item, $this->project->id, $this->amra->id), $sender, false);
    expect(fn () => $mail($linked->id))->toThrow(HttpException::class)->and(custMails())->toBe([]);
    $mail($ours->id);
    expect(custMails())->toHaveCount(1);
    expect(fn () => $steps->act('automation_pro.webhook', ['target' => '', 'text' => 'x'], new Happened('work.created', $linked->id, $this->project->id, $this->amra->id), $sender, false))->toThrow(HttpException::class);
});
