<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Automation\Automations;
use App\Branding\Brand;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Models\Role;
use App\Modules\TenantModules;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Run;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRating;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Domain\Issue;
use Symfony\Component\Mime\Email;

require_once __DIR__.'/desk.php';
require_once __DIR__.'/mailbox.php';

/*
 * S-2003: a rule reminds the customer and closes quiet requests. Service from Monday to Friday, 08:00 to 16:00 in
 * Sarajevo. 2 March 2027 is a Tuesday. All times are those of Sarajevo.
 */
beforeEach(function () {
    $this->travelTo(deskAt('2027-03-02 09:00'));
    $this->amra = deskUser('admin', 'Amra Admin');
    deskOn();
    app(TenantModules::class)->enable('automation');
    deskRealNotices();
    config(['mail.default' => 'array', 'mail.from.address' => 'desk@our.example']);
    $this->sent = [];
    Event::listen(MessageSending::class, function (MessageSending $e): void {
        $this->sent[] = $e->message;
    });
    $this->tarik = deskUser('service_agent', 'Tarik Service');
    $this->demo = deskCustomer('Demo d.o.o.');
    [$this->project, $package] = deskProject($this->demo, 'Support', $this->tarik, $this->amra);
    deskPlace($this->demo, $this->project->id, $package->id);
    $this->lena = deskPerson(deskContact($this->demo, 'Lena'));
    $this->lena->update(['locale' => 'bs']);
    $this->hours = deskHours(['days' => [['date' => '2027-03-05', 'name' => 'Closed', 'spans' => []]]]);
    app(Desk::class)->save(['rules_close' => true], $this->amra);
    $this->at = function (string $at): void {
        $this->travelTo(deskAt($at));
        $this->flushSession();
        app()->forgetScopedInstances();
        $this->artisan('projektrack:automation:due')->assertSuccessful();
        app()->forgetScopedInstances();
    };
    $this->steps = fn (array $also = []): array => [
        ['do' => 'servicedesk.wait', 'settings' => ['days' => '5']],
        ['do' => 'servicedesk.remind', 'settings' => ['text_en' => 'We still wait for you on {{request.number}}.', 'text_bs' => 'Čekamo vaš odgovor na {{request.number}}.']],
        ['do' => 'servicedesk.wait', 'settings' => ['days' => '5']],
        ['do' => 'servicedesk.close', 'settings' => ['text_en' => 'We close it.', 'text_bs' => 'Zatvaramo zahtjev.', 'also' => $also]],
    ];
    $this->rule = function (array $steps, $by = null): Rule {
        $this->actingAs($by ?? $this->amra)->post('/automation', ['name' => 'Quiet requests', 'project_id' => null, 'trigger' => 'servicedesk.waiting', 'on' => [], 'query' => '', 'steps' => $steps])->assertSessionHasNoErrors();
        $rule = Rule::query()->latest('id')->firstOrFail();
        $this->put("/automation/{$rule->id}/switch", ['enabled' => true])->assertRedirect()->assertSessionHasNoErrors();

        return $rule;
    };
    // At 10:00 Tarik asks Lena something, and the request waits for her.
    $this->wait = function (array $more = []): ServiceRequest {
        $request = deskAsk($this->lena, 'Printer', $more);
        ($this->at)('2027-03-02 10:00');
        deskReply($this->tarik, $request, 'Which model is it?', true)->assertSessionHasNoErrors();
        app()->forgetScopedInstances();

        return $request->refresh();
    };
    $this->said = fn (ServiceRequest $r): array => ServiceMessage::query()->where('service_request_id', $r->id)->whereNotNull('rule')->orderBy('id')->pluck('body')->all();
    $this->toLena = fn (): array => array_values(array_filter($this->sent, fn (Email $m): bool => $m->getTo()[0]->getAddress() === 'lena@example.com'));
});

it('reminds after five days of service in the language of the contact, and closes after five more with a notice', function () {
    ($this->rule)(($this->steps)());
    $request = ($this->wait)();
    $before = count(($this->toLena)());
    // Friday 5 March is a day off, so the fifth day is Wednesday 10 March.
    ($this->at)('2027-03-10 09:59');
    expect(($this->said)($request))->toBe([]);
    ($this->at)('2027-03-10 10:00');
    expect(($this->said)($request))->toBe(['Čekamo vaš odgovor na R-1001.'])->and($request->refresh()->public_status)->toBe('waiting')->and(($this->toLena)())->toHaveCount($before + 1);
    $this->actingAs($this->tarik)->get("/service-desk/requests/{$request->id}")->assertInertia(fn ($page) => $page->where('request.messages.2.rule', 'Quiet requests'));
    $this->actingAs($this->lena)->get("/portal/requests/{$request->number}")->assertInertia(fn ($page) => $page->where('request.messages.2.author', __('servicedesk:portal.team', ['company' => app(Brand::class)->forCustomers()['name']], 'bs')));

    ($this->at)('2027-03-17 09:59');
    expect($request->refresh()->public_status)->toBe('waiting');
    ($this->at)('2027-03-17 10:00');
    // Nobody asks how satisfied somebody is who said nothing.
    app(Desk::class)->save(['ratings_since' => deskAt('2027-03-01 00:00')], $this->amra);
    $this->travelTo(deskAt('2027-03-18 10:00'));
    app(Ratings::class)->scan();
    expect(ServiceRating::query()->exists())->toBeFalse();
    expect($request->refresh()->public_status)->toBe('solved')->and(($this->said)($request)[1])->toStartWith('Zatvaramo zahtjev.')->toContain('14')
        ->and(Issue::query()->findOrFail($request->issue_id)->status)->toBe('done')->and(($this->toLena)())->toHaveCount($before + 2)->and(Run::query()->sole()->status)->toBe('done');
});

it('ends when the customer answers, and begins anew when a person writes', function () {
    ($this->rule)(($this->steps)());
    $request = ($this->wait)();
    ($this->at)('2027-03-08 10:00');
    deskReply($this->tarik, $request, 'Did you find it?', true)->assertSessionHasNoErrors();
    ($this->at)('2027-03-10 10:00');
    expect(($this->said)($request))->toBe([]);
    ($this->at)('2027-03-15 10:00');
    expect(($this->said)($request))->toHaveCount(1);
    ($this->at)('2027-03-16 10:00');
    $this->actingAs($this->lena)->post("/portal/requests/{$request->number}/messages", ['body' => 'Model 7'])->assertSessionHasNoErrors();
    expect(Run::query()->whereIn('status', ['waiting', 'running'])->exists())->toBeFalse();
    ($this->at)('2027-03-30 10:00');
    expect($request->refresh()->public_status)->toBe('in_work')->and(($this->said)($request))->toHaveCount(1)->and(Run::query()->pluck('status')->unique()->values()->all())->toBe(['done']);
});

it('opens a request a rule closed when a mail comes within the days, and makes a linked one afterwards, as private as the first', function (bool $private) {
    mbBox();
    $colleague = deskPerson(deskContact($this->demo, 'Mia'), true);
    $kind = deskKind('Salary', [], ['only_requester' => $private]);
    ($this->rule)(($this->steps)());
    $request = ($this->wait)(['request_type_id' => $kind->id]);
    ($this->at)('2027-03-10 10:00');
    ($this->at)('2027-03-17 10:00');
    $mail = last(($this->toLena)());
    $answer = fn (string $text): string => mbMail($text, ['In-Reply-To' => trim($mail->getHeaders()->get('Message-ID')->getBodyAsString())], 'Lena Synthetic <lena@example.com>');
    ($this->at)('2027-03-20 10:00');
    mbArrive($answer('It is model 7'));
    expect($request->refresh()->public_status)->not->toBe('solved')->and($request->solved_at)->toBeNull()->and(Issue::query()->findOrFail($request->issue_id)->status)->not->toBe('done')->and(ServiceRequest::query()->count())->toBe(1);

    deskReply($this->tarik, $request, 'Thanks. Which room?', true)->assertSessionHasNoErrors();
    ($this->at)('2027-03-29 10:00');
    ($this->at)('2027-04-05 10:00');
    expect($request->refresh()->public_status)->toBe('solved');
    ($this->at)('2027-04-20 10:00');
    app(Webhooks::class)->create('Hub', 'https://hook.example.com/in', ['servicedesk.arrived', 'servicedesk.replied', 'servicedesk.solved'], $this->amra);
    mbArrive($answer('Room 12'));
    $new = ServiceRequest::query()->latest('number')->firstOrFail();
    expect($request->refresh()->public_status)->toBe('solved')->and($new->follows_id)->toBe($request->id)->and($new->only_requester)->toBe($private);
    // Who sees all requests of the customer sees neither the first nor the second, and nobody outside hears of it.
    app()->forgetScopedInstances();
    $this->flushSession()->actingAs($colleague)->get("/portal/requests/{$new->number}")->assertStatus($private ? 404 : 200);
    expect(Issue::query()->findOrFail($new->issue_id)->title)->toBe($private ? $new->neutral() : $new->subject)
        ->and(WebhookCall::query()->pluck('event')->unique()->values()->all())->toBe($private ? [] : ['servicedesk.arrived']);
})->with(['open' => false, 'private' => true]);

it('writes again the next day of service, also when the reminder left some seconds late', function () {
    [$wait, $remind, , $close] = ($this->steps)();
    $wait['settings']['days'] = '1';
    ($this->rule)([$wait, $remind, $wait, $close]);
    $request = ($this->wait)();
    ($this->at)('2027-03-03 10:00:40');
    expect(($this->said)($request))->toHaveCount(1);
    ($this->at)('2027-03-04 10:00:05');
    expect($request->refresh()->public_status)->toBe('solved')->and(($this->said)($request))->toHaveCount(2);
});

it('writes only within the hours of service', function () {
    // Lena reads English, and the rule has only the language of the company.
    $this->lena->update(['locale' => 'en']);
    ($this->rule)([['do' => 'servicedesk.remind', 'settings' => ['text_en' => '', 'text_bs' => 'Molimo odgovor.']]]);
    $request = deskAsk($this->lena, 'Printer');
    ($this->at)('2027-03-04 20:00');
    deskReply($this->tarik, $request, 'Which model is it?', true)->assertSessionHasNoErrors();
    expect(($this->said)($request))->toBe([]);
    // Friday is a day off, then comes the weekend.
    ($this->at)('2027-03-08 07:59');
    expect(($this->said)($request))->toBe([]);
    ($this->at)('2027-03-08 08:00');
    expect(($this->said)($request))->toBe(['Molimo odgovor.']);
});

it('closes nothing without a reminder or while the company does not let rules close, nothing of the highest priority unless it is named, and nothing for who may not write to customers', function (string $case) {
    $steps = ($this->steps)($case === 'named' ? ['highest'] : []);
    $by = null;
    if ($case === 'right') {
        $by = deskOnly('Writer', 'automation.view', 'automation.manage', 'work.view', 'servicedesk.view_queues', 'servicedesk.agent', 'servicedesk.reply_public');
        deskJoin($by, $this->project);
    }
    $rule = ($this->rule)($case === 'no reminder' ? [$steps[0], $steps[3]] : $steps, $by);
    $case !== 'right' || app(RoleManager::class)->revokePermissions(Role::query()->where('name', 'Writer')->firstOrFail(), ['servicedesk.reply_public']);
    $case !== 'off' || app(Desk::class)->save(['rules_close' => false], $this->amra);
    $request = ($this->wait)();
    in_array($case, ['highest', 'named'], true) && Issue::query()->whereKey($request->issue_id)->update(['priority' => 'highest']);
    foreach (['2027-03-10 10:00', '2027-03-17 10:00'] as $at) {
        ($this->at)($at);
    }
    $run = Run::query()->where('automation_rule_id', $rule->id)->sole();
    expect($request->refresh()->public_status)->toBe($case === 'named' ? 'solved' : 'waiting')->and($run->status)->toBe(in_array($case, ['highest', 'named'], true) ? 'done' : 'failed')
        ->and(($this->said)($request))->toHaveCount(match ($case) {
            'named' => 2, 'highest', 'off' => 1, default => 0,
        });
    if ($case === 'right') {
        expect(last($run->log)['what'])->toBe(__('automation:run.right'));
    }
})->with(['no reminder', 'off', 'highest', 'named', 'right']);

it('offers a rule to start from, and takes no words of the task into a text for customers', function () {
    $this->actingAs($this->amra)->post('/automation', ['name' => 'Rule', 'project_id' => null, 'trigger' => 'servicedesk.waiting', 'on' => [], 'query' => '', 'steps' => [['do' => 'servicedesk.remind', 'settings' => ['text_bs' => 'Q {{task.title}}']]]])
        ->assertSessionHasErrors('steps.0.settings.text_bs');
    $template = collect(app(Automations::class)->source('servicedesk')->templates())->firstWhere('name', 'servicedesk:auto.template.quiet');
    $this->post('/automation', ['name' => 'Quiet', 'project_id' => null, ...$template['content']])->assertSessionHasNoErrors();
    app(Desk::class)->save(['rules_close' => false], $this->amra);
    $this->post('/automation', ['name' => 'Quiet 2', 'project_id' => null, ...$template['content']])->assertSessionHasErrors('steps.3.settings.text_bs');
});
