<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Audit\AuditLog;
use App\Authorization\OnBehalf;
use App\Authorization\Permissions;
use App\Automation\Happened;
use App\I18n\Formats;
use App\I18n\Week;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use App\Users\OwnApproval;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\TaskTimes;
use Modules\Timesheets\Contracts\TimeApproved;
use Modules\Timesheets\Contracts\TimeBooking;
use Modules\Timesheets\Contracts\TimeEntryDropped;

/**
 * Booking, submitting, approving and correcting time.
 */
final class Timesheets implements TimeBooking
{
    /** Characters of a description: 10,000 of four bytes still fit a TEXT column of MySQL. */
    public const int DESCRIPTION = 10000;

    private const string APPROVE = 'timesheets.approve';

    public function __construct(
        private readonly ProjectDirectory $projects,
        private readonly Permissions $permissions,
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly BudgetWatch $budgets,
        private readonly TenantContext $tenant,
        private readonly DaysOff $daysOff,
        private readonly BookingRoles $roles,
        private readonly OwnApproval $own,
        private readonly OnBehalf $behalf,
    ) {}

    /**
     * Set the time of one cell of the timesheet: a user, a work package, a day.
     * Zero minutes empty it. What is submitted or approved stays untouched.
     * A person with several jobs in the project has a cell for each (BL-113).
     *
     * @param  bool  $entered  the time was written down on the day and is sent now: the job of that day counts
     */
    public function book(User $user, string $workPackageId, string $date, int $minutes, ?string $description, ?string $jobRoleId = null, bool $adding = false, bool $entered = false): ?TimeEntry
    {
        return DB::transaction(function () use ($user, $workPackageId, $date, $minutes, $description, $jobRoleId, $adding, $entered): ?TimeEntry {
            // Two requests for one user wait for each other.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->ensureOpen($date);

            // The contract the time counts at, whatever happens to the package later (P-4).
            $packages = $this->projects->workPackages([$workPackageId]);
            $contract = $packages === [] ? null : $this->projects->contractOf($workPackageId);
            [$role, $main, $held] = $this->jobOf($user->id, $packages[$workPackageId]['project_id'] ?? '', $jobRoleId, $workPackageId);
            $entry = $this->editable($user->id, $workPackageId, $date, $role, $main, true, $adding ? $contract : false);
            // Time without a job that day is the main one's from now on: a second job stands beside it,
            // also when the main job changes later, so a row never gets two drafts.
            if ($role !== $main && $minutes > 0) {
                TimeEntry::query()->where('user_id', $user->id)->where('work_package_id', $workPackageId)->whereDate('work_date', $date)
                    ->whereNull('job_role_id')->whereNull('corrects_id')->where('status', '!=', 'approved')->lockForUpdate()->get()
                    ->each(fn (TimeEntry $e) => $e->update(['job_role_id' => $main]));
            }

            if ($minutes === 0) {
                if ($entry !== null) {
                    event(new TimeEntryDropped($entry->id, 'emptied'));
                }
                $entry?->delete();

                return null;
            }
            if (! $this->projects->mayBook($user->id, $workPackageId, $date)) {
                throw ValidationException::withMessages(['work_package_id' => __('timesheets:errors.not_bookable')]);
            }
            // A job the person has, or had when this time was first booked.
            if ($role !== null && ! in_array($role, $held, true) && ($entry?->job_role_id !== $role || $minutes > $entry->duration_minutes)
                && ! ($entered && in_array($role, $this->roles->heldOn($user->id, $packages[$workPackageId]['project_id'], $date), true))) {
                throw ValidationException::withMessages(['job_role_id' => __('timesheets:errors.job_role')]);
            }
            // An approved absence of the whole day (S-0998); less than before is always taken.
            if ($minutes > ($entry->duration_minutes ?? 0) && $this->isAway($user, $date)) {
                throw ValidationException::withMessages(['date' => __('timesheets:errors.absent')]);
            }
            // A part of it is on tasks (S-1842): less than that would leave a task with more time than was worked.
            if (! $adding && $entry !== null && $minutes < $entry->duration_minutes && $minutes < ($tasks = app(TaskTimes::class)->within($entry->id))) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.on_tasks', ['hours' => sprintf('%d:%02d', intdiv($tasks, 60), $tasks % 60)])]);
            }
            $day = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', $date)->when($entry !== null, fn (Builder $q) => $q->whereKeyNot($entry?->id))->sum('duration_minutes');
            // Less than before is always taken, also where the day became shorter (another zone).
            if ((int) $day + $minutes > $this->dayMinutes($user, $date) && $minutes > ($entry->duration_minutes ?? 0)) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.day_full')]);
            }
            $from = $this->settings->get('timesheets.description_from_minutes');
            if (is_int($from) && $from > 0 && $minutes >= $from && trim((string) $description) === '') {
                throw ValidationException::withMessages(['description' => __('timesheets:errors.description_required', ['minutes' => $from])]);
            }

            $package = $packages[$workPackageId];
            $values = [
                'duration_minutes' => $minutes,
                'billable_minutes' => $this->draftBillable($user->id, $workPackageId, $contract, $role, $date, $minutes),
                'job_role_id' => $role,
                'description' => $description === null || trim($description) === '' ? null : trim($description),
                'status' => 'draft',
                'reject_reason' => null,
                'contract_id' => $contract,
            ];
            if ($entry === null) {
                return TimeEntry::query()->create([...$values, 'user_id' => $user->id, 'project_id' => $package['project_id'], 'work_package_id' => $workPackageId, 'work_date' => $date]);
            }
            if ($minutes > $entry->duration_minutes) {
                // A rate set by hand was given for the minutes that were there, never for those that come later (BL-171).
                event(new TimeEntryDropped($entry->id, 'grown', of: ['user' => $user->name, 'date' => $date]));
            }
            $entry->update($values);

            return $entry;
        }, 3);
    }

    /** Set the time of a cell that is on none of its tasks (S-1842): what the tasks have now is added to it. */
    public function bookRest(User $user, string $workPackageId, string $date, int $minutes, ?string $description, ?string $jobRoleId = null): ?TimeEntry
    {
        return DB::transaction(function () use ($user, $workPackageId, $date, $minutes, $description, $jobRoleId): ?TimeEntry {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = $this->draft($user, $workPackageId, $date, $jobRoleId);

            return $this->book($user, $workPackageId, $date, $minutes + ($entry === null ? 0 : app(TaskTimes::class)->within($entry)), $description, $jobRoleId);
        }, 3);
    }

    /** Whether the person is off the whole day by an approved absence (S-0998). */
    public function isAway(User $user, string $date): bool
    {
        return $this->daysOff->between($user->id, $date, $date)[$date]['away'] ?? false;
    }

    /** Add to the draft of a cell, for example what a timer measured or a device kept without a network ($entered). */
    public function addTo(User $user, string $workPackageId, string $date, int $minutes, ?string $description, ?string $jobRoleId = null, bool $entered = false, bool $toRow = false): ?TimeEntry
    {
        return DB::transaction(function () use ($user, $workPackageId, $date, $minutes, $description, $jobRoleId, $entered, $toRow): ?TimeEntry {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // The entry book() changes: added to what is there, not to an entry beside it.
            $package = $this->projects->workPackages([$workPackageId])[$workPackageId] ?? null;
            [$role, $main] = $this->jobOf($user->id, $package['project_id'] ?? '', $jobRoleId, $workPackageId);
            $entry = $this->editable($user->id, $workPackageId, $date, $role, $main, false, $toRow ? false : ($package === null ? null : $this->projects->contractOf($workPackageId)));
            // What the cell says already is not said again; a new text stays whole, so it tells which note belongs to what.
            $said = $description !== null && str_contains("; {$entry?->description}; ", '; '.trim($description).'; ');
            $notes = array_filter([$entry?->description, $said ? null : $description], fn (?string $n): bool => $n !== null && trim($n) !== '');
            $text = implode('; ', $notes);
            // Refused, not cut: the caller keeps what it measured and the person shortens the note.
            if (mb_strlen($text) > self::DESCRIPTION) {
                throw ValidationException::withMessages(['description' => __('timesheets:errors.description_full', ['limit' => self::DESCRIPTION])]);
            }

            return $this->book($user, $workPackageId, $date, ($entry->duration_minutes ?? 0) + $minutes, $notes === [] ? null : $text, $jobRoleId, adding: ! $toRow, entered: $entered);
        }, 3);
    }

    /** The job time on a package counts to now, where none is said. */
    public function usualJob(User $user, string $workPackageId): ?string
    {
        return $this->jobOf($user->id, $this->projects->workPackages([$workPackageId])[$workPackageId]['project_id'] ?? '', null, $workPackageId)[0];
    }

    public function jobs(User $user, string $workPackageId): array
    {
        $project = $this->projects->workPackages([$workPackageId])[$workPackageId]['project_id'] ?? '';
        $jobs = $this->roles->of($user->id, $project);
        if (count($jobs) < 2) {
            return [];
        }
        $first = $this->jobOf($user->id, $project, null, $workPackageId)[0];
        usort($jobs, fn (array $a, array $b): int => ($b['id'] === $first) <=> ($a['id'] === $first));

        return $jobs;
    }

    public function add(User $user, string $workPackageId, string $date, int $minutes, ?string $description, ?string $jobRoleId = null, bool $toRow = false): string
    {
        return $this->addTo($user, $workPackageId, $date, $minutes, $description, $jobRoleId, toRow: $toRow)->id ?? throw new \InvalidArgumentException('Only time that was worked is added.');
    }

    public function draft(User $user, string $workPackageId, string $date, ?string $jobRoleId = null): ?string
    {
        [$role, $main] = $this->jobOf($user->id, $this->projects->workPackages([$workPackageId])[$workPackageId]['project_id'] ?? '', $jobRoleId, $workPackageId);

        return $this->editable($user->id, $workPackageId, $date, $role, $main, true)?->id;
    }

    public function reword(User $user, string $entryId, array $texts, string $text, bool $onlyThere = false): void
    {
        DB::transaction(function () use ($user, $entryId, $texts, $text, $onlyThere): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = TimeEntry::query()->where('user_id', $user->id)->whereNull('corrects_id')->whereIn('status', TimeEntry::EDITABLE)->whereKey($entryId)->lockForUpdate()->firstOrFail();
            $this->ensureOpen($entry->work_date->toDateString());
            $rest = self::without($entry->description, $texts);
            if ($onlyThere && $rest === $entry->description) {
                return;
            }
            $said = str_contains("; {$rest}; ", '; '.trim($text).'; ');
            $new = implode('; ', array_filter([$rest, $said ? null : trim($text)], fn (?string $n): bool => $n !== null && trim($n) !== ''));
            if (mb_strlen($new) > self::DESCRIPTION) {
                throw ValidationException::withMessages(['description' => __('timesheets:errors.description_full', ['limit' => self::DESCRIPTION])]);
            }
            $entry->update(['description' => $new === '' ? null : $new]);
        }, 3);
    }

    /** Takes back time that was added a moment ago; what was changed since stays (S-1847). */
    public function undoAdd(User $user, string $entryId, int $minutes, ?string $text): ?TimeEntry
    {
        return DB::transaction(function () use ($user, $entryId, $minutes, $text): ?TimeEntry {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = TimeEntry::query()->where('user_id', $user->id)->whereNull('corrects_id')->whereIn('status', TimeEntry::EDITABLE)->whereKey($entryId)->lockForUpdate()->first();
            if ($entry === null) {
                throw ValidationException::withMessages(['time' => __('timesheets:errors.not_yours_any_more')]);
            }
            if ($entry->duration_minutes - $minutes < ($tasks = app(TaskTimes::class)->within($entry->id))) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.on_tasks', ['hours' => sprintf('%d:%02d', intdiv($tasks, 60), $tasks % 60)])]);
            }
            $this->take($user, $entry->id, $minutes, $text === null ? [] : [$text]);

            return TimeEntry::query()->find($entry->id);
        }, 3);
    }

    public function take(User $user, string $entryId, int $minutes, array $texts = []): void
    {
        DB::transaction(function () use ($user, $entryId, $minutes, $texts): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $entry = TimeEntry::query()->where('user_id', $user->id)->whereNull('corrects_id')->whereKey($entryId)->lockForUpdate()->first();
            if ($entry !== null && ! in_array($entry->status, TimeEntry::EDITABLE, true)) {
                throw ValidationException::withMessages(['time' => __('timesheets:errors.not_yours_any_more')]);
            }
            // Gone already, for example merged into another entry: the person sets it right in the timesheet.
            if ($entry !== null) {
                $this->ensureOpen($entry->work_date->toDateString());
                // A week from before its tasks were shown can have less than they have: the other tasks keep theirs (S-1842).
                $left = min($entry->duration_minutes, max(0, $entry->duration_minutes - $minutes, app(TaskTimes::class)->within($entry->id) - $minutes));
                if ($left === 0) {
                    event(new TimeEntryDropped($entry->id, 'emptied'));
                    $entry->delete();
                } else {
                    $entry->update(['duration_minutes' => $left, 'billable_minutes' => $this->draftBillable($user->id, $entry->work_package_id, $entry->contract_id, $entry->job_role_id, $entry->work_date->toDateString(), $left), 'description' => self::without($entry->description, $texts)]);
                }
            }
        }, 3);
    }

    /**
     * The texts of a cell without the first of these that stands there word for word; what the person wrote over stays.
     *
     * @param  list<string>  $texts
     */
    private static function without(?string $description, array $texts): ?string
    {
        $all = "; {$description}; ";
        foreach ($texts as $text) {
            $at = strpos($all, "; {$text}; ");
            if ($at !== false) {
                $left = trim(substr_replace($all, '; ', $at, strlen("; {$text}; ")), '; ');

                return $left === '' ? null : $left;
            }
        }

        return $description;
    }

    /** Submit the drafts and rejected entries of the week that holds the date. */
    public function submitWeek(User $user, string $date): int
    {
        return $this->submitBetween($user, ...self::week($date));
    }

    /**
     * Submit the drafts and rejected entries of these days together: all of them or none (S-1825). The rules of
     * the company hear of it once, with the hours of the whole period.
     */
    public function submitBetween(User $user, string $from, string $to): int
    {
        /** @var array<string, int> $minutes for each project */
        $minutes = [];
        /** @var list<string> $now the projects handed in with this call */
        $now = [];
        /** @var list<string> $ids */
        $ids = [];
        $count = DB::transaction(function () use ($user, $from, $to, &$minutes, &$now, &$ids): int {
            $entries = TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->whereIn('status', TimeEntry::EDITABLE)->orderBy('work_date')->orderBy('id')->lockForUpdate()->get();
            $this->ensureDescribed($entries, $user);
            foreach ($entries as $entry) {
                $this->ensureOpen($entry->work_date->toDateString());
                $entry->update(['status' => 'submitted', 'submitted_at' => now(), 'reject_reason' => null]);
            }
            $minutes = [];
            // A week can be handed in in parts: what counts is all of it that stands, not the last part.
            foreach (TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->whereNotIn('status', TimeEntry::EDITABLE)->get() as $entry) {
                $minutes[$entry->project_id] = ($minutes[$entry->project_id] ?? 0) + $entry->duration_minutes;
            }
            $now = array_values($entries->map(fn (TimeEntry $e): string => $e->project_id)->unique()->all());
            $ids = array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all());

            return $entries->count();
        }, 3);
        if ($count > 0) {
            $format = app(Formats::class)->for(null);
            $hours = fn (int $all): string => sprintf('%d:%02d', intdiv($all, 60), $all % 60);
            $all = array_sum($minutes);
            // The rules of a project are told its own hours only.
            event(new Happened('timesheets.submitted', null, null, $user->id, [], ['week.from' => $format->day($from), 'week.to' => $format->day($to), 'week.hours' => $hours($all)],
                ['hours' => $all, 'project' => $now], array_map(fn (int $m): array => ['data' => ['hours' => $m], 'values' => ['week.hours' => $hours($m)]], array_intersect_key($minutes, array_flip($now)))));
            // Nobody else could decide (S-1822); without the right to approve it waits as always.
            if ($this->own->on($user)) {
                $this->approve($user, $ids);
            }
        }

        return $count;
    }

    /**
     * Time from before the company asked for a text, or before a day grew: said with its days, before anything is handed in.
     *
     * @param  Collection<int, TimeEntry>  $entries
     */
    private function ensureDescribed(Collection $entries, User $user): void
    {
        $from = $this->settings->get('timesheets.description_from_minutes');
        if (! is_int($from) || $from <= 0) {
            return;
        }
        $format = app(Formats::class)->for($user);
        $days = $entries->filter(fn (TimeEntry $e): bool => $e->duration_minutes >= $from && trim((string) $e->description) === '')->map(fn (TimeEntry $e): string => $format->day($e->work_date->toDateString()))->unique();
        if ($days->isNotEmpty()) {
            throw ValidationException::withMessages(['description' => __('timesheets:errors.description_missing', ['minutes' => $from, 'days' => $days->implode(', ')])]);
        }
    }

    /** Whether the user approves time, also only as the deputy of somebody who is away (S-1844). */
    public function decides(User $user): bool
    {
        return $this->behalf->decides($user, self::APPROVE);
    }

    /** @return Builder<TimeEntry> submitted entries the user may decide on, with those of who is away and whose deputy they are (S-1844) */
    public function pendingFor(User $approver): Builder
    {
        return $this->behalf->query($approver, self::APPROVE, TimeEntry::query()->where('status', 'submitted'), $this->decidableBy(...));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, User> for whom a deputy decides on each entry; own decisions are left out
     */
    public function decidesFor(User $approver, array $ids): array
    {
        return $this->behalf->of($approver, self::APPROVE, $ids, $this->decidableBy(...));
    }

    /** @return Builder<TimeEntry> submitted entries the user may decide on by the own right: of others, and the own ones in a company of one person (S-1822) */
    private function decidableBy(User $approver): Builder
    {
        $query = TimeEntry::query()->where('status', 'submitted')->when(! $this->own->on($approver), fn (Builder $q) => $q->where('user_id', '!=', $approver->id));
        if ($this->permissions->allows($approver, 'timesheets.approve')) {
            return $query;
        }
        $ids = TimeEntry::query()->where('status', 'submitted')->distinct()->get(['project_id'])->map(fn (TimeEntry $e): string => $e->project_id)
            ->filter(fn (string $id): bool => $this->permissions->allows($approver, 'timesheets.approve', $id));

        return $query->whereIn('project_id', $ids->values());
    }

    /**
     * @param  list<string>  $ids
     * @param  CarbonInterface|null  $seen  when the list was read; what was handed in again since is left out
     */
    public function approve(User $approver, array $ids, ?CarbonInterface $seen = null): int
    {
        // Whose entries, read before the transaction: its first read is then the lock, and what it reads after
        // waiting is current, also a work role deleted meanwhile (S-1746). An entry never changes its person.
        $owners = TimeEntry::query()->whereIn('id', $ids)->pluck('user_id')->unique()->all();

        return DB::transaction(function () use ($approver, $ids, $owners, $seen): int {
            // People first, entries then, as in a booking: the cells of a person are decided one after the other.
            User::query()->whereIn('id', $owners)->orderBy('id')->lockForUpdate()->get(['id', 'tenant_id']);
            $entries = $this->pendingFor($approver)->whereIn('id', $ids)->when($seen !== null, fn (Builder $q) => $q->where('submitted_at', '<=', $seen))->lockForUpdate()->get();
            $for = $this->decidesFor($approver, array_values($entries->map(fn (TimeEntry $e): string => $e->id)->all()));
            $told = [];
            foreach ($entries as $entry) {
                $this->ensureOpen($entry->work_date->toDateString());
                $told[] = [$entry->user_id, $entry->project_id, $entry->work_date->toDateString(), $entry->duration_minutes];
                // Time booked before the person had jobs in the project takes the main one, as the week shows it (BL-113).
                $entry->job_role_id ??= $this->jobOf($entry->user_id, $entry->project_id, null)[1];
                // The rule of the cell is frozen by its first approval; the minimum counts once per cell (BL-032).
                $rule = $this->cellRule($entry);
                [$minutes, $billed] = $this->cellSums($entry);
                $entry->update([
                    'status' => 'approved', 'approved_by' => $approver->id, 'approved_for' => $for[$entry->id]->id ?? null, 'approved_at' => now(),
                    'billable_minutes' => $rule['billable'] ? max(0, Rounding::billable($minutes + $entry->duration_minutes, $rule['rounding'], $rule['minimum']) - $billed) : 0,
                    'billable' => $rule['billable'], 'rounding_minutes' => $rule['rounding'], 'minimum_minutes' => $rule['minimum'],
                ]);
                $this->audit->record('timesheets.entry.approved', $entry, [...($entry->job_role_id === null ? [] : ['job_role_id' => $entry->job_role_id]), 'minutes' => $entry->duration_minutes, 'billable_minutes' => $entry->billable_minutes, 'billable' => $rule['billable'], 'rounding_minutes' => $rule['rounding'], 'minimum_minutes' => $rule['minimum'], ...($entry->user_id === $approver->id ? ['approved_without_second_person' => true] : []), ...(isset($for[$entry->id]) ? ['stands_in_for' => $for[$entry->id]->id] : [])], $approver);
                $this->announce($entry);
            }
            $entries->groupBy(fn (TimeEntry $e): string => $e->contract_id ?? '')->each(fn (Collection $of, string $contract) => $this->watchBudget($contract, array_values($of->map(fn (TimeEntry $e): string => $e->work_date->toDateString())->unique()->all())));
            $this->tellRules('approved', $approver, $told);

            return $entries->count();
        }, 3);
    }

    /** @param list<string> $ids */
    public function reject(User $approver, array $ids, string $reason): int
    {
        $shortened = [];
        $entries = DB::transaction(function () use ($approver, $ids, $reason, &$shortened): array {
            $shortened = $told = [];
            // People first, entries then, in the order a booking takes them.
            User::query()->whereIn('id', TimeEntry::query()->whereIn('id', $ids)->select('user_id'))->orderBy('id')->lockForUpdate()->get(['id', 'tenant_id']);
            // The newest first: of two of one cell sent back together the first stays, with the day it was entered.
            $entries = $this->pendingFor($approver)->whereIn('id', $ids)->orderByDesc('id')->lockForUpdate()->get()->all();
            $for = $this->decidesFor($approver, array_values(array_map(fn (TimeEntry $e): string => $e->id, $entries)));
            foreach ($entries as $entry) {
                $this->ensureOpen($entry->work_date->toDateString());
                $cut = 0;
                $told[] = [$entry->user_id, $entry->project_id, $entry->work_date->toDateString(), $entry->duration_minutes];
                $entry->update([...$this->mergeCell($entry, $cut), 'status' => 'rejected', 'reject_reason' => $reason]);
                $this->audit->record('timesheets.entry.rejected', $entry, [...($cut > 0 ? ['description_cut' => $cut] : []), ...(isset($for[$entry->id]) ? ['stands_in_for' => $for[$entry->id]->id] : [])], $approver);
                if ($cut > 0) {
                    $shortened[$entry->user_id] ??= $entry->work_date->toDateString();
                }
            }
            $this->tellRules('rejected', $approver, $told);

            return $entries;
        }, 3);

        // One notice per person, not one per entry.
        foreach (array_unique(array_map(fn (TimeEntry $e): string => $e->user_id, $entries)) as $userId) {
            $first = array_find($entries, fn (TimeEntry $e): bool => $e->user_id === $userId);
            User::query()->findOrFail($userId)->notify(new TimeRejected($reason, $shortened[$userId] ?? $first?->work_date->toDateString() ?? '', isset($shortened[$userId]) ? self::DESCRIPTION : null));
        }

        return count($entries);
    }

    /**
     * One event for each person whose time was decided on, with all of it (S-1887).
     *
     * @param  list<array{string, string, string, int}>  $told  person, project, day and minutes of each entry
     */
    private function tellRules(string $what, User $actor, array $told): void
    {
        $format = app(Formats::class)->for(null);
        $hours = fn (int $all): string => sprintf('%d:%02d', intdiv($all, 60), $all % 60);
        foreach (array_unique(array_column($told, 0)) as $userId) {
            $of = array_values(array_filter($told, fn (array $t): bool => $t[0] === $userId));
            $minutes = [];
            foreach ($of as [, $project, , $some]) {
                $minutes[$project] = ($minutes[$project] ?? 0) + $some;
            }
            $all = array_sum($minutes);
            $days = array_column($of, 2) ?: [''];
            // The rules of a project are told its own hours only.
            event(new Happened("timesheets.{$what}", null, null, $actor->id, [], ['week.person' => User::query()->find($userId)->name ?? '', 'week.from' => $format->day(min($days)), 'week.to' => $format->day(max($days)), 'week.hours' => $hours($all)],
                ['hours' => $all, 'project' => array_keys($minutes)], array_map(fn (int $m): array => ['data' => ['hours' => $m], 'values' => ['week.hours' => $hours($m)]], $minutes)));
        }
    }

    /** A job given can bring two drafts into one row; a row has one entry to change (BL-113). */
    public function joinRows(string $userId, string $projectId): void
    {
        DB::transaction(function () use ($userId, $projectId): void {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $entries = TimeEntry::query()->where('user_id', $userId)->where('project_id', $projectId)
                ->whereIn('status', TimeEntry::EDITABLE)->whereNull('corrects_id')->orderBy('id')->lockForUpdate()->get();
            foreach ($entries as $entry) {
                // Joined into an earlier one already, or in a closed month: left alone.
                if (TimeEntry::query()->whereKey($entry->id)->doesntExist() || TimePeriod::lockedForWrite($entry->work_date->toDateString())) {
                    continue;
                }
                $cut = 0;
                $values = $this->mergeCell($entry, $cut, keepWhole: true);
                if ($values !== []) {
                    $entry->update($values);
                }
            }
            // Approved before the person had a job: it counts for this one from now on, also in the hours planned for it (S-1841).
            TimeEntry::query()->where('user_id', $userId)->where('project_id', $projectId)->where('status', 'approved')->whereNull('job_role_id')->whereNotNull('contract_id')->get(['id', 'tenant_id', 'contract_id', 'work_date'])
                ->groupBy(fn (TimeEntry $e): string => $e->contract_id ?? '')->each(fn (Collection $of, string $contract) => $this->watchBudget($contract, array_values($of->map(fn (TimeEntry $e): string => $e->work_date->toDateString())->unique()->all())));
        }, 3);
    }

    /**
     * Time booked on the cell since the entry was submitted joins it, so a cell
     * never holds two entries its owner may change. Only time booked on the
     * same contract joins: time of another contract stays where it was booked
     * (P-4, FIN-14 of 0.11).
     *
     * @param  int  $cut  characters of the joined description that did not fit the cell
     * @return array{duration_minutes?: int, billable_minutes?: int, description?: string|null}
     */
    private function mergeCell(TimeEntry $entry, int &$cut, bool $keepWhole = false): array
    {
        // Bookings of this person wait.
        $owner = User::query()->whereKey($entry->user_id)->lockForUpdate()->firstOrFail();
        // As the week shows it: time without a job stands with the main job.
        [$query, $job] = $this->ofJob($entry, $this->jobOf($entry->user_id, $this->projectOf($entry), null)[1]);
        $others = self::onContract($query->whereDate('work_date', $entry->work_date->toDateString()), $entry->contract_id)
            ->whereIn('status', TimeEntry::EDITABLE)->whereNull('corrects_id')->whereKeyNot($entry->id)->orderBy('id')->lockForUpdate()->get();
        // Nobody is told about a join by a job given, so it happens only where no text would be cut.
        $texts = array_unique(array_filter(Lists::strings([$entry->description, ...$others->pluck('description')->all()]), fn (string $n): bool => trim($n) !== ''));
        if ($others->isEmpty() || ($keepWhole && mb_strlen(implode('; ', $texts)) > self::DESCRIPTION)) {
            return [];
        }
        $minutes = $entry->duration_minutes;
        $notes = [$entry->description];
        $of = ['user' => $owner->name, 'date' => $entry->work_date->toDateString()];
        // What other modules keep for single entries is not carried onto the joined minutes.
        event(new TimeEntryDropped($entry->id, 'joined', of: $of));
        foreach ($others as $other) {
            $minutes += $other->duration_minutes;
            $notes[] = $other->description;
            event(new TimeEntryDropped($other->id, 'merged', $entry->id, $of));
            $other->delete();
        }
        $notes = array_unique(array_filter($notes, fn (?string $n): bool => $n !== null && trim($n) !== ''));
        $cut = max(0, mb_strlen(implode('; ', $notes)) - self::DESCRIPTION);

        return [
            'job_role_id' => $job,
            'duration_minutes' => $minutes,
            'billable_minutes' => $this->draftBillable($entry->user_id, $entry->work_package_id, $entry->contract_id, $job, $entry->work_date->toDateString(), $minutes),
            // Both texts stay whole up to what a cell takes, so the owner can still change it.
            'description' => $notes === [] ? null : mb_substr(implode('; ', $notes), 0, self::DESCRIPTION),
        ];
    }

    /** Book the difference to the right value; the approved entry itself stays. */
    public function correct(User $actor, TimeEntry $original, int $minutes, string $reason): TimeEntry
    {
        return DB::transaction(function () use ($actor, $original, $minutes, $reason): TimeEntry {
            // Like a booking: two changes of one user's day wait for each other.
            $owner = User::query()->whereKey($original->user_id)->lockForUpdate()->firstOrFail();
            $entry = TimeEntry::query()->whereKey($original->id)->lockForUpdate()->firstOrFail();
            abort_if($entry->user_id === $actor->id && ! $this->own->on($actor), 403);
            if ($entry->status !== 'approved' || $entry->corrects_id !== null) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.not_correctable')]);
            }
            $this->ensureOpen($entry->work_date->toDateString());

            $current = $entry->duration_minutes;
            foreach (TimeEntry::query()->where('corrects_id', $entry->id)->get() as $correction) {
                $current += $correction->duration_minutes;
            }
            if ($minutes === $current) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.no_difference')]);
            }
            $day = TimeEntry::query()->where('user_id', $entry->user_id)->whereDate('work_date', $entry->work_date->toDateString())->sum('duration_minutes');
            if ((int) $day + $minutes - $current > $this->dayMinutes($owner, $entry->work_date->toDateString()) && $minutes > $current) {
                throw ValidationException::withMessages(['minutes' => __('timesheets:errors.day_full')]);
            }

            // Billable by the rule of the cell as it was approved, the minimum once for the whole cell (BL-032).
            $rule = $this->cellRule($entry);
            [$cellMinutes, $cellBilled] = $this->cellSums($entry);
            $correction = TimeEntry::query()->create([
                'user_id' => $entry->user_id, 'project_id' => $entry->project_id, 'work_package_id' => $entry->work_package_id, 'work_date' => $entry->work_date->toDateString(),
                // At the contract of the entry it corrects (P-4), and in its job.
                'contract_id' => $entry->contract_id,
                'job_role_id' => $entry->job_role_id,
                'duration_minutes' => $minutes - $current,
                'billable_minutes' => ($rule['billable'] ? Rounding::billable($cellMinutes - $current + $minutes, $rule['rounding'], $rule['minimum']) : 0) - $cellBilled,
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'corrects_id' => $entry->id, 'correction_reason' => $reason,
                'billable' => $rule['billable'], 'rounding_minutes' => $rule['rounding'], 'minimum_minutes' => $rule['minimum'],
            ]);
            $this->audit->record('timesheets.entry.corrected', $correction, ['entry' => $entry->id, 'minutes' => $correction->duration_minutes, ...($entry->user_id === $actor->id ? ['approved_without_second_person' => true] : [])], $actor);

            $this->announce($correction);
            $this->watchBudget($correction->contract_id ?? '', [$correction->work_date->toDateString()]);

            return $correction;
        }, 3);
    }

    public function setLocked(User $actor, string $month, bool $locked, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $month, $locked, $reason): void {
            // The row is taken for writing: bookings and approvals that saw the month open end first (BL-032).
            TimePeriod::query()->createOrFirst(['month' => $month], ['locked' => $locked]);
            $period = TimePeriod::query()->where('month', $month)->lockForUpdate()->firstOrFail();
            $period->update(['locked' => $locked]);
            $this->audit->record($locked ? 'timesheets.period.locked' : 'timesheets.period.reopened', $period, ['month' => $month, ...($reason === null ? [] : ['reason' => $reason])], $actor);
        }, 3);
    }

    /** @return array{0: string, 1: string} first and last day of the week */
    public static function week(string $date): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') ?? CarbonImmutable::now('UTC');
        $first = Week::first($day);

        return [$first->toDateString(), $first->addDays(6)->toDateString()];
    }

    /** Minutes of the local day of the person: 1440, or 1380 and 1500 on the days the clocks change. */
    private function dayMinutes(User $user, string $date): int
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, $user->timezone ?? $this->tenant->current()->timezone);

        return $start === null ? 1440 : intdiv($start->addDay()->getTimestamp() - $start->getTimestamp(), 60);
    }

    /** What the approval of a draft will bill: by the rule of the cell, the minimum once per cell (BL-032). */
    private function draftBillable(string $userId, string $workPackageId, ?string $contractId, ?string $jobRoleId, string $date, int $minutes): int
    {
        $probe = (new TimeEntry)->forceFill(['user_id' => $userId, 'work_package_id' => $workPackageId, 'contract_id' => $contractId, 'job_role_id' => $jobRoleId, 'work_date' => $date]);
        $rule = $this->cellRule($probe);
        [$cellMinutes, $cellBilled] = $this->cellSums($probe);

        return $rule['billable'] ? max(0, Rounding::billable($cellMinutes + $minutes, $rule['rounding'], $rule['minimum']) - $cellBilled) : 0;
    }

    /**
     * Put what an approval bills now on entries that wait for it: a rule may have changed since they were booked
     * (S-1836). Nothing is stored.
     *
     * @param  Collection<int, TimeEntry>  $entries
     */
    public function foresee(Collection $entries): void
    {
        if ($entries->isEmpty()) {
            return;
        }
        $cell = fn (TimeEntry $e): string => "{$e->user_id}:{$e->work_package_id}:{$e->work_date->toDateString()}";
        $cells = $entries->values()->map($cell);
        $days = $cells->map(fn (string $of): string => substr($of, -10));
        $begun = TimeEntry::query()->where('status', 'approved')->whereIn('user_id', $entries->pluck('user_id')->unique())
            // With a function around the package and none around the day, so the index of a person and their days is used.
            ->whereIn(DB::raw("coalesce(work_package_id, '')"), $entries->pluck('work_package_id')->unique())
            ->where('work_date', '>=', $days->min())->where('work_date', '<', CarbonImmutable::parse((string) $days->max(), 'UTC')->addDay()->toDateString())->get(['id', 'tenant_id', 'user_id', 'work_package_id', 'work_date'])->mapWithKeys(fn (TimeEntry $e): array => [$cell($e) => true]);
        $packages = $this->projects->workPackages(Lists::strings($entries->pluck('work_package_id')->unique()));
        $rules = $this->projects->roundings(array_values($entries->map(fn (TimeEntry $e): array => ['project' => $e->project_id, 'contract' => $e->contract_id])->all()));
        $seen = [];
        foreach ($entries->values() as $i => $e) {
            // Two entries can wait in one cell: its minimum counts once, as in the approval.
            $key = "{$cells[$i]}:{$e->contract_id}:{$e->job_role_id}";
            // Approved in part already: the frozen rule and what is billed of it.
            $seen[$key] ??= isset($begun[$cells[$i]]) ? [$this->cellRule($e), ...$this->cellSums($e)] : [['billable' => $packages[$e->work_package_id]['billable'], ...$rules[$i]], 0, 0];
            [$rule, $minutes, $billed] = $seen[$key];
            $e->billable_minutes = $rule['billable'] ? max(0, Rounding::billable($minutes + $e->duration_minutes, $rule['rounding'], $rule['minimum']) - $billed) : 0;
            $seen[$key] = [$rule, $minutes + $e->duration_minutes, $billed + $e->billable_minutes];
        }
    }

    /**
     * The rule of the cell of an entry: as frozen by the first approval of the cell,
     * else the rule of today. Cells approved before the rule was frozen keep their
     * billable flag as approved and take the rounding of today, without a contract none.
     *
     * @return array{billable: bool, rounding: int, minimum: int}
     */
    private function cellRule(TimeEntry $entry): array
    {
        $approved = $this->cell($entry)->orderBy('approved_at')->orderBy('id')->get();
        $first = $approved->first(fn (TimeEntry $e): bool => $e->billable !== null);
        if ($first !== null) {
            return ['billable' => (bool) $first->billable, 'rounding' => (int) $first->rounding_minutes, 'minimum' => (int) $first->minimum_minutes];
        }
        $package = $this->projects->workPackages([$entry->work_package_id])[$entry->work_package_id];
        // The terms of the contract the time was booked on (P-4, FIN-12 of 0.11), else of the client or the company (S-1836).
        // Time without a contract was never rounded before there was a rule for the company, so what is approved of it stays.
        $rule = $approved->isNotEmpty() && $entry->contract_id === null ? ['rounding' => 1, 'minimum' => 0] : $this->projects->roundings([['project' => $package['project_id'], 'contract' => $entry->contract_id]])[0];
        $billable = $approved->isNotEmpty() ? $approved->contains(fn (TimeEntry $e): bool => $e->billable_minutes !== 0) : $package['billable'];

        return ['billable' => $billable, 'rounding' => $rule['rounding'], 'minimum' => $rule['minimum']];
    }

    /** @return array{0: int, 1: int} approved minutes and billable minutes of the cell of the entry */
    private function cellSums(TimeEntry $entry): array
    {
        $approved = $this->cell($entry)->get(['id', 'tenant_id', 'duration_minutes', 'billable_minutes']);

        return [
            $approved->reduce(fn (int $sum, TimeEntry $e): int => $sum + $e->duration_minutes, 0),
            $approved->reduce(fn (int $sum, TimeEntry $e): int => $sum + $e->billable_minutes, 0),
        ];
    }

    /**
     * Approved entries and corrections of the cell of the entry: one person, one work package,
     * one job, one day and the contract the time was booked on, so the rounding and the minimum of a
     * contract apply to its own time only (BL-032, FIN-13 of 0.11).
     *
     * @return Builder<TimeEntry>
     */
    private function cell(TimeEntry $entry): Builder
    {
        // Approved time without a job stays with the first job ever given, so its cell never changes.
        $first = $this->roles->first($entry->user_id, $this->projectOf($entry));

        return self::onContract($this->ofJob($entry, $first)[0]->whereDate('work_date', $entry->work_date->toDateString())->where('status', 'approved'), $entry->contract_id);
    }

    /**
     * Time of the person on the work package in the job of the entry. Time without a job belongs
     * to the job $owner, so the two are one.
     *
     * @return array{0: Builder<TimeEntry>, 1: string|null} the query and that job
     */
    private function ofJob(TimeEntry $entry, ?string $owner): array
    {
        $job = $entry->job_role_id ?? $owner;
        $query = TimeEntry::query()->where('user_id', $entry->user_id)->where('work_package_id', $entry->work_package_id)
            ->where(fn (Builder $q) => $q->where('job_role_id', $job)->when($job === $owner, fn (Builder $q) => $q->orWhereNull('job_role_id')));

        return [$query, $job];
    }

    private function projectOf(TimeEntry $entry): string
    {
        return $this->projects->workPackages([$entry->work_package_id])[$entry->work_package_id]['project_id'] ?? '';
    }

    /**
     * The job a booking is for: the one said, else the first job of the person that the work package is assigned to
     * (S-1710), else the main job of the person in the project.
     *
     * @return array{0: string|null, 1: string|null, 2: list<string>} the job, the main job and all the person has there
     */
    private function jobOf(string $userId, string $projectId, ?string $said, ?string $workPackageId = null): array
    {
        $held = array_column($this->roles->of($userId, $projectId), 'id');
        $ofPackage = $said === null && $workPackageId !== null && count($held) > 1 ? array_values(array_intersect($held, $this->projects->packageRoles($workPackageId)))[0] ?? null : null;

        return [$said ?? $ofPackage ?? $held[0] ?? null, $held[0] ?? null, $held];
    }

    /**
     * The entry of a cell its owner may change: the one booked first, which is the one the row shows,
     * also where a returned entry and a draft on another contract share it (BL-114). Booked again, it
     * moves to the contract the work package has now. Time added by itself (timer, capture, recurring)
     * goes to the entry on that contract first. Time booked without a job counts to the main job.
     *
     * @param  string|false|null  $addingOn  the contract of now when time is added; false when the row is set
     */
    private function editable(string $userId, string $workPackageId, string $date, ?string $role, ?string $main, bool $lock, string|false|null $addingOn = false): ?TimeEntry
    {
        // Time without a job shares the row of the main one.
        $query = fn (): Builder => TimeEntry::query()->where('user_id', $userId)->where('work_package_id', $workPackageId)->whereDate('work_date', $date)
            ->where(fn (Builder $q) => $q->where('job_role_id', $role)->when($role === $main, fn (Builder $q) => $q->orWhereNull('job_role_id')))
            ->whereIn('status', TimeEntry::EDITABLE)->whereNull('corrects_id')->when($lock, fn (Builder $q) => $q->lockForUpdate());

        return ($addingOn === false ? null : self::onContract($query(), $addingOn)->orderBy('id')->first()) ?? $query()->orderBy('id')->first();
    }

    /**
     * @param  Builder<TimeEntry>  $query
     * @return Builder<TimeEntry>
     */
    private static function onContract(Builder $query, ?string $contractId): Builder
    {
        return $contractId === null ? $query->whereNull('contract_id') : $query->where('contract_id', $contractId);
    }

    private function announce(TimeEntry $entry): void
    {
        event(new TimeApproved($entry->id, $entry->user_id, $entry->work_package_id, $entry->project_id, $entry->work_date->toDateString(), $entry->billable_minutes, $entry->duration_minutes, $entry->corrects_id, $entry->contract_id, $entry->job_role_id));
    }

    /**
     * The budget of the contract the time was booked on, counting only time booked on it (P-4).
     *
     * @param  list<string>  $days
     */
    private function watchBudget(string $contract, array $days): void
    {
        if ($contract === '') {
            return;
        }
        // Read with a lock, so a parallel approval is counted.
        $this->budgets->approved($contract, fn (): int => TimeEntry::query()->where('status', 'approved')->where('contract_id', $contract)->lockForUpdate()->get(['id', 'tenant_id', 'duration_minutes'])->sum(fn (TimeEntry $e): int => $e->duration_minutes), $days);
    }

    private function ensureOpen(string $date): void
    {
        if (TimePeriod::lockedForWrite($date)) {
            throw ValidationException::withMessages(['date' => __('timesheets:errors.locked', ['month' => substr($date, 0, 7)])]);
        }
    }
}
