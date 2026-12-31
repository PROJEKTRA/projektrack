<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Http\Controllers\Admin\DoctorController;
use App\Http\Controllers\Controller;
use App\Licensing\InstanceLicense;
use App\Licensing\InvalidLicense;
use App\Licensing\LicenseAccess;
use App\Licensing\LicenseSeats;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The state of the installation (S-1871), for the company of the operator only; anyone else gets the plain 404.
 */
class SystemController extends Controller
{
    private const array SEATS = ['type' => 'object', 'required' => ['full', 'light'], 'properties' => ['full' => ['type' => ['integer', 'null']], 'light' => ['type' => ['integer', 'null']]]];

    #[ApiOperation(
        summary: 'What the last system check found: each check with its severity, whether it is in order, and what to do. "checked_at" is null when none has run. Only for the company of the operator.',
        scope: 'core:admin', permission: 'core.admin', notFound: true,
        response: ['type' => 'object', 'required' => ['checked_at', 'findings'], 'properties' => ['checked_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'findings' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['check', 'severity', 'ok', 'title', 'detail', 'fix'], 'properties' => ['check' => ['type' => 'string'], 'severity' => ['type' => 'string'], 'ok' => ['type' => 'boolean'], 'title' => ['type' => 'string'], 'detail' => ['type' => ['string', 'null']], 'fix' => ['type' => 'string']]]]]],
    )]
    public function doctor(Request $request, Doctor $doctor, DoctorAccess $access): JsonResponse
    {
        abort_unless($access->allows($this->currentUser($request)), 404);
        $report = DoctorController::report($doctor);

        return response()->json(['checked_at' => $report['checkedAt'], 'findings' => $report['findings']]);
    }

    #[ApiOperation(
        summary: 'Ask for a new system check. It runs within a minute; its time in the last result then changes. Only for the company of the operator.',
        scope: 'core:admin', permission: 'core.admin', notFound: true, status: 202,
        response: ['type' => 'object', 'required' => ['requested'], 'properties' => ['requested' => ['type' => 'boolean']]],
    )]
    public function check(Request $request, DoctorAccess $access, Repository $cache, AuditLog $audit): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless($access->allows($user), 404);
        DoctorController::ask($user, $cache, $audit);

        return response()->json(['requested' => true], 202);
    }

    #[ApiOperation(
        summary: 'Send a test mail to the own address, at once. "sent" is false when the mail server refused it. Only for the company of the operator.',
        scope: 'core:admin', permission: 'core.admin', notFound: true,
        response: ['type' => 'object', 'required' => ['sent'], 'properties' => ['sent' => ['type' => 'boolean']]],
    )]
    public function mail(Request $request, DoctorAccess $access, AuditLog $audit): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless($access->allows($user), 404);

        return response()->json(['sent' => DoctorController::sendMail($user, $audit)]);
    }

    #[ApiOperation(
        summary: 'What the installation is licensed for: edition, last day, and the users allowed and counted. The license itself is not given. Without one the edition is "community" and no number is a limit. Only for the company of the operator.',
        scope: 'core:admin', permission: 'core.license.manage', notFound: true,
        response: ['type' => 'object', 'required' => ['edition', 'status', 'trial', 'expires_at', 'read_only_from', 'allowed', 'used', 'addons', 'clock_problem'], 'properties' => ['edition' => ['type' => 'string'], 'status' => ['type' => ['string', 'null']], 'trial' => ['type' => 'boolean'], 'expires_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'read_only_from' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'allowed' => self::SEATS, 'used' => self::SEATS, 'addons' => ['type' => 'array', 'items' => ['type' => 'string']], 'clock_problem' => ['type' => 'boolean', 'description' => 'The clock of the server was set back.']]],
    )]
    public function license(Request $request, LicenseAccess $access, InstanceLicense $licenses, LicenseSeats $seats): JsonResponse
    {
        abort_unless($access->allows($this->currentUser($request)), 404);
        $license = $licenses->current();
        try {
            $clock = $licenses->clockProblem();
        } catch (InvalidLicense) {
            $clock = false;
        }

        return response()->json([
            'edition' => $license === null ? 'community' : $license->edition->value,
            'status' => $licenses->status()?->value,
            'trial' => $license?->declaredStatus === 'trial',
            'expires_at' => $license?->expiresAt->toIso8601ZuluString(),
            'read_only_from' => $license?->readOnlyFrom()->toIso8601ZuluString(),
            'allowed' => ['full' => $license?->fullSeats, 'light' => $license?->lightSeats],
            'used' => ['full' => $seats->used(UserType::Full), 'light' => $seats->used(UserType::Light)],
            'addons' => $license->addons ?? [],
            'clock_problem' => $clock,
        ]);
    }
}
