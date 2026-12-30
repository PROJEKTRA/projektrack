<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\ServiceDesk\Domain\BlockedSender;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\IncomingMails;
use Modules\ServiceDesk\Domain\MailCare;
use Modules\ServiceDesk\Domain\MailReader;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Mails that wait for a person, spam, and whose mails are blocked (S-1977). */
class MailsController extends Controller
{
    public const string CONTACTS = 'crm.contacts.manage';

    public function index(Request $request, MailReader $reader): Response
    {
        $user = $this->currentUser($request);
        $show = self::chosen($request);

        return Inertia::render('ServiceDesk::Mails', [
            'show' => $show, 'mails' => $reader->page($show, $from = self::from($request)), 'groups' => $show === 'waiting' && $from === '' ? $reader->groups() : [], 'from' => $from, 'waiting' => $reader->waiting(), 'blocks' => $show === 'blocks' ? $reader->blocks() : [],
            'may' => ['kinds' => $user->can('servicedesk.request_types.manage'), 'targets' => $user->can(TargetsController::MANAGE), 'settings' => $user->can('servicedesk.portal.manage')],
        ]);
    }

    public function show(Request $request, string $mail, MailReader $reader, CompanyDirectory $companies, ContactDirectory $contacts): Response
    {
        $user = $this->currentUser($request);
        $company = $request->string('company')->toString();

        return Inertia::render('ServiceDesk::Mail', [
            'mail' => $reader->details(self::find($mail), $user), 'companies' => array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name']], $companies->choices()),
            'contacts' => Inertia::optional(fn (): array => $company !== '' && $companies->isActive($company) ? array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'email' => $c['email']], $contacts->of($company)) : []),
            'mayAddContact' => $user->can(self::CONTACTS),
        ]);
    }

    public function file(string $mail, string $file, FileStore $files): StreamedResponse
    {
        return $files->download(self::fileOf($mail, $file), false);
    }

    public function request(Request $request, string $mail, IncomingMails $mails, RequestReader $reader): RedirectResponse
    {
        $made = self::made($request, $mail, $mails, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mail_request', ['number' => $made->label()])]);

        return $this->to($made, $reader, $this->currentUser($request));
    }

    public function message(Request $request, string $mail, IncomingMails $mails, RequestReader $reader): RedirectResponse
    {
        $to = self::added($request, $mail, $mails, $reader, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mail_message', ['number' => $to->label()])]);

        return to_route('service_desk.show', $to->id);
    }

    public function spam(Request $request, string $mail, IncomingMails $mails): RedirectResponse
    {
        $mails->spam(self::find($mail), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mail_spam')]);

        return to_route('service_desk.mails.index');
    }

    /** All that waits of one sender goes with one yes (S-1992). */
    public function group(Request $request, IncomingMails $mails): RedirectResponse
    {
        $count = self::removedGroup($request, $mails, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mails_removed', ['count' => $count])]);

        return to_route('service_desk.mails.index');
    }

    public function block(Request $request, string $mail, IncomingMails $mails): RedirectResponse
    {
        $request->validate(['domain' => ['sometimes', 'boolean']]);
        $mails->block(self::find($mail), $request->boolean('domain'), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mail_blocked')]);

        return to_route('service_desk.mails.index', ['show' => 'blocks']);
    }

    public function unblock(Request $request, string $block, IncomingMails $mails): RedirectResponse
    {
        $mails->unblock(BlockedSender::query()->findOrFail($block), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mail_unblocked')]);

        return to_route('service_desk.mails.index', ['show' => 'blocks']);
    }

    /** The address of the customer is right after all: mails go there again (S-1902). */
    public function confirm(Request $request, string $item, RequestReader $reader, PortalAccounts $accounts, MailCare $care): RedirectResponse
    {
        self::confirmed($item, $reader, $accounts, $care, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mails_confirmed')]);

        return back();
    }

    public static function confirmed(string $item, RequestReader $reader, PortalAccounts $accounts, MailCare $care, User $user): void
    {
        $request = $reader->find($item, $user);
        $address = $accounts->recipient($request)[0];
        $address === null || $care->confirm($request, $address, $user);
    }

    public static function find(string $id): InboundMail
    {
        return InboundMail::query()->findOrFail($id);
    }

    public static function removedGroup(Request $request, IncomingMails $mails, User $user): int
    {
        $request->validate(['email' => ['required', 'string', 'max:254'], 'last' => ['required', 'ulid']]);

        return $mails->emptyGroup($request->string('email')->toString(), $request->string('last')->toString(), $user);
    }

    /** Only mails of this sender. */
    public static function from(Request $request): string
    {
        $from = $request->query('from');

        return is_string($from) ? mb_substr($from, 0, 254) : '';
    }

    public static function chosen(Request $request): string
    {
        $show = $request->query('show');

        return is_string($show) && in_array($show, ['spam', 'log', 'blocks'], true) ? $show : 'waiting';
    }

    public static function fileOf(string $mail, string $file): StoredFile
    {
        return self::find($mail)->files()->where('files.id', $file)->firstOrFail();
    }

    public static function made(Request $request, string $mail, IncomingMails $mails, User $user): ServiceRequest
    {
        $request->validate(['company_id' => ['required', 'string', 'max:26'], 'contact_id' => ['nullable', 'string', 'max:26'], 'add_contact' => ['sometimes', 'boolean']]);
        $add = $request->boolean('add_contact');
        abort_if($add && ! $user->can(self::CONTACTS), 403);

        return $mails->toRequest(self::find($mail), $request->string('company_id')->toString(), $request->string('contact_id')->toString() ?: null, $add, $user);
    }

    public static function added(Request $request, string $mail, IncomingMails $mails, RequestReader $reader, User $user): ServiceRequest
    {
        $from = self::find($mail);
        $request->validate(['number' => ['required', 'string', 'max:20']]);
        // As it stands on the request, or only its digits. One the person may not see is not found.
        $number = preg_match('/^\s*(?:R-)?(\d{1,9})\s*\z/i', $request->string('number')->toString(), $m) === 1 ? (int) $m[1] : 0;
        $found = ServiceRequest::query()->where('number', $number)->first();
        $to = $found === null || ! $reader->sees($found, $user) ? throw ValidationException::withMessages(['number' => __('servicedesk:mail.error.number')]) : $found;
        $mails->toMessage($from, $to, $user);

        return $to;
    }

    /** A request in a project the person does not see was made all the same. */
    private function to(ServiceRequest $request, RequestReader $reader, User $user): RedirectResponse
    {
        return $reader->sees($request, $user) ? to_route('service_desk.show', $request->id) : to_route('service_desk.mails.index');
    }
}
