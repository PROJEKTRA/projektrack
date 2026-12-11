<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain\Pql;

use App\Authorization\ProjectMemberships;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Traits\Localizable;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueLabel;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Sprint;
use Modules\Work\Domain\WorkProject;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\Workflows;

/**
 * What the names in a query mean. A name counts in every language the company
 * uses, so a shared filter works for whoever opens it. Only what a person may
 * see has a name here.
 *
 * @phpstan-type Word array{key: string, name: string, kind: string, values: list<string>}
 */
final class PqlWords
{
    use Localizable;

    /** Fields every task has, with the kind of their values. */
    public const array FIELDS = [
        'key' => 'key', 'project' => 'choice', 'customer' => 'choice', 'type' => 'choice', 'status' => 'choice', 'category' => 'choice', 'priority' => 'priority', 'assignee' => 'person', 'reporter' => 'person', 'watcher' => 'person',
        'title' => 'text', 'description' => 'text', 'comment' => 'text', 'text' => 'text', 'label' => 'choice', 'sprint' => 'choice', 'package' => 'choice', 'parent' => 'key',
        'points' => 'number', 'estimate' => 'hours', 'start' => 'date', 'due' => 'date', 'created' => 'moment', 'updated' => 'moment', 'resolved' => 'moment',
    ];

    public const array CATEGORIES = ['todo', 'in_progress', 'done'];

    private const int OFFER = 500;

    /** @var array<string, list<string>> names in all languages, by string */
    private array $names = [];

    public function __construct(
        private readonly Strings $strings,
        private readonly TenantLanguages $languages,
        private readonly Fields $fields,
        private readonly IssueTypes $types,
        private readonly Workflows $workflows,
        private readonly Access $access,
        private readonly ProjectDirectory $directory,
        private readonly ProjectMemberships $memberships,
        private readonly CompanyDirectory $companies,
    ) {}

    /** The own name of a field of every task, or the field the company added. */
    public function field(string $name): string|CustomField
    {
        $want = mb_strtolower($name);
        if (isset(self::FIELDS[$want])) {
            return $want;
        }
        foreach (array_keys(self::FIELDS) as $key) {
            if (in_array($want, $this->said("work:pql.name.{$key}"), true)) {
                return $key;
            }
        }

        return array_find($this->fields->all(), fn (CustomField $f): bool => mb_strtolower($f->name) === $want) ?? throw PqlError::at('no_field', $name);
    }

    /** Whether a new field of the company would never be found under its name. */
    public function taken(string $name): bool
    {
        $want = mb_strtolower($name);

        return isset(self::FIELDS[$want]) || array_any(array_keys(self::FIELDS), fn (string $key): bool => in_array($want, $this->said("work:pql.name.{$key}"), true));
    }

    /** @return list<string> ids */
    public function projects(string $name, User $user): array
    {
        $want = mb_strtolower($name);
        $mine = array_filter($this->directory->all(), $this->seen($user));
        $ids = array_column(array_filter($mine, fn (array $p): bool => mb_strtolower($p['name']) === $want || mb_strtolower($p['number']) === $want || strtolower($p['id']) === $want), 'id');
        if ($ids === []) {
            $ids = Lists::strings(WorkProject::query()->where('key', mb_strtoupper($name))->whereIn('project_id', array_column($mine, 'id'))->pluck('project_id'));
        }

        return $this->some($ids, $name);
    }

    /** @return list<string> ids of the projects for a customer */
    public function customers(string $name, User $user): array
    {
        $want = mb_strtolower($name);
        $mine = $this->served($user);
        $ids = array_keys(array_filter($this->companies->names(array_values(array_unique(array_column($mine, 'company_id')))), fn (string $n, string $id): bool => mb_strtolower($n) === $want || strtolower($id) === $want, ARRAY_FILTER_USE_BOTH));

        return $this->some(array_column(array_filter($mine, fn (array $p): bool => in_array($p['company_id'], $ids, true)), 'id'), $name);
    }

    /** @return list<string> ids */
    public function types(string $name): array
    {
        $want = mb_strtolower($name);

        $found = array_filter($this->types->all(), fn (IssueType $t): bool => $t->standard === $want || mb_strtolower($t->name) === $want || (str_starts_with($t->name, 'work:') && in_array($want, $this->said($t->name), true)));

        return $this->some(array_map(fn (IssueType $t): string => $t->id, $found), $name);
    }

    /** @return array<string, list<string>> keys of the statuses with this name, by workflow */
    public function statuses(string $name): array
    {
        $want = mb_strtolower($name);
        $found = [];
        foreach ($this->languages->locales()->available() as $locale) {
            $this->withLocale($locale, function () use ($want, &$found): void {
                foreach ($this->running() as $workflow) {
                    foreach ($workflow->statuses as $s) {
                        if (($s['key'] === $want || mb_strtolower($s['name']) === $want) && ! in_array($s['key'], $found[$workflow->id] ?? [], true)) {
                            $found[$workflow->id][] = $s['key'];
                        }
                    }
                }
            });
        }

        return $found === [] ? throw PqlError::at('no_value', $name) : $found;
    }

    public function category(string $name): string
    {
        $want = mb_strtolower($name);

        return array_find(self::CATEGORIES, fn (string $c): bool => $c === $want || in_array($want, $this->said("work:filter.{$c}"), true)) ?? throw PqlError::at('no_value', $name);
    }

    public function priority(string $name): string
    {
        $want = mb_strtolower($name);

        return array_find(Issue::PRIORITIES, fn (string $p): bool => $p === $want || in_array($want, $this->said("work:priority.{$p}"), true)) ?? throw PqlError::at('no_value', $name);
    }

    /** @return list<string> ids */
    public function people(string $name, User $user): array
    {
        $want = mb_strtolower($name);

        return $this->some(array_map(strval(...), array_keys(array_filter($this->colleagues($user), fn (string $n, string $id): bool => mb_strtolower($n) === $want || strtolower($id) === $want, ARRAY_FILTER_USE_BOTH))), $name);
    }

    /** @return list<string> ids */
    public function sprints(string $name, User $user): array
    {
        $ids = $this->access->projectIds($user);
        $want = mb_strtolower($name);
        $found = Sprint::query()->when($ids !== null, fn ($q) => $q->whereIn('project_id', $ids ?? []))->get(['id', 'name'])->filter(fn (Sprint $s): bool => mb_strtolower($s->name) === $want || strtolower($s->id) === $want);

        return $this->some(Lists::strings($found->pluck('id')), $name);
    }

    /** @return list<string> ids of the work packages with this name or code */
    public function packages(string $name, User $user): array
    {
        $want = mb_strtolower($name);
        $found = [];
        foreach ($this->directory->outline(array_column(array_filter($this->directory->all(), $this->seen($user)), 'id')) as $project) {
            foreach ($project['packages'] as $p) {
                if (in_array($want, [mb_strtolower($p['name']), mb_strtolower($p['code']), mb_strtolower("{$p['code']} {$p['name']}")], true)) {
                    $found[] = $p['id'];
                }
            }
        }

        return $this->some($found, $name);
    }

    /** @return list<string> ids of the choices with this name */
    public function choices(CustomField $field, string $name): array
    {
        $want = mb_strtolower($name);

        return $this->some(array_column(array_filter($field->options ?? [], fn (array $o): bool => mb_strtolower($o['name']) === $want), 'id'), $name);
    }

    /**
     * Everything an input can offer while somebody writes.
     *
     * @return list<Word>
     */
    public function offer(User $user): array
    {
        $people = array_values(array_unique(array_values($this->colleagues($user))));
        $ids = $this->access->projectIds($user);
        $values = [
            'project' => array_column(array_filter($this->directory->all(), $this->seen($user)), 'name'),
            'customer' => array_values($this->companies->names(array_values(array_unique(array_column($this->served($user), 'company_id'))))),
            'type' => array_map(fn (IssueType $t): string => $this->types->name($t), $this->types->all()),
            'status' => array_merge(...array_map(fn (Workflow $w): array => array_column($w->statuses, 'name'), $this->running())),
            'category' => array_map(fn (string $c): string => $this->strings->get("work:filter.{$c}"), self::CATEGORIES),
            'priority' => array_map(fn (string $p): string => $this->strings->get("work:priority.{$p}"), Issue::PRIORITIES),
            'label' => Lists::strings(IssueLabel::query()->whereIn('issue_id', $this->access->visible(Issue::query(), $user)->select('id'))->distinct()->orderBy('name')->limit(self::OFFER)->pluck('name')),
            'sprint' => Lists::strings(Sprint::query()->when($ids !== null, fn ($q) => $q->whereIn('project_id', $ids ?? []))->orderByDesc('id')->limit(self::OFFER)->pluck('name')),
        ];
        $words = [];
        foreach (self::FIELDS as $key => $kind) {
            $list = $kind === 'person' ? $people : $values[$key] ?? [];
            $words[] = ['key' => $key, 'name' => $this->strings->get("work:pql.name.{$key}"), 'kind' => $kind, 'values' => array_slice(array_values(array_unique($list)), 0, self::OFFER)];
        }
        foreach ($this->fields->all() as $field) {
            if ($field->active) {
                $words[] = ['key' => $field->name, 'name' => $field->name, 'kind' => ['select' => 'choice', 'multi_select' => 'choice', 'user' => 'person'][$field->kind] ?? $field->kind, 'values' => $field->kind === 'user' ? $people : array_column($field->options ?? [], 'name')];
            }
        }

        return $words;
    }

    /** @return array<string, string> people of the projects a person sees, by id */
    private function colleagues(User $user): array
    {
        $ids = $this->memberships->membersOf(array_column(array_filter($this->directory->all(), $this->seen($user)), 'id'));
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', [...$ids, $user->id])->orderBy('name')->pluck('name', 'id')->all();

        return $names;
    }

    /** @return array<int, array{id: string, company_id: string}> projects whose customer a person may know */
    private function served(User $user): array
    {
        return array_filter(array_filter($this->directory->all(), $this->seen($user)), fn (array $p): bool => $this->access->may($user, 'projects.view', $p['id']));
    }

    /** @return callable(array{id: string}): bool */
    private function seen(User $user): callable
    {
        $ids = $this->access->projectIds($user);

        return fn (array $p): bool => $ids === null || in_array($p['id'], $ids, true);
    }

    /** @return list<Workflow> those tasks run on */
    private function running(): array
    {
        return array_values(array_filter(array_map($this->workflows->find(...), Lists::strings(Issue::query()->distinct()->pluck('workflow_id')))));
    }

    /** @return list<string> a string in every language, in small letters */
    private function said(string $id): array
    {
        return $this->names[$id] ??= array_values(array_unique(array_map(fn (string $locale): string => mb_strtolower($this->strings->get($id, [], $locale)), $this->languages->locales()->available())));
    }

    /**
     * @param  array<array-key, string>  $ids
     * @return list<string>
     */
    private function some(array $ids, string $name): array
    {
        return $ids === [] ? throw PqlError::at('no_value', $name) : array_values($ids);
    }
}
