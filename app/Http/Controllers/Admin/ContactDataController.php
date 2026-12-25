<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Privacy\ContactData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Admin > Users > data of an outside person (S-1783). The address is never part of a page address. */
class ContactDataController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('admin/ContactData');
    }

    public function find(Request $request, ContactData $data): JsonResponse
    {
        return response()->json(['found' => $data->found($email = self::email($request)), 'warnings' => $data->warnings($email)]);
    }

    public function export(Request $request, ContactData $data): HttpResponse
    {
        return response($data->export(self::email($request), $this->currentUser($request)), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="contact.zip"', 'Cache-Control' => 'no-store']);
    }

    public function forget(Request $request, ContactData $data): RedirectResponse
    {
        $data->forget(self::email($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:privacy.contact.done')]);

        return to_route('admin.outside_people.show');
    }

    public static function email(Request $request): string
    {
        $request->validate(['email' => ['required', 'string', 'max:254', 'email:rfc']]);

        return $request->string('email')->toString();
    }
}
