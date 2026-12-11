<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;

/**
 * The approvers chosen for single persons (PRD-ABS-03). While one is away,
 * the deputy of that absence decides as well.
 */
final class Approvers
{
    public function __construct(private readonly WorkCalendar $calendar) {}

    /** @return list<string> who was chosen for a person and stands in today; empty when nobody was */
    public function of(string $userId): array
    {
        $chosen = ChosenApprover::query()->where('user_id', $userId)->first()?->approver_id;
        if ($chosen === null || User::query()->whereKey($chosen)->whereNull('deactivated_at')->doesntExist()) {
            return [];
        }
        $deputies = Lists::strings($this->away()->where('user_id', $chosen)->pluck('deputy_id'));

        return array_values(array_diff([$chosen, ...Lists::strings(User::query()->whereIn('id', $deputies)->whereNull('deactivated_at')->pluck('id'))], [$userId]));
    }

    /** @return list<string> people somebody was chosen for, also as a deputy today */
    public function peopleOf(string $approverId): array
    {
        $standsFor = Lists::strings(User::query()->whereIn('id', $this->away()->where('deputy_id', $approverId)->select('user_id'))->whereNull('deactivated_at')->pluck('id'));

        return Lists::strings(ChosenApprover::query()->whereIn('approver_id', [$approverId, ...$standsFor])->where('user_id', '!=', $approverId)->pluck('user_id'));
    }

    public function choose(string $userId, ?string $approverId): void
    {
        if ($approverId === null) {
            ChosenApprover::query()->where('user_id', $userId)->delete();
        } else {
            ChosenApprover::query()->updateOrCreate(['user_id' => $userId], ['approver_id' => $approverId]);
        }
    }

    /** @return Builder<AbsenceRequest> approved absences of today with a deputy */
    private function away(): Builder
    {
        $today = $this->calendar->today();

        return AbsenceRequest::query()->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes())->whereNotNull('deputy_id')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today);
    }
}
