<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Auth;
use Modules\Work\Contracts\Availability;

/**
 * Approved absences that cover today; not when today is a half day of them, nor does
 * work done elsewhere (remote, training, travel). Told only about people the viewer
 * may see in the team calendar.
 */
final class OutOfOffice implements Availability
{
    public function __construct(private readonly TenantModules $modules, private readonly Absences $absences, private readonly WorkCalendar $calendar) {}

    public function awayUntil(array $userIds): array
    {
        $viewer = Auth::user();
        if ($userIds === [] || ! $this->modules->isEnabled('absences') || ! $viewer instanceof User || ! $viewer->can('absences.request')) {
            return [];
        }
        // A token made for tasks does not read absences.
        if ($viewer->currentAccessToken() instanceof ApiToken && ! $viewer->tokenCan('absences:read')) {
            return [];
        }
        $seen = $this->absences->visibleTo($viewer)->whereIn('id', $userIds)->pluck('id')->all();
        $today = $this->calendar->today();
        $requests = AbsenceRequest::query()->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes())->whereIn('user_id', $seen)
            // Two hours at the dentist keep nobody away for the day (S-1854).
            ->whereNull('minutes')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->orderBy('end_date')->get();
        $away = $gone = [];
        foreach ($requests as $request) {
            // Who works half of today is here: a half day at the start or the end of the request.
            $half = ($request->half_start && $request->start_date->toDateString() === $today) || ($request->half_end && $request->end_date->toDateString() === $today);
            // Two halves of two requests make the day.
            $gone[$request->user_id] = ($gone[$request->user_id] ?? 0) + ($half ? 1 : 2);
            if ($gone[$request->user_id] >= 2) {
                $away[$request->user_id] = $request->end_date->toDateString();
            }
        }

        return $away;
    }
}
