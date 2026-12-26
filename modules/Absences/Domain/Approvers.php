<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\ProjectRole;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;

/**
 * The approvers chosen for single persons (PRD-ABS-03). While one is away,
 * the deputy of that absence decides as well.
 */
final class Approvers
{
    /** In place of a name: whoever leads a project of the person (S-1844). */
    public const string LEAD = 'project_lead';

    /** Who holds one of these can put anybody at the head of a project, so the leads do not decide on them (E-01). */
    private const array CHOOSES_LEADS = ['projects.create', 'projects.members.manage'];

    public function __construct(private readonly WorkCalendar $calendar, private readonly ProjectMemberships $memberships, private readonly Permissions $permissions) {}

    /** @return list<string> who was chosen for a person and stands in today; empty when nobody was, or nobody chosen is left */
    public function of(string $userId): array
    {
        $chosen = $this->chosenFor($userId);
        if ($chosen === []) {
            return [];
        }
        $deputies = $this->active(Lists::strings($this->away()->whereIn('user_id', $chosen)->pluck('deputy_id')));

        return array_values(array_diff(array_unique([...$chosen, ...$deputies]), [$userId]));
    }

    /** @return list<string> people somebody was chosen for, also as a deputy today */
    public function peopleOf(string $approverId): array
    {
        $deciders = [$approverId, ...Lists::strings(User::query()->whereIn('id', $this->away()->where('deputy_id', $approverId)->select('user_id'))->whereNull('deactivated_at')->pluck('id'))];
        $people = Lists::strings(ChosenApprover::query()->whereIn('approver_id', $deciders)->where('user_id', '!=', $approverId)->pluck('user_id'));
        $byLead = Lists::strings(ChosenApprover::query()->where('by_lead', true)->where('user_id', '!=', $approverId)->pluck('user_id'));
        $led = [];
        // Nobody decides on their own, so a person who leads and is away hands on nothing about themself.
        foreach ($byLead === [] ? [] : $deciders as $decider) {
            array_push($led, ...array_diff(array_intersect($byLead, $this->memberships->membersOf($this->ledBy($decider))), [$decider]));
        }
        array_push($people, ...array_map(fn (User $u): string => $u->id, User::query()->whereIn('id', $led)->get()->reject($this->choosesLeads(...))->all()));

        return array_values(array_unique($people));
    }

    /** @param string|null $approver the id of a person, LEAD, or null for everybody with the right */
    public function choose(string $userId, ?string $approver): void
    {
        if ($approver === null) {
            ChosenApprover::query()->where('user_id', $userId)->delete();
        } else {
            ChosenApprover::query()->updateOrCreate(['user_id' => $userId], ['approver_id' => $approver === self::LEAD ? null : $approver, 'by_lead' => $approver === self::LEAD]);
        }
    }

    /** @return list<string> */
    private function leadsOf(string $userId): array
    {
        $person = User::query()->find($userId);
        $role = $this->leads();
        if ($person === null || $role === null || $this->choosesLeads($person)) {
            return [];
        }
        $leads = [];
        foreach ($this->memberships->projectIds($person) as $project) {
            array_push($leads, ...$this->memberships->holding($project, [$role]));
        }

        return array_values(array_unique($leads));
    }

    /** @return list<string> who was chosen for a person, without who left */
    private function chosenFor(string $userId): array
    {
        $choice = ChosenApprover::query()->where('user_id', $userId)->first();
        $chosen = match (true) {
            $choice === null => [],
            $choice->by_lead => $this->leadsOf($userId),
            default => [(string) $choice->approver_id],
        };

        return $this->active(array_values(array_diff($chosen, [$userId])));
    }

    /** For whom a deputy decides on the person; null for who decides by the own right or was chosen. */
    public function standsFor(string $approverId, string $userId): ?string
    {
        $chosen = $this->chosenFor($userId);

        return in_array($approverId, $chosen, true) ? null : $this->away()->where('deputy_id', $approverId)->whereIn('user_id', $chosen)->orderBy('user_id')->first()?->user_id;
    }

    // shortcut: about four queries a person, to be read at once when a company has very many people set to their leads (BL-218).
    private function choosesLeads(User $person): bool
    {
        return array_intersect(self::CHOOSES_LEADS, $this->permissions->anywhere($person)) !== [];
    }

    /** @return list<string> projects the user leads today */
    private function ledBy(string $userId): array
    {
        $person = User::query()->find($userId);
        $role = $this->leads();

        return $person === null || $role === null ? [] : array_keys(array_filter($this->memberships->rolesByProject($person), fn (array $roles): bool => in_array($role, $roles, true)));
    }

    private function leads(): ?string
    {
        return ProjectRole::query()->where('key', self::LEAD)->first()?->id;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> in the same order, without who left
     */
    private function active(array $ids): array
    {
        return array_values(array_intersect($ids, Lists::strings(User::query()->whereIn('id', $ids)->whereNull('deactivated_at')->pluck('id'))));
    }

    /** @return Builder<AbsenceRequest> approved absences of today with a deputy */
    public function away(): Builder
    {
        $today = $this->calendar->today();

        return AbsenceRequest::query()->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes())->whereNotNull('deputy_id')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today);
    }
}
