<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Http;

use App\Branding\Brand;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as Page;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Domain\CapturedTime;
use Modules\Timesheets\Domain\Timesheets;

/**
 * Time without a network (PRD-TIME-04). A person switches it on for a device;
 * the page is then kept there and sends what was entered later. The worker and
 * the manifest are only for signed-in people, so nobody else learns of them.
 */
class OfflineController extends Controller
{
    public function page(Request $request, ProjectDirectory $projects, TenantContext $tenant): Page
    {
        $user = $this->currentUser($request);

        return Inertia::render('Timesheets::Offline', [
            'packages' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['project']}: {$p['code']} {$p['name']}"], $projects->bookable($user->id, now($user->timezone ?? $tenant->current()->timezone)->toDateString())),
        ]);
    }

    public function worker(): Response
    {
        return response((string) file_get_contents(__DIR__.'/../resources/offline/worker.js'), 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Service-Worker-Allowed' => '/', 'Cache-Control' => 'no-cache, private']);
    }

    public function manifest(Brand $brand): JsonResponse
    {
        $name = $brand->name();
        $logo = $brand->logoUrl();

        return response()->json([
            'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'id' => '/', 'scope' => '/', 'start_url' => route('timesheets.day', absolute: false), 'display' => 'standalone',
            'icons' => [$logo === null ? ['src' => '/favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml'] : ['src' => $logo, 'sizes' => 'any']],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'no-cache, private']);
    }

    public function store(Request $request, Timesheets $timesheets): JsonResponse
    {
        self::keep($request, $timesheets, $this->currentUser($request));

        return response()->json(['booked' => true]);
    }

    /** Shared with the API. */
    public static function keep(Request $request, Timesheets $timesheets, User $user): void
    {
        $request->validate(['key' => ['required', 'uuid'], 'minutes' => ['required', 'integer', 'min:1']]);
        $cell = TimesheetController::cell($request);
        $key = $request->string('key')->lower()->toString();
        DB::transaction(function () use ($cell, $key, $timesheets, $user): void {
            // Two windows of one device send one after the other.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (CapturedTime::query()->where('user_id', $user->id)->where('key', $key)->exists()) {
                return;
            }
            $timesheets->addTo($user, $cell['workPackageId'], $cell['date'], $cell['minutes'], $cell['description'], $cell['jobRoleId']);
            CapturedTime::query()->create(['user_id' => $user->id, 'key' => $key, 'created_at' => now()]);
        }, 3);
    }
}
