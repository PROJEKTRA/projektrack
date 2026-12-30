<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\DataReset\DataAreas;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * S-1743, slice 1: what a reset of the company's data would delete and keep. Nothing is deleted here.
 */
class DataResetController extends Controller
{
    private const string CHOICE = 'data_reset.choice';

    public function show(Request $request, DataAreas $areas): Response
    {
        $choice = $request->session()->get(self::CHOICE);
        $admins = DataAreas::administrators();
        $self = $this->currentUser($request);

        return Inertia::render('admin/DataReset', [
            'areas' => array_map(fn (array $a): array => ['key' => $a['key'], 'needs' => $a['needs']], $areas->all()),
            'people' => User::query()->where('user_type', '!=', UserType::Service)->orderBy('name')->orderBy('id')->limit(500)->get(['id', 'tenant_id', 'name', 'email'])
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'admin' => in_array($u->id, $admins, true), 'self' => $u->id === $self->id])->all(),
            'choice' => is_array($choice) ? $choice : ['keep_areas' => [], 'keep_users' => []],
            'counts' => is_array($choice) ? $areas->preview(self::list($choice['keep_areas'] ?? []), self::list($choice['keep_users'] ?? []), $self) : null,
        ]);
    }

    public function preview(Request $request, DataAreas $areas, AuditLog $audit): RedirectResponse
    {
        // Only the areas that exist: no free text reaches the audit log.
        $request->validate(['keep_areas' => ['present', 'array', 'max:50'], 'keep_areas.*' => ['string', Rule::in(array_column($areas->all(), 'key'))], 'keep_users' => ['present', 'array', 'max:500'], 'keep_users.*' => ['ulid']]);
        $choice = ['keep_areas' => self::list($request->array('keep_areas')), 'keep_users' => self::list($request->array('keep_users'))];
        $request->session()->put(self::CHOICE, $choice);
        $counts = $areas->preview($choice['keep_areas'], $choice['keep_users'], $this->currentUser($request));
        // What was looked at and how much, never who or what.
        $audit->record('data_reset.previewed', null, ['keep_areas' => $choice['keep_areas'], 'kept_people' => $counts['kept_people'], 'deleted_people' => $counts['deleted_people']], $this->currentUser($request));

        return to_route('admin.data_reset.show');
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_string(...)));
    }
}
