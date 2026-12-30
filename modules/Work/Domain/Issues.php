<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Automation\Causation;
use App\Automation\Happened;
use App\Files\FileStore;
use App\Models\ProjectRole;
use App\Models\StoredFile;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Releases;
use Modules\Work\Contracts\TaskGone;
use Modules\Work\Contracts\WayApprovals;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\Workflows;

/**
 * Tasks (PRD-TASK-01, PRD-TASK-05): what happens to them, with every change
 * in their history and a word to the people it concerns. The caller checks
 * the permissions; the workflow decides on every move.
 *
 * @phpstan-import-type Transition from Workflow
 *
 * @phpstan-type Values array{title?: string, description?: string|null, issue_type_id?: string, parent_id?: string|null, priority?: string, assignee_id?: string|null, reporter_id?: string, work_package_id?: string|null, sprint_id?: string|null, release_id?: string|null, points?: string|null, size?: string|null, estimate_minutes?: int|null, start_date?: string|null, due_date?: string|null}
 */
final class Issues
{
    private const int MAX_LABELS = 20;

    /** How long a deleted task can still be brought back (S-1794), and a comment by the operator. */
    public const int KEEP_DELETED_DAYS = 90;

    private const int MAX_FILES = 50;

    public function __construct(
        private readonly IssueTypes $types,
        private readonly Workflows $workflows,
        private readonly Access $access,
        private readonly ProjectDirectory $projects,
        private readonly FileStore $files,
        private readonly AuditLog $audit,
        private readonly TenantContext $tenant,
        private readonly Fields $fields,
        private readonly Releases $releases,
    ) {}

    /** The short name and the numbers of a project; made from its name on first use. */
    public function project(string $projectId): WorkProject
    {
        $known = WorkProject::query()->where('project_id', $projectId)->first();
        if ($known !== null) {
            return $known;
        }
        $name = $this->projects->projects([$projectId])[$projectId]['name'] ?? 'T';
        $letters = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: ''));
        $base = substr(ltrim($letters, '0123456789'), 0, 4) ?: 'T';
        for ($i = 1; ; $i++) {
            $key = $base.($i === 1 ? '' : $i);
            if (WorkProject::query()->where('key', $key)->exists()) {
                continue;
            }
            try {
                return DB::transaction(fn (): WorkProject => WorkProject::query()->create(['project_id' => $projectId, 'key' => $key, 'next_no' => 1]));
            } catch (UniqueConstraintViolationException) {
                // Somebody else took the name, or opened the project at the same moment.
                $known = WorkProject::query()->where('project_id', $projectId)->first();
                if ($known !== null) {
                    return $known;
                }
            }
        }
    }

    public function rename(string $projectId, string $key, User $actor): void
    {
        $project = $this->project($projectId);
        if ($project->key === $key) {
            return;
        }
        if (WorkProject::query()->where('key', $key)->exists()) {
            throw ValidationException::withMessages(['key' => __('work:errors.key_taken')]);
        }
        $this->audit->record('work.key_changed', $project, ['from' => $project->key, 'to' => $key], $actor);
        $project->update(['key' => $key]);
    }

    /**
     * @param  Values  $values
     * @param  list<string>  $labels
     * @param  array<array-key, mixed>|null  $own  fields of the company; null when nobody can be asked for the required ones
     */
    public function create(string $projectId, array $values, array $labels, User $actor, ?array $own = null): Issue
    {
        $values = ['description' => null, 'parent_id' => null, 'priority' => 'normal', 'assignee_id' => null, 'work_package_id' => null, 'sprint_id' => null, 'release_id' => null, 'points' => null, 'size' => null, 'estimate_minutes' => null, 'start_date' => null, 'due_date' => null, ...$values];
        $values['reporter_id'] ??= $actor->id;
        $projectKey = $this->project($projectId)->id;
        $issue = DB::transaction(function () use ($projectId, $projectKey, $values, $labels, $actor, $own): Issue {
            // Numbers without a gap between two people who create at once, and one last place.
            $project = WorkProject::query()->lockForUpdate()->findOrFail($projectKey);
            $type = array_find($this->types->offered($projectId), fn (IssueType $t): bool => $t->id === ($values['issue_type_id'] ?? null)) ?? throw ValidationException::withMessages(['issue_type_id' => __('work:errors.type')]);
            $workflow = $this->types->workflowOf($type, $projectId);
            $issue = new Issue([
                ...$values, 'project_id' => $projectId, 'no' => $project->next_no, 'workflow_id' => $workflow->id, 'status' => $workflow->initial()['key'], 'status_category' => $workflow->initial()['category'],
                'rank' => $this->lastRank($projectId), 'lock_version' => 1, 'title_unread' => app(Causation::class)->unread(),
            ]);
            $this->check($issue, $type, array_keys($values), $actor);
            $issue->save();
            $project->update(['next_no' => $project->next_no + 1]);
            $this->setLabels($issue, $labels);
            if ($own !== null) {
                $this->fields->put($issue, $own, true);
            }
            $this->note($issue, 'created', null, null, $actor);
            foreach (array_unique(array_filter([$issue->reporter_id, $issue->assignee_id])) as $id) {
                $this->follow($issue, $id);
            }

            return $issue;
        }, 3);
        if ($issue->assignee_id !== null) {
            $this->tell([$issue->assignee_id], 'work.assigned', $issue, $actor);
        }
        $this->tell($this->mentioned($issue->description, '', $issue->project_id), 'work.mentioned', $issue, $actor);
        event(new Happened('work.created', $issue->id, $issue->project_id, $actor->id));

        return $issue;
    }

    /**
     * @param  Values  $values  only what changes
     * @param  list<string>|null  $labels  null leaves them
     * @param  int|null  $seen  version the author looked at; null writes over anything
     * @param  array<array-key, mixed>  $own  fields of the company that change
     * @param  bool  $quiet  who gets it hears of it in another way
     */
    public function change(string $id, array $values, ?array $labels, ?int $seen, User $actor, array $own = [], bool $quiet = false): Issue
    {
        $before = '';
        $assigned = null;
        $touched = [];
        $issue = DB::transaction(function () use ($id, $values, $labels, $seen, $actor, $own, &$before, &$assigned, &$touched): Issue {
            $issue = $this->locked($id);
            if ($seen !== null && $issue->lock_version !== $seen) {
                throw ValidationException::withMessages(['version' => __('work:errors.changed_meanwhile')]);
            }
            $before = (string) $issue->description;
            $issue->fill($values);
            $changed = array_values(array_filter(array_keys($values), fn (string $f): bool => self::text($issue->getAttribute($f)) !== self::text($issue->getOriginal($f))));
            $type = $this->types->find($issue->issue_type_id) ?? throw ValidationException::withMessages(['issue_type_id' => __('work:errors.type')]);
            $this->check($issue, $type, $changed, $actor);
            if (in_array('issue_type_id', $changed, true)) {
                $this->retype($issue, $type);
                // A part goes with its task, so it has no release of its own.
                if ($type->level === -1) {
                    $issue->release_id = null;
                }
                $changed = array_values(array_unique([...$changed, ...array_filter(['status', 'status_category', 'release_id'], fn (string $f): bool => $issue->isDirty($f))]));
            }
            $had = $has = null;
            if ($labels !== null) {
                $had = implode(', ', Lists::strings($issue->labels()->pluck('name')));
                $this->setLabels($issue, $labels);
                $has = implode(', ', Lists::strings($issue->labels()->pluck('name')));
                if ($has !== $had) {
                    $this->note($issue, 'labels', $had, $has, $actor);
                }
            }
            $fields = $this->fields->put($issue, $own, false);
            foreach ($fields as $field => [$old, $new]) {
                $this->note($issue, "field:{$field}", $old, $new, $actor);
            }
            if ($changed === [] && $has === $had && $fields === []) {
                return $issue;
            }
            $touched = [...$changed, ...($has === $had ? [] : ['labels']), ...array_map(fn (string $f): string => "field:{$f}", array_keys($fields))];
            foreach ($changed as $field) {
                $this->note($issue, $field, self::text($issue->getOriginal($field)), self::text($issue->getAttribute($field)), $actor, $field !== 'status');
            }
            if (in_array('title', $changed, true) && app(Causation::class)->rule() === null) {
                $issue->title_unread = false;
            }
            $issue->lock_version++;
            $issue->save();
            if (in_array('assignee_id', $changed, true) && $issue->assignee_id !== null) {
                $this->follow($issue, $issue->assignee_id);
                $assigned = $issue->assignee_id;
            }

            return $issue;
        }, 3);
        if ($assigned !== null && ! $quiet) {
            $this->tell([$assigned], 'work.assigned', $issue, $actor);
        }
        $this->tell($this->mentioned($issue->description, $before, $issue->project_id), 'work.mentioned', $issue, $actor);
        if ($touched !== []) {
            event(new Happened('work.changed', $id, $issue->project_id, $actor->id, ['field' => $touched]));
        }

        return $issue;
    }

    /**
     * Take a transition of the workflow.
     *
     * @param  string  $how  key of the transition, or of the status to get to
     * @param  bool  $byStatus  as on a board, where somebody drops a card into a column
     */
    public function move(string $id, string $how, bool $byStatus, ?string $comment, User $actor): Issue
    {
        return $this->take($id, $how, $byStatus, $comment, $actor, null);
    }

    /**
     * Asks for the approval a way needs (S-1915). Everything else it needs has to be there; a comment is written now, by
     * who asks.
     */
    public function askApproval(string $id, string $key, ?string $comment, User $actor): void
    {
        $issue = Issue::query()->findOrFail($id);
        $workflow = $this->workflows->find($issue->workflow_id) ?? throw new \LogicException('A task has a workflow.');
        $way = array_find($workflow->available($issue->status, $this->person($issue, $actor, $this->lastSteps([$issue->id]))), fn (array $t): bool => $t['key'] === $key);
        if ($way === null || ! in_array(Workflow::APPROVAL, $way['require'], true)) {
            throw ValidationException::withMessages(['transition' => __('work:errors.no_way')]);
        }
        $this->needs($way, [...$this->present($issue, $comment), Workflow::APPROVAL => true]);
        app(WayApprovals::class)->ask(['task' => $issue->id, 'project' => $issue->project_id, 'workflow' => $workflow->id, 'key' => $way['key'], 'name' => $way['name'], 'from' => $issue->status, 'to' => $way['to']], $actor);
        if ($comment !== null && in_array('comment', $way['require'], true)) {
            $this->comment($issue, $comment, $actor);
        }
    }

    /**
     * The way that was asked for, after the yes: only in the workflow and from where the task stood then, and to where
     * the way led.
     */
    public function approved(string $id, string $workflow, string $key, string $from, string $to, User $actor): Issue
    {
        return $this->take($id, $key, false, null, $actor, ['workflow' => $workflow, 'from' => $from, 'to' => $to]);
    }

    /** @param array{workflow: string, from: string, to: string}|null $approved */
    private function take(string $id, string $how, bool $byStatus, ?string $comment, User $actor, ?array $approved): Issue
    {
        $assigned = null;
        [$issue, $status, $tell] = DB::transaction(function () use ($id, $how, $byStatus, $comment, $actor, $approved, &$assigned): array {
            $issue = $this->locked($id);
            $workflow = $this->workflows->find($issue->workflow_id) ?? throw new \LogicException('A task has a workflow.');
            $person = $this->person($issue, $actor, $this->lastSteps([$issue->id]));
            $way = $approved !== null ? $this->way($workflow, $issue, $how, $approved)
                : array_find($workflow->available($issue->status, $person), fn (array $t): bool => $t[$byStatus ? 'to' : 'key'] === $how);
            if ($way === null) {
                $other = array_any($workflow->available($issue->status, [...$person, 'before' => false]), fn (array $t): bool => $t[$byStatus ? 'to' : 'key'] === $how);
                throw ValidationException::withMessages(['transition' => __($other ? 'work:errors.other_person' : 'work:errors.no_way')]);
            }
            $this->needs($way, [...$this->present($issue, $comment), ...($approved === null ? [] : [Workflow::APPROVAL => true, 'comment' => true])]);
            $status = $workflow->status($way['to']) ?? throw new \LogicException('A transition leads to a status.');
            $assignee = match ($way['assign']) {
                // An account that only writes for others is nobody to give a task to, nor is who approved it from outside of the project.
                'actor' => $actor->user_type === UserType::Service || ($approved !== null && ! isset($this->access->people($issue->project_id)[$actor->id])) ? $issue->assignee_id : $actor->id,
                'reporter' => User::query()->whereKey($issue->reporter_id)->where('user_type', UserType::Service)->exists() ? $issue->assignee_id : $issue->reporter_id,
                'none' => null,
                default => $issue->assignee_id,
            };
            $new = ['status' => $status['key'], 'status_category' => $status['category'], 'assignee_id' => $assignee];
            foreach ($new as $field => $value) {
                if ($issue->getAttribute($field) !== $value) {
                    $this->note($issue, $field, self::text($issue->getAttribute($field)), $value, $actor);
                }
            }
            if ($assignee !== null && $assignee !== $issue->assignee_id) {
                $this->follow($issue, $assignee);
                $assigned = $assignee;
            }
            $issue->update([...$new, 'resolved_at' => $status['category'] === 'done' ? ($issue->resolved_at ?? now()) : null, 'lock_version' => $issue->lock_version + 1]);
            if ($comment !== null && trim($comment) !== '') {
                IssueComment::query()->create(['issue_id' => $issue->id, 'author_id' => $actor->id, 'body' => trim($comment)]);
                $this->follow($issue, $actor->id);
            }

            return [$issue, $status, $way['tell']];
        }, 3);
        if ($assigned !== null) {
            $this->tell([$assigned], 'work.assigned', $issue, $actor);
        }
        $mentioned = $this->mentioned($comment, '', $issue->project_id);
        $this->tell($mentioned, 'work.mentioned', $issue, $actor);
        $this->tell(array_diff([...$this->watchers($issue), ...$this->named($issue, $tell)], $mentioned, [$assigned]), 'work.changed', $issue, $actor, $status['key']);
        event(new Happened('work.moved', $id, $issue->project_id, $actor->id, ['to' => $status['key']]));

        return $issue;
    }

    /**
     * A card dropped on a board: its row (assignee, priority or parent), its
     * step of the workflow and its place, all or none. The row comes first, so
     * that a step can ask for what the row gives. The caller checks the permissions.
     *
     * @param  Values  $row  only the fields of the row
     * @param  int|null  $seen  version the author looked at; null writes over anything
     * @param  string|null  $how  key of the transition, or of the status to get to; null leaves the status
     * @param  \Closure(Issue): void|null  $recheck  runs on the locked task before anything changes; it aborts to refuse
     */
    public function drop(string $id, array $row, ?int $seen, ?string $how, bool $byStatus, ?string $comment, ?string $afterId, ?string $beforeId, User $actor, ?\Closure $recheck = null): Issue
    {
        return DB::transaction(function () use ($id, $row, $seen, $how, $byStatus, $comment, $afterId, $beforeId, $actor, $recheck): Issue {
            // The caller's permission check ran before the lock: run it again on the locked row.
            if ($recheck !== null) {
                $recheck($this->locked($id));
            }
            if ($seen !== null && $this->locked($id)->lock_version !== $seen) {
                throw ValidationException::withMessages(['version' => __('work:errors.changed_meanwhile')]);
            }
            if ($row !== []) {
                $this->change($id, $row, null, null, $actor);
            }
            if ($how !== null) {
                $this->move($id, $how, $byStatus, $comment, $actor);
            }
            if ($afterId !== null || $beforeId !== null) {
                $this->rank($id, $afterId, $beforeId);
            }

            return Issue::query()->findOrFail($id);
        }, 3);
    }

    /** Put a task between two others of its project in the common order; nulls are the ends. */
    public function rank(string $id, ?string $afterId, ?string $beforeId): Issue
    {
        $projectKey = $this->project(Issue::query()->findOrFail($id)->project_id)->id;

        return DB::transaction(function () use ($id, $projectKey, $afterId, $beforeId): Issue {
            WorkProject::query()->lockForUpdate()->findOrFail($projectKey);
            $issue = $this->locked($id);
            $near = fn (?string $other): ?Issue => $other === null || $other === $id ? null : Issue::query()->where('project_id', $issue->project_id)->find($other);
            [$after, $before] = [$near($afterId), $near($beforeId)];
            // One neighbour is enough: the other is whoever stands next to it, seen or not.
            if ($after !== null) {
                $next = Issue::query()->where('project_id', $issue->project_id)->whereKeyNot($id)->where('rank', '>', $after->rank)->orderBy('rank')->first();
                $rank = $next === null ? Rank::after($after->rank) : Rank::between($after->rank, $next->rank);
            } elseif ($before !== null) {
                $last = Issue::query()->where('project_id', $issue->project_id)->whereKeyNot($id)->where('rank', '<', $before->rank)->orderByDesc('rank')->first();
                $rank = $last === null ? Rank::before($before->rank) : Rank::between($last->rank, $before->rank);
            } else {
                return $issue;
            }
            // Another place in the order is no change of the work: its age stays.
            $issue->timestamps = false;
            $issue->update(['rank' => $rank]);
            if (strlen($rank) > Rank::MAX) {
                $this->renew($issue->project_id);
            }

            return $issue->refresh();
        }, 3);
    }

    public function delete(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $issue = $this->locked($id);
            if (Issue::query()->where('parent_id', $id)->exists()) {
                throw ValidationException::withMessages(['issue' => __('work:errors.has_children')]);
            }
            $this->note($issue, 'deleted', null, null, $actor);
            $this->audit->record('work.issue_deleted', $issue, ['no' => $issue->no, 'project' => $issue->project_id], $actor);
            $issue->delete();
            event(new TaskGone($issue->id, actorId: $actor->id));
            DB::afterCommit(fn () => Cache::forget(IssueReader::labelsKey($issue->project_id)));
        }, 3);
    }

    /**
     * What can still be brought back in a project, the last deleted first (S-1794).
     *
     * @return Builder<Issue>
     */
    public static function deleted(string $projectId): Builder
    {
        return Issue::query()->onlyTrashed()->where('project_id', $projectId)->where('deleted_at', '>=', now()->subDays(self::KEEP_DELETED_DAYS))->orderByDesc('deleted_at')->orderByDesc('id');
    }

    /** Back with its number, comments, files and links; what it was part of may be gone meanwhile (S-1794). */
    public function restore(Issue $deleted, User $actor): Issue
    {
        return DB::transaction(function () use ($deleted, $actor): Issue {
            $issue = self::deleted($deleted->project_id)->lockForUpdate()->findOrFail($deleted->id);
            if ($issue->parent_id !== null && Issue::query()->whereKey($issue->parent_id)->doesntExist()) {
                $issue->parent_id = null;
            }
            if ($issue->sprint_id !== null && $issue->status_category !== 'done' && Sprint::query()->whereKey($issue->sprint_id)->where('state', '!=', 'closed')->doesntExist()) {
                $issue->sprint_id = null;
            }
            if ($issue->release_id !== null && $issue->status_category !== 'done' && $this->releases->shown() && $this->releases->problem($issue->release_id, $issue->project_id) !== null) {
                $issue->release_id = null;
            }
            $left = array_filter(['parent_id', 'sprint_id', 'release_id'], fn (string $f): bool => $issue->isDirty($f));
            $this->note($issue, 'restored', null, null, $actor);
            // What it is no longer part of was so until now: earlier days keep it.
            foreach ($left as $field) {
                $this->note($issue, $field, self::text($issue->getOriginal($field)), null, $actor);
            }
            $issue->lock_version++;
            $issue->restore();
            event(new TaskGone($issue->id, back: true, actorId: $actor->id));
            $this->audit->record('work.issue_restored', $issue, ['no' => $issue->no, 'project' => $issue->project_id], $actor);
            DB::afterCommit(fn () => Cache::forget(IssueReader::labelsKey($issue->project_id)));

            return $issue;
        }, 3);
    }

    public function comment(Issue $issue, string $body, User $actor): IssueComment
    {
        $comment = DB::transaction(function () use ($issue, $body, $actor): IssueComment {
            $this->follow($issue, $actor->id);
            // Somebody was here: "updated" in a query counts comments too.
            Issue::query()->whereKey($issue->id)->update(['updated_at' => now()]);

            return IssueComment::query()->create(['issue_id' => $issue->id, 'author_id' => $actor->id, 'body' => $body, 'rule' => app(Causation::class)->rule()]);
        });
        $mentioned = $this->mentioned($body, '', $issue->project_id);
        $this->tell($mentioned, 'work.mentioned', $issue, $actor);
        $this->tell(array_diff($this->watchers($issue), $mentioned), 'work.changed', $issue, $actor);
        event(new Happened('work.commented', $issue->id, $issue->project_id, $actor->id));

        return $comment;
    }

    /** Only the own words. */
    public function editComment(IssueComment $comment, string $body, User $actor): void
    {
        abort_unless($comment->author_id === $actor->id, 403);
        $before = $comment->body;
        $comment->update(['body' => $body, 'edited_at' => now()]);
        $this->audit->record('work.comment_edited', $comment, ['issue' => $comment->issue_id], $actor);
        $issue = Issue::query()->findOrFail($comment->issue_id);
        $this->tell($this->mentioned($body, $before, $issue->project_id), 'work.mentioned', $issue, $actor);
    }

    /** Take a text out of the history for good, wherever the task kept it: a password that was written by mistake (WRK-4). */
    public function emptyEvent(Issue $issue, string $eventId, User $actor): void
    {
        DB::transaction(function () use ($issue, $eventId, $actor): void {
            $event = IssueEvent::query()->where('issue_id', $issue->id)->where(fn ($q) => $q->whereIn('field', ['title', 'description'])->orWhere('field', 'like', 'field:%'))->findOrFail($eventId);
            $gone = array_filter([$event->old_value, $event->new_value], fn (?string $v): bool => $v !== null);
            foreach (IssueEvent::query()->where('issue_id', $issue->id)->where('field', $event->field)->get() as $e) {
                $kept = array_map(fn (?string $v): ?string => in_array($v, $gone, true) ? null : $v, ['old_value' => $e->old_value, 'new_value' => $e->new_value]);
                $e->update($kept);
            }
            $this->audit->record('work.history_emptied', $issue, ['no' => $issue->no, 'field' => str_starts_with($event->field, 'field:') ? 'own' : $event->field], $actor);
        });
    }

    /** What was deleted long ago goes for good; the hours booked on a task keep its number and title (WRK-8). */
    public function prune(int $page = 200): void
    {
        $long = now()->subDays(self::KEEP_DELETED_DAYS);
        // Not forceDelete(): on a query it forgets the scope of the company.
        IssueComment::query()->onlyTrashed()->where('deleted_at', '<', $long)->toBase()->delete();
        // Parts before what they are part of: the next run takes what still has some.
        foreach (Issue::query()->onlyTrashed()->where('deleted_at', '<', $long)->lazyByIdDesc($page) as $issue) {
            DB::transaction(function () use ($issue): void {
                foreach (IssueFile::query()->where('issue_id', $issue->id)->get() as $file) {
                    $stored = StoredFile::query()->find($file->file_id);
                    $file->delete();
                    if ($stored !== null) {
                        $this->files->delete($stored, null);
                    }
                }
                if (IssueTime::query()->where('issue_id', $issue->id)->doesntExist() && Issue::query()->withTrashed()->where('parent_id', $issue->id)->doesntExist()) {
                    $issue->forceDelete();
                } else {
                    IssueComment::query()->withTrashed()->where('issue_id', $issue->id)->toBase()->delete();
                    IssueEvent::query()->where('issue_id', $issue->id)->where('field', 'description')->delete();
                    $issue->update(['description' => null]);
                }
            });
        }
    }

    /** The own words, or who may delete tasks. */
    public function removeComment(IssueComment $comment, bool $any, User $actor): void
    {
        abort_unless($any || $comment->author_id === $actor->id, 403);
        $this->audit->record('work.comment_deleted', $comment, ['issue' => $comment->issue_id, 'author' => $comment->author_id], $actor);
        $comment->delete();
    }

    /** @param string $kind as read from this task, for example "blocked_by" */
    public function link(Issue $issue, string $kind, Issue $other, User $actor): void
    {
        $turned = array_search($kind, IssueLink::KINDS, true);
        [$kind, $source, $target] = isset(IssueLink::KINDS[$kind]) ? [$kind, $issue, $other] : [(string) $turned, $other, $issue];
        if ($issue->id === $other->id) {
            throw ValidationException::withMessages(['other' => __('work:errors.link_self')]);
        }
        DB::transaction(function () use ($kind, $source, $target, $issue, $other, $actor): void {
            $pair = IssueLink::query()->where('kind', $kind)->where(fn ($q) => $q->where(['source_id' => $source->id, 'target_id' => $target->id])->orWhere(['source_id' => $target->id, 'target_id' => $source->id]));
            if ($pair->exists()) {
                throw ValidationException::withMessages(['other' => __('work:errors.linked')]);
            }
            IssueLink::query()->create(['kind' => $kind, 'source_id' => $source->id, 'target_id' => $target->id]);
            $this->note($issue, 'link', null, $other->id, $actor);
            $this->note($other, 'link', null, $issue->id, $actor);
        });
    }

    public function unlink(Issue $issue, IssueLink $link, User $actor): void
    {
        if ($issue->id !== $link->source_id && $issue->id !== $link->target_id) {
            abort(404);
        }
        DB::transaction(function () use ($link, $actor): void {
            foreach ([[$link->source_id, $link->target_id], [$link->target_id, $link->source_id]] as [$one, $other]) {
                $this->note(Issue::query()->withTrashed()->findOrFail($one), 'link', $other, null, $actor);
            }
            $link->delete();
        });
    }

    public function watch(Issue $issue, bool $watching, User $user): void
    {
        IssueWatcher::query()->updateOrCreate(['issue_id' => $issue->id, 'user_id' => $user->id], ['watching' => $watching]);
    }

    /** @return list<string> */
    public function watchers(Issue $issue): array
    {
        return array_values(IssueWatcher::query()->where('issue_id', $issue->id)->where('watching', true)->get()->map(fn (IssueWatcher $w): string => $w->user_id)->all());
    }

    public function attach(Issue $issue, UploadedFile $upload, User $actor): IssueFile
    {
        // Before the transaction, which would take back the entry in the audit log that a file was refused as malware.
        $checked = $this->files->check($upload, 'attachments', $actor, keep: true);

        return DB::transaction(function () use ($issue, $upload, $actor, $checked): IssueFile {
            if (IssueFile::query()->where('issue_id', $issue->id)->count() >= self::MAX_FILES) {
                throw ValidationException::withMessages(['file' => __('work:errors.files', ['limit' => self::MAX_FILES])]);
            }
            $file = $this->files->store($upload, 'attachments', $actor, checked: $checked);
            $this->note($issue, 'file', null, $file->original_name, $actor);

            return IssueFile::query()->create(['issue_id' => $issue->id, 'file_id' => $file->id]);
        });
    }

    /** The own file, or who may edit the task. */
    public function detach(Issue $issue, IssueFile $file, bool $any, User $actor): void
    {
        abort_unless($file->issue_id === $issue->id, 404);
        $stored = StoredFile::query()->findOrFail($file->file_id);
        abort_unless($any || $stored->uploaded_by === $actor->id, 403);
        DB::transaction(function () use ($issue, $file, $stored, $actor): void {
            $this->note($issue, 'file', $stored->original_name, null, $actor);
            $file->delete();
            $this->files->delete($stored, $actor);
        });
    }

    /**
     * @param  array{workflow: string, from: string, to: string}  $approved
     * @return Transition
     */
    private function way(Workflow $workflow, Issue $issue, string $key, array $approved): array
    {
        return ($workflow->id !== $approved['workflow'] || $issue->status !== $approved['from'] ? null : array_find($workflow->from($issue->status), fn (array $t): bool => $t['key'] === $key && $t['to'] === $approved['to'] && in_array(Workflow::APPROVAL, $t['require'], true)))
            ?? throw ValidationException::withMessages(['transition' => __('work:errors.approval_late')]);
    }

    /**
     * @param  Transition  $way
     * @param  array<string, bool>  $present
     */
    private function needs(array $way, array $present): void
    {
        $missing = Workflow::missing($way, $present);
        if (in_array(Workflow::APPROVAL, $missing, true)) {
            throw ValidationException::withMessages(['transition' => __(app(WayApprovals::class)->offered() ? 'work:errors.needs_approval' : 'work:errors.approval_off')]);
        }
        if ($missing !== []) {
            throw ValidationException::withMessages(['transition' => __('work:errors.missing', ['what' => implode(', ', array_map(fn (string $m): string => str_starts_with($m, 'field:') ? ($this->fields->find(substr($m, 6))->name ?? '') : (string) __("work:need.{$m}"), $missing))])]);
        }
    }

    /**
     * What a task has of the things a transition may ask for.
     *
     * @return array<string, bool>
     */
    public function present(Issue $issue, ?string $comment = null): array
    {
        return [
            'assignee' => $issue->assignee_id !== null, 'estimate' => $issue->estimate_minutes !== null || $issue->points !== null || $issue->size !== null,
            'due_date' => $issue->due_date !== null, 'work_package' => $issue->work_package_id !== null, 'comment' => trim((string) $comment) !== '',
            'children_done' => Issue::query()->where('parent_id', $issue->id)->where('status_category', '!=', 'done')->doesntExist(),
            'description' => trim((string) $issue->description) !== '', 'start_date' => $issue->start_date !== null, 'sprint' => $issue->sprint_id !== null,
            'label' => $issue->labels()->exists(),
            // As the page of the task counts it, with the time of its sub-tasks.
            'time' => IssueTime::query()->whereIn('issue_id', Issue::query()->whereKey($issue->id)->orWhere('parent_id', $issue->id)->select('id'))->exists(),
            ...array_reduce($this->fields->shown($issue), fn (array $own, array $f): array => [...$own, "field:{$f['id']}" => $f['values'] !== []], []),
        ];
    }

    /**
     * What a person is to a task, for the steps of its workflow.
     *
     * @param  array<string, list<string>>  $last  of lastSteps()
     * @return array{assignee: bool, reporter: bool, lead: bool, roles: list<string>, before: bool}
     */
    public function person(Issue $issue, User $user, array $last): array
    {
        return [
            'assignee' => $issue->assignee_id === $user->id, 'reporter' => $issue->reporter_id === $user->id,
            'lead' => $this->access->leads($user, $issue->project_id), 'roles' => $this->access->roles($user, $issue->project_id),
            // A rule acts in the name of its author, but nobody looked.
            'before' => in_array($user->id, $last[$issue->id] ?? [], true) || app(Causation::class)->rule() !== null,
        ];
    }

    /**
     * @param  array<array-key, string>  $ids
     * @return array<string, list<string>> who took the last step of each task, at first who made it. A rule is no
     *                                     second person: its owner and who pressed its button come on top of the person before
     */
    public function lastSteps(array $ids): array
    {
        $last = [];
        foreach (IssueEvent::query()->whereIn('issue_id', $ids)->whereIn('field', ['created', 'status'])->where('taken', true)->orderBy('id')->get() as $event) {
            $last[$event->issue_id] = array_values(array_filter([...($event->rule === null ? [] : $last[$event->issue_id] ?? []), $event->actor_id, $event->started_by]));
        }

        return $last;
    }

    /**
     * The people a step of the workflow tells.
     *
     * @param  list<string>  $tell
     * @return list<string|null>
     */
    private function named(Issue $issue, array $tell): array
    {
        $roles = array_map(fn (string $t): string => substr($t, 5), array_values(array_filter($tell, fn (string $t): bool => str_starts_with($t, 'role:'))));
        if (in_array('lead', $tell, true)) {
            $roles = [...$roles, ...Lists::strings(ProjectRole::query()->where('key', 'project_lead')->pluck('id'))];
        }

        return [
            ...$this->access->holding($issue->project_id, $roles),
            in_array('assignee', $tell, true) ? $issue->assignee_id : null,
            in_array('reporter', $tell, true) ? $issue->reporter_id : null,
        ];
    }

    public function note(Issue $issue, string $field, ?string $old, ?string $new, ?User $actor, bool $taken = true): void
    {
        $cause = app(Causation::class);
        IssueEvent::query()->create(['issue_id' => $issue->id, 'actor_id' => $actor?->id, 'field' => $field, 'old_value' => $old, 'new_value' => $new, 'rule' => $cause->rule(), 'started_by' => $cause->starter(), 'run_id' => $cause->run(), 'taken' => $taken, 'occurred_at' => now()]);
    }

    private function locked(string $id): Issue
    {
        return Issue::query()->lockForUpdate()->findOrFail($id);
    }

    /**
     * That what changed fits together and belongs to the project.
     *
     * @param  array<int, string>  $changed
     */
    private function check(Issue $issue, IssueType $type, array $changed, User $actor): void
    {
        $refuse = fn (string $field, string $why): never => throw ValidationException::withMessages([$field => __("work:errors.{$why}")]);
        if (array_intersect(['issue_type_id', 'parent_id'], $changed) !== []) {
            if ($issue->exists && ! in_array($type->id, array_column($this->types->offered($issue->project_id), 'id'), true) && in_array('issue_type_id', $changed, true)) {
                $refuse('issue_type_id', 'type');
            }
            $parent = $issue->parent_id === null ? null : Issue::query()->where('project_id', $issue->project_id)->find($issue->parent_id);
            $above = $parent === null ? null : $this->types->find($parent->issue_type_id)?->level;
            if (($issue->parent_id !== null && $parent === null) || ($above !== null && $above !== $type->level + 1)) {
                $refuse('parent_id', 'parent');
            }
            if ($type->level === -1 && $parent === null) {
                $refuse('parent_id', 'needs_parent');
            }
            if ($issue->exists) {
                $below = Issue::query()->where('parent_id', $issue->id)->distinct()->pluck('issue_type_id');
                foreach (Lists::strings($below) as $child) {
                    if ($this->types->find($child)?->level !== $type->level - 1) {
                        $refuse('issue_type_id', 'type_children');
                    }
                }
            }
        }
        // A step can be meant for the reporter: nobody makes themselves one (WFL-4).
        if ($issue->exists && in_array('reporter_id', $changed, true) && $issue->reporter_id === $actor->id && ! $this->access->leads($actor, $issue->project_id)) {
            $refuse('reporter_id', 'own_reporter');
        }
        $people = null;
        foreach (['assignee_id', 'reporter_id'] as $field) {
            $id = $issue->getAttribute($field);
            if (in_array($field, $changed, true) && $id !== null && $id !== $actor->id) {
                $people ??= $this->access->people($issue->project_id);
                if (! is_string($id) || ! isset($people[$id])) {
                    $refuse($field, 'person');
                }
            }
        }
        if (in_array('work_package_id', $changed, true) && $issue->work_package_id !== null && ($this->projects->workPackages([$issue->work_package_id])[$issue->work_package_id]['project_id'] ?? null) !== $issue->project_id) {
            $refuse('work_package_id', 'package');
        }
        if (in_array('sprint_id', $changed, true) && $issue->sprint_id !== null && Sprint::query()->where('project_id', $issue->project_id)->where('state', '!=', 'closed')->whereKey($issue->sprint_id)->doesntExist()) {
            $refuse('sprint_id', 'sprint');
        }
        if (in_array('release_id', $changed, true) && ($issue->exists || $issue->release_id !== null)) {
            $why = match (true) {
                // Who sees no releases takes none away without knowing.
                $issue->release_id === null => $this->releases->shown() ? null : (string) __('work:errors.release'),
                $type->level === -1 => (string) __('work:errors.release_part'),
                default => $this->releases->problem($issue->release_id, $issue->project_id),
            };
            if ($why !== null) {
                throw ValidationException::withMessages(['release_id' => $why]);
            }
        }
        if ($issue->start_date !== null && $issue->due_date !== null && $issue->due_date->lt($issue->start_date)) {
            $refuse('due_date', 'due_before_start');
        }
    }

    private function retype(Issue $issue, IssueType $type): void
    {
        $workflow = $this->types->workflowOf($type, $issue->project_id);
        if ($workflow->id === $issue->workflow_id) {
            return;
        }
        $status = $workflow->status($issue->status) ?? IssuesOnWorkflows::like($workflow, $issue->status_category);
        // Where a second person has to look, a task from a workflow without that check starts anew. Behind an approval it
        // always does: those who approve here never saw it (S-1915).
        if ($workflow->approved($status['key']) || ($workflow->checked($status['key']) && $this->workflows->find($issue->workflow_id)?->checked($issue->status) !== true)) {
            $status = $workflow->initial();
        }
        $issue->fill(['workflow_id' => $workflow->id, 'status' => $status['key'], 'status_category' => $status['category'], 'resolved_at' => $status['category'] === 'done' ? ($issue->resolved_at ?? now()) : null]);
    }

    /** @param list<string> $names */
    private function setLabels(Issue $issue, array $names): void
    {
        $wanted = [];
        foreach ($names as $name) {
            $name = mb_strtolower(trim((string) preg_replace('/[\s,]+/u', ' ', $name)));
            if ($name !== '') {
                $wanted[$name] = $name;
            }
        }
        if (count($wanted) > self::MAX_LABELS) {
            throw ValidationException::withMessages(['labels' => __('work:errors.labels', ['limit' => self::MAX_LABELS])]);
        }
        $has = $issue->labels()->get()->keyBy('name');
        foreach ($has as $name => $label) {
            if (! isset($wanted[(string) $name])) {
                $label->delete();
            }
        }
        foreach ($wanted as $name) {
            if (! $has->has($name)) {
                IssueLabel::query()->create(['issue_id' => $issue->id, 'name' => $name]);
            }
        }
        $issue->unsetRelation('labels');
        if ($has->count() !== count($wanted) || array_diff_key($wanted, $has->all()) !== []) {
            DB::afterCommit(fn () => Cache::forget(IssueReader::labelsKey($issue->project_id)));
        }
    }

    private function follow(Issue $issue, string $userId): void
    {
        // Whoever said no stays out.
        IssueWatcher::query()->firstOrCreate(['issue_id' => $issue->id, 'user_id' => $userId], ['watching' => true]);
    }

    /**
     * People of the project a text names as "@Name Surname" that it did not name before.
     *
     * @return list<string>
     */
    private function mentioned(?string $text, string $before, string $projectId): array
    {
        if ($text === null || ! str_contains($text, '@')) {
            return [];
        }
        $people = $this->access->people($projectId);
        // The longest names first, so "@Ana Marić" is not also "@Ana".
        uasort($people, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $found = function (string $in) use ($people): array {
            $ids = [];
            foreach ($people as $id => $name) {
                $in = (string) preg_replace('/@'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', ' ', $in, -1, $count);
                if ($count > 0) {
                    $ids[] = $id;
                }
            }

            return $ids;
        };

        return array_values(array_diff($found($text), str_contains($before, '@') ? $found($before) : []));
    }

    /**
     * Tell people, but never the one who did it, nor who may no longer see the task.
     *
     * @param  array<int, string|null>  $userIds
     */
    private function tell(array $userIds, string $type, Issue $issue, User $actor, ?string $status = null): void
    {
        $ids = array_values(array_unique(array_filter($userIds, fn (?string $id): bool => $id !== null && $id !== $actor->id)));
        if ($ids !== []) {
            TellPeople::dispatch($this->tenant->id(), $ids, $type, $issue->id, $actor->name, $status);
        }
    }

    private function lastRank(string $projectId): string
    {
        $last = Issue::query()->withTrashed()->where('project_id', $projectId)->max('rank');

        return is_string($last) ? Rank::after($last) : Rank::FIRST;
    }

    private function renew(string $projectId): void
    {
        $rank = Rank::FIRST;
        foreach (Issue::query()->withTrashed()->where('project_id', $projectId)->orderBy('rank')->orderBy('id')->pluck('id') as $id) {
            Issue::query()->withTrashed()->whereKey($id)->toBase()->update(['rank' => $rank]);
            $rank = Rank::after($rank);
        }
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->toDateString(),
            is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
