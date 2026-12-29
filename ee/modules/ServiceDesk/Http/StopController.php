<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\ServiceRequest;

/** Stops mails about requests with the link of a mail (S-1974). The mail program of a customer may open it: only the button counts. */
class StopController extends Controller
{
    public function show(Request $request, string $mail, string $key, Strings $strings, TenantLanguages $languages): Response
    {
        $found = MailStops::find($mail, $key);
        $locale = $languages->official($found->locale);
        $number = ServiceRequest::query()->findOrFail($found->service_request_id)->label();
        // A guest has no texts of modules: every word comes with the page.
        $say = fn (string $id): string => $strings->get("servicedesk:portal.stop.{$id}", ['number' => $number], $locale);

        return Inertia::render('ServiceDesk::Shared', [
            'locale' => $locale, 'dir' => $strings->direction($locale), 'done' => $request->session()->get('service_desk_stopped'), 'here' => route('service_desk.stop.store', ['mail' => $mail, 'key' => $key], false),
            'words' => ['title' => $say('title'), 'text' => $say('text'), 'request' => $say('request'), 'all' => $say('all'), 'done' => $say('done')],
        ]);
    }

    public function store(Request $request, string $mail, string $key): RedirectResponse
    {
        $found = MailStops::find($mail, $key);
        $data = $request->validate(['what' => ['required', Rule::in(['request', 'all'])]]);
        MailStops::stop($found->recipient, $data['what'] === 'request' ? $found->service_request_id : '');

        return to_route('service_desk.stop.show', ['mail' => $mail, 'key' => $key])->with('service_desk_stopped', true);
    }
}
