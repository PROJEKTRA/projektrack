<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Modules\Timesheets\Contracts\BookingRoles;

/**
 * Minutes that came to or went from a day after it was over (S-1848). It names no person and no text, but it is still
 * about people: who knows the ids of a company can work out whose "cell" it is. It goes with the project.
 *
 * @property string|null $project_id null: since when changes are noted
 * @property string $cell with the job role, as the notes from before S-2041 have it
 * @property string|null $place without it: what is added up; null in the notes from before
 * @property CarbonInterface $work_date
 * @property int $minutes
 * @property CarbonInterface $entered_at when the entry was first made
 * @property CarbonInterface $changed_at
 */
#[Fillable(['project_id', 'cell', 'place', 'work_date', 'minutes', 'entered_at', 'changed_at'])]
class TimeEntryChange extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    /** Called when an entry was changed or deleted; a new one is late by its own first day. */
    public static function note(TimeEntry $entry): void
    {
        $was = (new TimeEntry)->setRawAttributes($entry->getRawOriginal());
        $is = $entry->exists ? $entry : null;
        // An entry gets its job later when a second one is booked beside it: that moves no time.
        if ($is !== null && $is->job_role_id !== $was->job_role_id && $was->job_role_id === null) {
            $was->job_role_id = $is->job_role_id;
        }
        $changes = $is !== null && self::cell($was) === self::cell($is) ? [[$is, $is->duration_minutes - $was->duration_minutes]] : [[$was, -$was->duration_minutes], ...($is === null ? [] : [[$is, $is->duration_minutes]])];
        $today = now(app(TenantContext::class)->current()->timezone)->toDateString();
        foreach ($changes as [$of, $minutes]) {
            if ($minutes !== 0 && $of->work_date->toDateString() < $today) {
                self::query()->create(['project_id' => $of->project_id, 'cell' => self::cell($of), 'place' => self::place($of), 'work_date' => $of->work_date->toDateString(), 'minutes' => $minutes, 'entered_at' => $entry->created_at ?? now(), 'changed_at' => now()]);
            }
        }
    }

    /** Person, day and work package: changes of one place are added up, whatever the job role. */
    public static function place(TimeEntry $e): string
    {
        return hash('sha256', implode('|', [$e->user_id, $e->work_date->toDateString(), $e->project_id, $e->work_package_id]));
    }

    public static function cell(TimeEntry $e): string
    {
        // As the week shows it: time without a job stands with the main job.
        $job = $e->job_role_id ?? app(BookingRoles::class)->first($e->user_id, $e->project_id) ?? '';

        return hash('sha256', implode('|', [$e->user_id, $e->work_date->toDateString(), $e->project_id, $e->work_package_id, $job]));
    }

    protected function casts(): array
    {
        return ['work_date' => 'date', 'minutes' => 'integer', 'entered_at' => 'datetime', 'changed_at' => 'datetime'];
    }
}
