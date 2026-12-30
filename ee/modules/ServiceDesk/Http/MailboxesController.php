<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\InboundMail;
use Modules\ServiceDesk\Domain\RequestMailboxes;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\ServiceMailbox;

/** Mailboxes whose mails become requests (S-1976). Only on the page: they hold a password. */
class MailboxesController extends Controller
{
    public function index(Request $request, Desk $desk): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('ServiceDesk::Mailboxes', [
            'mailboxes' => self::list(), 'limit' => RequestMailboxes::LIMIT,
            'kinds' => array_values(RequestType::query()->where('active', true)->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => ['id' => $t->id, 'name' => $desk->text($t->name)])->all()),
            // Mails that come back go to the sender of the installation; when that is another mailbox, nobody here learns of them.
            'sender' => config()->string('mail.from.address'),
            'may' => ['requests' => $user->can('servicedesk.view_queues'), 'kinds' => $user->can('servicedesk.request_types.manage'), 'targets' => $user->can(TargetsController::MANAGE), 'settings' => $user->can('servicedesk.portal.manage')],
        ]);
    }

    public function test(Request $request, RequestMailboxes $mailboxes): RedirectResponse
    {
        $given = self::connection($request);
        $id = $request->string('id')->toString();
        $found = $mailboxes->test($id === '' ? null : ServiceMailbox::query()->findOrFail($id), $given['host'], $given['username'], $given['password']);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mailbox_tested', ['count' => $found['mails']])]);

        return back();
    }

    public function store(Request $request, RequestMailboxes $mailboxes): RedirectResponse
    {
        return $this->saved($request, null, $mailboxes);
    }

    public function update(Request $request, string $mailbox, RequestMailboxes $mailboxes): RedirectResponse
    {
        return $this->saved($request, ServiceMailbox::query()->findOrFail($mailbox), $mailboxes);
    }

    public function send(string $mailbox, RequestMailboxes $mailboxes): RedirectResponse
    {
        $mailboxes->sendTest(ServiceMailbox::query()->findOrFail($mailbox));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mailbox_sent')]);

        return back();
    }

    public function destroy(Request $request, string $mailbox, RequestMailboxes $mailboxes): RedirectResponse
    {
        $mailboxes->remove(ServiceMailbox::query()->findOrFail($mailbox), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mailbox_removed')]);

        return to_route('service_desk.mailboxes.index');
    }

    /** @return list<array{id: string, name: string, address: string, host: string, username: string, request_type_id: string|null, checked_at: string|null, error: string|null, test: string, today: int}> without the password */
    public static function list(): array
    {
        $day = now(app(TenantContext::class)->current()->timezone)->startOfDay()->utc();

        return array_values(ServiceMailbox::query()->orderBy('id')->get()->map(fn (ServiceMailbox $m): array => [
            ...$m->only(['id', 'name', 'address', 'host', 'username', 'request_type_id', 'error']), 'checked_at' => $m->checked_at?->toIso8601String(), 'test' => $m->testState(),
            'today' => InboundMail::query()->where('mailbox_id', $m->id)->where('created_at', '>=', $day)->count(),
        ])->all());
    }

    private function saved(Request $request, ?ServiceMailbox $mailbox, RequestMailboxes $mailboxes): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:80'], 'address' => ['required', 'string', 'email:rfc', 'max:191'], 'request_type_id' => ['nullable', 'string', Rule::in(RequestType::query()->where('active', true)->pluck('id')->push((string) $mailbox?->request_type_id)->all())],
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:-1 year'],
        ]);
        $given = self::connection($request);
        $mailboxes->save($mailbox, [
            'name' => $request->string('name')->trim()->toString(), 'host' => $given['host'], 'username' => $given['username'], 'address' => $request->string('address')->trim()->lower()->toString(),
            'request_type_id' => $request->string('request_type_id')->toString() ?: null,
        ], $given['password'], $request->string('from')->toString() ?: null, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.mailbox_saved')]);

        return to_route('service_desk.mailboxes.index');
    }

    /** @return array{host: string, username: string, password: string} */
    private static function connection(Request $request): array
    {
        $request->validate([
            // A name, never an address: it has to match the certificate.
            'host' => ['required', 'string', 'max:191', 'regex:/^(?=.*[a-z])[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/i'], 'username' => ['required', 'string', 'max:191'], 'password' => ['nullable', 'string', 'max:500'],
        ]);

        return ['host' => $request->string('host')->lower()->toString(), 'username' => $request->string('username')->toString(), 'password' => $request->string('password')->toString()];
    }
}
