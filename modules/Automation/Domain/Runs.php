<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Models\User;
use App\Support\Lists;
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

    /** @var array<string, bool> what the reader may see, asked once each */
    private array $shown = [];

    public function __construct(private readonly Rules $rules, private readonly Definition $definition, private readonly Permissions $permissions, private readonly Automations $automations, private readonly ProjectDirectory $projects) {}

    /** Whether a person may read what a rule did: "done" would answer a condition they may not know. */
    public function reads(Rule $rule, User $user, ?RuleVersion $version = null): bool
    {
        return $this->permissions->allows($user, 'automation.logs.view', $rule->project_id) && $this->readsVersion($version ?? $this->rules->version($rule), $user);
    }

    /** The same for a run: by the conditions and the project of the rule as it was then, not as it is now. */
    public function readsRun(Rule $rule, Run $run, User $user): bool
    {
        return $this->reads($rule, $user) && $this->readsVersion($this->then($run), $user);
    }

    /** Whether the list of rules may say how the last run ended: only while it was a rule of the same project. */
    public function ended(Rule $rule, Run $run, User $user): bool
    {
        $then = $this->then($run);

        return $then->projectId() === $rule->project_id && $this->definition->knows($this->rules->version($rule)->content, $user, $rule->project_id) && $this->definition->knows($then->content, $user, $rule->project_id);
    }

    private function then(Run $run): RuleVersion
    {
        return RuleVersion::query()->where('automation_rule_id', $run->automation_rule_id)->where('version_no', $run->version_no)->firstOrFail();
    }

    private function readsVersion(RuleVersion $version, User $user): bool
    {
        return $this->permissions->allows($user, 'automation.logs.view', $version->projectId()) && $this->definition->knows($version->content, $user, $version->projectId());
    }

    /**
     * The versions whose runs a person may read.
     *
     * @param  list<string>  $rules
     * @return array<string, RuleVersion> by rule and number
     */
    private function versions(array $rules, User $user): array
    {
        $found = [];
        $ran = Run::query()->selectRaw('1')->whereColumn('automation_runs.automation_rule_id', 'automation_rule_versions.automation_rule_id')->whereColumn('automation_runs.version_no', 'automation_rule_versions.version_no');
        foreach (RuleVersion::query()->whereIn('automation_rule_id', $rules)->whereExists($ran)->get() as $version) {
            if ($this->readsVersion($version, $user)) {
                $found["{$version->automation_rule_id} {$version->version_no}"] = $version;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, RuleVersion>  $versions
     * @return Builder<Run> their runs, the newest first
     */
    private static function of(array $versions): Builder
    {
        $numbers = [];
        foreach ($versions as $version) {
            $numbers[$version->automation_rule_id][] = $version->version_no;
        }

        return Run::query()->latest('id')->where(function (Builder $q) use ($numbers): void {
            // Without any there is nothing to read.
            $q->whereRaw('1 = 0');
            foreach ($numbers as $rule => $of) {
                $q->orWhere(fn (Builder $o) => $o->where('automation_rule_id', $rule)->whereIn('version_no', $of));
            }
        });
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
        $wanted = $filters['rule'] ?? '';
        $versions = $this->versions(Lists::strings($rules->modelKeys()), $user);
        $runs = self::of($wanted === '' ? $versions : array_filter($versions, fn (RuleVersion $v): bool => $v->automation_rule_id === $wanted))
            ->when($filters['run'] ?? null, fn (Builder $q, string $id) => $q->whereKey($id))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($from, fn (Builder $q, CarbonImmutable $at) => $q->where('created_at', '>=', $at))
            ->when($to, fn (Builder $q, CarbonImmutable $at) => $q->where('created_at', '<', $at))
            ->when($item !== '', fn (Builder $q) => $q->whereIn('item_id', $this->found($item, $user)))
            ->paginate(self::PAGE)->withQueryString();
        $byId = $rules->keyBy('id');
        $projects = $this->projects->projects(array_values(array_unique(array_filter(array_map(fn (RuleVersion $v): ?string => $v->projectId(), $versions)))));
        $names = self::names($runs->getCollection()->all());

        $data = array_map(function (Run $run) use ($byId, $versions, $projects, $names, $user): array {
            $rule = $byId[$run->automation_rule_id] ?? throw new \LogicException('The runs are those of these rules.');

            $then = $versions["{$run->automation_rule_id} {$run->version_no}"];
            $project = $then->projectId();

            return ['rule' => ['id' => $rule->id, 'name' => $rule->name], 'project' => $project === null ? null : $projects[$project]['name'] ?? '', 'trigger' => $this->definition->trigger($then->content['trigger'])['label'] ?? null, ...$this->line($then, $run, $names, $user)];
        }, array_values($runs->items()));

        return ['data' => $data, 'current_page' => $runs->currentPage(), 'last_page' => $runs->lastPage(), 'prev_page_url' => $runs->previousPageUrl(), 'next_page_url' => $runs->nextPageUrl()];
    }

    /** @return list<array<string, mixed>> the last runs of one rule, for who may read them */
    public function last(Rule $rule, User $user, int $limit): array
    {
        $versions = $this->versions([$rule->id], $user);
        $runs = self::of($versions)->limit($limit)->get();
        $names = self::names($runs->all());

        return array_values($runs->map(fn (Run $r): array => $this->line($versions["{$rule->id} {$r->version_no}"], $r, $names, $user))->all());
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> where the person can read these runs, by id; without those they may not read
     */
    public function links(array $ids, User $user): array
    {
        $runs = Run::query()->whereIn('id', $ids)->get(['id', 'automation_rule_id', 'version_no']);
        $versions = $this->versions(Lists::strings($runs->pluck('automation_rule_id')->unique()), $user);
        $may = Rule::query()->whereIn('id', $runs->pluck('automation_rule_id')->unique())->get()->filter(fn (Rule $r): bool => $this->reads($r, $user))->modelKeys();
        $links = [];
        foreach ($runs as $run) {
            if (in_array($run->automation_rule_id, $may, true) && isset($versions["{$run->automation_rule_id} {$run->version_no}"])) {
                $links[$run->id] = route('automation.log', ['run' => $run->id], false);
            }
        }

        return $links;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function line(RuleVersion $then, Run $run, array $names, User $user): array
    {
        $hidden = $this->hidden($then, $run, $user);
        $link = $hidden || $run->item_id === null ? null : $this->automations->source((string) $this->automations->itemsOf($then->content['trigger']))?->link($run->item_id);

        return ['id' => $run->id, 'status' => $run->status, 'item' => $hidden ? null : $run->item, 'link' => $link, 'person' => $names[$run->actor_id] ?? null, 'version' => $run->version_no, 'at' => $run->created_at->toIso8601String(), 'resume_at' => $run->resume_at?->toIso8601String(), 'log' => $this->lines($then, $run, $user, $hidden)];
    }

    /**
     * The lines of a run as this person may read them.
     *
     * @return list<Entry>
     */
    public function told(Run $run, User $user): array
    {
        $then = $this->then($run);

        return $this->lines($then, $run, $user, $this->hidden($then, $run, $user));
    }

    /** @return list<Entry> */
    private function lines(RuleVersion $then, Run $run, User $user, bool $hidden): array
    {
        return array_map(function (array $entry) use ($then, $user, $hidden): array {
            if ($hidden) {
                return [...$entry, 'what' => (string) __('automation:log.hidden')];
            }
            $needs = $this->automations->source(explode('.', $entry['do'])[0])?->reads($entry['do']);

            return $needs === null || $this->permissions->allows($user, $needs['right'], $then->projectId()) ? $entry : [...$entry, 'what' => (string) __('automation:log.hidden_step', ['step' => __($needs['label'])])];
        }, $run->log);
    }

    /** Whether what the rule started on, or what else its texts tell of, is nothing for this person. */
    private function hidden(RuleVersion $then, Run $run, User $user): bool
    {
        [$trigger, $item] = [...explode(' ', $run->about ?? '', 2), ''];

        return ! $this->shows($then->content['trigger'], $run->item_id, $user, $then->projectId()) || ($run->about !== null && ! $this->shows($trigger, $item === '' ? null : $item, $user, $then->projectId()));
    }

    private function shows(string $trigger, ?string $item, User $user, ?string $projectId): bool
    {
        return $this->shown["{$user->id} {$trigger} {$item} {$projectId}"] ??= $this->definition->shows($trigger, $item, $user, $projectId);
    }

    /** @return list<string> the ids of what the person means by a text like "PRO-12" */
    private function found(string $text, User $user): array
    {
        return array_values(array_filter(array_map(fn (AutomationSource $source): ?string => $source->item($text, $user)['id'] ?? null, $this->automations->sources())));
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
