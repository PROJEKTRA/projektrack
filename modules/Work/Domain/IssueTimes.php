<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Timesheets\Contracts\TaskTimeBooked;
use Modules\Timesheets\Contracts\TaskTimer;
use Modules\Timesheets\Contracts\TimeBooking;
use Modules\Timesheets\Contracts\TimeEntryDropped;
use Modules\Work\Contracts\TimeLabels;

/**
 * Time on tasks (PRD-TASK-08): it goes into the timesheet of the person on the
 * work package of the task, and from there into controlling like all other time.
 */
final class IssueTimes
{
    public function __construct(private readonly TenantModules $modules, private readonly TenantContext $tenant, private readonly TimeLabels $labels) {}

    /** The work package time of a task counts at: its own, else the one of the task above. */
    public function package(Issue $issue): ?string
    {
        for ($at = $issue, $step = 0; $at !== null && $step < 3; $step++) {
            if ($at->work_package_id !== null) {
                return $at->work_package_id;
            }
            $at = $at->parent_id === null ? null : Issue::query()->find($at->parent_id);
        }

        return null;
    }

    public function open(User $user): bool
    {
        return $this->modules->isEnabled('timesheets') && $user->can('timesheets.book');
    }

    /** Who else reads a note on this time, as the module says that knows. */
    public function hint(Issue $issue): ?string
    {
        return $this->labels->hint($issue->id);
    }

    /** @return list<array{id: string, name: string}> the job roles to choose from, the one taken where none is said first; empty without a choice (S-1750) */
    public function roles(?string $package, User $user): array
    {
        return $package === null || ! $this->open($user) ? [] : app(TimeBooking::class)->jobs($user, $package);
    }

    public function book(Issue $issue, string $key, string $date, int $minutes, ?string $note, User $user, ?string $jobRoleId = null): IssueTime
    {
        abort_unless($this->open($user), 403);
        $package = $this->package($issue) ?? throw ValidationException::withMessages(['minutes' => __('work:errors.no_package')]);

        return DB::transaction(function () use ($issue, $key, $date, $minutes, $note, $package, $user, $jobRoleId): IssueTime {
            $entry = app(TimeBooking::class)->add($user, $package, $date, $minutes, $this->line($issue, $key, $note), $jobRoleId);

            return IssueTime::query()->create(['issue_id' => $issue->id, 'user_id' => $user->id, 'work_date' => $date, 'minutes' => $minutes, 'note' => $note, 'time_entry_id' => $entry]);
        }, 3);
    }

    /**
     * The own time on a task on a day is this from now on, as far as it is not handed in (S-1842): the entry of its
     * cell changes by the difference, so other time in it stays.
     *
     * @param  string|false|null  $note  false leaves what is written
     * @param  bool  $seen  the person sees the task; own time on another one only becomes less
     * @return string|null the entry that was changed; null when nothing is left of it
     */
    public function set(Issue $issue, string $key, string $package, string $date, int $minutes, string|false|null $note, User $user, ?string $jobRoleId, bool $seen = true): ?string
    {
        abort_unless($this->open($user), 403);

        return DB::transaction(function () use ($issue, $key, $package, $date, $minutes, $note, $user, $jobRoleId, $seen): ?string {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = app(TimeBooking::class)->draft($user, $package, $date, $jobRoleId);
            $times = $entry === null ? new Collection : IssueTime::query()->where('issue_id', $issue->id)->where('user_id', $user->id)->where('time_entry_id', $entry)->orderBy('id')->lockForUpdate()->get();
            $more = $minutes - $times->sum(fn (IssueTime $t): int => $t->minutes);
            abort_if(! $seen && $times->isEmpty(), 404);
            if (! $seen && $more > 0) {
                throw ValidationException::withMessages(['issue_id' => __('work:errors.not_seen')]);
            }
            if ($more > 0 && $this->package($issue) !== $package) {
                throw ValidationException::withMessages(['issue_id' => __('work:errors.other_package')]);
            }
            $text = fn (?string $said): string => $this->line($issue, $key, $said);

            // Several notes were written on the task: each stays with its time.
            $one = $times->count() === 1 ? $times->sole() : null;
            // Newest first; what is taken out whole takes its text along.
            for ($less = -$more; $less > 0 && ($time = $times->pop()) !== null; $less -= $cut) {
                $cut = min($less, $time->minutes);
                app(TimeBooking::class)->take($user, $time->time_entry_id, $cut, $cut === $time->minutes ? $this->texts($time) : []);
                $cut === $time->minutes ? $time->delete() : $time->update(['minutes' => $time->minutes - $cut]);
            }
            if ($one !== null && $seen && $note !== false && $minutes > 0 && $note !== $one->note) {
                app(TimeBooking::class)->reword($user, $one->time_entry_id, $this->texts($one), $text($note));
                $one->update(['note' => $note]);
            }
            if ($more > 0) {
                $on = $one ?? $times->last();
                // To the entry its minutes were counted in, also where a draft on the contract of now stands beside it.
                $id = app(TimeBooking::class)->add($user, $package, $date, $more, $on === null ? $text($note === false ? null : $note) : null, $jobRoleId, toRow: true);
                if ($on !== null) {
                    $on->update(['minutes' => $on->minutes + $more]);
                } else {
                    IssueTime::query()->create(['issue_id' => $issue->id, 'user_id' => $user->id, 'work_date' => $date, 'minutes' => $more, 'note' => $note === false ? null : $note, 'time_entry_id' => $id]);
                }
                $entry = $id;
            }

            return $entry === null || app(TimeBooking::class)->draft($user, $package, $date, $jobRoleId) === null ? null : $entry;
        }, 3);
    }

    /** The timer of the person runs on this task from now on; one that ran is booked first (S-1756). @return int its minutes */
    public function startTimer(Issue $issue, string $key, User $user, ?string $jobRoleId): int
    {
        abort_unless($this->open($user), 403);
        $package = $this->package($issue) ?? throw ValidationException::withMessages(['timer' => __('work:errors.no_package')]);

        return app(TaskTimer::class)->startOn($user, $package, $issue->id, $this->line($issue, $key, null), $jobRoleId);
    }

    /** @return int the minutes booked */
    public function stopTimer(Issue $issue, User $user, ?string $note): int
    {
        abort_unless($this->open($user), 403);

        return DB::transaction(function () use ($issue, $user, $note): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Stopped or moved to another task meanwhile, for example in another window: that one goes on.
            if (($this->timer($issue, $user)['here'] ?? false) === false) {
                throw ValidationException::withMessages(['timer' => __('work:errors.timer_gone')]);
            }

            return app(TaskTimer::class)->stop($user, $note);
        }, 3);
    }

    /** @return array{here: bool, started_at: string}|null the running timer of the person, on this task or elsewhere */
    public function timer(Issue $issue, User $user): ?array
    {
        $state = $this->open($user) ? app(TaskTimer::class)->state($user) : null;

        return $state === null ? null : ['here' => $state['issue_id'] === $issue->id, 'started_at' => $state['started_at']];
    }

    /** Wherever the timer was stopped, its time belongs to the task, as long as the person can open it. */
    public function booked(TaskTimeBooked $event): void
    {
        $issue = Issue::query()->find($event->issueId);
        $user = User::query()->find($event->userId);
        if ($issue === null || $user === null || ! app(Access::class)->may($user, 'work.view', $issue->project_id)) {
            return;
        }
        foreach ($event->parts as $part) {
            IssueTime::query()->create(['issue_id' => $issue->id, 'user_id' => $user->id, 'work_date' => $part['date'], 'minutes' => $part['minutes'], 'note' => $event->note === null ? null : mb_substr($event->note, 0, 500), 'time_entry_id' => $part['entry_id']]);
        }
    }

    /** Take the own time back, out of the timesheet too, as long as it was not submitted. */
    public function remove(IssueTime $time, User $user): void
    {
        abort_unless($time->user_id === $user->id && $this->open($user), 403);
        DB::transaction(function () use ($time, $user): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // As it is now: another window may have changed it or taken it back.
            $time = IssueTime::query()->whereKey($time->id)->lockForUpdate()->first();
            if ($time === null) {
                return;
            }
            app(TimeBooking::class)->take($user, $time->time_entry_id, $time->minutes, $this->texts($time));
            $time->delete();
        }, 3);
    }

    /**
     * The title of a task has to go (S-1982). Time a person may still change gets the new one, so that nothing of the old
     * stays when it is taken back later. What was handed in is not changed.
     *
     * @param  string|null  $label  the name its time and that of its parts stands under, when a module gives it one; it stays alone
     */
    public function retitle(Issue $issue, string $old, string $new, ?string $label = null): void
    {
        $key = app(IssueReader::class)->key($issue);
        $parts = Issue::query()->withTrashed()->where('parent_id', $issue->id)->pluck('id');
        $tasks = [$issue->id, ...$parts, ...Issue::query()->withTrashed()->whereIn('parent_id', $parts)->pluck('id')];
        foreach (IssueTime::query()->whereIn('issue_id', $tasks)->get() as $time) {
            $user = User::query()->find($time->user_id);
            if ($user === null) {
                continue;
            }
            $rest = $time->note === null ? '' : "; {$time->note}";
            $words = [["{$key}: {$old}{$rest}", "{$key}: {$new}{$rest}"], ...($label === null ? [] : [["{$label}: {$old}{$rest}", "{$label}{$rest}"]])];
            try {
                foreach ($words as [$from, $to]) {
                    app(TimeBooking::class)->reword($user, $time->time_entry_id, [$from], $to, true);
                }
            } catch (ModelNotFoundException|ValidationException) {
                // Handed in, approved or in a closed month.
            }
        }
    }

    /** @return list<string> what booking this time wrote into the timesheet; nothing other time of the task still needs (BL-172) */
    private function texts(IssueTime $time): array
    {
        $issue = Issue::query()->withTrashed()->find($time->issue_id);
        if ($issue === null) {
            return [];
        }
        $key = app(IssueReader::class)->key($issue);
        $name = $this->name($issue);
        // Parts of a request stand under its name too, so its text is theirs as well.
        $others = IssueTime::query()->where('time_entry_id', $time->time_entry_id)->whereKeyNot($time->id)->get()->filter(fn (IssueTime $t): bool => $t->issue_id === $time->issue_id
            || ($name !== null && ($other = Issue::query()->withTrashed()->find($t->issue_id)) !== null && $this->name($other) === $name))->pluck('note')->all();
        if ($others !== []) {
            // The timer writes title and note as two texts; the title is still needed.
            return $time->note === null || in_array($time->note, $others, true) ? [] : [...($name === null ? [] : ["{$name['label']}: {$time->note}"]), "{$key}: {$time->note}", $time->note];
        }
        // The text keeps the title the task had when the time was booked.
        $titles = array_unique([$issue->title, ...Lists::strings(IssueEvent::query()->where('issue_id', $issue->id)->where('field', 'title')->whereNotNull('old_value')->pluck('old_value'))]);

        $texts = array_map(fn (string $title): string => "{$key}: {$title}", array_values($titles));
        if ($name !== null) {
            array_unshift($texts, $this->line($issue, $key, null));
        }

        return $time->note === null ? $texts : [...array_map(fn (string $text): string => "{$text}; {$time->note}", $texts), ...($name === null ? [] : ["{$name['label']}: {$time->note}"]), "{$key}: {$time->note}"];
    }

    /** What stands in the timesheet for time on a task: its key and title or note, or the name another module knows it by (S-1905). */
    private function line(Issue $issue, string $key, ?string $note): string
    {
        $name = $this->name($issue);
        $text = $note ?? ($name === null ? $issue->title : $name['title']);

        return ($name['label'] ?? $key).($text === null ? '' : ": {$text}");
    }

    /** @return array{label: string, title: string|null}|null of the task, else of the one above it */
    private function name(Issue $issue): ?array
    {
        for ($at = $issue, $step = 0; $at !== null && $step < 3; $step++) {
            $name = $this->labels->of($at->id);
            if ($name !== null) {
                return $name;
            }
            $at = $at->parent_id === null ? null : Issue::query()->withTrashed()->find($at->parent_id);
        }

        return null;
    }

    /** Somebody emptied the cell in the timesheet: nothing was worked after all. */
    public function dropped(TimeEntryDropped $event): void
    {
        if ($event->cause === 'emptied') {
            IssueTime::query()->where('time_entry_id', $event->entryId)->delete();
        } elseif ($event->into !== null) {
            IssueTime::query()->where('time_entry_id', $event->entryId)->update(['time_entry_id' => $event->into]);
        }
    }

    /** Minutes of a task, its parts included. */
    public function sum(Issue $issue): int
    {
        return (int) IssueTime::query()->whereIn('issue_id', Issue::query()->whereKey($issue->id)->orWhere('parent_id', $issue->id)->select('id'))->sum('minutes');
    }

    public function today(User $user): string
    {
        return now($user->timezone ?? $this->tenant->current()->timezone)->toDateString();
    }
}
