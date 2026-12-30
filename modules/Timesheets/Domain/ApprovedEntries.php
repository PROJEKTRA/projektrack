<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\SubmittedTime;
use Modules\Timesheets\Contracts\TimeEntryState;

/** @phpstan-import-type ApprovedRow from ApprovedTime */
final class ApprovedEntries implements ApprovedTime, SubmittedTime, TimeEntryState
{
    /**
     * Earlier than any work date. As a lower bound it keeps the index on project
     * and date in use: without statistics SQLite takes the index on the status,
     * which almost every entry shares (performance budget).
     */
    public const string FIRST_DAY = '1000-01-01';

    public function state(string $entryId): ?string
    {
        $owner = TimeEntry::query()->whereKey($entryId)->value('user_id');
        if (! is_string($owner)) {
            return null;
        }
        // People first, entries then, as an approval takes them (BL-038, no race with an approval).
        User::query()->whereKey($owner)->lockForUpdate()->first(['id', 'tenant_id']);
        $status = TimeEntry::query()->whereKey($entryId)->lockForUpdate()->value('status');

        return is_string($status) ? $status : null;
    }

    public function between(string $projectId, string $from, string $to): array
    {
        return $this->rows(TimeEntry::query()->where('project_id', $projectId), $from, $to);
    }

    public function ofProjects(array $projectIds, string $from, string $to): array
    {
        return $this->rows(TimeEntry::query()->whereIn('project_id', $projectIds), $from, $to);
    }

    public function ofPerson(string $userId, string $from, string $to): array
    {
        return $this->rows(TimeEntry::query()->where('user_id', $userId), $from, $to);
    }

    /**
     * @param  EloquentBuilder<TimeEntry>  $query
     * @return list<ApprovedRow>
     */
    private function rows(EloquentBuilder $query, string $from, string $to): array
    {
        $entries = $query->where('status', 'approved')
            ->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->orderBy('work_date')->orderBy('id')->get();
        $users = User::query()->whereIn('id', $entries->pluck('user_id')->unique()->values())->get()->keyBy('id');

        return array_values($entries->map(fn (TimeEntry $e): array => [
            'id' => $e->id, 'date' => $e->work_date->toDateString(), 'user_id' => $e->user_id, 'user' => $users->get($e->user_id)->name ?? '',
            'work_package_id' => $e->work_package_id, 'contract_id' => $e->contract_id, 'job_role_id' => $e->job_role_id, 'project_id' => $e->project_id, 'minutes' => $e->duration_minutes, 'billable_minutes' => $e->billable_minutes,
            'description' => $e->description ?? $e->correction_reason, 'correction' => $e->corrects_id !== null, 'corrects' => $e->corrects_id,
        ])->all());
    }

    public function billableOf(string $userId): array
    {
        return TimeEntry::query()->where('user_id', $userId)->where('status', 'approved')->where('billable_minutes', '!=', 0)->get(['id', 'tenant_id', 'corrects_id', 'billable_minutes'])
            ->mapWithKeys(fn (TimeEntry $e): array => [$e->id => ['of' => $e->corrects_id ?? $e->id, 'minutes' => $e->billable_minutes]])->all();
    }

    public function sums(string $from, string $to): array
    {
        $result = [];
        // Plain comparisons, so the index on the date is used; no models for thousands of rows.
        $rows = TimeEntry::query()->where('status', 'approved')
            ->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())
            ->toBase()->get(['id', 'project_id', 'duration_minutes', 'billable_minutes']);
        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->project_id) && is_numeric($row->duration_minutes) && is_numeric($row->billable_minutes)) {
                $result[$row->project_id][] = ['id' => $row->id, 'minutes' => (int) $row->duration_minutes, 'billable_minutes' => (int) $row->billable_minutes];
            }
        }

        return $result;
    }

    public function first(string $from, string $to, int $limit): array
    {
        $result = [];
        // The limit is taken by the database; plain comparisons keep the index on the date in use.
        $rows = TimeEntry::query()->where('status', 'approved')
            ->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())
            // No models for the rows: building 500 of them took most of the time of the margin page.
            ->orderBy('work_date')->orderBy('id')->limit(max(0, $limit))->toBase()->get(['id', 'user_id', 'project_id', 'work_date', 'duration_minutes']);
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        foreach ($rows as $e) {
            if (is_string($e->id) && is_string($e->user_id) && is_string($e->project_id) && is_string($e->work_date) && is_numeric($e->duration_minutes)) {
                $name = $users->get($e->user_id);
                // The day only, whatever the database adds to a date column.
                $result[] = ['id' => $e->id, 'date' => substr($e->work_date, 0, 10), 'user' => is_string($name) ? $name : '', 'project_id' => $e->project_id, 'minutes' => (int) $e->duration_minutes];
            }
        }

        return $result;
    }

    public function open(string $from, string $to, int $limit): array
    {
        $result = [];
        $rows = TimeEntry::query()->where('status', '!=', 'approved')
            ->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())
            ->orderBy('work_date')->orderBy('id')->limit(max(0, $limit))->toBase()->get(['id', 'user_id', 'project_id', 'work_date', 'duration_minutes', 'status']);
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        foreach ($rows as $e) {
            if (is_string($e->id) && is_string($e->user_id) && is_string($e->project_id) && is_string($e->work_date) && is_numeric($e->duration_minutes) && is_string($e->status)) {
                $name = $users->get($e->user_id);
                $result[] = ['id' => $e->id, 'date' => substr($e->work_date, 0, 10), 'user' => is_string($name) ? $name : '', 'project_id' => $e->project_id, 'minutes' => (int) $e->duration_minutes, 'status' => $e->status];
            }
        }

        return $result;
    }

    public function openCount(string $projectId, string $from, string $to): int
    {
        return TimeEntry::query()->where('project_id', $projectId)->where('status', '!=', 'approved')->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->count();
    }

    public function openOfPerson(string $userId, array $projectIds, string $from, string $to): int
    {
        return TimeEntry::query()->where('user_id', $userId)->whereIn('project_id', $projectIds)->where('status', '!=', 'approved')->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->count();
    }

    public function worked(string $projectId, string $userId): bool
    {
        return TimeEntry::query()->where('project_id', $projectId)->where('user_id', $userId)->where('status', 'approved')->exists();
    }

    /**
     * Only days of work in the period, or all; plain comparisons keep the index on project and date in use.
     *
     * @param  EloquentBuilder<TimeEntry>  $query
     * @return EloquentBuilder<TimeEntry>
     */
    public static function within(EloquentBuilder $query, ?string $from, ?string $to): EloquentBuilder
    {
        return $query->where('work_date', '>=', $from ?? self::FIRST_DAY)
            ->when($to !== null, fn (EloquentBuilder $q) => $q->where('work_date', '<', CarbonImmutable::parse($to ?? '', 'UTC')->addDay()->toDateString()));
    }

    /** @param  string|list<string>  $projectIds */
    public function approvedQuery(string|array $projectIds, ?string $from = null, ?string $to = null): Builder
    {
        // The tenant scope comes with the query; no models, the database sums.
        return self::within(TimeEntry::query()->whereIn('project_id', (array) $projectIds)->where('status', 'approved'), $from, $to)
            ->select(['id', 'work_package_id', 'contract_id', 'job_role_id', 'work_date', 'duration_minutes as minutes', 'billable_minutes'])->toBase();
    }

    public function billable(array $projectIds, string $from, string $to): array
    {
        $entries = self::within(TimeEntry::query()->whereIn('project_id', $projectIds)->where('status', 'submitted'), $from, $to)->orderBy('work_date')->orderBy('id')->get();
        // What the approval will put on it: the main job where none was said, and the rounding of today. Never saved.
        $jobs = [];
        foreach ($entries->whereNull('job_role_id')->groupBy('user_id') as $user => $of) {
            $jobs[$user] = app(BookingRoles::class)->ofAll((string) $user, array_values(array_unique($of->map(fn (TimeEntry $e): string => $e->project_id)->all())));
        }
        foreach ($entries as $entry) {
            $entry->job_role_id ??= $jobs[$entry->user_id][$entry->project_id][0]['id'] ?? null;
        }
        app(Timesheets::class)->foresee($entries);

        return array_values($entries->filter(fn (TimeEntry $e): bool => $e->billable_minutes !== 0)
            ->map(fn (TimeEntry $e): array => ['id' => $e->id, 'user_id' => $e->user_id, 'project_id' => $e->project_id, 'work_package_id' => $e->work_package_id, 'contract_id' => $e->contract_id, 'job_role_id' => $e->job_role_id, 'date' => $e->work_date->toDateString(), 'billable_minutes' => $e->billable_minutes])->all());
    }
}
