<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;

/**
 * Several work packages from rows copied out of a spreadsheet, and taking them
 * back (BL-055). The page and the API use the same two actions.
 */
class WorkPackagePasteController extends Controller
{
    /** The most rows one paste takes. */
    public const int MAX_ROWS = 200;

    #[ApiOperation(
        summary: 'Create several work packages in one step, all or none: a row with a wrong value or an unknown parent code creates nothing. Each row has a name, planned_minutes (whole minutes, optional) and the wbs_code of an existing work package as parent_code (optional, empty for the top level). Up to 200 rows. The answer names the paste_id, with which the whole paste can be undone, and the new packages.',
        scope: 'projects:write',
        permission: 'projects.wbs.manage,project',
        response: ['type' => 'object', 'required' => ['paste_id', 'packages'], 'properties' => [
            'paste_id' => ['type' => 'string'],
            'packages' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'wbs_code', 'name', 'planned_minutes'], 'properties' => ['id' => ['type' => 'string'], 'wbs_code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'planned_minutes' => ['type' => ['integer', 'null']]]]],
        ]],
        status: 201,
        request: ['type' => 'object', 'required' => ['rows'], 'properties' => ['rows' => ['type' => 'array', 'minItems' => 1, 'maxItems' => self::MAX_ROWS, 'items' => ['type' => 'object', 'required' => ['name'], 'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 191],
            'planned_minutes' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 60000000],
            'parent_code' => ['type' => ['string', 'null'], 'maxLength' => 60],
        ]]]]],
        tag: 'projects',
    )]
    public function store(Request $request, string $project, WorkBreakdown $wbs, AuditLog $audit): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        /** @var array{rows: list<array{name: string, planned_minutes?: int|null, parent_code?: string|null}>} $input */
        $input = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*' => ['array'],
            'rows.*.name' => ['required', 'string', 'max:191'],
            'rows.*.planned_minutes' => ['nullable', 'integer', 'between:0,60000000'],
            'rows.*.parent_code' => ['nullable', 'string', 'max:60'],
        ]);
        $rows = array_map(fn (array $row): array => ['name' => $row['name'], 'planned_minutes' => $row['planned_minutes'] ?? null, 'parent_code' => $row['parent_code'] ?? null], $input['rows']);
        $pasteId = strtolower((string) Str::ulid());

        $packages = DB::transaction(function () use ($request, $model, $rows, $pasteId, $wbs, $audit): array {
            $packages = $wbs->paste($model, $rows, $pasteId);
            // Each package is created in the history of the project as one made by hand is.
            $user = $this->currentUser($request);
            foreach ($packages as $package) {
                $audit->record('projects.work_package.created', $package, ['code' => $package->wbs_code, 'paste_id' => $pasteId], $user);
            }
            $audit->record('projects.work_package.pasted', $model, ['paste_id' => $pasteId, 'count' => count($packages), 'codes' => array_map(fn (WorkPackage $p): string => $p->wbs_code, $packages)], $user);

            return $packages;
        });

        return response()->json(['paste_id' => $pasteId, 'packages' => array_map(fn (WorkPackage $p): array => $p->only(['id', 'wbs_code', 'name', 'planned_minutes']), $packages)], 201);
    }

    #[ApiOperation(
        summary: 'Undo a paste: removes exactly the work packages it created, all or none, and only while nothing hangs on them: no booked time, timer or recurring booking, no milestone or dependency, no rate or surcharge rule or service report made for one of them, no package below them that came from elsewhere, nothing else that refers to them. It is refused as well when a package was edited since the paste and more than 24 hours after it (exactly 24 hours is still allowed). Otherwise 422 with the reason for paste_id and nothing is removed.',
        scope: 'projects:write',
        permission: 'projects.wbs.manage,project',
        response: ['type' => 'object', 'required' => ['removed'], 'properties' => ['removed' => ['type' => 'integer']]],
        request: ['type' => 'object', 'required' => ['paste_id'], 'properties' => ['paste_id' => ['type' => 'string']]],
        tag: 'projects',
    )]
    public function undo(Request $request, string $project, WorkBreakdown $wbs, AuditLog $audit): JsonResponse
    {
        $model = Project::query()->findOrFail($project);
        $request->validate(['paste_id' => ['required', 'ulid']]);
        $pasteId = strtolower($request->string('paste_id')->toString());

        $removed = DB::transaction(function () use ($request, $model, $pasteId, $wbs, $audit): array {
            $removed = $wbs->undoPaste($model, $pasteId);
            // The ids keep the created entries of the removed packages in the history of the project (BL-102).
            $audit->record('projects.work_package.paste_undone', $model, ['paste_id' => $pasteId, 'count' => count($removed['codes']), 'codes' => $removed['codes'], 'ids' => $removed['ids']], $this->currentUser($request));

            return $removed;
        });

        return response()->json(['removed' => count($removed['codes'])]);
    }
}
