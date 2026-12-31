<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Doctor\Finding;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\TestMail;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Admin > System check (S-0988): the last report of `projektrack doctor`
 * with plain-language fixes, and a button to check again. Operator
 * administrators only (DoctorAccess); anyone else gets the plain 404.
 */
class DoctorController extends Controller
{
    public function index(Request $request, Doctor $doctor, DoctorAccess $access): Response
    {
        abort_unless($access->allows($this->currentUser($request)), 404);

        return Inertia::render('admin/Doctor', self::report($doctor));
    }

    /** @return array{checkedAt: string|null, findings: list<array{check: string, severity: string, ok: bool, detail: string|null, title: mixed, fix: mixed}>} what the last check found; also for the API */
    public static function report(Doctor $doctor): array
    {
        $last = $doctor->last();

        return [
            'checkedAt' => $last['at'] ?? null,
            'findings' => $last === null ? [] : array_map(fn (Finding $finding): array => [
                'check' => $finding->check,
                'severity' => $finding->severity,
                'ok' => $finding->ok,
                'detail' => $finding->detail,
                'title' => __($finding->title()),
                'fix' => __($finding->fix()),
            ], $last['findings']),
        ];
    }

    /**
     * The scheduler runs the check within a minute: no queue worker needed on
     * plain hosting, and repeated requests make one run.
     */
    public function store(Request $request, DoctorAccess $access, Repository $cache, AuditLog $audit): RedirectResponse
    {
        $user = $this->currentUser($request);
        abort_unless($access->allows($user), 404);
        self::ask($user, $cache, $audit);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:doctor.page.requested')]);

        return back();
    }

    public static function ask(User $user, Repository $cache, AuditLog $audit): void
    {
        $cache->put(Doctor::REQUESTED_KEY, true, now()->addHour());
        $audit->record('doctor.requested', null, [], $user);
    }

    /**
     * A test mail to the administrator's own address, sent at once (BL-071).
     * A failure is logged; the page says only that it failed.
     */
    public function mail(Request $request, DoctorAccess $access, AuditLog $audit): RedirectResponse
    {
        $user = $this->currentUser($request);
        abort_unless($access->allows($user), 404);
        $sent = self::sendMail($user, $audit);
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($sent ? 'core:doctor.test_mail.sent' : 'core:doctor.test_mail.failed')]);

        return back();
    }

    public static function sendMail(User $user, AuditLog $audit): bool
    {
        try {
            $user->notify(new TestMail($user));
            $sent = true;
        } catch (Throwable $e) {
            report($e);
            $sent = false;
        }
        $audit->record('doctor.test_mail', null, ['sent' => $sent], $user);

        return $sent;
    }
}
