<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Database\Eloquent\Collection;
use Modules\Timesheets\Contracts\TaskTimes;

/** Own time on tasks as the week shows and changes it (S-1842). */
final class TasksInWeek implements TaskTimes
{
    /** Read before the work packages are looked at; ten of them are shown. */
    private const int READ = 50;

    public function __construct(private readonly TenantModules $modules, private readonly Access $access, private readonly IssueReader $reader, private readonly IssueTimes $times, private readonly TaskFinder $tasks) {}

    public function of(User $user, array $entryIds): ?array
    {
        if (! $this->modules->isEnabled('work') || $this->access->projectIds($user) === []) {
            return null;
        }
        $times = $entryIds === [] ? new Collection : IssueTime::query()->where('user_id', $user->id)->whereIn('time_entry_id', $entryIds)->orderBy('id')->get();
        $issues = $times->isEmpty() ? new Collection : $this->access->visible(Issue::query(), $user)->whereIn('id', $times->pluck('issue_id')->unique()->values())->get()->keyBy('id');
        $rows = [];
        foreach ($times as $time) {
            $issue = $issues->get($time->issue_id);
            $rows[] = ['issue_id' => $time->issue_id, 'entry_id' => $time->time_entry_id, 'key' => $issue === null ? null : $this->reader->key($issue), 'title' => $issue?->title, 'minutes' => $time->minutes, 'note' => $time->note];
        }

        return $rows;
    }

    public function within(string $entryId): int
    {
        return $this->modules->isEnabled('work') ? (int) IssueTime::query()->where('time_entry_id', $entryId)->sum('minutes') : 0;
    }

    public function set(User $user, string $issueId, string $workPackageId, string $date, int $minutes, string|false|null $note, ?string $jobRoleId): ?string
    {
        abort_unless($this->modules->isEnabled('work'), 404);
        $issue = $this->access->visible(Issue::query(), $user)->find($issueId);
        $seen = $issue !== null;
        // Deleted, or in a project the person left: the time on it is still theirs to take back.
        $issue ??= Issue::query()->withTrashed()->whereIn('id', IssueTime::query()->where('user_id', $user->id)->select('issue_id'))->find($issueId) ?? abort(404);

        return $this->times->set($issue, $this->reader->key($issue), $workPackageId, $date, $minutes, $note, $user, $jobRoleId, $seen);
    }

    public function find(User $user, string $text, array $workPackageIds): array
    {
        if ($workPackageIds === [] || ! $this->modules->isEnabled('work') || $this->access->projectIds($user) === []) {
            return [];
        }
        $found = $text === ''
            ? $this->access->visible(Issue::query(), $user)->where('assignee_id', $user->id)->where('status_category', '!=', 'done')->orderByDesc('updated_at')->orderByDesc('id')->limit(self::READ)->get()->all()
            : $this->tasks->matching($user, $text, self::READ);
        $rows = [];
        foreach ($found as $issue) {
            $package = $this->times->package($issue);
            if ($package !== null && in_array($package, $workPackageIds, true) && count($rows) < 10) {
                $rows[] = ['id' => $issue->id, 'key' => $this->reader->key($issue), 'title' => $issue->title, 'work_package_id' => $package];
            }
        }

        return $rows;
    }
}
