<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use Modules\Work\Contracts\Cover;

/**
 * Approved absences that cover today; not when today is a half day of them, nor does work done elsewhere (remote,
 * training, travel).
 */
final readonly class AwayToday implements Cover
{
    public function __construct(private TenantModules $modules, private WorkCalendar $calendar) {}

    public function today(?array $userIds = null): array
    {
        if ($userIds === [] || ! $this->modules->isEnabled('absences')) {
            return [];
        }
        $today = $this->calendar->today();
        $requests = AbsenceRequest::query()->where('status', 'approved')->whereIn('type', AbsenceRequest::awayTypes())->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
            // Two hours at the dentist keep nobody away for the day (S-1854).
            ->whereNull('minutes')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->orderBy('end_date')->get();
        $away = $gone = $deputies = [];
        foreach ($requests as $request) {
            // Who works half of today is here: a half day at the start or the end of the request.
            $half = ($request->half_start && $request->start_date->toDateString() === $today) || ($request->half_end && $request->end_date->toDateString() === $today);
            // Two halves of two requests make the day.
            $gone[$request->user_id] = ($gone[$request->user_id] ?? 0) + ($half ? 1 : 2);
            $deputies[$request->user_id] = $request->deputy_id ?? $deputies[$request->user_id] ?? null;
            if ($gone[$request->user_id] >= 2) {
                $away[$request->user_id] = $request->end_date->toDateString();
            }
        }
        // A deputy who has left stands in for nobody.
        $here = User::query()->whereIn('id', array_filter($deputies))->whereNull('deactivated_at')->pluck('id')->all();

        foreach ($away as $id => $until) {
            $away[$id] = ['until' => $until, 'deputy' => in_array($deputies[$id], $here, true) ? $deputies[$id] : null];
        }

        return $away;
    }
}
