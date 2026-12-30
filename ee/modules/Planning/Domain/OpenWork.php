<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;

/** Planned hours of people who left (S-1926): the days after the last one are open. Nothing is moved, it is only counted so. */
final readonly class OpenWork
{
    public function __construct(private Permissions $permissions, private Allocations $allocations) {}

    /** Called inside the transaction that closes the account; the notices go out when it is done. */
    public function left(User $person): void
    {
        if ($person->deactivated_at === null) {
            return;
        }
        $day = $this->allocations->dayOf($person->deactivated_at);
        $open = [];
        $planners = [];
        foreach (Allocation::query()->where('user_id', $person->id)->whereDate('end_date', '>', $day)->withSum(['days as open_minutes' => fn (Builder $q): Builder => $q->where('day', '>', $day)], 'minutes')->orderBy('id')->get() as $allocation) {
            $minutes = $allocation->getAttribute('open_minutes');
            if (is_numeric($minutes) && (int) $minutes > 0) {
                $open[$allocation->project_id] = ($open[$allocation->project_id] ?? 0) + (int) $minutes;
                $planners[$allocation->project_id][] = $allocation->planned_by;
            }
        }
        $notices = [];
        foreach (Project::query()->whereIn('id', array_keys($open))->where('status', '!=', 'closed')->get() as $project) {
            $notice = new OpenWorkNotice($project->id, $project->name, $person->name, $open[$project->id] ?? 0);
            foreach ($this->toTell($project->id, array_values(array_unique(array_filter($planners[$project->id] ?? []))), $person) as $user) {
                $notices[] = [$user, $notice];
            }
        }
        DB::afterCommit(function () use ($notices): void {
            foreach ($notices as [$user, $notice]) {
                $user->notify($notice);
            }
        });
    }

    /** A person whose account is deleted leaves the hours open, without a name. */
    public function deleted(User $person): void
    {
        Allocation::query()->where('user_id', $person->id)->update(['user_id' => null]);
        Allocation::query()->where('planned_by', $person->id)->update(['planned_by' => null]);
    }

    /**
     * Who planned the hours and still may; when nobody of them can, the people of the project who may plan there.
     *
     * @param  list<string>  $planners
     * @return list<User>
     */
    private function toTell(string $projectId, array $planners, User $person): array
    {
        // Somebody whose account is closed as well hears nothing.
        $here = fn (array $ids): array => Lists::strings(User::query()->whereIn('id', $ids)->whereKeyNot($person->id)->whereNull('deactivated_at')->pluck('id'));
        $may = fn (array $ids): array => $this->permissions->holders('planning.plan', $projectId, $here($ids));
        $ids = $may($planners) ?: $may(Lists::strings(ProjectMember::query()->where('project_id', $projectId)->distinct()->pluck('user_id')));

        return array_values(User::query()->whereIn('id', $ids)->get()->all());
    }
}
