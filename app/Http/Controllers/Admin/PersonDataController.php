<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Authorization\ChangeableUsers;
use App\Authorization\UserType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Privacy\PeopleData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Users > data of a person: the file for a request for access (S-1765), and the name removed (S-1766). */
class PersonDataController extends Controller
{
    public function show(string $user, PeopleData $data): Response
    {
        $person = User::query()->where('user_type', '!=', UserType::Service)->findOrFail($user);

        $open = $person->anonymized_at === null && $person->deactivated_at !== null ? $data->open($person) : [];
        $texts = fn (bool $waits, bool $told = false): array => array_column(array_filter($open, fn (array $o): bool => $o['waits'] === $waits && ($o['told'] ?? false) === $told), 'text');

        return Inertia::render('admin/PersonData', ['person' => ['id' => $person->id, 'name' => $person->name, 'email' => $person->email], 'state' => $data->state($person), 'open' => $texts(true), 'left' => $texts(false), 'told' => $texts(false, true), 'keptUntil' => $data->keptUntil($person), 'reason' => $data->reason($person)]);
    }

    public function export(Request $request, string $user, PeopleData $data): HttpResponse
    {
        $person = User::query()->where('user_type', '!=', UserType::Service)->findOrFail($user);

        return response($data->export($person, $this->currentUser($request)), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="person.zip"', 'Cache-Control' => 'no-store']);
    }

    public function anonymize(Request $request, string $user, PeopleData $data, ChangeableUsers $users): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $users->find($actor, $user);
        $request->validate(['name' => ['required', 'string', 'max:200'], 'reason' => ['nullable', 'string', 'max:500']]);
        $data->anonymize($person, $request->string('name')->toString(), $request->string('reason')->toString(), $actor);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:privacy.done')]);

        return to_route('admin.users.index');
    }
}
