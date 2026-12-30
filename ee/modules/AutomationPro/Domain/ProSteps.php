<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Ai\Gateway;
use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Causation;
use App\Automation\Done;
use App\Automation\Happened;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Modules\TenantModules;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\Workflows;
use Throwable;

/**
 * What rules of the Business edition can do more (PRD-AUTO-01 to PRD-AUTO-05):
 * follow the clock, branch, wait, ask for an approval, send mails and talk to
 * other systems.
 *
 * @phpstan-import-type Option from AutomationSource
 * @phpstan-import-type Setting from AutomationSource
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Action from AutomationSource
 * @phpstan-import-type Step from AutomationSource
 * @phpstan-import-type Template from AutomationSource
 */
final class ProSteps extends AutomationSource
{
    private const int MAX_MAILS = 5;

    private const int MAX_EACH = 10;

    /** Characters of a value a rule keeps for later steps (S-1889). */
    private const int MAX_KEPT = 500;

    /** Values a rule keeps in one run. */
    private const int MAX_VALUES = 20;

    public function __construct(
        private readonly Automations $automations,
        private readonly Clock $clock,
        private readonly Connections $connections,
        private readonly Approvals $approvals,
        private readonly TenantContext $tenant,
        private readonly TenantModules $modules,
        private readonly AuditLog $audit,
        private readonly Formats $formats,
        private readonly AiStep $ai,
        private readonly Gateway $gateway,
        private readonly Causation $causation,
        private readonly TenantLanguages $languages,
        private readonly Permissions $permissions,
        private readonly QuoteStep $quotes,
        private readonly Questions $questions,
        private readonly Workflows $workflows,
    ) {}

    public function answers(): array
    {
        return ['ai.answer'];
    }

    public function outward(): array
    {
        return ['automation_pro.mail', 'automation_pro.webhook', 'automation_pro.invoice', 'automation_pro.quote'];
    }

    public function asks(): array
    {
        return ['automation_pro.approve'];
    }

    public function keeps(string $action, array $settings): ?string
    {
        return $action === 'automation_pro.keep' && is_string($settings['name'] ?? null) ? $settings['name'] : null;
    }

    public function reads(string $action): ?array
    {
        return match ($action) {
            'automation_pro.invoice' => ['right' => 'invoices.view', 'label' => 'automation_pro:do.invoice'],
            'automation_pro.quote' => ['right' => 'quotes.view', 'label' => 'automation_pro:do.quote'],
            default => null,
        };
    }

    public function triggers(): array
    {
        $times = [];
        for ($half = 0; $half < 48; $half++) {
            $time = sprintf('%02d:%s', intdiv($half, 2), $half % 2 === 0 ? '00' : '30');
            $times[] = ['value' => $time, 'text' => $time];
        }
        $clock = [
            self::setting('every', 'choice', true, self::options('every', Clock::EVERY)),
            self::setting('time', 'choice', true, $times),
            self::setting('weekday', 'choice', false, array_map(fn (int $d): array => ['value' => (string) $d, 'text' => (string) __("automation_pro:weekday.{$d}")], range(1, 7))),
            self::setting('monthday', 'number', false),
        ];
        $hooks = $this->connections->choices('in');

        return [
            self::trigger('schedule', null, 'automation.manage', $clock, []),
            ...($this->modules->isEnabled('work') ? [self::trigger('tasks', 'work', 'work.view', $clock, [])] : []),
            ...($hooks === [] ? [] : [self::trigger('webhook', null, 'automation.manage', [self::setting('hook', 'choice', true, $hooks)], array_map(fn (string $f): string => "hook.{$f}", array_keys(Connections::FIELDS)))]),
            ...($this->modules->isEnabled('work') ? [[...self::trigger('way', 'work', 'work.view', [self::setting('way', 'choice', false, $this->ways())], ['way.name']), 'also' => ['workflow.design']]] : []),
            self::trigger('approval', null, 'automation.logs.view', [self::setting('outcome', 'choice', false, array_map(fn (string $s): array => ['value' => $s, 'text' => (string) __("automation_pro:status.{$s}")], ['approved', 'refused', 'expired']))], ['approval.subject', 'approval.outcome']),
        ];
    }

    public function actions(User $user, ?string $projectId): array
    {
        $roles = [['value' => 'owner', 'text' => (string) __('automation:who.owner')]];
        $relations = [];
        foreach ($this->automations->sources() as $source) {
            array_push($roles, ...$source->roles());
            array_push($relations, ...$source->relations());
        }
        $people = array_values(User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all());
        $targets = $this->connections->choices('out');
        // One step of an approval; what a rule from before says is its only one (S-1909).
        $step = [
            [...self::setting('step', 'text', false), 'words' => false],
            // Asking a customer sends a mail out of the company, so it needs the same right (S-2000).
            [...self::setting('asks', 'choice', false, $this->sends($user, $projectId) ? [['value' => 'customer', 'text' => __('automation_pro:asks.customer')]] : []), 'none' => 'automation_pro:asks.team'],
            [...self::setting('who', 'choices', true, [...$roles, ...$people]), 'when' => ['asks', ['']]],
            [...self::setting('contacts', 'text', false), 'words' => false, 'when' => ['asks', ['customer']]],
            [...self::setting('question', 'long', true), 'when' => ['asks', ['customer']]],
            self::setting('mode', 'choice', true, self::options('mode', ['one', 'all'])), self::setting('days', 'number', false),
        ];
        $customers = $this->invoices($user) ? StepPrice::customers() : [];
        $price = [...self::setting('price', 'amount', true), 'currency_of' => 'customer'];

        return [
            self::action('if', 'work', [self::setting('query', 'query', true), self::setting('then', 'steps', false), self::setting('else', 'steps', false)]),
            self::action('each', 'work', [self::setting('relation', 'choice', true, $relations), self::setting('steps', 'steps', true)]),
            self::action('wait', null, [self::setting('unit', 'choice', true, self::options('unit', Clock::UNITS)), self::setting('amount', 'number', false)]),
            self::action('approve', null, [
                self::setting('subject', 'text', true), ...$step, [...self::setting('more', 'list', false), 'max' => Approvals::MAX_STEPS - 1, 'each' => $step],
                self::setting('then', 'steps', false), self::setting('else', 'steps', false),
            ]),
            ...($this->ai->offered($user) ? [self::action('ai', null, [
                self::setting('way', 'choice', true, array_map(fn (string $w): array => ['value' => $w, 'text' => (string) __("automation_pro:ai.way.{$w}")], AiStep::WAYS)), self::setting('text', 'long', true),
                // An instruction: words of others do not belong in it.
                [...self::setting('about', 'text', false), 'words' => false], self::setting('language', 'choice', false, array_map(fn (string $l): array => ['value' => $l, 'text' => locale_get_display_name($l, $l) ?: $l], $this->languages->locales()->reviewed())),
            ])] : []),
            ...($this->sends($user, $projectId) ? [self::action('mail', null, [self::setting('to', 'text', true), self::setting('subject', 'text', true), self::setting('text', 'long', true)])] : []),
            ...($targets === [] || ! $this->sends($user, $projectId) ? [] : [self::action('webhook', null, [self::setting('target', 'choice', true, $targets), self::setting('text', 'long', false)])]),
            ...($customers === [] ? [] : [self::action('invoice', null, [self::setting('customer', 'choice', true, $customers), self::setting('line', 'text', true), self::setting('quantity', 'number', true), $price])]),
            ...(($clients = $this->quotes->customers($user)) === [] ? [] : [self::action('quote', null, [self::setting('customer', 'choice', true, $clients), self::setting('title', 'text', true), self::setting('line', 'text', true), self::setting('quantity', 'number', true), $price])]),
            self::action('keep', null, [[...self::setting('name', 'text', true), 'words' => false, 'keeps' => true], self::setting('text', 'long', true)]),
            self::action('note', null, [self::setting('text', 'text', true)]),
        ];
    }

    public function templates(): array
    {
        $say = fn (string $key): string => (string) __("automation_pro:template.{$key}");
        $morning = ['every' => 'workday', 'time' => '08:00', 'weekday' => '', 'monthday' => ''];

        return [
            ...($this->modules->isEnabled('work') ? [
                self::template('due', 'automation_pro.tasks', $morning, 'due = +1d AND category != done', [['do' => 'automation.notify', 'settings' => ['to' => ['work.assignee'], 'text' => $say('due_text')]]]),
                self::template('quiet', 'automation_pro.tasks', $morning, 'updated <= -30d AND category != done', [
                    ['do' => 'work.comment', 'settings' => ['text' => $say('quiet_text')]],
                    ['do' => 'automation.notify', 'settings' => ['to' => ['work.assignee', 'work.reporter'], 'text' => $say('quiet_text')]],
                ]),
                self::template('maintenance', 'automation_pro.schedule', ['every' => 'month', 'time' => '08:00', 'weekday' => '', 'monthday' => '1'], '', [
                    ['do' => 'work.create', 'settings' => ['project' => '', 'title' => $say('maintenance_text'), 'description' => '', 'link' => '']],
                ]),
                self::template('change', AsksForWays::WAY, ['way' => ''], '', [
                    ['do' => 'automation_pro.approve', 'settings' => ['step' => '', 'asks' => '', 'who' => [], 'mode' => 'one', 'days' => '5', 'more' => [], 'subject' => '{{way.name}}: {{task.key}} {{task.title}}', 'then' => [], 'else' => [['do' => 'work.comment', 'settings' => ['text' => $say('approval_no')]]]]],
                ]),
                self::template('approval', 'work.created', [], 'priority >= high', [
                    ['do' => 'automation_pro.approve', 'settings' => ['who' => [], 'mode' => 'one', 'subject' => '{{task.key}} {{task.title}}', 'days' => '3', 'then' => [['do' => 'work.comment', 'settings' => ['text' => $say('approval_yes')]]], 'else' => [['do' => 'work.comment', 'settings' => ['text' => $say('approval_no')]]]]],
                ]),
            ] : []),
            self::template('budget', 'projects.budget', ['reached' => '90'], '', [
                ['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => $say('budget_text')]],
            ]),
            ...($this->modules->isEnabled('service_reports') ? [self::template('reports', 'automation_pro.schedule', ['every' => 'month', 'time' => '08:00', 'weekday' => '', 'monthday' => '3'], '', [
                ['do' => 'service_reports.make', 'settings' => ['period' => 'month', 'amounts' => 'without', 'tell' => 'leads']],
            ])] : []),
            ...($this->modules->isEnabled('invoices') ? [self::template('overdue', 'invoices.overdue', [], '', [
                ['do' => 'automation_pro.wait', 'settings' => ['unit' => 'workdays', 'amount' => '3']],
                ['do' => 'automation.notify', 'settings' => ['to' => ['owner'], 'text' => $say('overdue_text')]],
            ])] : []),
        ];
    }

    public function next(string $trigger, mixed $settings, CarbonImmutable $after): ?CarbonImmutable
    {
        return in_array($trigger, ['automation_pro.schedule', 'automation_pro.tasks'], true) && is_array($settings) ? $this->clock->next($settings, $after) : null;
    }

    public function wrong(string $action, array $settings): ?array
    {
        if ($action === 'automation_pro.keep') {
            return preg_match('/^[a-z_]{1,30}\z/', (string) $this->keeps($action, $settings)) === 1 ? null : ['name', (string) __('automation_pro:errors.keep_name')];
        }
        $price = is_string($settings['price'] ?? null) ? str_replace(',', '.', trim($settings['price'])) : '';
        // What a word fills in is looked at when the rule runs.
        if (! in_array($action, ['automation_pro.invoice', 'automation_pro.quote'], true) || preg_match('/\{\{\s*[a-z_.]+\s*\}\}/', $price) === 1) {
            return null;
        }
        $problem = StepPrice::problem(is_string($settings['customer'] ?? null) ? $settings['customer'] : '', $price);

        return $problem === null ? null : ['price', $problem];
    }

    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $text = fn (string $key): string => is_string($settings[$key] ?? null) ? trim($settings[$key]) : '';

        return match ($action) {
            'automation_pro.if' => $this->branch($text('query'), $settings, $happened, $as),
            'automation_pro.each' => $this->each($text('relation'), self::steps($settings, 'steps'), $happened, $as),
            'automation_pro.wait' => $this->wait($text('unit'), (int) $text('amount'), $as),
            'automation_pro.approve' => $this->approve($settings, $text('subject'), $happened, $as, $trial),
            'automation_pro.decided' => $this->decided($text('approval'), $settings, $happened, $as),
            'automation_pro.ai' => $this->ai->take($text('way'), $text('text'), $text('about'), $text('language'), $as, $this->rule(), $trial),
            'automation_pro.mail' => $this->mail($text('to'), $text('subject'), $text('text'), $happened, $as, $trial),
            'automation_pro.webhook' => $this->webhook($text('target'), $text('text'), $happened, $as, $trial),
            'automation_pro.invoice' => $this->invoice($text('customer'), $text('line'), $text('quantity'), str_replace(',', '.', $text('price')), $as, $trial),
            'automation_pro.quote' => $this->quotes->take($text('customer'), $text('title'), $text('line'), $text('quantity'), $text('price'), $as, $trial),
            // The log stays longer than the run, so it does not hold the value.
            'automation_pro.keep' => self::keep($text('name'), $text('text'), $happened),
            'automation_pro.note' => $this->note($text('text'), $happened, $as, $trial),
            default => parent::act($action, $settings, $happened, $as, $trial),
        };
    }

    /** @param array<string, mixed> $settings */
    private function branch(string $query, array $settings, Happened $happened, User $as): Done
    {
        $holds = $this->source($happened)->find($query, $as, null, (string) $happened->itemId, 1) !== [];

        return new Done((string) __($holds ? 'automation_pro:did.then' : 'automation_pro:did.else'), self::steps($settings, $holds ? 'then' : 'else'));
    }

    /** @param list<Step> $steps */
    private function each(string $relation, array $steps, Happened $happened, User $as): Done
    {
        $ids = array_slice($this->source($happened)->related((string) $happened->itemId, $relation, $as), 0, self::MAX_EACH);
        $next = [];
        foreach ($ids as $id) {
            foreach ($steps as $step) {
                $next[] = [...$step, 'item' => $id];
            }
        }

        return new Done((string) __('automation_pro:did.each', ['count' => count($ids)]), $next);
    }

    private function wait(string $unit, int $amount, User $as): Done
    {
        $until = $this->clock->after($amount, $unit);

        return new Done((string) __('automation_pro:did.wait', ['time' => $this->formats->for($as)->dateTime($until)]), [], $until);
    }

    /** The questions a step puts to customers; whom they go to is asked of the contacts, so it is no text. */
    public function leaves(string $action, array $settings): array
    {
        if ($action === 'automation_pro.decided') {
            // As written in the rule, for the look whether a text has changed while the approval waits.
            return is_array($settings['leaves'] ?? null) ? Lists::strings($settings['leaves']) : [];
        }
        if ($action !== 'automation_pro.approve') {
            return [];
        }
        $texts = [];
        foreach ([$settings, ...(is_array($settings['more'] ?? null) ? $settings['more'] : [])] as $step) {
            if (is_array($step) && ($step['asks'] ?? '') === 'customer' && is_string($step['question'] ?? null)) {
                $texts[] = $step['question'];
            }
        }

        return $texts;
    }

    /** @return list<array{value: string, text: string}> the ways of all workflows that need an approval */
    private function ways(): array
    {
        $ways = [];
        foreach ($this->modules->isEnabled('workflow') ? $this->workflows->choices() : [] as $choice) {
            foreach ($this->workflows->find($choice['id'])->transitions ?? [] as $way) {
                if (in_array(Workflow::APPROVAL, $way['require'], true)) {
                    $ways[] = ['value' => AsksForWays::value($choice['id'], $way['key']), 'text' => "{$choice['name']}: {$way['name']}"];
                }
            }
        }

        return $ways;
    }

    /** @param array<string, mixed> $settings */
    private function approve(array $settings, string $subject, Happened $happened, User $as, bool $trial): Done
    {
        $steps = [];
        $type = $this->automations->itemsOf($happened->trigger);
        $project = $this->projectOf($happened, $as);
        /** @var list<array<string, mixed>> $more */
        $more = is_array($settings['more'] ?? null) ? $settings['more'] : [];
        foreach ([$settings, ...$more] as $i => $step) {
            $text = fn (string $key): string => is_string($step[$key] ?? null) ? trim($step[$key]) : '';
            $customer = $text('asks') === 'customer';
            abort_if($customer && ! $this->sends($as, $project), 403);
            $steps[] = [
                'name' => $text('step'), 'ask' => $customer ? 'customer' : 'team', 'who' => $customer ? [] : $this->asked(is_array($step['who'] ?? null) ? $step['who'] : [], $happened, [$as->id, is_string($settings['author'] ?? null) ? $settings['author'] : ''], isset($settings['more']), $i),
                'everybody' => $text('mode') === 'all', 'days' => (int) $text('days'), 'to' => $customer && ! $trial ? $this->questions->contacts($text('contacts'), $type, $happened->itemId, $project, $as) : [], 'text' => $customer ? $text('question') : '', 'out' => AsksForWays::spoken($happened),
            ];
        }
        $customers = array_keys(array_filter($steps, fn (array $s): bool => $s['ask'] === 'customer'));
        // Words of AI reach a customer only after somebody of the company read them, and never after a no (WFL-3).
        if (($settings['unread'] ?? false) === true && $customers !== [] && ($customers[0] === 0 || ($settings['refused'] ?? false) === true)) {
            throw ValidationException::withMessages(['question' => __('automation_pro:errors.unread_customer')]);
        }
        $texts = array_map(fn (int $at): string => $steps[$at]['text'], $customers);
        if (Questions::bringsAddress($steps, is_array($settings['raw'] ?? null) ? Lists::strings($settings['raw']) : [], $texts)) {
            throw ValidationException::withMessages(['question' => __('automation_pro:errors.address_customer')]);
        }
        $did = (string) __('automation_pro:did.approve', ['subject' => $subject]);
        if ($trial) {
            return new Done($did, self::steps($settings, 'then'), values: ['ai.checked' => '1', 'approved' => '1']);
        }
        $due = $this->clock->after($steps[0]['days'] > 0 ? $steps[0]['days'] : 14, 'days');
        $detail = Approvals::detail([...(is_array($settings['sends'] ?? null) ? $settings['sends'] : []), ...Approvals::forCustomer($texts)], $happened->values['ai.answer'] ?? '');
        if (mb_strlen($detail) > Approvals::MAX_SHOWN) {
            // Nobody says yes to what the page cannot show.
            throw ValidationException::withMessages(['then' => __('automation_pro:errors.shown', ['limit' => Approvals::MAX_SHOWN])]);
        }
        // An answer to an answer is still about what the first rule started on.
        $about = $happened->about ?? ['trigger' => $happened->trigger, 'item' => $happened->itemId];
        $approval = $this->approvals->ask($subject, $happened->itemId === null ? null : $this->source($happened)->link($happened->itemId), $steps[0]['who'], $steps[0]['everybody'], $due, $as, $detail, $customers === [] ? $happened->projectId : $project, ($settings['by_ai'] ?? false) === true, trim("{$about['trigger']} {$about['item']}"), [
            'steps' => $steps, 'item' => $happened->itemId === null ? null : [(string) $type, $happened->itemId], 'started_by' => $happened->actorId,
            'written_by' => is_string($settings['author'] ?? null) ? $settings['author'] : null, 'seal' => is_string($settings['seal'] ?? null) ? $settings['seal'] : '',
        ]);

        return new Done($did, [['do' => 'automation_pro.decided', 'settings' => ['approval' => $approval->id, 'then' => self::steps($settings, 'then'), 'else' => self::steps($settings, 'else'), 'leaves' => $settings['raw'] ?? [], 'last' => ($settings['last'] ?? false) === true, 'in_place_of' => $settings['in_place_of'] ?? '']]], $due, "approval:{$approval->id}");
    }

    /**
     * Whom a step of an approval asks. Nobody approves their own request: whoever set the rule off is left out. Two
     * things stay as they were: a rule saved before S-1909 asks the same people, and a step that names nobody but the
     * owner of the rule is a confirmation, not an approval.
     *
     * @param  array<array-key, mixed>  $who
     * @param  array{0: string, 1: string}  $own  whose rights the rule has, and who wrote it
     * @return list<string>
     */
    private function asked(array $who, Happened $happened, array $own, bool $strict, int $step): array
    {
        $ids = [];
        foreach ($who as $one) {
            if ($one === 'owner') {
                $ids[] = $own[0];
            } elseif (is_string($one) && str_contains($one, '.')) {
                array_push($ids, ...($happened->itemId === null ? [] : $this->automations->source(explode('.', $one)[0])?->people($happened->itemId, $one) ?? []));
            } elseif (is_string($one)) {
                $ids[] = $one;
            }
        }
        // Who can answer at all: somebody who left does not count as another one.
        $ids = Lists::strings(User::query()->whereIn('id', array_unique($ids))->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->pluck('id'));
        $spoken = array_intersect($ids, AsksForWays::spoken($happened));
        if ($spoken !== []) {
            $ids = array_values(array_diff($ids, $spoken));
            if ($ids === []) {
                throw ValidationException::withMessages(['who' => __('automation_pro:errors.way_twice', ['step' => $step + 1])]);
            }
        }
        if (($happened->values['ai.answer'] ?? '') !== '' && count($ids) > 1) {
            // The author of the rule does not wave the words of AI through where others are asked (WFL-3).
            $ids = array_values(array_diff($ids, $own));
        }
        if ($strict && $who !== ['owner'] && in_array($happened->actorId, $ids, true)) {
            $ids = array_values(array_diff($ids, [$happened->actorId]));
            if ($ids === []) {
                throw ValidationException::withMessages(['who' => __('automation_pro:errors.own_request', ['step' => $step + 1])]);
            }
        }

        return $ids;
    }

    /** @param array<string, mixed> $settings */
    private function decided(string $id, array $settings, Happened $happened, User $as): Done
    {
        $approval = $this->approvals->close($id);
        if ($approval->status === 'open') {
            // Another step has begun since: the run waits for that one now.
            return new Done((string) __('automation_pro:did.step', ['step' => $approval->position, 'steps' => count($approval->plan ?? [])]), [['do' => 'automation_pro.decided', 'settings' => $settings]], CarbonImmutable::parse($approval->due_at), "approval:{$id}");
        }
        if ($approval->status === 'stopped') {
            throw ValidationException::withMessages(['who' => __("automation_pro:stopped.{$approval->why}", ['subject' => $approval->subject])]);
        }
        $yes = $approval->status === 'approved';
        // A way of a workflow opens with the last yes the rule asks for, and only for the task it was asked for (S-1915).
        if ($yes && ($settings['last'] ?? false) === true && AsksForWays::isFor($happened)) {
            app(AsksForWays::class)->approved($approval, $happened, $as, is_string($settings['in_place_of'] ?? null) ? $settings['in_place_of'] : '');
        }
        // What AI wrote was on the page of the approval.
        if (($happened->values['ai.request'] ?? '') !== '') {
            $this->gateway->decided($happened->values['ai.request'], $yes, $approval->votes->whereNotNull('approved')->sortBy('decided_at')->last()?->user_id);
        }

        if ($approval->status === 'expired' && $happened->trigger === AsksForWays::WAY) {
            $settings['else'] = AsksForWays::inPlaceOf($approval->id, is_array($settings['else'] ?? null) ? $settings['else'] : []);
        }

        return new Done((string) __("automation_pro:status.{$approval->status}"), self::steps($settings, $yes ? 'then' : 'else'), values: [
            ...AsksForWays::leaves($approval, $happened),
            // A no to an answer stays until there is a new one, whoever is asked next (AUT-17).
            'ai.checked' => $yes && ($happened->values['ai.refused'] ?? '') === '' ? '1' : '', ...($yes ? [] : ['ai.refused' => '1']), 'approved' => $yes ? '1' : '',
        ]);
    }

    /** A step can be about a linked item of another project: its own project says who the customer is and who may send. */
    private function projectOf(Happened $happened, User $as): ?string
    {
        $type = $this->automations->itemsOf($happened->trigger);
        $item = $happened->itemId === null || $type === null ? null : $this->automations->source($type)?->item($happened->itemId, $as);

        return $item['project_id'] ?? ($type === 'work' && $happened->itemId !== null ? null : $happened->projectId);
    }

    /** Whether the rules of a person may send mails and call other systems (AUT-12). */
    private function sends(User $user, ?string $projectId): bool
    {
        return $this->permissions->allows($user, 'automation_pro.send', $projectId);
    }

    private function mail(string $to, string $subject, string $text, Happened $happened, User $as, bool $trial): Done
    {
        abort_unless($this->sends($as, $this->projectOf($happened, $as)), 403);
        $addresses = array_values(array_unique(array_filter(array_map(trim(...), explode(',', $to)), fn (string $a): bool => $a !== '')));
        if ($addresses === [] || count($addresses) > self::MAX_MAILS || array_any($addresses, fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) === false)) {
            throw ValidationException::withMessages(['to' => __('automation_pro:errors.mail_to', ['limit' => self::MAX_MAILS])]);
        }
        if (! $trial) {
            // The policy for external sharing holds for rules too (BL-101); the refusal is audited and fails the step.
            app(ExternalSharing::class)->ensure($addresses, 'automation', $as, 'to');
            $mail = (new MailMessage)->subject((string) preg_replace('/\s+/u', ' ', $subject))->greeting(' ')->salutation(' ');
            foreach (preg_split('/\n{2,}/', $text) ?: [] as $part) {
                $mail->line(AppNotice::escapeMarkdown(['text' => $part])['text']);
            }
            $sent = [];
            try {
                foreach ($addresses as $address) {
                    Notification::route('mail', $address)->notifyNow(new StepMail($mail));
                    $sent[] = mb_strtolower(substr((string) strrchr($address, '@'), 1));
                }
            } catch (Throwable $e) {
                report($e);

                throw ValidationException::withMessages(['to' => __('automation_pro:errors.mail_failed')]);
            } finally {
                // The run is deleted after a while; that something left the company stays, without its words.
                if ($sent !== []) {
                    $this->audit->record('automation_pro.mail_sent', null, ['rule' => $this->rule(), 'count' => count($sent), 'domains' => array_values(array_unique($sent))], $as);
                }
            }
        }

        return new Done((string) __('automation_pro:did.mail', ['to' => implode(', ', $addresses)]), reached: array_map(mb_strtolower(...), $addresses));
    }

    private function webhook(string $target, string $text, Happened $happened, User $as, bool $trial): Done
    {
        $project = $this->projectOf($happened, $as);
        abort_unless($this->sends($as, $project), 403);
        $connection = Connection::query()->where('direction', 'out')->find($target) ?? throw ValidationException::withMessages(['target' => __('automation:errors.choice')]);
        if (! $trial) {
            $answered = false;
            try {
                $this->connections->send($connection, ['id' => (string) Str::ulid(), 'trigger' => $happened->trigger, 'item_id' => $happened->itemId, 'project_id' => $project, 'text' => $text]);
                $answered = true;
            } finally {
                // Also without a good answer the text may have arrived.
                $this->audit->record('automation_pro.webhook_sent', $connection, ['rule' => $this->rule(), 'connection' => $connection->name, 'host' => parse_url((string) $connection->url, PHP_URL_HOST), 'answered' => $answered], $as);
            }
        }

        return new Done((string) __('automation_pro:did.webhook', ['name' => $connection->name]));
    }

    /** The rule whose step is taken now. */
    private function rule(): ?string
    {
        return array_slice($this->causation->rules(), -1)[0] ?? null;
    }

    /** A draft only: a person checks and issues it. */
    private function invoice(string $customer, string $line, string $quantity, string $price, User $as, bool $trial): Done
    {
        abort_unless($this->invoices($as), 403);
        $name = app(CompanyDirectory::class)->names([$customer])[$customer] ?? throw ValidationException::withMessages(['customer' => __('automation:errors.choice')]);
        if (preg_match('/^[1-9]\d{0,3}\z/', $quantity) !== 1) {
            throw ValidationException::withMessages(['price' => __('automation_pro:errors.price')]);
        }
        // The currency of the customer may be another one since the rule was saved.
        if (($problem = StepPrice::problem($customer, $price)) !== null) {
            throw ValidationException::withMessages(['price' => $problem]);
        }
        if (! $trial) {
            $today = CarbonImmutable::now($this->tenant->current()->timezone)->toDateString();
            app(InvoiceDrafts::class)->draft($customer, $today, $today, [['description' => $line, 'quantity' => $quantity, 'unit' => 'piece', 'unit_price' => $price, 'rate_class' => 'standard']], $as);
        }

        return new Done((string) __('automation_pro:did.invoice', ['name' => $name]));
    }

    private static function keep(string $name, string $text, Happened $happened): Done
    {
        $kept = array_filter(array_keys($happened->values), fn (string $w): bool => str_starts_with($w, 'kept.') && $w !== "kept.{$name}");
        if (count($kept) >= self::MAX_VALUES) {
            throw ValidationException::withMessages(['name' => __('automation_pro:errors.keep_many', ['limit' => self::MAX_VALUES])]);
        }

        return new Done((string) __('automation_pro:did.keep', ['name' => $name]), values: ["kept.{$name}" => mb_substr($text, 0, self::MAX_KEPT)]);
    }

    private function note(string $text, Happened $happened, User $as, bool $trial): Done
    {
        if (! $trial) {
            $this->audit->record('automation_pro.note', null, ['text' => $text, 'trigger' => $happened->trigger, 'item' => $happened->itemId], $as);
        }

        return new Done((string) __('automation_pro:did.note', ['text' => $text]));
    }

    private function invoices(User $user): bool
    {
        return $this->modules->isEnabled('invoices') && $this->modules->isEnabled('crm') && $user->can('invoices.create');
    }

    /**
     * @param  array<string, mixed>  $on
     * @param  list<Step>  $steps
     * @return Template
     */
    private static function template(string $key, string $trigger, array $on, string $query, array $steps): array
    {
        return ['name' => "automation_pro:template.{$key}", 'hint' => "automation_pro:template.{$key}_hint", 'content' => ['trigger' => $trigger, 'on' => $on, 'query' => $query, 'steps' => $steps]];
    }

    /** The module the item of a rule belongs to. */
    private function source(Happened $happened): AutomationSource
    {
        return $this->automations->source((string) $this->automations->itemsOf($happened->trigger)) ?? throw ValidationException::withMessages(['item' => __('automation:run.gone')]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<Step>
     */
    private static function steps(array $settings, string $key): array
    {
        /** @var list<Step> $steps checked when the rule was saved */
        $steps = is_array($settings[$key] ?? null) ? $settings[$key] : [];

        return $steps;
    }

    /**
     * @param  list<Setting>  $settings
     * @param  list<string>  $values
     * @return Trigger
     */
    private static function trigger(string $key, ?string $items, string $permission, array $settings, array $values): array
    {
        return ['key' => "automation_pro.{$key}", 'label' => "automation_pro:on.{$key}", 'items' => $items, 'permission' => $permission, 'settings' => $settings, 'values' => $values];
    }

    /**
     * @param  list<Setting>  $settings
     * @return Action
     */
    private static function action(string $key, ?string $items, array $settings): array
    {
        return ['key' => "automation_pro.{$key}", 'label' => "automation_pro:do.{$key}", 'items' => $items, 'settings' => $settings];
    }

    /**
     * @param  'text'|'long'|'number'|'amount'|'choice'|'choices'|'query'|'steps'|'list'  $kind
     * @param  list<Option>  $options
     * @return Setting
     */
    private static function setting(string $key, string $kind, bool $required, array $options = []): array
    {
        return ['key' => $key, 'label' => "automation_pro:set.{$key}", 'kind' => $kind, 'required' => $required, 'options' => $options];
    }

    /**
     * @param  list<string>  $keys
     * @return list<Option>
     */
    private static function options(string $group, array $keys): array
    {
        return array_map(fn (string $k): array => ['value' => $k, 'text' => (string) __("automation_pro:{$group}.{$k}")], $keys);
    }
}
