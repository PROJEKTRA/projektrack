<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * What rules did, for who may read it (S-2013). A run acts with the rights of the owner of its rule and can name
 * what the reader may not know: such a line says only that a step ran.
 *
 * @phpstan-import-type Entry from Run
 *
 * @phpstan-type Filters array{from?: string|null, to?: string|null, rule?: string|null, status?: string|null, item?: string|null, run?: string|null}
 */
final class Runs
{
    public const array STATUSES = ['done', 'failed', 'skipped', 'stopped', 'waiting', 'running'];

    private const int PAGE = 50;

    /** @var array<string, array{id: string, project_id: string}|null> items the reader asked for, once each */
    private array $items = [];

    public function __construct(private readonly Rules $rules, private readonly Definition $definition, private readonly Permissions $permissions, private readonly Automations $automations, private readonly ProjectDirectory $projects) {}

    /** Whether a person may read what a rule did: "done" would answer a condition they may not know. */
    public function reads(Rule $rule, User $user, ?RuleVersion $version = null): bool
    {
        return $this->permissions->allows($user, 'automation.logs.view', $rule->project_id) && $this->definition->knows(($version ?? $this->rules->version($rule))->content, $user, $rule->project_id);
    }

    /** @return Collection<int, Rule> rules whose runs the person may read, by name */
    public function rules(User $user): Collection
    {
        $found = $this->rules->visible($user)->get();
        $versions = RuleVersion::query()->whereIn('id', $found->pluck('current_version_id'))->get()->keyBy('id');

        return $found->filter(fn (Rule $r): bool => $this->reads($r, $user, $versions[(string) $r->current_version_id] ?? null))->values();
    }

    /**
     * @param  Collection<int, Rule>  $rules  from rules()
     * @param  Filters  $filters
     * @return array{data: list<array<string, mixed>>, current_page: int, last_page: int, prev_page_url: string|null, next_page_url: string|null}
     */
    public function page(Collection $rules, array $filters, User $user, string $timezone): array
    {
        $day = fn (string $key): ?CarbonImmutable => ($filters[$key] ?? '') === '' ? null : CarbonImmutable::parse((string) $filters[$key], $timezone)->utc();
        $from = $day('from');
        $to = $day('to')?->setTimezone($timezone)->addDay()->utc();
        $item = trim((string) ($filters['item'] ?? ''));
        $runs = Run::query()->whereIn('automation_rule_id', $rules->modelKeys())->latest('id')
            ->when($filters['rule'] ?? null, fn (Builder $q, string $id) => $q->where('automation_rule_id', $id))
            ->when($filters['run'] ?? null, fn (Builder $q, string $id) => $q->whereKey($id))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($from, fn (Builder $q, CarbonImmutable $at) => $q->where('created_at', '>=', $at))
            ->when($to, fn (Builder $q, CarbonImmutable $at) => $q->where('created_at', '<', $at))
            ->when($item !== '', fn (Builder $q) => $q->whereIn('item_id', $this->found($item, $user)))
            ->paginate(self::PAGE)->withQueryString();
        $byId = $rules->keyBy('id');
        $projects = $this->projects->projects(array_values(array_unique(array_filter($rules->map(fn (Rule $r): ?string => $r->project_id)->all()))));
        $names = self::names($runs->getCollection()->all());

        $data = array_map(function (Run $run) use ($byId, $projects, $names, $user): array {
            $rule = $byId[$run->automation_rule_id] ?? throw new \LogicException('The runs are those of these rules.');

            return ['rule' => ['id' => $rule->id, 'name' => $rule->name], 'project' => $rule->project_id === null ? null : $projects[$rule->project_id]['name'] ?? '', 'trigger' => $this->definition->trigger($rule->trigger)['label'] ?? null, ...$this->line($rule, $run, $names, $user)];
        }, array_values($runs->items()));

        return ['data' => $data, 'current_page' => $runs->currentPage(), 'last_page' => $runs->lastPage(), 'prev_page_url' => $runs->previousPageUrl(), 'next_page_url' => $runs->nextPageUrl()];
    }

    /** @return list<array<string, mixed>> the last runs of one rule, for who may read them */
    public function last(Rule $rule, User $user, int $limit): array
    {
        $runs = Run::query()->where('automation_rule_id', $rule->id)->latest('id')->limit($limit)->get();
        $names = self::names($runs->all());

        return array_values($runs->map(fn (Run $r): array => $this->line($rule, $r, $names, $user))->all());
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> where the person can read these runs, by id; without those they may not read
     */
    public function links(array $ids, User $user): array
    {
        $runs = Run::query()->whereIn('id', $ids)->get(['id', 'automation_rule_id']);
        $may = Rule::query()->whereIn('id', $runs->pluck('automation_rule_id')->unique())->get()->filter(fn (Rule $r): bool => $this->reads($r, $user))->modelKeys();
        $links = [];
        foreach ($runs as $run) {
            if (in_array($run->automation_rule_id, $may, true)) {
                $links[$run->id] = route('automation.log', ['run' => $run->id], false);
            }
        }

        return $links;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function line(Rule $rule, Run $run, array $names, User $user): array
    {
        $hidden = $this->hidden($rule, $run, $user);
        $link = $hidden || $run->item_id === null ? null : $this->automations->source((string) $this->automations->itemsOf($rule->trigger))?->link($run->item_id);

        return ['id' => $run->id, 'status' => $run->status, 'item' => $hidden ? null : $run->item, 'link' => $link, 'person' => $names[$run->actor_id] ?? null, 'version' => $run->version_no, 'at' => $run->created_at->toIso8601String(), 'resume_at' => $run->resume_at?->toIso8601String(), 'log' => $this->told($rule, $run, $user, $hidden)];
    }

    /**
     * The lines of a run as this person may read them.
     *
     * @return list<Entry>
     */
    public function told(Rule $rule, Run $run, User $user, ?bool $hidden = null): array
    {
        $hidden ??= $this->hidden($rule, $run, $user);

        return array_map(function (array $entry) use ($rule, $user, $hidden): array {
            if ($hidden) {
                return [...$entry, 'what' => (string) __('automation:log.hidden')];
            }
            $needs = $this->automations->source(explode('.', $entry['do'])[0])?->reads($entry['do']);

            return $needs === null || $this->permissions->allows($user, $needs['right'], $rule->project_id) ? $entry : [...$entry, 'what' => (string) __('automation:log.hidden_step', ['step' => __($needs['label'])])];
        }, $run->log);
    }

    /** Whether what the rule started on is nothing for this person. */
    private function hidden(Rule $rule, Run $run, User $user): bool
    {
        $trigger = $this->definition->trigger($rule->trigger);
        // A clock or a hook tells nothing of a record; the right it asks for is the one to make rules.
        if ($trigger === null || ($trigger['permission'] !== 'automation.manage' && ! $this->definition->sees($trigger, $user, $rule->project_id))) {
            return true;
        }

        return $trigger['items'] !== null && $run->item_id !== null && $this->item($trigger['items'], $run->item_id, $user) === null;
    }

    /** @return array{id: string, project_id: string}|null */
    private function item(string $module, string $id, User $user): ?array
    {
        $key = "{$user->id} {$module} {$id}";
        if (! array_key_exists($key, $this->items)) {
            $this->items[$key] = $this->automations->source($module)?->item($id, $user);
        }

        return $this->items[$key];
    }

    /** @return list<string> the ids of what the person means by a text like "PRO-12" */
    private function found(string $text, User $user): array
    {
        return array_values(array_filter(array_map(fn (string $module): ?string => $this->item($module, $text, $user)['id'] ?? null, array_keys($this->automations->sources()))));
    }

    /**
     * @param  array<Run>  $runs
     * @return array<string, string>
     */
    private static function names(array $runs): array
    {
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', array_unique(array_filter(array_map(fn (Run $r): ?string => $r->actor_id, $runs))))->pluck('name', 'id')->all();

        return $names;
    }
}
