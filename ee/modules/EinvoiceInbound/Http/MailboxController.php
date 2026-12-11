<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\EinvoiceInbound\Domain\IncomingMail;
use Modules\EinvoiceInbound\Domain\Mailboxes;

class MailboxController extends Controller
{
    public function show(Mailboxes $mailboxes): Response
    {
        return Inertia::render('EinvoiceInbound::Mailbox', self::state($mailboxes));
    }

    public function save(Request $request, Mailboxes $mailboxes): RedirectResponse
    {
        $request->validate([
            // A name, never an address: it has to match the certificate.
            'host' => ['required', 'string', 'max:191', 'regex:/^(?=.*[a-z])[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/i'],
            'username' => ['required', 'string', 'max:191'],
            'password' => ['nullable', 'string', 'max:500'],
        ]);
        $mailboxes->save($request->string('host')->lower()->toString(), $request->string('username')->toString(), $request->string('password')->toString(), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.mailbox_saved')]);

        return to_route('einvoice_inbound.mailbox');
    }

    public function remove(Request $request, Mailboxes $mailboxes): RedirectResponse
    {
        $mailboxes->remove($this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('einvoice_inbound:toast.mailbox_removed')]);

        return to_route('einvoice_inbound.mailbox');
    }

    /** @return array{mailbox: array{host: string, username: string, checked_at: string|null, error: string|null}|null, mails: list<array{id: string, received_at: string, sender: string, subject: string, results: list<array{file: string, invoice: string|null, error: string|null}>|null}>} without the password */
    public static function state(Mailboxes $mailboxes): array
    {
        $m = $mailboxes->current();

        return [
            'mailbox' => $m === null ? null : ['host' => $m->host, 'username' => $m->username, 'checked_at' => $m->checked_at?->toIso8601String(), 'error' => $m->error],
            'mails' => array_values(IncomingMail::query()->orderByDesc('id')->limit(50)->get()->map(fn (IncomingMail $x): array => [
                'id' => $x->id, 'received_at' => $x->created_at->toIso8601String(), 'sender' => $x->sender, 'subject' => $x->subject, 'results' => $x->results,
            ])->all()),
        ];
    }
}
