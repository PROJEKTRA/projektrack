<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Timesheets\Domain\Timers;

class TimerController extends Controller
{
    public function start(Request $request, Timers $timers): RedirectResponse
    {
        $request->validate(['work_package_id' => ['required', 'ulid'], 'job_role_id' => ['nullable', 'ulid']]);
        $timers->start($this->currentUser($request), $request->string('work_package_id')->lower()->toString(), $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null);

        return self::page($request);
    }

    public function stop(Request $request, Timers $timers): RedirectResponse
    {
        $minutes = self::stopTimer($request, $timers);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('timesheets:timer.booked', ['minutes' => $minutes])]);

        return self::page($request);
    }

    /** Back to the day the person looked at (S-0946), otherwise to the week. */
    private static function page(Request $request): RedirectResponse
    {
        $day = TimesheetController::validDay($request->input('day'));

        return $day === null ? to_route('timesheets.index') : to_route('timesheets.day', ['date' => $day]);
    }

    /** Stop the timer of the user, at now or at the local time "ended_at" (BL-035); the minutes booked. */
    public static function stopTimer(Request $request, Timers $timers): int
    {
        $request->validate(['description' => ['nullable', 'string', 'max:2000'], 'ended_at' => ['nullable', 'string', 'date_format:Y-m-d\TH:i']]);
        $note = $request->input('description');
        $end = $request->input('ended_at');
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $timers->stop($user, is_string($note) ? $note : null, is_string($end) ? $end : null);
    }

    public function discard(Request $request, Timers $timers): RedirectResponse
    {
        $timers->discard($this->currentUser($request));

        return self::page($request);
    }
}
