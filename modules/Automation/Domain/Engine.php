<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Causation;
use App\Automation\Happened;
use App\Automation\PausedRuns;
use App\DataReset\DataAreas;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs rules (PRD-AUTO-06, PRD-AUTO-07). Every step is taken as the owner of
 * the rule and checked like anything this person does.
 *
 * Rules do not set off themselves, neither directly nor through others, and a
 * chain ends after a few rules. A rule that runs too often is paused; at the
 * limit of the company only the runs stop, or one person could stop all rules.
 *
 * @phpstan-import-type Step from AutomationSource
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Content from Definition
 * @phpstan-import-type Entry from Run
 */
final class Engine implements PausedRuns
{
    use Localizable;

    private const int MAX_CHAIN = 5;

    public const int RULE_PER_HOUR = 500;

    public const int TENANT_PER_DAY = 10000;

    /** Items one scheduled run takes at most. */
    private const int MAX_ITEMS = 200;

    /** Steps one run takes at most, with those inside branches and for each linked item. */
    private const int MAX_TAKEN = 100;

    private const int KEEP_DAYS = 90;

    private const int KEEP_SKIPPED_DAYS = 7;

    /** A job takes two minutes at most: who still runs after this has lost its worker. */
    private const int DEAD_AFTER_MINUTES = 60;

    public function __construct(
        private readonly Automations $automations,
        private readonly Definition $definition,
        private readonly Conditions $conditions,
        private readonly Rules $rules,
        private readonly Causation $causation,
        private readonly Permissions $permissions,
        private readonly AuditLog $audit,
        private readonly TenantContext $tenant,
    ) {}

    /** Find the rules for what happened; they run behind the request. */
    public function happened(Happened $happened): void
    {
        // Kept for a while, so that a rule can be tried on it before it is on (S-2015).
        Heard::keep($happened);
        $chain = $this->causation->rules();
        $projects = self::touched($happened);
        $rules = Rule::query()->where('trigger', $happened->trigger)->where('enabled', true)->whereNull('paused')->whereNotIn('id', $chain)
            ->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('project_id', $projects))->orderBy('id')->get();
        foreach ($rules as $rule) {
            RunRule::dispatch($this->tenant->id(), $rule->id, $happened, $chain);
        }
    }

    public function listening(Happened $happened): int
    {
        $rules = Rule::query()->where('trigger', $happened->trigger)->where('enabled', true)->whereNull('paused')
            ->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('project_id', self::touched($happened)))->get();

        return $rules->filter(function (Rule $rule) use ($happened): bool {
            $trigger = $this->definition->trigger($rule->trigger);
            $content = $this->rules->version($rule)->content;
            $owner = $this->runner($rule, $rule->runs_as_id ?? $rule->owner_id);

            return $trigger !== null && ! is_string($owner) && self::fits($content['on'], $trigger, $happened) && $this->asking($content['steps'])
                && $this->refusal($rule, $content, $trigger, $happened->in($rule->project_id), $owner) === null;
        })->count();
    }

    /**
     * Whether one of the steps, or a step inside of one, asks people.
     *
     * @param  array<mixed>  $steps
     */
    private function asking(array $steps): bool
    {
        return array_any($steps, fn (mixed $s): bool => is_array($s) && (
            (is_string($s['do'] ?? null) && in_array($s['do'], $this->automations->source(explode('.', $s['do'])[0])?->asks() ?? [], true))
            || (is_array($s['settings'] ?? null) && array_any($s['settings'], fn (mixed $inside): bool => is_array($inside) && $this->asking($inside)))
        ));
    }

    /** @return list<string> the projects whose rules hear of it */
    public static function touched(Happened $happened): array
    {
        return [...($happened->projectId === null ? [] : [$happened->projectId]), ...array_keys($happened->parts)];
    }

    /** @param list<string> $chain rules that led here */
    public function run(string $ruleId, Happened $happened, array $chain): ?Run
    {
        $rule = Rule::query()->where('enabled', true)->whereNull('paused')->find($ruleId);
        $trigger = $rule === null ? null : $this->definition->trigger($rule->trigger);
        if ($rule === null || $trigger === null) {
            return null;
        }
        $version = $this->rules->version($rule);
        if (! self::fits($version->content['on'], $trigger, $happened)) {
            return null;
        }
        // The rule may have been moved since: a project the event does not touch is told nothing of it.
        if ($rule->project_id !== null && ! in_array($rule->project_id, self::touched($happened), true)) {
            return null;
        }
        $happened = $happened->in($rule->project_id);
        $owner = $this->runner($rule, $rule->runs_as_id ?? $rule->owner_id);
        $run = new Run(['automation_rule_id' => $rule->id, 'version_no' => $version->version_no, 'item_id' => $happened->itemId, 'actor_id' => $happened->actorId, 'log' => [], 'status' => 'stopped', 'finished_at' => now()]);
        if (is_string($owner)) {
            return $this->pause($rule, $run, $owner);
        }
        $happened = $this->definition->told($happened, $owner);
        $run->about = $happened->about === null ? null : trim("{$happened->about['trigger']} {$happened->about['item']}");

        // What a rule writes can leave the organization: no text nobody has read, no calendar of a person (S-1773).
        return $this->withLocale(app(TenantLanguages::class)->official($owner->preferredLocale()), function () use ($rule, $version, $trigger, $owner, $run, $happened, $chain): Run {
            if (count($chain) >= self::MAX_CHAIN) {
                return $this->close($run, 'stopped', [self::entry('', (string) __('automation:run.chain', ['limit' => self::MAX_CHAIN]), false)]);
            }
            if (Run::query()->whereNotIn('status', ['skipped', 'stopped'])->where('automation_rule_id', $rule->id)->where('created_at', '>=', now()->subHour())->count() >= self::RULE_PER_HOUR) {
                return $this->pause($rule, $run, 'limit');
            }
            if (Run::query()->whereNotIn('status', ['skipped', 'stopped'])->where('created_at', '>=', now()->subDay())->count() >= self::TENANT_PER_DAY) {
                $this->full();

                return $this->close($run, 'stopped', [self::entry('', (string) __('automation:run.company_limit', ['limit' => self::TENANT_PER_DAY]), false)]);
            }
            try {
                $run->item = $this->label($trigger, $happened, $owner);
                $why = $this->refusal($rule, $version->content, $trigger, $happened, $owner);
            } catch (Throwable $e) {
                return $this->failed($rule, $run, [self::entry('', self::why($e), false)]);
            }
            if ($why !== null) {
                return $this->close($run, 'skipped', [self::entry('', $why, false)]);
            }

            // What only the conditions needed is not kept with a run that waits.
            $told = self::with($happened, []);

            return $this->go($rule, $run, $version->content['steps'], $told, $chain, $owner);
        });
    }

    /** What a run waits for has happened. */
    public function wake(string $key): void
    {
        foreach (Run::query()->where('status', 'waiting')->where('wake', $key)->get() as $run) {
            RunRule::dispatch($this->tenant->id(), $run->id, null, []);
        }
    }

    /** Go on with a run whose wait is over. */
    public function resume(string $runId): void
    {
        // Only one worker takes it.
        if (Run::query()->whereKey($runId)->where('status', 'waiting')->update(['status' => 'running', 'resume_at' => null, 'wake' => null]) !== 1) {
            return;
        }
        $run = Run::query()->findOrFail($runId);
        $rule = Rule::query()->findOrFail($run->automation_rule_id);
        $state = $run->state ?? [];
        // The steps are those of who owned the rule when it began: nobody lends them their rights by taking the rule over.
        $owner = $this->runner($rule, is_string($state['owner'] ?? null) ? $state['owner'] : $rule->owner_id);
        $happened = isset($state['happened']) && is_string($state['happened']) ? unserialize($state['happened'], ['allowed_classes' => [Happened::class]]) : null;
        if (! $rule->enabled || $rule->paused !== null || is_string($owner) || ! $happened instanceof Happened) {
            $this->close($run, 'stopped', [...$run->log, self::entry('', (string) __('automation:run.off'), false)]);

            return;
        }
        /** @var list<Step> $steps */
        $steps = is_array($state['steps'] ?? null) ? $state['steps'] : [];
        /** @var list<string> $chain */
        $chain = is_array($state['chain'] ?? null) ? $state['chain'] : [];
        $this->withLocale(app(TenantLanguages::class)->official($owner->preferredLocale()), fn (): Run => $this->go($rule, $run, $steps, $happened, $chain, $owner));
    }

    /**
     * What a rule would do, without doing it: for an item, or for something that happened or could (S-2015). Only
     * then the conditions are tried as well, and the steps are told even when they would not be taken.
     *
     * @param  Content  $content  checked
     * @return array{item: string|null, holds: bool, today: bool, conditions: list<array{field: string, asked: string, value: string, holds: bool}>, log: list<Entry>, reached: list<string>}
     */
    public function trial(array $content, string $name, ?string $projectId, ?string $itemId, User $user, ?Happened $told = null): array
    {
        $trigger = $this->definition->trigger($content['trigger']) ?? abort(404);
        $rule = new Rule(['name' => $name, 'project_id' => $projectId]);
        $happened = $told ?? new Happened($content['trigger'], $itemId, $projectId, $user->id, [], array_fill_keys($trigger['values'], '?'));
        $holds = $this->holds($rule, $content, $trigger, $happened, $user);
        $conditions = $told === null || ! $this->definition->sees($trigger, $user, $happened->projectId ?? $projectId) ? [] : [
            ...self::settings($content['on'], $trigger, $happened),
            ...($content['query'] === '' ? [] : [['field' => (string) __('automation:try_query'), 'asked' => $content['query'], 'value' => '', 'holds' => $holds]]),
            ...$this->conditions->explain($content['conditions'] ?? [], $trigger, $happened, $user, $projectId),
        ];
        $said = ['item' => $this->label($trigger, $happened, $user), 'holds' => $holds && array_all($conditions, fn (array $c): bool => $c['holds']), 'today' => $told !== null && $trigger['items'] !== null, 'conditions' => $conditions, 'log' => [], 'reached' => []];
        if (! $holds && $conditions === []) {
            return $said;
        }

        // In the language of a run, so that it shows what the run would write.
        return $this->withLocale(app(TenantLanguages::class)->official(app()->getLocale()), function () use ($rule, $trigger, $content, $happened, $user, $said): array {
            $taken = $this->take($rule, $trigger, $content['steps'], [], $happened, [], $user, true);

            return [...$said, 'item' => $this->label($trigger, $happened, $user), 'log' => $taken['log'], 'reached' => $taken['reached']];
        });
    }

    /** Start a rule by hand, now. */
    public function start(Rule $rule, string $item, User $user): Run
    {
        $trigger = $this->definition->trigger($rule->trigger);
        abort_if($trigger === null || ! ($trigger['manual'] ?? false) || ! $rule->enabled || $rule->paused !== null, 404);
        $found = $this->automations->source((string) $trigger['items'])?->item($item, $user) ?? abort(404);
        abort_if($rule->project_id !== null && $rule->project_id !== $found['project_id'], 404);
        abort_unless($this->permissions->allows($user, 'automation.run_manual', $found['project_id']), 403);

        return $this->run($rule->id, new Happened($rule->trigger, $found['id'], $found['project_id'], $user->id), []) ?? abort(404);
    }

    /** Runs whose wait is over, and rules that follow the clock. */
    public function due(): void
    {
        foreach (Run::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(self::DEAD_AFTER_MINUTES))->limit(100)->get() as $run) {
            $rule = Rule::query()->findOrFail($run->automation_rule_id);
            $locale = User::query()->find($rule->owner_id)?->preferredLocale() ?? app()->getLocale();
            $this->withLocale(app(TenantLanguages::class)->official($locale), fn (): Run => $this->failed($rule, $run, [...$run->log, self::entry('', (string) __('automation:run.died'), false)]));
        }
        foreach (Run::query()->where('status', 'waiting')->where('resume_at', '<=', now())->orderBy('resume_at')->limit(500)->pluck('id') as $id) {
            if (is_string($id)) {
                RunRule::dispatch($this->tenant->id(), $id, null, []);
            }
        }
        foreach (Rule::query()->where('enabled', true)->whereNull('paused')->where('next_run_at', '<=', now())->orderBy('next_run_at')->limit(200)->get() as $rule) {
            $content = $this->rules->version($rule)->content;
            // Moved on first, so that a rule that fails here is not tried every minute.
            $rule->update(['next_run_at' => $this->rules->next($rule->trigger, $content['on'])]);
            $trigger = $this->definition->trigger($rule->trigger);
            $owner = $this->runner($rule, $rule->runs_as_id ?? $rule->owner_id);
            if ($trigger === null) {
                continue;
            }
            if (is_string($owner)) {
                $this->pause($rule, new Run(['automation_rule_id' => $rule->id, 'version_no' => $this->rules->version($rule)->version_no, 'log' => []]), $owner);

                continue;
            }
            if ($trigger['items'] === null) {
                RunRule::dispatch($this->tenant->id(), $rule->id, new Happened($rule->trigger, null, $rule->project_id), []);

                continue;
            }
            $source = $this->automations->source($trigger['items']);
            if ($source === null) {
                continue;
            }
            try {
                $ids = $source->find($content['query'], $owner, $rule->project_id, null, self::MAX_ITEMS);
            } catch (ValidationException $e) {
                $this->failed($rule, new Run(['automation_rule_id' => $rule->id, 'version_no' => $this->rules->version($rule)->version_no]), [self::entry('', self::why($e), false)]);

                continue;
            }
            foreach ($ids as $id) {
                RunRule::dispatch($this->tenant->id(), $rule->id, new Happened($rule->trigger, $id, $source->item($id, $owner)['project_id'] ?? $rule->project_id), []);
            }
        }
    }

    public function prune(): int
    {
        // Nobody looks at more of them, and a hook that is called all day must not fill the table.
        foreach (Heard::query()->distinct()->pluck('trigger') as $trigger) {
            $last = Heard::query()->where('trigger', $trigger)->latest('id')->skip(Heard::KEPT - 1)->first(['id']);
            if ($last !== null) {
                Heard::query()->where('trigger', $trigger)->where('id', '<', $last->id)->toBase()->delete();
            }
        }
        $old = Run::query()->where('status', '!=', 'waiting')->where(fn (Builder $q) => $q->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->orWhere(fn (Builder $s) => $s->where('status', 'skipped')->where('created_at', '<', now()->subDays(self::KEEP_SKIPPED_DAYS))));

        return $old->toBase()->delete() + Heard::query()->where('occurred_at', '<', now()->subDays(Heard::KEEP_DAYS))->toBase()->delete();
    }

    /**
     * Why a rule does not run for what happened, in words for its log; null when it runs.
     *
     * @param  Content  $content
     * @param  Trigger  $trigger
     */
    private function refusal(Rule $rule, array $content, array $trigger, Happened $happened, User $owner): ?string
    {
        if (! $this->definition->sees($trigger, $owner, $happened->projectId ?? $rule->project_id)) {
            return (string) __('automation:skip.right');
        }
        if (! $this->holds($rule, $content, $trigger, $happened, $owner)) {
            return (string) __($content['query'] === '' ? 'automation:skip.right' : 'automation:skip.query', ['query' => $content['query']]);
        }
        $fails = array_find($this->conditions->explain($content['conditions'] ?? [], $trigger, $happened, $owner, $rule->project_id), fn (array $c): bool => ! $c['holds']);

        return $fails === null ? null : (string) __('automation:skip.condition', ['field' => $fails['field'], 'asked' => $fails['asked'], 'value' => $fails['value']]);
    }

    /**
     * @param  Content  $content
     * @param  Trigger  $trigger
     */
    private function holds(Rule $rule, array $content, array $trigger, Happened $happened, User $owner): bool
    {
        // Nobody learns through a rule what they may not see.
        if (! $this->definition->sees($trigger, $owner, $happened->projectId ?? $rule->project_id)) {
            return false;
        }

        return $trigger['items'] === null || ($happened->itemId !== null && ($this->automations->source($trigger['items'])?->find($content['query'], $owner, $rule->project_id, $happened->itemId, 1) ?? []) !== []);
    }

    /**
     * @param  list<Step>  $steps
     * @param  list<string>  $chain
     */
    private function go(Rule $rule, Run $run, array $steps, Happened $happened, array $chain, User $owner): Run
    {
        $trigger = $this->definition->trigger($rule->trigger) ?? throw new \LogicException('A running rule has a trigger.');
        // There before its first step: when the worker dies, somebody hears of it (AUT-10).
        $run->fill(['status' => 'running', 'finished_at' => null])->save();
        $result = $this->take($rule, $trigger, $steps, $run->log, $happened, $chain, $owner, false, $run->id);
        if ($result['resume_at'] !== null) {
            $run->fill(['status' => 'waiting', 'log' => $result['log'], 'resume_at' => $result['resume_at'], 'wake' => $result['wake'], 'finished_at' => null, 'state' => ['steps' => $result['rest'], 'happened' => serialize($happened), 'chain' => $chain, 'owner' => $owner->id]])->save();

            return $run;
        }

        return $result['ok'] ? $this->close($run, 'done', $result['log']) : $this->failed($rule, $run, $result['log']);
    }

    /**
     * @param  Trigger  $trigger
     * @param  list<Step>  $steps
     * @param  list<Entry>  $log
     * @param  Happened  $happened  gets the words steps leave for those after them
     * @param  list<string>  $chain
     * @param  string|null  $runId  null in a trial
     * @return array{ok: bool, log: list<Entry>, rest: list<Step>, resume_at: CarbonImmutable|null, wake: string|null, reached: list<string>}
     */
    private function take(Rule $rule, array $trigger, array $steps, array $log, Happened &$happened, array $chain, User $owner, bool $trial, ?string $runId = null): array
    {
        $reached = [];
        while ($steps !== []) {
            $step = array_shift($steps);
            if (count($log) >= self::MAX_TAKEN) {
                return ['ok' => false, 'log' => [...$log, self::entry($step['do'], (string) __('automation:errors.many_steps', ['limit' => self::MAX_TAKEN]), false)], 'rest' => [], 'resume_at' => null, 'wake' => null, 'reached' => $reached];
            }
            try {
                $source = $this->automations->source(explode('.', $step['do'])[0]) ?? throw ValidationException::withMessages(['do' => __('automation:errors.action')]);
                // A step can be about an item that hangs together with the first one.
                $at = isset($step['item']) ? new Happened($happened->trigger, $step['item'], $happened->projectId, $happened->actorId, $happened->facts, $happened->values, at: $happened->at, about: $happened->about) : $happened;
                // Read anew for every step: the one before may have changed the item.
                $values = $this->values($rule, $trigger, $at, $owner);
                $outward = in_array($step['do'], $source->outward(), true);
                $words = self::used($step['settings']);
                $written = ($values['ai.checked'] ?? '') !== '1' && in_array('ai.answer', $words, true);
                // What a person was shown about this item with the question, and said yes to.
                $asked = self::asked($values, $step['item'] ?? '');
                $of = $step['item'] ?? '';
                $approved = ($values["approved:{$of}"] ?? '') === '1' && $asked !== [];
                // The title of an item can be one of AI too, where a rule wrote it and nobody has read it.
                $mark = $values['ai.unread'] ?? '';
                $unread = ! $approved && in_array($mark, $words, true);
                // A value kept from words of AI stays one of AI, until a person was shown it and said yes (S-1889).
                $kept = array_values(array_intersect(array_filter(explode(' ', $values['ai.kept'] ?? '')), $words));
                $hidden = array_any($kept, fn (string $w): bool => ! $approved || ! isset($asked[$w]) || ($values['ai.refused'] ?? '') === '1');
                if ($outward && ($written || $unread || $hidden)) {
                    throw ValidationException::withMessages(['do' => __('automation:errors.unchecked')]);
                }
                if ($outward && $approved) {
                    $values = [...$values, ...$asked];
                }
                $settings = self::filled($step['settings'], $values);
                $asks = in_array($step['do'], $source->asks(), true);
                $byAi = $written || $kept !== [] || in_array($mark, $words, true);
                if ($asks) {
                    $raw = $source->leaves($step['do'], $step['settings']);
                    if ($raw !== [] && $approved) {
                        // As shown with the question before, like every step that sends.
                        $values = [...$values, ...$asked];
                        $settings = self::filled($step['settings'], $values);
                    }
                    $settings['by_ai'] = $byAi;
                    // Words of AI nobody has read: a question to a customer needs a person before it.
                    $inside = array_merge(...array_map(Definition::used(...), $raw));
                    $settings['unread'] = (($values['ai.checked'] ?? '') !== '1' && in_array('ai.answer', $inside, true)) || (! $approved && in_array($mark, $inside, true))
                        || array_any(array_intersect($kept, $inside), fn (string $w): bool => ! $approved || ! isset($asked[$w]) || ($values['ai.refused'] ?? '') === '1');
                    $settings['refused'] = ($values['ai.refused'] ?? '') === '1' && $settings['unread'];
                    $settings['raw'] = $raw;
                    // Whether this yes is the last one the rule asks for.
                    $settings['last'] = ! $this->asking([...(is_array($settings['then'] ?? null) ? $settings['then'] : []), ...$steps]);
                    // Also where the steps are those of a service account.
                    $settings['author'] = $rule->owner_id;
                    $settings['sends'] = $this->sends([...(is_array($settings['then'] ?? null) ? $settings['then'] : []), ...array_map(fn (array $s): array => ['for' => ($s['item'] ?? '') === $of, ...$s], $steps)], $values, $at, $owner);
                    $settings['seal'] = self::seal($settings['sends'], $source->leaves($step['do'], $settings));
                }
                // Of the texts a step writes only a title is a word for others; a choice of the author's own list is none of AI.
                $title = is_string($step['settings']['title'] ?? null) ? Definition::used($step['settings']['title']) : null;
                $spread = ($written && ($values['ai.free'] ?? '') === '1' && in_array('ai.answer', $title ?? [], true)) || ($mark !== '' && ($title === null || in_array($mark, $title, true))) || array_intersect($kept, $title ?? []) !== [];
                $done = $this->causation->within([...$chain, (string) $rule->id], fn () => $source->act($step['do'], $settings, $at, $owner, $trial), $rule->name, str_ends_with($rule->trigger, '.manual') ? $at->actorId : null, $spread, $runId);
                $leaves = array_diff_key($done->values, ['approved' => 1]);
                $name = $source->keeps($step['do'], $settings);
                if ($name !== null) {
                    $others = array_diff(array_filter(explode(' ', $values['ai.kept'] ?? '')), ["kept.{$name}"]);
                    $leaves['ai.kept'] = implode(' ', [...$others, ...($byAi ? ["kept.{$name}"] : [])]);
                }
                $keep = "asked:{$of}:";
                // An answer is about one item, until the item is asked about or taken up again.
                foreach ([...($asks || isset($done->values['approved']) ? [$of] : []), ...array_diff(array_filter(array_column($done->next, 'item'), is_string(...)), [$of])] as $item) {
                    $leaves["approved:{$item}"] = $item === $of ? $done->values['approved'] ?? '' : '';
                }
                if ($asks) {
                    // What is sent after a yes is what was shown with the question.
                    foreach ($values as $word => $value) {
                        if (preg_match('/^(ai\.|asked:|approved:)/', $word) !== 1) {
                            $leaves[$keep.$word] = $value;
                        }
                    }
                } elseif (explode('.', $step['do'])[0] === $trigger['items'] && $steps !== [] && $asked !== []) {
                    // What the rule itself has changed since then counts as it is now. Steps that cannot change the item are
                    // left out: what is new after a slow one was written by somebody else (AUT-16).
                    foreach ([...array_diff_assoc($this->values($rule, $trigger, $at, $owner), $values), ...$done->values] as $word => $value) {
                        if (isset($asked[$word])) {
                            $leaves[$keep.$word] = $value;
                        }
                    }
                }
            } catch (Throwable $e) {
                return ['ok' => false, 'log' => [...$log, self::entry($step['do'], self::why($e), false)], 'rest' => [], 'resume_at' => null, 'wake' => null, 'reached' => $reached];
            }
            array_push($reached, ...$done->reached);
            // A trial shows what would leave the company, with its words filled in.
            $log[] = self::entry($step['do'], $trial && $outward ? implode("\n", [$done->what, ...self::texts($settings)]) : $done->what, true);
            $happened = $leaves === [] ? $happened : self::with($happened, $leaves);
            if ($done->stop) {
                break;
            }
            $steps = [...(isset($step['item']) ? array_map(fn (array $s): array => ['item' => $step['item'], ...$s], $done->next) : $done->next), ...$steps];
            if ($done->resumeAt !== null && ! $trial) {
                return ['ok' => true, 'log' => $log, 'rest' => $steps, 'resume_at' => $done->resumeAt, 'wake' => $done->wake, 'reached' => $reached];
            }
        }

        return ['ok' => true, 'log' => $log, 'rest' => [], 'resume_at' => null, 'wake' => null, 'reached' => $reached];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    private static function filled(array $settings, array $values): array
    {
        foreach ($settings as $key => $value) {
            if (is_array($value) && self::entries($value) !== []) {
                $settings[$key] = array_map(fn (array $entry): array => self::filled($entry, $values), self::entries($value));

                continue;
            }
            // A condition is never put together from texts, nor what AI is asked to do.
            if (is_string($value) && $key !== 'query' && $key !== 'about') {
                // One word is one address: who sends the word does not make a list of it.
                $settings[$key] = Definition::fill($value, $key === 'to' ? array_map(fn (string $v): string => explode(',', $v)[0], $values) : $values);
            }
        }

        return $settings;
    }

    /**
     * The entries of a setting that is a list of its own; nothing for steps, which are filled in when it is their turn.
     *
     * @param  array<mixed>  $value
     * @return list<array<string, mixed>>
     */
    private static function entries(array $value): array
    {
        /** @var list<array<string, mixed>> $entries checked when the rule was saved */
        $entries = array_values(array_filter($value, is_array(...)));

        return $entries !== [] && count($entries) === count($value) && ! array_any($entries, fn (array $e): bool => isset($e['do'])) ? $entries : [];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string> the words its texts fill in, also those of its entries
     */
    private static function used(array $settings): array
    {
        $words = [];
        foreach ($settings as $value) {
            if (is_string($value)) {
                array_push($words, ...Definition::used($value));
            } elseif (is_array($value)) {
                foreach (self::entries($value) as $entry) {
                    array_push($words, ...self::used($entry));
                }
            }
        }

        return $words;
    }

    /**
     * @param  list<string>  $sends
     * @param  list<string>  $leaves
     */
    private static function seal(array $sends, array $leaves): string
    {
        return hash('sha256', json_encode([$sends, $leaves], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function postpone(string $key, CarbonImmutable $until): void
    {
        Run::query()->where('status', 'waiting')->where('wake', $key)->update(['resume_at' => $until]);
    }

    public function renew(string $key, string $seal): ?array
    {
        $run = Run::query()->where('status', 'waiting')->where('wake', $key)->lockForUpdate()->first();
        $rule = $run === null ? null : Rule::query()->find($run->automation_rule_id);
        $trigger = $rule === null ? null : $this->definition->trigger($rule->trigger);
        $state = $run->state ?? [];
        $owner = is_string($state['owner'] ?? null) ? User::query()->whereNull('deactivated_at')->find($state['owner']) : null;
        $happened = is_string($state['happened'] ?? null) ? unserialize($state['happened'], ['allowed_classes' => [Happened::class]]) : null;
        /** @var list<Step> $steps */
        $steps = is_array($state['steps'] ?? null) ? $state['steps'] : [];
        $step = array_shift($steps);
        if ($run === null || $rule === null || $trigger === null || $owner === null || ! $happened instanceof Happened || $step === null || $trigger['items'] === null) {
            return null;
        }

        return $this->withLocale(app(TenantLanguages::class)->official($owner->preferredLocale()), function () use ($run, $rule, $trigger, $owner, $happened, $steps, $step, $state, $seal): ?array {
            $of = $step['item'] ?? '';
            $at = $of === '' ? $happened : new Happened($happened->trigger, $of, $happened->projectId, $happened->actorId, $happened->facts, $happened->values, at: $happened->at, about: $happened->about);
            try {
                $fresh = $at->itemId === null ? [] : $this->automations->source((string) $trigger['items'])?->values($at->itemId, $owner) ?? [];
            } catch (Throwable) {
                // The item is gone or closed to the owner: the run says so when it goes on.
                return null;
            }
            // Only the item is read anew: the day and who set it off are those of the question.
            $words = array_diff_key([...self::asked($happened->values, $of), ...$fresh], ['ai.unread' => 1]);
            $values = [...$this->values($rule, $trigger, $at, $owner), ...$words];
            $then = is_array($step['settings']['then'] ?? null) ? $step['settings']['then'] : [];
            $sends = $this->sends([...$then, ...array_map(fn (array $s): array => ['for' => ($s['item'] ?? '') === $of, ...$s], $steps)], $values, $at, $owner);
            $raw = $this->automations->source(explode('.', $step['do'])[0])?->leaves($step['do'], $step['settings']) ?? [];
            $leaves = array_map(fn (string $t): string => Definition::fill($t, $values), $raw);
            if (self::seal($sends, $leaves) === $seal) {
                return null;
            }
            $kept = [];
            foreach ($words as $word => $value) {
                $kept["asked:{$of}:{$word}"] = $value;
            }
            $run->update(['state' => [...$state, 'happened' => serialize(self::with($happened, $kept))]]);
            $mark = $fresh['ai.unread'] ?? '';

            return ['sends' => $sends, 'leaves' => $leaves, 'raw' => $raw, 'answer' => $happened->values['ai.answer'] ?? '', 'unread' => $mark !== '' && in_array($mark, array_merge(...array_map(Definition::used(...), $raw)), true), 'seal' => self::seal($sends, $leaves)];
        });
    }

    /**
     * What steps would send, for who is asked about it. "for" says no for steps about another item than the one asked about.
     *
     * @param  array<mixed>  $steps
     * @param  array<string, string>|null  $values  null inside a part for other items: their words are not known yet
     * @return list<string>
     */
    private function sends(array $steps, ?array $values, Happened $at, User $owner): array
    {
        $texts = [];
        foreach ($steps as $step) {
            $do = is_array($step) && is_string($step['do'] ?? null) ? $step['do'] : '';
            /** @var array<string, mixed> $settings */
            $settings = is_array($step) && is_array($step['settings'] ?? null) ? $step['settings'] : [];
            $source = $this->automations->source(explode('.', $do)[0]);
            $known = is_array($step) && ($step['for'] ?? true) === false ? null : $values;
            if ($source !== null && in_array($do, $source->outward(), true)) {
                $settings = $known === null ? $settings : self::filled($settings, $values);
                try {
                    $what = $source->act($do, $settings, $at, $owner, true)->what;
                } catch (Throwable) {
                    // It would fail as it stands; the texts say enough.
                    $what = '';
                }
                $texts[] = implode("\n", array_filter([$what, ...self::texts($settings)], fn (string $t): bool => $t !== ''));

                continue;
            }
            // A question to a customer inside of a part leaves as well.
            array_push($texts, ...($source?->leaves($do, $known === null ? $settings : self::filled($settings, $values)) ?? []));
            foreach (['then', 'else', 'steps'] as $part) {
                array_push($texts, ...$this->sends(is_array($settings[$part] ?? null) ? $settings[$part] : [], $part === 'steps' ? null : $known, $at, $owner));
            }
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string> the words of a step that leaves the company, the subject first
     */
    private static function texts(array $settings): array
    {
        return array_values(array_filter(array_diff_key(['subject' => '', ...$settings], ['to' => 1, 'target' => 1, 'customer' => 1]), fn (mixed $t): bool => is_string($t) && $t !== ''));
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string> the words as they were when a person was asked about this item
     */
    private static function asked(array $values, string $item): array
    {
        $words = [];
        foreach ($values as $word => $value) {
            if (str_starts_with($word, "asked:{$item}:")) {
                $words[substr($word, strlen("asked:{$item}:"))] = $value;
            }
        }

        return $words;
    }

    /** @param array<string, string> $values words to add */
    private static function with(Happened $happened, array $values): Happened
    {
        return new Happened($happened->trigger, $happened->itemId, $happened->projectId, $happened->actorId, $happened->facts, [...$happened->values, ...$values], at: $happened->at, about: $happened->about);
    }

    /**
     * @param  Trigger  $trigger
     * @return array<string, string>
     */
    private function values(Rule $rule, array $trigger, Happened $happened, User $owner): array
    {
        return [
            'rule' => $rule->name, 'person' => $happened->actorId === null ? '' : User::query()->find($happened->actorId)->name ?? '', 'today' => app(Formats::class)->for(null)->day(CarbonImmutable::now($this->tenant->current()->timezone)->toDateString()),
            ...$happened->values, ...($trigger['items'] === null || $happened->itemId === null ? [] : $this->automations->source($trigger['items'])?->values($happened->itemId, $owner) ?? []),
        ];
    }

    /** @param Trigger $trigger */
    public function label(array $trigger, Happened $happened, User $owner): ?string
    {
        if ($trigger['items'] === null || $happened->itemId === null) {
            return null;
        }
        try {
            $values = array_values($this->automations->source($trigger['items'])?->values($happened->itemId, $owner) ?? []);
        } catch (HttpExceptionInterface) {
            // Not a thing the owner of the rule may see, so not in the log either.
            return null;
        }

        return mb_substr(implode(' ', array_slice($values, 0, 2)), 0, 300);
    }

    /**
     * @param  array<string, mixed>  $on
     * @param  Trigger  $trigger
     */
    private static function fits(array $on, array $trigger, Happened $happened): bool
    {
        // A rule on the clock or by hand has settings of its own, not conditions.
        if ($happened->facts === []) {
            return true;
        }

        return array_all($trigger['settings'], function (array $s) use ($on, $happened): bool {
            $want = $on[$s['key']] ?? '';

            return $want === '' || in_array($want, (array) ($happened->facts[$s['key']] ?? []), true);
        });
    }

    /**
     * What the settings of the trigger ask for, and what there was.
     *
     * @param  array<string, mixed>  $on
     * @param  Trigger  $trigger
     * @return list<array{field: string, asked: string, value: string, holds: bool}>
     */
    private static function settings(array $on, array $trigger, Happened $happened): array
    {
        $found = [];
        foreach ($happened->facts === [] ? [] : $trigger['settings'] as $s) {
            $want = $on[$s['key']] ?? '';
            if (is_string($want) && $want !== '') {
                $names = array_column($s['options'] ?? [], 'text', 'value');
                $was = (array) ($happened->facts[$s['key']] ?? []);
                $found[] = [
                    'field' => (string) __($s['label']), 'asked' => __('automation:op.is').' '.($names[$want] ?? $want),
                    'value' => $was === [] ? (string) __('automation:unknown') : implode(', ', array_map(fn (string $v): string => $names[$v] ?? $v, $was)), 'holds' => in_array($want, $was, true),
                ];
            }
        }

        return $found;
    }

    /** Whose rights a run has: a person, or a service account of the company. A text says why there is nobody. */
    private function runner(Rule $rule, string $id): User|string
    {
        $user = User::query()->whereNull('deactivated_at')->find($id);
        if ($id === $rule->runs_as_id || $user?->user_type === UserType::Service) {
            // Who may use the account wrote the steps, so it needs no right to make rules itself (S-2006).
            return $this->automations->accounts()?->usable($id) ?? 'account';
        }
        if ($user === null) {
            return 'owner';
        }

        // Whoever lost the right to make rules does not act through an old one (AUT-13).
        return $this->permissions->allows($user, 'automation.manage', $rule->project_id) ? $user : 'manage';
    }

    private function pause(Rule $rule, Run $run, string $why): Run
    {
        $rule->update(['paused' => $why]);
        $this->audit->record('automation.rule_paused', $rule, ['name' => $rule->name, 'why' => $why]);
        $this->tell($rule, 'paused');

        return $this->close($run, 'stopped', [...$run->log, self::entry('', (string) __("automation:run.{$why}"), false)]);
    }

    /** The administrators hear once a day that the rules of the company stand still. */
    private function full(): void
    {
        if (Cache::add("automation-full:{$this->tenant->id()}", true, now()->addDay())) {
            foreach (User::query()->whereNull('deactivated_at')->whereIn('id', DataAreas::administrators())->get() as $user) {
                try {
                    $user->notify(new RuleNotice('automation.trouble', 'automation:notice.company_limit', ['limit' => self::TENANT_PER_DAY], '/automation'));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /** @param list<Entry> $log */
    private function failed(Rule $rule, Run $run, array $log): Run
    {
        // Once is enough: not for every run of a broken rule.
        if (Run::query()->where('automation_rule_id', $rule->id)->whereIn('status', ['done', 'failed'])->when($run->exists, fn (Builder $q) => $q->whereKeyNot($run->id))->latest('id')->value('status') !== 'failed') {
            $this->tell($rule, 'failed');
        }

        return $this->close($run, 'failed', $log);
    }

    /** @param list<Entry> $log */
    private function close(Run $run, string $status, array $log): Run
    {
        $run->fill(['status' => $status, 'log' => $log, 'state' => null, 'resume_at' => null, 'wake' => null, 'finished_at' => now()])->save();

        return $run;
    }

    private function tell(Rule $rule, string $what): void
    {
        // Nobody owns what runs as a service account: the administrators hear of it.
        foreach (User::query()->whereNull('deactivated_at')->whereIn('id', $rule->runs_as_id === null ? [$rule->owner_id] : DataAreas::administrators())->get() as $user) {
            try {
                $user->notify(new RuleNotice('automation.trouble', "automation:notice.{$what}", ['name' => $rule->name], "/automation/{$rule->id}"));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** @return Entry */
    private static function entry(string $do, string $what, bool $ok): array
    {
        return ['do' => $do, 'what' => $what, 'ok' => $ok];
    }

    private static function why(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return $e->validator->errors()->first();
        }
        if ($e instanceof ModelNotFoundException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 404)) {
            return (string) __('automation:run.gone');
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403) {
            return (string) __('automation:run.right');
        }
        report($e);

        return (string) __('automation:run.error');
    }
}
