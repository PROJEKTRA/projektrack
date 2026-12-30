<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Authorization\ProjectMemberships;
use App\Automation\Automations;
use App\Models\User;
use App\Support\Contains;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Releases;
use Modules\Work\Contracts\WayApprovals;
use Modules\Work\Domain\Pql\PqlError;
use Modules\Work\Domain\Pql\PqlSearch;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\Workflows;

/**
 * Tasks as people read them: with names in place of ids.
 *
 * @phpstan-type Named array{id: string, name: string}
 * @phpstan-type Row array{id: string, key: string, title: string, project_id: string, project: string, type_id: string, type: string, level: int, parent_id: string|null, status: string, status_name: string, category: string, column: string, priority: string, assignee: Named|null, sprint_id: string|null, points: string|null, estimate_minutes: int|null, start_date: string|null, due_date: string|null, release?: Named|null, size?: string|null, labels: list<string>, updated_at: string, version: int}
 */
final class IssueReader
{
    /** What a row of a list needs. The description can be long, and the backlog has two thousand rows (BL-181). */
    private const array LISTED = [
        'id', 'project_id', 'no', 'title', 'issue_type_id', 'workflow_id', 'status', 'status_category', 'parent_id', 'priority', 'assignee_id',
        'sprint_id', 'release_id', 'points', 'size', 'estimate_minutes', 'start_date', 'due_date', 'updated_at', 'lock_version',
    ];

    /** @var array<string, string> project id => short name */
    private array $keys = [];

    public function __construct(
        private readonly IssueTypes $types,
        private readonly Workflows $workflows,
        private readonly Access $access,
        private readonly ProjectDirectory $projects,
        private readonly Issues $issues,
        private readonly Boards $boards,
        private readonly IssueTimes $times,
        private readonly Fields $fields,
        private readonly Availability $availability,
        private readonly PqlSearch $search,
        private readonly ProjectMemberships $memberships,
        private readonly TeamHours $hours,
        private readonly Releases $releases,
    ) {}

    /**
     * Narrow a list down.
     *
     * @param  Builder<Issue>  $query
     * @param  array<string, string>  $by  pql (a query, which can also give the order), project, q, state (open, done), assignee (me, none or an id), type, label, sprint (none or an id), parent, due (overdue, week or none), due_from and due_to (dates), created_from, created_to, updated_from and updated_to (days of the company), reporter (me or an id)
     * @return Builder<Issue>
     *
     * @throws PqlError
     */
    public function filter(Builder $query, array $by, User $user): Builder
    {
        $by = array_filter($by, fn (string $v): bool => $v !== '');
        if (isset($by['pql'])) {
            $this->search->apply($query, $by['pql'], $user);
        }
        if (isset($by['q'])) {
            $query->where(function (Builder $q) use ($by): void {
                Contains::where($q, 'title', $by['q']);
                if (preg_match('/^(?:([a-z][a-z0-9]*)-)?(\d{1,9})\z/i', trim($by['q']), $m) === 1) {
                    $q->orWhere(fn (Builder $n) => $n->where('no', (int) $m[2])->when($m[1] !== '', fn (Builder $p) => $p->whereIn('project_id', WorkProject::query()->where('key', strtoupper($m[1]))->select('project_id'))));
                }
            });
        }
        match ($by['state'] ?? '') {
            'open' => $query->where('status_category', '!=', 'done'),
            'todo', 'in_progress', 'done' => $query->where('status_category', $by['state']),
            default => null,
        };
        // Days are those of the company; "week" runs until the coming Sunday.
        $today = now()->setTimezone(app(TenantContext::class)->current()->timezone);
        match ($by['due'] ?? '') {
            'overdue' => $query->whereDate('due_date', '<', $today->toDateString())->where('status_category', '!=', 'done'),
            'week' => $query->whereDate('due_date', '>=', $today->toDateString())->whereDate('due_date', '<=', $today->endOfWeek(CarbonInterface::SUNDAY)->toDateString())->where('status_category', '!=', 'done'),
            'none' => $query->whereNull('due_date'),
            default => null,
        };
        // What is no day is left out: not every database takes it.
        $day = fn (string $key): ?string => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $by[$key] ?? '', $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $m[1] >= '1900' && $m[1] <= '9998' ? $m[0] : null;
        foreach (['due_from' => '>=', 'due_to' => '<='] as $key => $way) {
            if ($from = $day($key)) {
                $query->whereDate('due_date', $way, $from);
            }
        }
        // A moment belongs to the day the company saw, which starts and ends at its own midnight.
        foreach (['created' => 'created_at', 'updated' => 'updated_at'] as $key => $column) {
            if ($from = $day("{$key}_from")) {
                $query->where($column, '>=', Carbon::parse($from, $today->getTimezone())->utc());
            }
            if ($to = $day("{$key}_to")) {
                $query->where($column, '<', Carbon::parse($to, $today->getTimezone())->addDay()->startOfDay()->utc());
            }
        }
        match ($by['assignee'] ?? '') {
            '' => null,
            'me' => $query->where('assignee_id', $user->id),
            'none' => $query->whereNull('assignee_id'),
            default => $query->where('assignee_id', $by['assignee']),
        };
        if (isset($by['reporter'])) {
            $query->where('reporter_id', $by['reporter'] === 'me' ? $user->id : $by['reporter']);
        }
        foreach (['project' => 'project_id', 'type' => 'issue_type_id', 'parent' => 'parent_id', 'priority' => 'priority'] as $key => $column) {
            if (isset($by[$key])) {
                $query->where($column, $by[$key]);
            }
        }
        if (isset($by['sprint'])) {
            $by['sprint'] === 'none' ? $query->whereNull('sprint_id') : $query->where('sprint_id', $by['sprint']);
        }
        if (isset($by['label'])) {
            $query->whereIn('id', IssueLabel::query()->where('name', mb_strtolower($by['label']))->select('issue_id'));
        }

        return $query;
    }

    /**
     * @param  iterable<int, Issue>  $issues
     * @return list<Row>
     */
    public function rows(iterable $issues): array
    {
        $list = collect($issues);
        $people = $this->names($list->pluck('assignee_id')->all());
        $ids = Lists::strings($list->pluck('project_id')->unique());
        $projects = $this->projects->projects($ids);
        // All short names at once; key() would ask for each project alone.
        foreach (WorkProject::query()->whereIn('project_id', array_diff($ids, array_keys($this->keys)))->get() as $project) {
            $this->keys[$project->project_id] = $project->key;
        }
        $labels = [];
        foreach (IssueLabel::query()->whereIn('issue_id', $list->pluck('id'))->orderBy('name')->toBase()->get(['issue_id', 'name']) as $label) {
            $line = (array) $label;
            if (is_string($line['issue_id']) && is_string($line['name'])) {
                $labels[$line['issue_id']][] = $line['name'];
            }
        }
        // As the database writes a day; a date object for each would take a tenth of the time of a full board.
        $day = fn (Issue $i, string $field): ?string => is_string($value = $i->getAttributes()[$field] ?? null) ? substr($value, 0, 10) : null;
        // The same as toIso8601String(), times are stored in UTC.
        $time = fn (Issue $i): string => is_string($value = $i->getAttributes()['updated_at'] ?? null) ? str_replace(' ', 'T', substr($value, 0, 19)).'+00:00' : $i->updated_at->toIso8601String();
        $checks = [];
        foreach (IssueCheck::query()->whereIn('issue_id', $list->pluck('id'))->selectRaw('issue_id, count(*) as total, sum(case when done = ? then 1 else 0 end) as ticked', [true])->groupBy('issue_id')->toBase()->get() as $sum) {
            $line = (array) $sum;
            if (is_string($line['issue_id'])) {
                $checks[$line['issue_id']] = ['done' => is_numeric($line['ticked']) ? (int) $line['ticked'] : 0, 'total' => is_numeric($line['total']) ? (int) $line['total'] : 0];
            }
        }
        $releases = $this->releases->shown() ? $this->releases->names(array_values(array_unique(Lists::strings($list->pluck('release_id'))))) : null;
        $rows = $names = $states = $types = [];
        foreach ($list as $i) {
            // As the database wrote them: reading all fields through the model took half the time of a full board.
            /** @var array{id: string, project_id: string, issue_type_id: string, workflow_id: string, status: string, assignee_id?: string|null, title: string, parent_id?: string|null, status_category: string, priority: string, sprint_id?: string|null, points?: string|int|float|null, estimate_minutes?: int|string|null, size?: string|null, release_id?: string|null} $a */
            $a = $i->getAttributes();
            [$id, $projectId, $typeId, $workflowId, $status, $assigneeId] = [$a['id'], $a['project_id'], $a['issue_type_id'], $a['workflow_id'], $a['status'], $a['assignee_id'] ?? null];
            $type = $types[$typeId] ??= $this->types->find($typeId);
            $column = "{$workflowId}.{$status}";
            $rows[] = [
                'id' => $id, 'key' => ($this->keys[$projectId] ?? '')."-{$i->no}", 'title' => $a['title'], 'project_id' => $projectId, 'project' => $projects[$projectId]['name'] ?? '',
                'type_id' => $typeId, 'type' => $type === null ? '' : $names[$type->id] ??= $this->types->name($type), 'level' => $type->level ?? 0, 'parent_id' => $a['parent_id'] ?? null,
                'status' => $status, 'status_name' => $states[$column] ??= $this->workflow($i)->status($status)['name'] ?? $status, 'category' => $a['status_category'], 'column' => $column,
                'priority' => $a['priority'], 'assignee' => $assigneeId === null ? null : ['id' => $assigneeId, 'name' => $people[$assigneeId] ?? ''],
                'sprint_id' => $a['sprint_id'] ?? null, 'points' => isset($a['points']) ? self::points($i->points) : null, 'estimate_minutes' => isset($a['estimate_minutes']) ? (int) $a['estimate_minutes'] : null, 'start_date' => $day($i, 'start_date'), 'due_date' => $day($i, 'due_date'),
                // Only where there are releases; one that is gone for good has no name and is as none.
                ...($releases === null ? [] : ['size' => $a['size'] ?? null, 'release' => isset($releases[$a['release_id'] ?? '']) ? ['id' => $a['release_id'] ?? '', 'name' => $releases[$a['release_id'] ?? '']] : null]),
                'labels' => $labels[$id] ?? [], 'checks' => $checks[$id] ?? null, 'updated_at' => $time($i), 'version' => $i->lock_version,
            ];
        }

        return $rows;
    }

    /**
     * What the backlog page shows of each task, nothing more: two thousand full rows would be most of its time (BL-181).
     *
     * @param  Collection<int, Issue>  $list
     * @return list<array<string, mixed>>
     */
    private function lines(Collection $list, string $projectId): array
    {
        $people = $this->names($list->pluck('assignee_id')->all());
        $key = $this->issues->project($projectId)->key;
        $rows = $names = $states = [];
        foreach ($list as $i) {
            [$typeId, $status, $assigneeId] = [$i->issue_type_id, $i->status, $i->assignee_id];
            $type = $this->types->find($typeId);
            $rows[] = [
                'id' => $i->id, 'key' => "{$key}-{$i->no}", 'title' => $i->title, 'type' => $type === null ? '' : $names[$typeId] ??= $this->types->name($type),
                'status_name' => $states["{$i->workflow_id}.{$status}"] ??= $this->workflow($i)->status($status)['name'] ?? $status, 'category' => $i->status_category,
                'assignee' => $assigneeId === null ? null : ['id' => $assigneeId, 'name' => $people[$assigneeId] ?? ''],
                'sprint_id' => $i->sprint_id, 'points' => self::points($i->points), 'estimate_minutes' => $i->estimate_minutes,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function details(Issue $issue, User $user): array
    {
        $row = $this->rows([$issue])[0];
        $may = fn (string $permission): bool => $this->access->may($user, $permission, $issue->project_id);
        $package = $issue->work_package_id === null ? null : $this->projects->workPackages([$issue->work_package_id])[$issue->work_package_id] ?? null;
        $sprint = $issue->sprint_id === null ? null : Sprint::query()->find($issue->sprint_id);
        $links = IssueLink::query()->where('source_id', $issue->id)->orWhere('target_id', $issue->id)->orderBy('id')->get();
        $others = $this->access->visible(Issue::query()->whereIn('id', $links->flatMap(fn (IssueLink $l): array => [$l->source_id, $l->target_id])->unique()->values()), $user)->get();
        $others = array_column($this->rows($others), null, 'id');
        $comments = IssueComment::query()->where('issue_id', $issue->id)->orderBy('id')->get();
        $files = IssueFile::query()->where('issue_id', $issue->id)->with('file')->orderBy('id')->get();
        $watchers = $this->issues->watchers($issue);
        $names = $this->names([$issue->reporter_id, ...$watchers, ...$comments->pluck('author_id'), ...$files->pluck('file.uploaded_by')]);
        $parent = $issue->parent_id === null ? null : Issue::query()->find($issue->parent_id);

        return [
            ...$row,
            'description' => $issue->description, 'reporter' => ['id' => $issue->reporter_id, 'name' => $names[$issue->reporter_id] ?? ''],
            'created_at' => $issue->created_at->toIso8601String(), 'resolved_at' => $issue->resolved_at?->toIso8601String(),
            'work_package' => $package === null ? null : ['id' => $package['id'], 'name' => "{$package['code']} {$package['name']}"],
            'sprint' => $sprint === null ? null : ['id' => $sprint->id, 'name' => $sprint->name],
            ...($this->releases->shown() ? ['initiative' => $this->releases->initiative(array_values(array_filter([$issue->id, $issue->parent_id]))), 'idea' => $this->releases->idea($issue->id)] : []),
            'parent' => $parent === null ? null : ['id' => $parent->id, 'key' => $this->key($parent), 'title' => $parent->title],
            'children' => $this->rows(Issue::query()->where('parent_id', $issue->id)->orderBy('rank')->get()),
            'transitions' => $this->ways($issue, $user),
            'links' => array_values(array_filter(array_map(function (IssueLink $l) use ($issue, $others): ?array {
                $out = $l->source_id === $issue->id;
                $other = $others[$out ? $l->target_id : $l->source_id] ?? null;

                return $other === null ? null : ['id' => $l->id, 'kind' => $out ? $l->kind : IssueLink::KINDS[$l->kind], 'issue' => $other];
            }, $links->all()))),
            'comments' => array_values($comments->map(fn (IssueComment $c): array => ['id' => $c->id, 'author' => $names[$c->author_id] ?? '', 'body' => $c->body, 'at' => $c->created_at->toIso8601String(), 'edited' => $c->edited_at !== null, 'rule' => $c->rule, 'own' => $c->author_id === $user->id])->all()),
            'files' => array_values($files->filter(fn (IssueFile $f): bool => $f->file !== null)->map(fn (IssueFile $f): array => ['id' => $f->id, 'name' => $f->file->original_name ?? '', 'bytes' => $f->file->size_bytes ?? 0, 'by' => $names[(string) $f->file?->uploaded_by] ?? '', 'at' => $f->created_at->toIso8601String(), 'own' => $f->file?->uploaded_by === $user->id])->all()),
            'checklist' => array_values(IssueCheck::query()->where('issue_id', $issue->id)->orderBy('sort_order')->orderBy('id')->get()->map(fn (IssueCheck $c): array => ['id' => $c->id, 'text' => $c->text, 'done' => $c->done])->all()),
            'fields' => $this->fields->shown($issue), 'history' => $this->history($issue, $user), 'time' => $this->time($issue, $user),
            'watching' => in_array($user->id, $watchers, true), 'watchers' => array_map(fn (string $id): string => $names[$id] ?? '', $watchers),
            'may' => ['edit' => $may('work.edit'), 'assign' => $may('work.assign'), 'transition' => $may('work.transition'), 'comment' => $may('work.comment'), 'delete' => $may('work.delete'), 'create' => $may('work.create')],
        ];
    }

    /** @return list<array{key: string, name: string, to: string, comment: bool, approval: string|null, missing: list<string>}> the steps the person can take now; approval: "ask" when it needs one, "off" when nobody can be asked */
    private function ways(Issue $issue, User $user): array
    {
        if (! $this->access->may($user, 'work.transition', $issue->project_id)) {
            return [];
        }
        $workflow = $this->workflow($issue);
        $present = $this->issues->present($issue);
        $ask = app(WayApprovals::class)->offered() ? 'ask' : 'off';

        return array_map(fn (array $t): array => ['key' => $t['key'], 'name' => $t['name'], 'to' => $workflow->status($t['to'])['name'] ?? '', 'comment' => in_array('comment', $t['require'], true), 'approval' => in_array(Workflow::APPROVAL, $t['require'], true) ? $ask : null, 'missing' => array_values(array_diff(Workflow::missing($t, $present), ['comment', Workflow::APPROVAL]))], $workflow->available($issue->status, $this->issues->person($issue, $user, $this->issues->lastSteps([$issue->id]))));
    }

    /** @return list<array{key: string, name: string, to: string, comment: bool, approval: string|null, missing: list<string>}> those that ask for nothing more */
    public function steps(Issue $issue, User $user): array
    {
        return array_values(array_filter($this->ways($issue, $user), fn (array $t): bool => ! $t['comment'] && $t['approval'] === null && $t['missing'] === []));
    }

    /**
     * Who can be given a task of a project, until when somebody is away (PRD-ABS-08), and who
     * hears of a mention, since they may see the tasks (S-1755).
     *
     * @return list<array{id: string, name: string, away: string|null, told: bool}>
     */
    public function people(string $projectId): array
    {
        $people = self::list($this->access->people($projectId));
        $away = $this->availability->awayUntil(array_column($people, 'id'));
        $told = $this->access->seeing($projectId, array_column($people, 'id'));

        return array_map(fn (array $p): array => [...$p, 'away' => $away[$p['id']] ?? null, 'told' => in_array($p['id'], $told, true)], $people);
    }

    /**
     * What a person can choose for a task of a project.
     *
     * @return array<string, mixed>
     */
    public function options(string $projectId): array
    {
        $levels = [];
        foreach ($this->types->all() as $type) {
            $levels[$type->level][] = $type->id;
        }
        $parents = Issue::query()->where('project_id', $projectId)->whereIn('issue_type_id', [...($levels[1] ?? []), ...($levels[0] ?? [])])->where('status_category', '!=', 'done')->orderByDesc('no')->limit(500)->get();

        return [
            'types' => array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $this->types->name($t), 'level' => $t->level, 'standard' => $t->standard], $this->types->offered($projectId)),
            'statuses' => $this->statuses($projectId), 'people' => $this->people($projectId),
            'packages' => array_map(fn (array $p): array => ['id' => $p['id'], 'name' => "{$p['code']} {$p['name']}"], $this->projects->outline([$projectId])[$projectId]['packages'] ?? []),
            'sprints' => array_values(Sprint::query()->where('project_id', $projectId)->where('state', '!=', 'closed')->orderBy('state')->orderBy('id')->get()->map(fn (Sprint $s): array => ['id' => $s->id, 'name' => $s->name])->all()),
            ...($this->releases->shown() ? ['releases' => $this->releases->choices($projectId)] : []),
            ...($this->releases->sized($projectId) ? ['sizes' => Issue::SIZES] : []),
            'parents' => array_values($parents->map(fn (Issue $i): array => ['id' => $i->id, 'name' => $this->key($i).' '.$i->title, 'level' => $this->types->find($i->issue_type_id)->level ?? 0])->all()),
            // Kept for a while, as every page of the project asks for it; a new label is there at once (Issues::setLabels).
            'labels' => Lists::strings(Cache::remember(self::labelsKey($projectId), 600, fn (): array => IssueLabel::query()->whereIn('issue_id', Issue::query()->where('project_id', $projectId)->select('id'))->distinct()->orderBy('name')->limit(200)->pluck('name')->all())),
            'priorities' => Issue::PRIORITIES,
            'fields' => array_map(fn (CustomField $f): array => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'required' => $f->required, 'options' => $f->options ?? [], 'type_ids' => $f->type_ids], $this->fields->asked($projectId)),
        ];
    }

    /** @return list<Named> statuses the tasks of a project can have, each once */
    private function statuses(string $projectId): array
    {
        $found = [];
        foreach ($this->types->offered($projectId) as $type) {
            foreach ($this->types->workflowOf($type, $projectId)->statuses as $s) {
                $found[$s['key']] ??= ['id' => $s['key'], 'name' => $s['name']];
            }
        }

        return array_values($found);
    }

    public static function labelsKey(string $projectId): string
    {
        return "work.labels.{$projectId}";
    }

    /** @return array<string, mixed> cards by rank; done ones of the last two weeks, on a Scrum board those of the sprint */
    public function board(string $projectId, User $user): array
    {
        $kind = $this->boards->kind($projectId);
        $sprint = $kind === 'scrum' ? Sprint::query()->where('project_id', $projectId)->where('state', 'active')->first() : null;
        $cards = [];
        if ($kind === 'kanban' || $sprint !== null) {
            $query = $this->types->ofLevels(Issue::query()->where('project_id', $projectId), -1, 0)->orderBy('rank');
            $sprint !== null
                // Sub-tasks go with the task they are a part of.
                ? $query->where(fn (Builder $q) => $q->where('sprint_id', $sprint->id)->orWhereIn('parent_id', Issue::query()->where('sprint_id', $sprint->id)->select('id')))
                : $query->where(fn (Builder $q) => $q->where('status_category', '!=', 'done')->orWhere('resolved_at', '>=', now()->subDays($this->boards->doneDays($projectId))));
            // Where not all fit, the open ones come first and then the newest done ones.
            $shown = $query->reorder()->orderByRaw("case when status_category = 'done' then 1 else 0 end")->orderByDesc('resolved_at')->orderBy('rank')->limit(1000)->get();
            $cards = $this->rows($shown->sortBy('rank', SORT_STRING)->values());
        }
        $parents = Issue::query()->whereIn('id', array_filter(array_column($cards, 'parent_id')))->get();

        return [
            'kind' => $kind, 'columns' => $this->boards->columns($projectId), 'cards' => $cards,
            'parents' => array_values($parents->map(fn (Issue $i): array => ['id' => $i->id, 'name' => $this->key($i).' '.$i->title])->all()),
            'sprint' => $sprint === null ? null : self::sprint($sprint),
            'done_days' => $this->boards->doneDays($projectId), 'view' => $this->boards->view($projectId),
            'may' => ['move' => $this->access->may($user, 'work.transition', $projectId), 'rank' => $this->access->may($user, 'work.edit', $projectId), 'assign' => $this->access->may($user, 'work.assign', $projectId), 'manage' => $this->access->may($user, 'work.boards.manage', $projectId), 'create' => $this->access->may($user, 'work.create', $projectId)],
        ];
    }

    /** @return array<string, mixed> */
    public function backlog(string $projectId, User $user, bool $short = false): array
    {
        $sprints = Sprint::query()->where('project_id', $projectId)->where('state', '!=', 'closed')->orderBy('state')->orderBy('id')->get();
        $found = $this->types->ofLevels(Issue::query()->where('project_id', $projectId), 0)
            ->where(fn (Builder $q) => $q->whereIn('sprint_id', $sprints->pluck('id'))->orWhere(fn (Builder $b) => $b->whereNull('sprint_id')->where('status_category', '!=', 'done')))->orderBy('rank')->limit(2000)->get(self::LISTED);
        $rows = $short ? $this->lines($found, $projectId) : $this->rows($found);

        return [
            // The hours the team has without holidays and absences (PRD-ABS-07).
            'sprints' => array_values($sprints->map(fn (Sprint $s): array => [...self::sprint($s), 'hours' => $s->start_date === null || $s->end_date === null ? null : $this->hoursOf($projectId, $s->start_date->toDateString(), $s->end_date->toDateString(), $user)])->all()), 'issues' => $rows,
            'may' => ['plan' => $this->access->may($user, 'work.edit', $projectId), 'sprints' => $this->access->may($user, 'work.sprints.manage', $projectId), 'create' => $this->access->may($user, 'work.create', $projectId)],
        ];
    }

    /** @return array{full: int, free: int}|null of those in the project on each day, also when they left it since (S-2034) */
    private function hoursOf(string $projectId, string $from, string $to, User $for): ?array
    {
        $team = $this->memberships->membersBetween([$projectId], $from, $to);

        return $this->hours->between(array_keys($team), $from, $to, $team, $for);
    }

    /** @return array{id: string, name: string, goal: string|null, state: string, start_date: string|null, end_date: string|null, plan: array{points: float, count: int}|null} */
    public static function sprint(Sprint $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'goal' => $s->goal, 'state' => $s->state, 'start_date' => $s->start_date?->toDateString(), 'end_date' => $s->end_date?->toDateString(), 'plan' => $s->plan];
    }

    public function key(Issue $issue): string
    {
        return ($this->keys[$issue->project_id] ??= $this->issues->project($issue->project_id)->key)."-{$issue->no}";
    }

    /** @return array{minutes: int, book: bool, today: string, hint: string|null, roles: list<array{id: string, name: string}>, rows: list<array{id: string, day: string, person: string, minutes: int, note: string|null, own: bool}>} the sum for everybody, single rows only the own ones and those a person approves */
    private function time(Issue $issue, User $user): array
    {
        $all = $this->access->may($user, 'timesheets.approve', $issue->project_id);
        $rows = IssueTime::query()->where('issue_id', $issue->id)->when(! $all, fn (Builder $q) => $q->where('user_id', $user->id))->orderByDesc('work_date')->orderByDesc('id')->limit(200)->get();
        $names = $this->names($rows->pluck('user_id')->all());
        $package = $this->times->package($issue);

        return [
            'minutes' => $this->times->sum($issue), 'book' => $this->times->open($user) && $package !== null, 'today' => $this->times->today($user), 'hint' => $this->times->hint($issue), 'roles' => $this->times->roles($package, $user), 'timer' => $this->times->timer($issue, $user),
            'rows' => array_values($rows->map(fn (IssueTime $t): array => ['id' => $t->id, 'day' => $t->work_date->toDateString(), 'person' => $names[$t->user_id] ?? '', 'minutes' => $t->minutes, 'note' => $t->note, 'own' => $t->user_id === $user->id])->all()),
        ];
    }

    /** @return list<array{id: string, at: string, by: string, rule: string|null, run: string|null, field: string, name: string|null, old: string|null, new: string|null}> newest first, at most 200; "name" is that of a field of the company */
    private function history(Issue $issue, User $user): array
    {
        $events = IssueEvent::query()->where('issue_id', $issue->id)->whereNotIn('field', ['status_category', ...($this->releases->shown() ? [] : ['release_id', 'size'])])->orderByDesc('occurred_at')->orderByDesc('id')->limit(200)->get();
        $ids = fn (string ...$fields): array => Lists::strings($events->whereIn('field', $fields)->flatMap(fn (IssueEvent $e): array => [$e->old_value, $e->new_value])->filter()->unique());
        $people = $this->names([...$events->pluck('actor_id'), ...$ids('assignee_id', 'reporter_id')]);
        $sprints = Sprint::query()->whereIn('id', $ids('sprint_id'))->pluck('name', 'id');
        $releases = $this->releases->names($ids('release_id'));
        $packages = $this->projects->workPackages($ids('work_package_id'));
        $tasks = [];
        // A task the reader may not see is mentioned without its number (WRK-1).
        foreach ($this->access->visible(Issue::query()->withTrashed(), $user)->whereIn('id', $ids('parent_id', 'link'))->get() as $other) {
            $tasks[$other->id] = $this->key($other);
        }
        $workflow = $this->workflow($issue);
        $word = function (string $field, ?string $value) use ($people, $sprints, $releases, $packages, $tasks, $workflow): ?string {
            if ($value === null) {
                return null;
            }
            $type = $field === 'issue_type_id' ? $this->types->find($value) : null;
            $name = match ($field) {
                'assignee_id', 'reporter_id' => $people[$value] ?? '',
                'sprint_id' => $sprints[$value] ?? '',
                'release_id' => $releases[$value] ?? '',
                'work_package_id' => $packages[$value]['name'] ?? '',
                'parent_id', 'link' => $tasks[$value] ?? (string) __('work:hidden_task'),
                'issue_type_id' => $type === null ? '' : $this->types->name($type),
                'status' => $workflow->status($value)['name'] ?? $value,
                default => $value,
            };

            return is_string($name) ? $name : '';
        };

        $runs = app(Automations::class)->runs(Lists::strings($events->pluck('run_id')->filter()->unique()), $user);

        return array_values($events->map(function (IssueEvent $e) use ($people, $word, $runs): array {
            $line = ['id' => $e->id, 'at' => $e->occurred_at->toIso8601String(), 'by' => $people[(string) $e->actor_id] ?? '', 'rule' => $e->rule, 'run' => $runs[(string) $e->run_id] ?? null];
            if (str_starts_with($e->field, 'field:')) {
                $field = $this->fields->find(substr($e->field, 6));
                $text = fn (?string $value): ?string => $value === null || $field === null ? null : $this->fields->text($field, $value);

                return [...$line, 'field' => 'own', 'name' => $field->name ?? '', 'old' => $text($e->old_value), 'new' => $text($e->new_value)];
            }

            return [...$line, 'field' => str_replace('_id', '', $e->field), 'name' => null, 'old' => $word($e->field, $e->old_value), 'new' => $word($e->field, $e->new_value)];
        })->all());
    }

    /**
     * Per task, the status a person can give it in each other column of a
     * board over several workflows (BL-091).
     *
     * @param  Collection<int, Issue>  $issues
     * @return array<string, array<string, string>>
     */
    public function moves(Collection $issues, User $user): array
    {
        $moves = $may = [];
        // Only a workflow with a step for other eyes asks who was there before.
        $last = $this->issues->lastSteps(Lists::strings($issues->filter(fn (Issue $i): bool => array_any($this->workflow($i)->transitions, fn (array $t): bool => $t['other']))->pluck('id')));
        foreach ($issues as $issue) {
            if (! $may[$issue->project_id] ??= $this->access->may($user, 'work.transition', $issue->project_id)) {
                continue;
            }
            $workflow = $this->workflow($issue);
            foreach ($workflow->available($issue->status, $this->issues->person($issue, $user, $last)) as $step) {
                // The board has no field for a comment and asks nobody: such a step is taken on the task.
                if (array_intersect(['comment', Workflow::APPROVAL], $step['require']) !== []) {
                    continue;
                }
                $category = $workflow->status($step['to'])['category'] ?? null;
                if ($category !== null && $category !== $issue->status_category) {
                    $moves[$issue->id][$category] ??= $step['to'];
                }
            }
        }

        return $moves;
    }

    private function workflow(Issue $issue): Workflow
    {
        return $this->workflows->find($issue->workflow_id) ?? throw new \LogicException('A task has a workflow.');
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', array_unique(Lists::strings($ids)))->pluck('name', 'id')->all();

        return $names;
    }

    /**
     * @param  array<string, string>  $names
     * @return list<Named>
     */
    private static function list(array $names): array
    {
        return array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
    }

    /** "3" and not "3.0". */
    private static function points(?string $points): ?string
    {
        return $points === null ? null : (string) preg_replace('/\.0\z/', '', $points);
    }
}
