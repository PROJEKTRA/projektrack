<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Automation\Causation;
use App\Automation\Done;
use App\Automation\Happened;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * What requests bring to rules (S-1911). Their items are the tasks, so that every step on tasks can follow; a request
 * without a task starts no rule.
 *
 * @phpstan-import-type Option from AutomationSource
 * @phpstan-import-type Setting from AutomationSource
 * @phpstan-import-type Action from AutomationSource
 * @phpstan-import-type Step from AutomationSource
 * @phpstan-import-type Template from AutomationSource
 * @phpstan-import-type Trigger from AutomationSource
 */
final class DeskAutomation extends AutomationSource
{
    private const string QUEUE = 'queue:';

    /** How long a run waits at most for the time of a request to go on. */
    private const int STILL_DAYS = 30;

    /** Days of service a rule waits for the customer at most (S-2003). */
    private const int MOST_DAYS = 60;

    /** What a text to a customer may name of the request: its other words are of the team. */
    private const array WORDS = ['request.number', 'today'];

    public function __construct(
        private readonly Clocks $clocks,
        private readonly Handing $handing,
        private readonly Notices $notices,
        private readonly GivingOut $giving,
        private readonly QueueContents $queues,
        private readonly RequestReader $reader,
        private readonly RequestFilter $filter,
        private readonly Desk $desk,
        private readonly Tasks $tasks,
        private readonly CompanyDirectory $companies,
        private readonly Permissions $permissions,
        private readonly Causation $causation,
        private readonly Formats $formats,
        private readonly Requests $requests,
        private readonly Hours $hours,
        private readonly PortalAccounts $accounts,
        private readonly TenantLanguages $languages,
        private readonly TenantContext $tenant,
        private readonly Sorter $sorter,
        private readonly DeskOpen $open,
    ) {}

    public function triggers(): array
    {
        $target = self::setting('target', array_map(fn (string $k): array => ['value' => $k, 'text' => (string) __("servicedesk:clock.{$k}")], ServiceClock::KINDS));
        $which = [
            self::setting('priority', array_map(fn (string $p): array => ['value' => $p, 'text' => (string) __("work:priority.{$p}")], Tasks::PRIORITIES)),
            self::setting('queue', array_map(fn (array $q): array => ['value' => $q['id'], 'text' => $q['name']], self::ownQueues())),
        ];

        $kinds = array_values(RequestType::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => ['value' => $t->id, 'text' => $this->desk->text($t->name)])->all());

        return [
            self::trigger(RequestEvents::ARRIVED, [self::setting('kind', $kinds), ...$which]),
            self::trigger(RequestEvents::WARNING, [$target, ...$which], ['request.target']),
            self::trigger(RequestEvents::MISSED, [$target, ...$which], ['request.target']),
            self::trigger(RequestEvents::NOBODY, $which),
            self::trigger(RequestEvents::WAITING, [self::setting('kind', $kinds), ...$which]),
        ];
    }

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        return $projectId !== null || ! $this->permissions->allows($user, 'crm.view') ? [] : [
            ['key' => 'customer', 'label' => 'automation:field.customer', 'kind' => 'choices', 'options' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $this->companies->choices())],
        ];
    }

    public function actions(User $user, ?string $projectId): array
    {
        return [...($this->permissions->allows($user, RequestReader::AGENT) ? $this->giving($user) : []), ...($this->permissions->allows($user, RequestReader::REPLY) ? $this->asking() : [])];
    }

    /** @return list<Action> */
    private function giving(User $user): array
    {
        $to = [
            ...array_map(fn (array $q): array => ['value' => self::QUEUE.$q['id'], 'text' => (string) __('servicedesk:auto.to_queue', ['name' => $q['name']])], self::ownQueues()),
            ...array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $this->filter->people($user)),
        ];

        $ways = array_map(fn (string $w): array => ['value' => $w, 'text' => (string) __("servicedesk:auto.way.{$w}")], GivingOut::WAYS);

        return [['key' => 'servicedesk.give', 'label' => 'servicedesk:auto.do.give', 'items' => 'work', 'settings' => [
            [...self::setting('queue', array_map(fn (array $q): array => ['value' => $q['id'], 'text' => $q['name']], self::ownQueues())), 'required' => true],
            [...self::setting('first', $ways), 'required' => true], self::setting('second', $ways), self::setting('third', $ways),
        ]], ['key' => 'servicedesk.hand', 'label' => 'servicedesk:auto.do.hand', 'items' => 'work', 'settings' => [
            [...self::setting('to', $to), 'required' => true],
            ['key' => 'after', 'label' => 'servicedesk:auto.set.after', 'kind' => 'number', 'required' => false, 'range' => ['min' => '1', 'max' => '9999', 'digits' => 0, 'error' => 'servicedesk:errors.auto_after']],
        ]], ...($this->sorter->automates($user) ? [['key' => 'servicedesk.sort', 'label' => 'servicedesk:auto.do.sort', 'items' => 'work', 'settings' => [
            [...self::setting('way', array_map(fn (string $w): array => ['value' => $w, 'text' => (string) __("servicedesk:auto.sort.{$w}")], ['propose', 'set'])), 'required' => true],
        ]]] : [])];
    }

    /** @return list<Action> steps for a customer who does not answer (S-2003) */
    private function asking(): array
    {
        $texts = array_map(fn (string $l): array => [
            'key' => "text_{$l}", 'label' => 'servicedesk:auto.set.text', 'name' => (string) __('servicedesk:auto.set.text_in', ['language' => $this->languages->label($l)]), 'kind' => 'long', 'required' => $l === $this->tenant->current()->default_locale,
        ], $this->languages->locales()->available());

        return [
            ['key' => 'servicedesk.wait', 'label' => 'servicedesk:auto.do.wait', 'items' => 'work', 'settings' => [
                ['key' => 'days', 'label' => 'servicedesk:auto.set.days', 'kind' => 'number', 'required' => true, 'range' => ['min' => '1', 'max' => (string) self::MOST_DAYS, 'digits' => 0, 'error' => 'servicedesk:auto.error.days']],
            ]],
            ['key' => 'servicedesk.remind', 'label' => 'servicedesk:auto.do.remind', 'items' => 'work', 'settings' => $texts],
            ['key' => 'servicedesk.close', 'label' => 'servicedesk:auto.do.close', 'items' => 'work', 'settings' => [...$texts, ['key' => 'also', 'label' => 'servicedesk:auto.set.also', 'kind' => 'choices', 'required' => false, 'options' => [['value' => 'highest', 'text' => (string) __('servicedesk:auto.also.highest')]]]]],
        ];
    }

    public function outward(): array
    {
        return ['servicedesk.remind', 'servicedesk.close'];
    }

    public function wrong(string $action, array $settings): ?array
    {
        if (! in_array($action, $this->outward(), true)) {
            return null;
        }
        $own = "text_{$this->tenant->current()->default_locale}";
        if ($action === 'servicedesk.close' && ! $this->desk->settings()->rules_close) {
            return [$own, (string) __('servicedesk:auto.error.off')];
        }
        foreach ($settings as $key => $text) {
            if (str_starts_with($key, 'text_') && is_string($text) && preg_match_all('/\{\{\s*(.*?)\s*\}\}/u', $text, $words) > 0 && array_diff($words[1], self::WORDS) !== []) {
                return [$key, (string) __('servicedesk:auto.error.words', ['words' => implode(', ', array_map(fn (string $w): string => "{{{$w}}}", self::WORDS))])];
            }
        }

        return null;
    }

    public function templates(): array
    {
        $text = fn (string $which): array => array_combine(array_map(fn (string $l): string => "text_{$l}", $all = $this->languages->locales()->available()), array_map(fn (string $l): string => (string) __("servicedesk:auto.template.{$which}", [], $l), $all));
        $wait = ['do' => 'servicedesk.wait', 'settings' => ['days' => '5']];
        $remind = [$wait, ['do' => 'servicedesk.remind', 'settings' => $text('text_remind')]];

        return [
            self::ready('remind', $remind),
            // Only where the company lets rules close.
            ...($this->desk->settings()->rules_close ? [self::ready('quiet', [...$remind, $wait, ['do' => 'servicedesk.close', 'settings' => $text('text_close')]])] : []),
        ];
    }

    /**
     * @param  list<Step>  $steps
     * @return Template
     */
    private static function ready(string $name, array $steps): array
    {
        return ['name' => "servicedesk:auto.template.{$name}", 'hint' => "servicedesk:auto.template.{$name}_hint", 'content' => ['trigger' => RequestEvents::WAITING, 'on' => [], 'query' => '', 'steps' => $steps]];
    }

    public function roles(): array
    {
        return [['value' => 'servicedesk.head', 'text' => (string) __('servicedesk:auto.head')]];
    }

    public function people(string $itemId, string $role): array
    {
        $request = $role === 'servicedesk.head' ? self::of($itemId) : null;

        // Whoever may not open the request hears nothing of it.
        return $request === null ? [] : array_map(fn (User $u): string => $u->id, $this->notices->heads($request, $this->queues->of($request)));
    }

    public function reads(string $action): array
    {
        return ['right' => RequestReader::VIEW, 'label' => str_replace('servicedesk.', 'servicedesk:auto.do.', $action)];
    }

    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        return match ($action) {
            'servicedesk.give' => $this->give($settings, $happened, $as, $trial),
            'servicedesk.sort' => $this->sort($settings, $happened, $as, $trial),
            'servicedesk.hand' => $this->hand($settings, $happened, $as, $trial),
            'servicedesk.wait' => $this->wait($settings, $happened, $as, $trial),
            'servicedesk.remind', 'servicedesk.close' => $this->tell($action, $settings, $happened, $as, $trial),
            default => parent::act($action, $settings, $happened, $as, $trial),
        };
    }

    /** @param array<string, mixed> $settings */
    private function give(array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $request = $this->request($happened, $as);
        $text = fn (string $key): string => is_string($settings[$key] ?? null) ? $settings[$key] : '';
        $queue = ServiceQueue::query()->find($text('queue')) ?? throw ValidationException::withMessages(['queue' => __('servicedesk:errors.auto_to')]);
        $ways = array_values(array_intersect(array_unique([$text('first'), $text('second'), $text('third')]), GivingOut::WAYS));
        $given = $this->giving->give($request, $queue, $ways, (string) $this->causation->rule(), $as, $trial);

        return new Done((string) match (true) {
            $given['held'] => __('servicedesk:auto.did.held'),
            $given['missing'] !== [] => __('servicedesk:auto.did.nobody_free_skill', ['name' => $queue->name, 'skills' => implode(', ', $given['missing'])]),
            $given['person'] === null => __('servicedesk:auto.did.nobody_free', ['name' => $queue->name]),
            default => __('servicedesk:auto.did.given', ['name' => $given['person']->name, 'way' => __("servicedesk:auto.way.{$given['way']}")]),
        });
    }

    /** @param array<string, mixed> $settings  "used" beside those of the rule: so many minutes the clock has used when the wait is over */
    private function hand(array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $request = $this->request($happened, $as);
        $text = fn (string $key): string => is_string($settings[$key] ?? null) ? $settings[$key] : '';
        $to = $this->receiver($text('to'));
        $target = $happened->facts['target'] ?? null;
        $after = (int) $text('after');
        if (is_string($target) && ! $trial) {
            $mark = $text('used') !== '' ? (int) $text('used') : $this->clocks->used($request, $target, $happened->at) + $after;
            $at = $this->clocks->reaches($request, $target, $mark);
            if ($at === false) {
                return new Done((string) __('servicedesk:auto.did.not_needed'));
            }
            if ($at === null || $at->isFuture()) {
                return new Done(
                    (string) ($at === null ? __('servicedesk:auto.did.still') : __('servicedesk:auto.did.wait', ['time' => $this->formats->for($as)->dateTime($at)])),
                    [['do' => 'servicedesk.hand', 'settings' => ['to' => $text('to'), 'used' => (string) $mark]]],
                    $at ?? now()->toImmutable()->addDays(self::STILL_DAYS), Clocks::goesOn($request->id),
                );
            }
        } elseif ($after > 0 && ! $trial) {
            throw ValidationException::withMessages(['after' => __('servicedesk:errors.auto_after_what')]);
        }
        if (! $trial) {
            $this->handing->hand($request, $to, (string) $this->causation->rule(), $as);
        }

        return new Done((string) __($trial && $after > 0 ? 'servicedesk:auto.did.hand_after' : 'servicedesk:auto.did.hand', ['to' => $to instanceof User ? $to->name : (string) __('servicedesk:auto.to_queue', ['name' => $to->name]), 'minutes' => $after]));
    }

    /** @param array<string, mixed> $settings  "until" beside that of the rule: when the wait is over */
    private function wait(array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $request = $this->asked($happened, $as);
        $days = is_numeric($settings['days'] ?? null) ? (int) $settings['days'] : 0;
        if ($days < 1 || $days > self::MOST_DAYS) {
            throw ValidationException::withMessages(['days' => __('servicedesk:auto.error.days')]);
        }
        if ($trial) {
            return new Done((string) __('servicedesk:auto.did.wait_days', ['days' => $days]));
        }
        if ($this->over($request, $happened)) {
            return $this->ended();
        }
        if (is_string($settings['until'] ?? null)) {
            $until = CarbonImmutable::parse($settings['until']);
        } else {
            // From what the customer read last, also when that was a reminder.
            $said = ServiceMessage::query()->where('service_request_id', $request->id)->where('side', 'staff')->orderByDesc('written_at')->first();
            $since = CarbonImmutable::parse($happened->at);
            $until = $this->hours->of($request)->days($said === null ? $since : $since->max($said->written_at), $days) ?? throw ValidationException::withMessages(['days' => __('servicedesk:auto.error.no_hours')]);
        }

        return $until->isFuture()
            ? $this->later('waits', $until, ['do' => 'servicedesk.wait', 'settings' => ['days' => (string) $days, 'until' => $until->utc()->toIso8601String()]], $request, $as)
            : new Done((string) __('servicedesk:auto.did.quiet', ['days' => $days]));
    }

    /**
     * Writes to the customer in their language, and closes the request where the step says so.
     *
     * @param  array<string, mixed>  $settings
     */
    private function tell(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $request = $this->asked($happened, $as);
        $refuse = fn (string $why) => throw ValidationException::withMessages(['do' => __("servicedesk:auto.error.{$why}")]);
        $close = $action === 'servicedesk.close';
        $this->open->writes() || $refuse('license');
        ! $close || $this->desk->settings()->rules_close || $refuse('off');
        [$address, $locale, $account] = $this->accounts->recipient($request);
        if ($address === null || (! $account && MailStops::stopped($address, $request->id, 'answer'))) {
            $refuse('nobody');
        }
        $own = $this->tenant->current()->default_locale;
        $locale = $this->languages->official($locale ?? $own);
        $text = fn (string $l): string => is_string($settings["text_{$l}"] ?? null) ? trim($settings["text_{$l}"]) : '';
        $locale = $text($locale) === '' ? $own : $locale;
        $text($locale) !== '' || $refuse('no_text');
        if (! $trial) {
            if ($this->over($request, $happened)) {
                return $this->ended();
            }
            $task = $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id] ?? null;
            if ($close && ($task['priority'] ?? null) === 'highest' && ! in_array('highest', is_array($settings['also'] ?? null) ? $settings['also'] : [], true)) {
                return new Done((string) __('servicedesk:auto.did.highest'), stop: true);
            }
            $open = $this->hours->of($request)->open(now()) ?? $refuse('no_hours');
            if ($open->isFuture()) {
                return $this->later('night', $open, ['do' => $action, 'settings' => $settings], $request, $as);
            }
            $this->requests->byRule($request, $as, implode("\n\n", [$text($locale), ...($close ? [$this->reopening($locale)] : [])]), (string) $this->causation->rule(), $close);
        }

        return new Done((string) __($close ? 'servicedesk:auto.did.close' : 'servicedesk:auto.did.remind'), reached: [$address]);
    }

    /** How the customer opens it again, below every notice of a closing. */
    private function reopening(string $locale): string
    {
        $days = $this->desk->settings()->reopen_days;

        return (string) __($days > 0 ? 'servicedesk:auto.reopen' : 'servicedesk:auto.anew', ['days' => $days], $locale);
    }

    /** Whether the customer has answered, or a person has written since this run began: then another one has begun. */
    private function over(ServiceRequest $request, Happened $happened): bool
    {
        return $request->public_status !== 'waiting' || ServiceMessage::query()->where('service_request_id', $request->id)->whereNull('rule')->where('written_at', '>', CarbonImmutable::parse($happened->at))->exists();
    }

    private function ended(): Done
    {
        return new Done((string) __('servicedesk:auto.did.ended'), stop: true);
    }

    /** @param Step $step */
    private function later(string $what, CarbonInterface $at, array $step, ServiceRequest $request, User $as): Done
    {
        return new Done((string) __("servicedesk:auto.did.{$what}", ['time' => $this->formats->for($as)->dateTime($at)]), [$step], $at->toImmutable(), RequestEvents::moves($request->id));
    }

    /** The request of the task, for a person who may write to its customer. */
    private function asked(Happened $happened, User $as): ServiceRequest
    {
        $found = self::of((string) $happened->itemId) ?? throw ValidationException::withMessages(['do' => __('servicedesk:errors.auto_no_request')]);
        $request = $this->reader->find($found->id, $as);
        abort_unless($this->permissions->allows($as, RequestReader::REPLY), 403);

        return $request;
    }

    /**
     * The request is there whatever AI says: without an answer the log tells why, and the next step is taken (S-1913).
     *
     * @param  array<string, mixed>  $settings
     */
    private function sort(array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $request = $this->request($happened, $as);
        abort_unless($this->sorter->changes($request, $as), 403);
        if ($trial) {
            // A trial costs nothing and sends nothing.
            return new Done((string) __('servicedesk:auto.did.sort_would'));
        }
        if (! $this->sorter->automates($as)) {
            return new Done((string) __('servicedesk:auto.did.sort_none', ['why' => __('core:ai.off')]));
        }
        try {
            $sorting = $this->sorter->ask($request, $as, ['id' => array_slice($this->causation->rules(), -1)[0] ?? '', 'name' => (string) $this->causation->rule()], ($settings['way'] ?? '') === 'set');
        } catch (ValidationException $e) {
            return new Done((string) __('servicedesk:auto.did.sort_none', ['why' => $e->validator->errors()->first()]));
        }
        $named = $this->sorter->named($sorting->proposed());
        $what = implode(', ', [...array_intersect_key($named, ['kind' => 1, 'queue' => 1]), ...(isset($named['priority']) ? [(string) __("work:priority.{$named['priority']}")] : [])]);

        return new Done((string) __("servicedesk:auto.did.sort_{$sorting->state}", ['what' => $what]));
    }

    /** What AI sorted for a rule: how often it was right (S-1913). */
    public function figure(string $ruleId, User $user): ?string
    {
        $kept = $this->permissions->allows($user, RequestReader::VIEW) ? $this->sorter->kept($ruleId) : ['taken' => 0, 'total' => 0];

        return $kept['total'] === 0 ? null : (string) __('servicedesk:auto.sort.kept', $kept);
    }

    /** The request of the task, for a person who may give it to somebody. */
    private function request(Happened $happened, User $as): ServiceRequest
    {
        $found = self::of((string) $happened->itemId) ?? throw ValidationException::withMessages(['to' => __('servicedesk:errors.auto_no_request')]);
        $request = $this->reader->find($found->id, $as);
        abort_unless($this->permissions->allows($as, RequestReader::AGENT) && $this->tasks->may($as, 'work.assign', (string) $request->project_id), 403);

        return $request;
    }

    private function receiver(string $to): ServiceQueue|User
    {
        return (str_starts_with($to, self::QUEUE) ? ServiceQueue::query()->find(substr($to, strlen(self::QUEUE))) : User::query()->whereNull('deactivated_at')->find($to))
            ?? throw ValidationException::withMessages(['to' => __('servicedesk:errors.auto_to')]);
    }

    private static function of(string $issueId): ?ServiceRequest
    {
        return ServiceRequest::query()->where('issue_id', $issueId)->where('task_gone', false)->first();
    }

    /** @return list<array{id: string, name: string}> */
    private static function ownQueues(): array
    {
        return array_values(ServiceQueue::query()->orderBy('name')->get()->map(fn (ServiceQueue $q): array => ['id' => $q->id, 'name' => $q->name])->all());
    }

    /**
     * @param  list<Setting>  $settings
     * @param  list<string>  $values
     * @return Trigger
     */
    private static function trigger(string $key, array $settings, array $values = []): array
    {
        return ['key' => $key, 'label' => str_replace('servicedesk.', 'servicedesk:auto.on.', $key), 'items' => 'work', 'permission' => RequestReader::VIEW, 'also' => ['work.view'], 'settings' => $settings, 'values' => ['request.number', 'request.customer', ...$values]];
    }

    /**
     * @param  list<Option>  $options
     * @return Setting
     */
    private static function setting(string $key, array $options): array
    {
        return ['key' => $key, 'label' => "servicedesk:auto.set.{$key}", 'kind' => 'choice', 'required' => false, 'options' => $options];
    }
}
