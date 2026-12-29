<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Automation\Done;
use App\Automation\Happened;
use App\I18n\Formats;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlSearch;
use Modules\Workflow\Contracts\Workflows;

/**
 * What tasks bring to rules: their triggers, steps on them, and queries as conditions.
 *
 * @phpstan-import-type Option from AutomationSource
 * @phpstan-import-type Setting from AutomationSource
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Action from AutomationSource
 * @phpstan-import-type Values from Issues
 */
final class WorkAutomation extends AutomationSource
{
    /** Fields whose change can start a rule, with their labels. */
    private const array FIELDS = ['title' => 'title', 'description' => 'description', 'issue_type_id' => 'issue_type', 'priority' => 'priority', 'assignee_id' => 'assignee', 'labels' => 'label', 'sprint_id' => 'sprint', 'work_package_id' => 'work_package', 'points' => 'points', 'estimate_minutes' => 'estimate', 'start_date' => 'start_date', 'due_date' => 'due_date', 'parent_id' => 'parent'];

    /** Fields a rule can empty, with their columns. */
    private const array EMPTIED = ['start_date' => 'start_date', 'due_date' => 'due_date', 'estimate' => 'estimate_minutes', 'points' => 'points', 'sprint' => 'sprint_id', 'work_package' => 'work_package_id'];

    public function __construct(
        private readonly Issues $issues,
        private readonly IssueReader $reader,
        private readonly IssueTypes $types,
        private readonly Access $access,
        private readonly Permissions $permissions,
        private readonly PqlSearch $search,
        private readonly Workflows $workflows,
        private readonly ProjectDirectory $projects,
        private readonly Formats $formats,
        private readonly Fields $fields,
        private readonly TenantContext $tenant,
    ) {}

    public function triggers(): array
    {
        $fields = [];
        foreach (self::FIELDS as $field => $label) {
            $fields[] = ['value' => $field, 'text' => (string) __("work:field.{$label}")];
        }
        foreach ($this->fields->all() as $own) {
            if ($own->active) {
                $fields[] = ['value' => "field:{$own->id}", 'text' => $own->name, ...($own->project_ids === null ? [] : ['projects' => $own->project_ids])];
            }
        }

        return [
            self::trigger('created'),
            self::trigger('changed', [['key' => 'field', 'label' => 'work:auto.set.field', 'kind' => 'choice', 'required' => false, 'options' => $fields]]),
            self::trigger('moved', [['key' => 'to', 'label' => 'work:auto.set.to', 'kind' => 'choice', 'required' => false, 'options' => $this->statuses()]]),
            self::trigger('commented'),
            [...self::trigger('manual'), 'manual' => true],
        ];
    }

    public function actions(User $user, ?string $projectId): array
    {
        $priorities = array_map(fn (string $p): array => ['value' => $p, 'text' => (string) __("work:priority.{$p}")], Issue::PRIORITIES);
        $projects = array_values(array_filter($this->access->projects($user, 'work.create'), fn (array $p): bool => $projectId === null || $p['id'] === $projectId));
        $people = [];
        foreach ($projectId !== null ? [$projectId] : array_column($this->access->projects($user), 'id') as $id) {
            $people += $this->access->people($id);
        }
        asort($people);
        $people = array_map(fn (string $id, string $name): array => ['value' => $id, 'text' => $name], array_keys($people), $people);

        return [
            self::action('assign', true, [self::setting('who', 'choice', true, [['value' => 'nobody', 'text' => (string) __('work:auto.who.nobody')], ['value' => 'actor', 'text' => (string) __('work:auto.who.actor')], ['value' => 'reporter', 'text' => (string) __('work:auto.who.reporter')], ...$people])]),
            self::action('move', true, [self::setting('status', 'choice', true, $this->statuses())]),
            self::action('edit', true, $this->editable($projectId, $priorities, $people)),
            self::action('comment', true, [self::setting('text', 'long', true)]),
            self::action('subtask', true, [self::setting('title', 'text', true)]),
            self::action('watch', true, [self::setting('person', 'choice', true, $people)]),
            self::action('create', false, [self::setting('project', 'choice', true, [['value' => 'event', 'text' => (string) __('work:auto.project_event')], ...array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $projects)]), self::setting('title', 'text', true), self::setting('description', 'long', false), self::setting('link', 'choice', false, self::kinds())]),
            self::action('clone', true, [self::setting('link', 'choice', false, self::kinds())]),
        ];
    }

    public function templates(): array
    {
        $say = fn (string $key): string => (string) __("work:auto.template.{$key}");

        return [
            ['name' => 'work:auto.template.done', 'hint' => 'work:auto.template.done_hint', 'content' => ['trigger' => 'work.moved', 'on' => ['to' => 'done'], 'query' => '', 'steps' => [
                ['do' => 'automation.notify', 'settings' => ['to' => ['work.reporter'], 'text' => $say('done_text')]],
            ]]],
            ['name' => 'work:auto.template.assign', 'hint' => 'work:auto.template.assign_hint', 'content' => ['trigger' => 'work.created', 'on' => [], 'query' => 'assignee IS EMPTY', 'steps' => [
                ['do' => 'work.assign', 'settings' => ['who' => '']],
            ]]],
            ['name' => 'work:auto.template.start', 'hint' => 'work:auto.template.start_hint', 'content' => ['trigger' => 'projects.created', 'on' => [], 'query' => '', 'steps' => array_map(
                fn (string $task): array => ['do' => 'work.create', 'settings' => ['project' => 'event', 'title' => $say("start_{$task}")]],
                ['kickoff', 'contacts', 'plan'],
            )]],
        ];
    }

    public function relations(): array
    {
        return array_map(fn (string $r): array => ['value' => "work.{$r}", 'text' => (string) __("work:auto.relation.{$r}")], ['subtasks', 'parent', 'linked']);
    }

    public function related(string $itemId, string $relation, User $as): array
    {
        $found = $this->access->visible(Issue::query(), $as);
        match ($relation) {
            'work.subtasks' => $found->where('parent_id', $itemId),
            'work.parent' => $found->whereIn('id', Issue::query()->whereKey($itemId)->whereNotNull('parent_id')->select('parent_id')),
            'work.linked' => $found->where(fn ($q) => $q->whereIn('id', IssueLink::query()->where('source_id', $itemId)->select('target_id'))->orWhereIn('id', IssueLink::query()->where('target_id', $itemId)->select('source_id'))),
            default => $found->whereRaw('1 = 0'),
        };

        return Lists::strings($found->orderBy('id')->limit(100)->pluck('id'));
    }

    public function words(): array
    {
        return ['task.key', 'task.title', 'task.status', 'task.priority', 'task.assignee', 'task.reporter', 'task.project', 'task.due'];
    }

    public function values(string $itemId, User $as): array
    {
        $issue = $this->access->issue($itemId, $as);
        $name = fn (?string $id): string => $id === null ? '' : User::query()->find($id)->name ?? '';

        return [
            'task.key' => $this->reader->key($issue), 'task.title' => $issue->title, 'task.status' => $this->workflows->find($issue->workflow_id)?->status($issue->status)['name'] ?? '',
            'task.priority' => (string) __("work:priority.{$issue->priority}"), 'task.assignee' => $name($issue->assignee_id), 'task.reporter' => $name($issue->reporter_id),
            'task.project' => $this->projects->projects([$issue->project_id])[$issue->project_id]['name'] ?? '', 'task.due' => $issue->due_date === null ? '' : $this->formats->for(null)->day($issue->due_date->toDateString()),
            // No word for texts: it names the one that AI wrote and nobody has read.
            ...($issue->title_unread ? ['ai.unread' => 'task.title'] : []),
        ];
    }

    public function roles(): array
    {
        return array_map(fn (string $r): array => ['value' => "work.{$r}", 'text' => (string) __("work:auto.who.{$r}")], ['assignee', 'reporter', 'watchers']);
    }

    public function people(string $itemId, string $role): array
    {
        $issue = Issue::query()->findOrFail($itemId);
        $people = match ($role) {
            'work.assignee' => $issue->assignee_id === null ? [] : [$issue->assignee_id],
            'work.reporter' => [$issue->reporter_id],
            'work.watchers' => Lists::strings(IssueWatcher::query()->where('issue_id', $itemId)->where('watching', true)->pluck('user_id')),
            default => [],
        };

        // Whoever has left the project since hears nothing of its tasks (AUT-9).
        return $this->permissions->holders('work.view', $issue->project_id, $people);
    }

    public function find(string $query, User $as, ?string $projectId, ?string $itemId, int $limit): array
    {
        $found = $this->access->visible(Issue::query(), $as)->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))->when($itemId !== null, fn ($q) => $q->whereKey($itemId));
        try {
            $this->search->apply($found, $query, $as);
        } catch (PqlError $e) {
            throw ValidationException::withMessages(['query' => $e->getMessage()]);
        }

        return Lists::strings($found->orderBy('id')->limit($limit)->pluck('id'));
    }

    public function item(string $text, User $user): ?array
    {
        $text = trim($text);
        $issue = $this->access->visible(Issue::query(), $user)->find($text);
        if ($issue === null && preg_match('/^([A-Za-z][A-Za-z0-9]*)-(\d{1,9})\z/', $text, $m) === 1) {
            $project = WorkProject::query()->where('key', strtoupper($m[1]))->first();
            $issue = $project === null ? null : $this->access->visible(Issue::query(), $user)->where('project_id', $project->project_id)->where('no', (int) $m[2])->first();
        }

        return $issue === null ? null : ['id' => $issue->id, 'project_id' => $issue->project_id];
    }

    public function link(string $itemId): string
    {
        return "/tasks/{$itemId}";
    }

    public function reads(string $action): array
    {
        return ['right' => 'work.view', 'label' => str_replace('work.', 'work:auto.do.', $action)];
    }

    public function wrong(string $action, array $settings): ?array
    {
        $day = fn (string $key): ?int => is_string($settings[$key] ?? null) && $settings[$key] !== '' ? (int) $settings[$key] : null;

        return $action === 'work.edit' && $day('start_in') !== null && $day('due_in') !== null && $day('due_in') < $day('start_in') ? ['due_in', (string) __('work:errors.due_before_start')] : null;
    }

    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $text = fn (string $key): string => is_string($settings[$key] ?? null) ? trim($settings[$key]) : '';
        if ($action === 'work.create') {
            return $this->create($text('project'), $text('title'), $text('description'), $text('link'), $happened, $as, $trial);
        }
        $item = (string) $happened->itemId;

        return match ($action) {
            'work.assign' => $this->assign($item, $text('who'), $happened, $as, $trial),
            'work.move' => $this->move($item, $text('status'), $as, $trial),
            'work.edit' => $this->edit($item, $settings, $happened, $as, $trial),
            'work.comment' => $this->comment($item, $text('text'), $as, $trial),
            'work.subtask' => $this->subtask($item, $text('title'), $as, $trial),
            'work.clone' => $this->copy($item, $text('link'), $as, $trial),
            'work.watch' => $this->watch($item, $text('person'), $as, $trial),
            default => parent::act($action, $settings, $happened, $as, $trial),
        };
    }

    private function create(string $projectId, string $title, string $description, string $link, Happened $happened, User $as, bool $trial): Done
    {
        // A trial on nothing in particular has no project yet.
        if ($projectId === 'event' && $trial && $happened->projectId === null) {
            return new Done((string) __('work:auto.did.create', ['title' => self::title($title), 'project' => __('work:auto.project_event')]));
        }
        $projectId = $projectId === 'event' ? $happened->projectId ?? throw ValidationException::withMessages(['project' => __('work:errors.no_event_project')]) : $projectId;
        $project = $this->access->project($projectId, $as, 'work.create');
        $type = array_find($this->types->offered($projectId), fn (IssueType $t): bool => $t->level === 0) ?? throw ValidationException::withMessages(['type' => __('work:errors.type')]);
        $title = self::title($title);
        if (! $trial) {
            $issue = $this->issues->create($projectId, ['title' => $title, 'description' => $description === '' ? null : $description, 'issue_type_id' => $type->id], [], $as);
            if ($link !== '' && $happened->itemId !== null) {
                $this->issues->link($this->access->issue($happened->itemId, $as, 'work.edit'), $link, $issue, $as);
            }
            $title = $this->reader->key($issue).' '.$title;
        }

        return new Done((string) __('work:auto.did.create', ['title' => $title, 'project' => $project['name']]));
    }

    private function copy(string $item, string $link, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as);
        $this->access->project($issue->project_id, $as, 'work.create');
        $title = $issue->title;
        if (! $trial) {
            $copy = $this->issues->create($issue->project_id, $issue->only(['title', 'description', 'issue_type_id', 'parent_id', 'priority', 'assignee_id', 'work_package_id', 'estimate_minutes']), Lists::strings($issue->labels()->pluck('name')), $as);
            if ($link !== '') {
                $this->issues->link($this->access->issue($item, $as, 'work.edit'), $link, $copy, $as);
            }
            $title = $this->reader->key($copy).' '.$title;
        }

        return new Done((string) __('work:auto.did.clone', ['title' => $title]));
    }

    /** @return list<Option> */
    private static function kinds(): array
    {
        return array_map(fn (string $k): array => ['value' => $k, 'text' => (string) __("work:link.{$k}")], ['relates', 'blocks', 'blocked_by']);
    }

    private function assign(string $item, string $who, Happened $happened, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as, 'work.assign');
        $id = match ($who) {
            'nobody' => null,
            'actor' => $happened->actorId,
            'reporter' => $issue->reporter_id,
            default => $who,
        };
        $name = $id === null ? (string) __('work:auto.who.nobody') : $this->access->people($issue->project_id)[$id] ?? throw ValidationException::withMessages(['assignee_id' => __('work:errors.person')]);
        if (! $trial) {
            $this->issues->change($item, ['assignee_id' => $id], null, null, $as);
        }

        return new Done((string) __('work:auto.did.assign', ['name' => $name]));
    }

    private function move(string $item, string $status, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as, 'work.transition');
        $name = $this->workflows->find($issue->workflow_id)?->status($status)['name'] ?? throw ValidationException::withMessages(['transition' => __('work:errors.no_way')]);
        if (! $trial && $issue->status !== $status) {
            $this->issues->move($item, $status, true, null, $as);
        }

        return new Done((string) __('work:auto.did.move', ['status' => $name]));
    }

    /**
     * What a rule can set on a task: its fields, and those the company added (S-1761).
     *
     * @param  list<Option>  $priorities
     * @param  list<Option>  $people
     * @return list<Setting>
     */
    private function editable(?string $projectId, array $priorities, array $people): array
    {
        $actor = ['value' => 'actor', 'text' => (string) __('work:auto.who.actor')];
        $packages = $projectId === null ? [] : $this->projects->outline([$projectId])[$projectId]['packages'] ?? [];
        $own = $empty = [];
        foreach ($projectId === null ? array_filter($this->fields->all(), fn (CustomField $f): bool => $f->active) : $this->fields->asked($projectId) as $field) {
            [$kind, $options] = match ($field->kind) {
                'number' => ['decimal', []],
                'date' => ['number', []],
                'select', 'multi_select' => [$field->kind === 'select' ? 'choice' : 'choices', array_values(array_map(fn (array $o): array => ['value' => $o['id'], 'text' => $o['name']], array_filter($field->options ?? [], fn (array $o): bool => $o['active'])))],
                'user' => ['choice', $people],
                default => ['text', []],
            };
            $name = $field->kind === 'date' ? (string) __('work:auto.set.own_date', ['name' => $field->name]) : $field->name;
            $own[] = [...self::setting("field:{$field->id}", $kind, false, $options), 'name' => $name];
            if (! $field->required) {
                $empty[] = ['value' => "field:{$field->id}", 'text' => $field->name];
            }
        }

        return [
            self::setting('priority', 'choice', false, $priorities), self::setting('start_in', 'number', false), self::setting('due_in', 'number', false),
            [...self::setting('estimate', 'decimal', false), 'range' => ['min' => '0.01', 'max' => '100000', 'digits' => 4, 'error' => 'work:errors.auto_estimate']],
            [...self::setting('points', 'decimal', false), 'range' => ['min' => '0', 'max' => '9999', 'digits' => 1, 'error' => 'work:errors.auto_points']],
            self::setting('sprint', 'choice', false, [['value' => 'active', 'text' => (string) __('work:auto.sprint_active')]]),
            ...($packages === [] ? [] : [self::setting('work_package', 'choice', false, array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['code']} {$p['name']}"], $packages))]),
            self::setting('reporter', 'choice', false, [$actor, ...$people]), self::setting('add_labels', 'text', false), self::setting('remove_labels', 'text', false),
            ...$own,
            self::setting('clear', 'choices', false, [...array_map(fn (string $f): array => ['value' => $f, 'text' => (string) __("work:field.{$f}")], array_keys(self::EMPTIED)), ...$empty]),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function edit(string $item, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as, 'work.edit');
        $text = fn (string $key): string => is_string($settings[$key] ?? null) ? trim($settings[$key]) : '';
        $day = fn (string $in): string => CarbonImmutable::now($this->tenant->current()->timezone)->addDays((int) $in)->toDateString();
        $say = fn (string $key, string $what): string => __("work:field.{$key}").": {$what}";
        $values = $own = $did = $left = [];
        // Emptied first: what is set as well stays set.
        foreach (Lists::strings(is_array($settings['clear'] ?? null) ? $settings['clear'] : []) as $field) {
            if (isset(self::EMPTIED[$field])) {
                $values[self::EMPTIED[$field]] = null;
                $did[$field] = $say($field, (string) __('work:auto.emptied'));
            } else {
                $own[substr($field, 6)] = null;
            }
        }
        if ($text('priority') !== '') {
            $values['priority'] = $text('priority');
            $did['priority'] = $say('priority', (string) __("work:priority.{$text('priority')}"));
        }
        foreach (['start_in' => 'start_date', 'due_in' => 'due_date'] as $key => $field) {
            if ($text($key) !== '') {
                $values[$field] = $day($text($key));
                $did[$field] = $say($field, $this->formats->for($as)->day($values[$field]));
            }
        }
        foreach (['estimate', 'points'] as $field) {
            if ($text($field) !== '') {
                $number = BigDecimal::of(str_replace(',', '.', $text($field)));
                $minutes = $field === 'estimate' ? $number->multipliedBy(60)->toScale(0, RoundingMode::HalfUp)->toInt() : 0;
                if ($field === 'estimate' ? $minutes < 1 || $minutes > 6000000 : $number->isNegative() || $number->isGreaterThan(9999) || $number->strippedOfTrailingZeros()->getScale() > 1) {
                    throw ValidationException::withMessages([$field => __("work:errors.auto_{$field}")]);
                }
                $values[self::EMPTIED[$field]] = $field === 'estimate' ? $minutes : (string) $number;
                $did[$field] = $say($field, $text($field));
            }
        }
        if ($text('sprint') !== '') {
            $sprint = Sprint::query()->where('project_id', $issue->project_id)->where('state', 'active')->first();
            if ($sprint === null) {
                $left[] = (string) __('work:field.sprint');
            } else {
                $values['sprint_id'] = $sprint->id;
                $did['sprint'] = $say('sprint', $sprint->name);
            }
        }
        if ($text('work_package') !== '') {
            $values['work_package_id'] = $text('work_package');
            $did['work_package'] = $say('work_package', $this->projects->workPackages([$text('work_package')])[$text('work_package')]['name'] ?? '');
        }
        if ($text('reporter') !== '') {
            $id = $text('reporter') === 'actor' ? $happened->actorId : $text('reporter');
            $name = $id === null ? null : $this->access->people($issue->project_id)[$id] ?? null;
            if ($name === null) {
                throw ValidationException::withMessages(['reporter_id' => __('work:errors.person')]);
            }
            $values['reporter_id'] = $id;
            $did['reporter'] = $say('reporter', $name);
        }
        $labels = null;
        $names = fn (string $list): array => array_values(array_filter(array_map(fn (string $l): string => mb_strtolower(trim($l)), explode(',', $list)), fn (string $l): bool => $l !== ''));
        if ($text('add_labels') !== '' || $text('remove_labels') !== '') {
            $labels = array_values(array_unique([...array_diff(Lists::strings($issue->labels()->pluck('name')), $names($text('remove_labels'))), ...$names($text('add_labels'))]));
            $did['label'] = $say('label', implode(', ', $labels));
        }
        foreach ($settings as $key => $value) {
            if (str_starts_with($key, 'field:') && $value !== '' && $value !== []) {
                $own[substr($key, 6)] = $value;
            }
        }
        $asked = array_column($this->fields->asked($issue->project_id, $issue->issue_type_id), null, 'id');
        foreach ($own as $id => $value) {
            $field = $asked[$id] ?? null;
            if ($field === null) {
                $left[] = $this->fields->find($id)->name ?? '';
                unset($own[$id]);

                continue;
            }
            if ($field->kind === 'date' && is_string($value)) {
                $own[$id] = $value = $day($value);
            }
            $did[] = "{$field->name}: ".match (true) {
                $value === null => __('work:auto.emptied'),
                $field->kind === 'date' && is_string($value) => $this->formats->for($as)->day($value),
                default => $this->fields->text($field, implode(',', Lists::strings((array) $value))),
            };
        }
        if ($left !== []) {
            $did[] = (string) __('work:auto.left_out', ['what' => implode(', ', $left)]);
        }
        if ($values === [] && $own === [] && $labels === null) {
            throw ValidationException::withMessages(['priority' => $left === [] ? __('work:errors.bulk_nothing') : end($did)]);
        }
        if (! $trial) {
            $this->issues->change($item, $values, $labels, null, $as, $own);
        }

        return new Done((string) __('work:auto.did.edit', ['what' => implode('; ', $did)]));
    }

    private function comment(string $item, string $body, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as, 'work.comment');
        if (! $trial && $body !== '') {
            $this->issues->comment($issue, mb_substr($body, 0, 10000), $as);
        }

        return new Done((string) __('work:auto.did.comment', ['text' => mb_substr($body, 0, 200)]));
    }

    private function subtask(string $item, string $title, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as);
        $this->access->project($issue->project_id, $as, 'work.create');
        $level = $this->types->find($issue->issue_type_id)->level ?? 0;
        $type = array_find($this->types->offered($issue->project_id), fn (IssueType $t): bool => $t->level === $level - 1) ?? throw ValidationException::withMessages(['type' => __('work:errors.type')]);
        $title = self::title($title);
        if (! $trial) {
            $title = $this->reader->key($this->issues->create($issue->project_id, ['title' => $title, 'issue_type_id' => $type->id, 'parent_id' => $item], [], $as)).' '.$title;
        }

        return new Done((string) __('work:auto.did.subtask', ['title' => $title]));
    }

    private function watch(string $item, string $person, User $as, bool $trial): Done
    {
        $issue = $this->access->issue($item, $as, 'work.edit');
        $name = $this->access->people($issue->project_id)[$person] ?? throw ValidationException::withMessages(['person' => __('work:errors.person')]);
        if (! $trial) {
            // Whoever said no stays out.
            IssueWatcher::query()->firstOrCreate(['issue_id' => $item, 'user_id' => $person], ['watching' => true]);
        }

        return new Done((string) __('work:auto.did.watch', ['name' => $name]));
    }

    private static function title(string $title): string
    {
        $title = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $title), 0, 255));

        return $title !== '' ? $title : throw ValidationException::withMessages(['title' => __('work:auto.no_title')]);
    }

    /**
     * @param  list<Setting>  $settings
     * @return Trigger
     */
    private static function trigger(string $key, array $settings = []): array
    {
        return ['key' => "work.{$key}", 'label' => "work:auto.on.{$key}", 'items' => 'work', 'permission' => 'work.view', 'settings' => $settings, 'values' => []];
    }

    /**
     * @param  list<Setting>  $settings
     * @return Action
     */
    private static function action(string $key, bool $item, array $settings): array
    {
        return ['key' => "work.{$key}", 'label' => "work:auto.do.{$key}", 'items' => $item ? 'work' : null, 'settings' => $settings];
    }

    /**
     * @param  'text'|'long'|'number'|'decimal'|'choice'|'choices'  $kind
     * @param  list<Option>  $options
     * @return Setting
     */
    private static function setting(string $key, string $kind, bool $required, array $options = []): array
    {
        return ['key' => $key, 'label' => "work:auto.set.{$key}", 'kind' => $kind, 'required' => $required, 'options' => $options];
    }

    /** @return list<Option> statuses of all workflows, each once */
    private function statuses(): array
    {
        $found = [];
        foreach ($this->workflows->choices() as $choice) {
            foreach ($this->workflows->find($choice['id'])->statuses ?? [] as $s) {
                $found[$s['key']] ??= ['value' => $s['key'], 'text' => $s['name']];
            }
        }

        return array_values($found);
    }
}
