<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Models\ApiToken;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules of the company (PRD-AUTO-01, PRD-AUTO-06). A rule of one project
 * belongs to who manages rules there, a rule of the company to who does so
 * everywhere.
 *
 * Whoever saves a rule owns it from then on: otherwise somebody could write
 * steps that run with the rights of another. A rule of the company can run as an
 * account that belongs to nobody (S-2006): only who has all the rights of the
 * account writes its steps.
 *
 * @phpstan-import-type Content from Definition
 */
final class Rules
{
    /** Rules of a project, and of the company for all its projects. */
    private const int MAX = 200;

    public function __construct(private readonly Definition $definition, private readonly Automations $automations, private readonly Permissions $permissions, private readonly AuditLog $audit) {}

    /** @return list<string>|null projects where the person has a right; null for everywhere */
    public function projects(User $user, string $permission): ?array
    {
        return $this->permissions->allows($user, $permission) ? null
            : array_values(array_filter($this->permissions->projectIds($user), fn (string $id): bool => $this->permissions->allows($user, $permission, $id)));
    }

    /** @return Builder<Rule> */
    public function visible(User $user): Builder
    {
        $ids = $this->projects($user, 'automation.view');

        return Rule::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('project_id', $ids))->orderBy('name')->orderBy('id');
    }

    /** A rule somebody may not see looks like one that does not exist. */
    public function find(string $id, User $user, string $permission = 'automation.view'): Rule
    {
        $rule = Rule::query()->find($id);
        abort_if($rule === null || ! $this->permissions->allows($user, 'automation.view', $rule->project_id), 404);
        abort_unless($this->permissions->allows($user, $permission, $rule->project_id), 403);

        return $rule;
    }

    public function version(Rule $rule): RuleVersion
    {
        return RuleVersion::query()->findOrFail($rule->current_version_id);
    }

    /**
     * @param  array<array-key, mixed>  $content  as sent
     * @param  int|null  $seen  version the author looked at; null for a new rule
     */
    public function save(?string $id, string $name, ?string $projectId, array $content, ?int $seen, User $actor): Rule
    {
        $old = $id === null ? null : $this->find($id, $actor, 'automation.manage');
        abort_unless($this->permissions->allows($actor, 'automation.manage', $projectId), 403);
        if ($old !== null && ! $this->definition->knows($this->version($old)->content, $actor, $old->project_id)) {
            throw ValidationException::withMessages(['conditions' => __('automation:errors.hidden_conditions')]);
        }
        if ($old !== null && ! array_key_exists('conditions', $content) && ($content['trigger'] ?? null) === $old->trigger) {
            // A program that does not know conditions does not take them away.
            $content['conditions'] = $this->version($old)->content['conditions'] ?? [];
        }
        $content = $this->definition->check($content, $actor, $projectId);

        return DB::transaction(function () use ($old, $name, $projectId, $content, $seen, $actor): Rule {
            $rule = $old === null ? new Rule(['enabled' => false]) : Rule::query()->lockForUpdate()->findOrFail($old->id);
            abort_unless($this->lends($rule, $actor), 403);
            if ($rule->runs_as_id !== null && $projectId !== null) {
                throw ValidationException::withMessages(['project_id' => __('automation:errors.runs_as_company')]);
            }
            $no = 1;
            if ($old !== null) {
                $no = $this->version($rule)->version_no;
                if ($seen !== $no) {
                    throw ValidationException::withMessages(['version' => __('automation:errors.changed_meanwhile')]);
                }
                $no++;
            } elseif (Rule::query()->where('project_id', $projectId)->count() >= self::MAX) {
                throw ValidationException::withMessages(['name' => __('automation:errors.many_rules', ['limit' => self::MAX])]);
            }
            $from = $old === null ? null : $rule->owner_id;
            $rule->fill(['name' => $name, 'project_id' => $projectId, 'owner_id' => $actor->id, 'trigger' => $content['trigger'], 'paused' => null, 'next_run_at' => $this->next($content['trigger'], $content['on'])])->save();
            $version = RuleVersion::query()->create(['automation_rule_id' => $rule->id, 'version_no' => $no, 'content' => $content, 'scope' => $projectId ?? RuleVersion::COMPANY, 'created_by' => $actor->id]);
            $rule->update(['current_version_id' => $version->id]);
            $this->audit->record('automation.rule_saved', $rule, ['name' => $name, 'version' => $no, 'owner_before' => $from, 'steps' => self::kinds($content['steps'])], $actor);

            return $rule;
        }, 3);
    }

    /** Switch a rule on or off. On makes the person its owner, like saving does. */
    public function switch(Rule $rule, bool $on, User $actor): void
    {
        DB::transaction(function () use ($rule, $on, $actor): void {
            // Asked while the rule is held: meanwhile somebody may let it run as an account (S-2006).
            $locked = Rule::query()->lockForUpdate()->findOrFail($rule->id);
            if ($on) {
                abort_unless($this->lends($locked, $actor), 403);
                // The rights or choices may have changed since it was saved.
                $this->definition->check($this->version($locked)->content, $actor, $locked->project_id);
            }
            $locked->update(['enabled' => $on, 'paused' => null, ...($on ? ['owner_id' => $actor->id, 'next_run_at' => $this->next($locked->trigger, $this->version($locked)->content['on'])] : [])]);
            $this->audit->record($on ? 'automation.rule_enabled' : 'automation.rule_disabled', $locked, ['name' => $locked->name], $actor);
        }, 3);
        $rule->refresh();
    }

    /**
     * Let a rule of the company run as a service account, or as the person again. A rule whose account cannot be
     * used any more can always be taken over: it then does only what the person may do.
     *
     * @param  string|null  $account  null for the person
     * @param  int  $seen  version the person looked at
     */
    public function runAs(Rule $rule, ?string $account, int $seen, User $actor): void
    {
        DB::transaction(function () use ($rule, $account, $seen, $actor): void {
            $locked = Rule::query()->lockForUpdate()->findOrFail($rule->id);
            $version = $this->version($locked);
            abort_unless($this->lends($locked, $actor) || ($account === null && $this->stands($locked)), 403);
            if ($seen !== $version->version_no) {
                throw ValidationException::withMessages(['version' => __('automation:errors.changed_meanwhile')]);
            }
            if (! $this->definition->knows($version->content, $actor, $locked->project_id)) {
                throw ValidationException::withMessages(['conditions' => __('automation:errors.hidden_conditions')]);
            }
            if ($account !== null) {
                $accounts = $this->automations->accounts() ?? abort(404);
                abort_unless($accounts->may($actor, $accounts->usable($account) ?? abort(404)), 403);
                if ($locked->project_id !== null) {
                    throw ValidationException::withMessages(['runs_as' => __('automation:errors.runs_as_company')]);
                }
            }
            $this->definition->check($version->content, $actor, $locked->project_id);
            $before = $locked->runs_as_id;
            $locked->update(['runs_as_id' => $account, 'owner_id' => $actor->id, 'paused' => $locked->paused === 'account' ? null : $locked->paused]);
            $this->audit->record('automation.rule_runs_as', $locked, ['name' => $locked->name, 'account' => $account, 'account_before' => $before], $actor);
        }, 3);
    }

    /**
     * Whether the person may write steps for who the rule runs as: their own, or those of an account they may use. A
     * connected app never writes for an account: the rule would go on after the app and the person are gone.
     */
    public function lends(Rule $rule, User $actor): bool
    {
        if ($rule->runs_as_id === null) {
            return true;
        }
        $token = $actor->currentAccessToken();
        if ($token instanceof ApiToken && $token->app_id !== null) {
            return false;
        }
        $accounts = $this->automations->accounts();
        $account = $accounts?->usable($rule->runs_as_id);

        return $accounts !== null && $account !== null && $accounts->may($actor, $account);
    }

    /** Whether the rule stands still because its account cannot be used any more. */
    public function stands(Rule $rule): bool
    {
        return $rule->runs_as_id !== null && $this->automations->accounts()?->usable($rule->runs_as_id) === null;
    }

    public function delete(Rule $rule, User $actor): void
    {
        DB::transaction(function () use ($rule, $actor): void {
            $locked = Rule::query()->lockForUpdate()->findOrFail($rule->id);
            abort_unless($this->lends($locked, $actor) || $this->stands($locked), 403);
            $this->audit->record('automation.rule_deleted', $locked, ['name' => $locked->name, 'steps' => self::kinds($this->version($locked)->content['steps'])], $actor);
            $locked->delete();
        }, 3);
    }

    /**
     * @param  array<mixed>  $steps
     * @return list<string> the kinds of steps, also of those inside others
     */
    private static function kinds(array $steps): array
    {
        $kinds = [];
        array_walk_recursive($steps, function (mixed $value, int|string $key) use (&$kinds): void {
            if ($key === 'do' && is_string($value)) {
                $kinds[$value] = $value;
            }
        });

        return array_values($kinds);
    }

    /** @param array<string, mixed> $on */
    public function next(string $trigger, array $on): ?CarbonImmutable
    {
        return $this->automations->source(explode('.', $trigger)[0])?->next($trigger, $on, CarbonImmutable::now());
    }

    /** @return list<array{id: string, name: string}> rules a person may start by hand on an item */
    public function buttons(string $module, string $projectId, User $user): array
    {
        if (! $this->permissions->allows($user, 'automation.run_manual', $projectId)) {
            return [];
        }

        return array_values(Rule::query()->where('trigger', "{$module}.manual")->where('enabled', true)->whereNull('paused')
            ->where(fn (Builder $q) => $q->whereNull('project_id')->orWhere('project_id', $projectId))->orderBy('name')->get()
            ->map(fn (Rule $r): array => ['id' => $r->id, 'name' => $r->name])->all());
    }
}
