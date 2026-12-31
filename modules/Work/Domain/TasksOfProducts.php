<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\ProductTasks;

/**
 * @phpstan-import-type Row from ProductTasks
 */
final class TasksOfProducts implements ProductTasks
{
    /** What a page of a release shows at most. */
    private const int MOST = 500;

    public function __construct(private readonly Access $access, private readonly IssueReader $reader, private readonly Issues $issues, private readonly IssueTypes $types) {}

    public function projectIds(User $user): ?array
    {
        return $this->access->projectIds($user);
    }

    public function rows(array $ids, User $user): array
    {
        $rows = $this->read($this->access->visible(Issue::query()->whereIn('id', $ids), $user));

        $places = array_flip($ids);
        uksort($rows, fn (string $a, string $b): int => ($places[$a] ?? 0) <=> ($places[$b] ?? 0));

        return $rows;
    }

    public function under(array $epicIds): array
    {
        $under = [];
        foreach (array_chunk($epicIds, 1000) as $ids) {
            foreach (Issue::query()->whereIn('parent_id', $ids)->toBase()->get(['id', 'parent_id']) as $row) {
                $line = (array) $row;
                if (is_string($line['id']) && is_string($line['parent_id'])) {
                    $under[$line['id']] = $line['parent_id'];
                }
            }
        }

        return $under;
    }

    public function parent(string $id): ?string
    {
        return Issue::query()->find($id)?->parent_id;
    }

    public function search(array $projectIds, string $text, User $user, int $most = 20): array
    {
        $query = $this->types->ofLevels($this->access->visible(Issue::query(), $user)->whereIn('project_id', $projectIds), 0, 1);
        if (trim($text) !== '') {
            $this->reader->filter($query, ['q' => trim($text)], $user);
        }

        return array_values($this->read($query->orderByRaw("case when status_category = 'done' then 1 else 0 end")->orderByDesc('updated_at')->orderByDesc('id')->limit($most)));
    }

    public function open(array $projectIds): array
    {
        $open = array_fill_keys($projectIds, []);
        foreach (self::ranked($this->openOf($projectIds)) as $id => $row) {
            $open[$row['project_id']][] = ['id' => $id, 'project_id' => $row['project_id']];
        }

        return array_merge(...array_values($open));
    }

    public function described(string $id): array
    {
        return ['description' => trim(Issue::query()->findOrFail($id)->description ?? '') !== '', 'checklist' => IssueCheck::query()->where('issue_id', $id)->exists()];
    }

    public function mayOrder(User $user, string $projectId): bool
    {
        return $this->access->may($user, 'work.edit', $projectId);
    }

    public function reorder(string $projectId, array $ids, User $actor): array
    {
        abort_unless($this->mayOrder($actor, $projectId), 403);

        return DB::transaction(function () use ($projectId, $ids): array {
            WorkProject::query()->where('project_id', $projectId)->lockForUpdate()->first();
            $now = self::ranked($this->openOf([$projectId])->lockForUpdate());
            $before = array_map(strval(...), array_keys($now));
            $after = [...array_values(array_intersect($ids, $before)), ...array_values(array_diff($before, $ids))];
            // The places stay, only who stands on them changes: nothing else in the project moves.
            foreach (array_column($now, 'rank') as $n => $rank) {
                if ($after[$n] !== $before[$n]) {
                    Issue::query()->whereKey($after[$n])->toBase()->update(['rank' => $rank]);
                }
            }

            return $before;
        }, 3);
    }

    /**
     * @param  list<string>  $projectIds
     * @return Builder<Issue>
     */
    private function openOf(array $projectIds): Builder
    {
        return $this->types->ofLevels(Issue::query()->whereIn('project_id', $projectIds)->where('status_category', '!=', 'done'), 0);
    }

    /**
     * @param  Builder<Issue>  $query
     * @return array<string, array{project_id: string, rank: string}> by id, in the order of the projects
     */
    private static function ranked(Builder $query): array
    {
        $rows = [];
        foreach ($query->orderBy('rank')->orderBy('id')->toBase()->get(['id', 'project_id', 'rank']) as $row) {
            $line = (array) $row;
            if (is_string($line['id']) && is_string($line['project_id']) && is_string($line['rank'])) {
                $rows[$line['id']] = ['project_id' => $line['project_id'], 'rank' => $line['rank']];
            }
        }

        return $rows;
    }

    public function inRelease(string $releaseId, User $user): array
    {
        $found = $this->access->visible(self::effective($this->types->ofLevels(Issue::query(), 0, 1), $releaseId), $user);
        $total = (clone $found)->count();

        return ['rows' => array_values($this->read($found->orderBy('project_id')->orderBy('rank')->orderBy('id')->limit(self::MOST))), 'total' => $total];
    }

    public function types(string $projectId): array
    {
        $offered = array_filter($this->types->offered($projectId), fn (IssueType $t): bool => $t->level >= 0);

        return array_values(array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $this->types->name($t), 'level' => $t->level], $offered));
    }

    public function create(string $projectId, string $typeId, string $title, ?string $description, User $actor): string
    {
        abort_unless($this->access->may($actor, 'work.create', $projectId), 403);

        return $this->issues->create($projectId, ['title' => $title, 'description' => $description, 'issue_type_id' => $typeId], [], $actor)->id;
    }

    public function finished(string $releaseId, User $user): array
    {
        $found = $this->access->visible(self::effective($this->types->ofLevels(Issue::query()->where('status_category', 'done'), 0), $releaseId), $user)->with('labels')->orderBy('project_id')->orderBy('rank')->orderBy('id')->get();

        return array_values($found->map(fn (Issue $i): array => ['id' => $i->id, 'title' => $i->title, 'kind' => $this->types->find($i->issue_type_id)?->standard, 'labels' => Lists::strings($i->labels->pluck('name'))])->all());
    }

    public function release(array $ids, ?string $releaseId, User $actor): void
    {
        DB::transaction(function () use ($ids, $releaseId, $actor): void {
            foreach (array_values(array_unique($ids)) as $id) {
                $issue = Issue::query()->find($id);
                if ($issue === null || ! $this->access->may($actor, 'work.view', $issue->project_id)) {
                    throw ValidationException::withMessages(['tasks' => __('work:errors.unknown')]);
                }
                if (! $this->access->may($actor, 'work.edit', $issue->project_id)) {
                    throw ValidationException::withMessages(['tasks' => $this->reader->key($issue).': '.__('work:errors.bulk_right')]);
                }
                try {
                    $this->issues->change($id, ['release_id' => $releaseId], null, null, $actor);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['tasks' => $this->reader->key($issue).': '.$e->validator->errors()->first()]);
                }
            }
        });
    }

    public function moveOpen(string $releaseId, ?string $to, User $actor): array
    {
        return DB::transaction(function () use ($releaseId, $to, $actor): array {
            $epics = [];
            foreach ($this->types->ofLevels(Issue::query()->where('release_id', $releaseId), 1)->lockForUpdate()->get() as $epic) {
                $parts = Issue::query()->where('parent_id', $epic->id)->whereNull('release_id')->lockForUpdate()->get();
                if ($epic->status_category === 'done' && ! $parts->contains(fn (Issue $i): bool => $i->status_category !== 'done')) {
                    continue;
                }
                // The epic goes on with what is open; what was done under it was done in this release.
                foreach ($parts->where('status_category', 'done') as $done) {
                    $this->put($done, $releaseId, $actor);
                }
                $epics[] = $epic;
            }
            $open = $this->types->ofLevels(Issue::query()->where('release_id', $releaseId)->where('status_category', '!=', 'done'), 0)->lockForUpdate()->get()->all();
            foreach ([...$epics, ...$open] as $issue) {
                $this->put($issue, $to, $actor);
            }

            return array_map(fn (Issue $i): string => $i->id, [...$epics, ...array_values($open)]);
        }, 3);
    }

    public function bringBack(array $ids, ?string $from, string $releaseId, User $actor): void
    {
        DB::transaction(function () use ($ids, $from, $releaseId, $actor): void {
            foreach (array_chunk($ids, 1000) as $some) {
                foreach (Issue::query()->whereIn('id', $some)->where('release_id', $from)->lockForUpdate()->get() as $issue) {
                    $this->put($issue, $releaseId, $actor);
                }
            }
        }, 3);
    }

    public function releasedFrom(array $releaseIds, array $projectIds): array
    {
        $counts = [];
        foreach (Issue::query()->whereIn('release_id', $releaseIds)->whereIn('project_id', $projectIds)->selectRaw('project_id, count(*) as n')->groupBy('project_id')->toBase()->get() as $row) {
            $line = (array) $row;
            if (is_string($line['project_id']) && is_numeric($line['n'])) {
                $counts[$line['project_id']] = (int) $line['n'];
            }
        }

        return $counts;
    }

    private function put(Issue $issue, ?string $releaseId, User $actor): void
    {
        $this->issues->note($issue, 'release_id', $issue->release_id, $releaseId, $actor);
        $issue->update(['release_id' => $releaseId, 'lock_version' => $issue->lock_version + 1]);
    }

    /**
     * What is in a release, itself or through its epic.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    private static function effective(Builder $query, string $releaseId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('release_id', $releaseId)->orWhere(fn (Builder $b) => $b->whereNull('release_id')->whereIn('parent_id', Issue::query()->where('release_id', $releaseId)->select('id'))));
    }

    /**
     * @param  Builder<Issue>  $query
     * @return array<string, Row>
     */
    private function read(Builder $query): array
    {
        $found = $query->get();
        $releases = $found->pluck('release_id', 'id');
        $sizes = $found->pluck('size', 'id');
        $rows = [];
        foreach ($this->reader->rows($found) as $r) {
            $rows[$r['id']] = [
                'id' => $r['id'], 'key' => $r['key'], 'title' => $r['title'], 'project_id' => $r['project_id'], 'project' => $r['project'], 'type' => $r['type'], 'level' => $r['level'], 'parent_id' => $r['parent_id'], 'release_id' => is_string($releases[$r['id']]) ? $releases[$r['id']] : null,
                'status_name' => $r['status_name'], 'category' => $r['category'], 'assignee' => $r['assignee']['name'] ?? null, 'points' => $r['points'], 'size' => is_string($sizes[$r['id']]) ? $sizes[$r['id']] : null, 'minutes' => $r['estimate_minutes'], 'due_date' => $r['due_date'],
            ];
        }

        return $rows;
    }
}
