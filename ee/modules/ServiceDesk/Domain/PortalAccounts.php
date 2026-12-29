<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Auth\PasswordTokens;
use App\Auth\Sessions;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\I18n\TenantLanguages;
use App\Models\Role;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\PlanLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;

/**
 * Accounts of the portal for contacts of customers (S-1893, S-1971, S-1981). An account is tied to each customer it
 * may work for; only the person behind the address makes a tie work, with the link of the invitation.
 */
final readonly class PortalAccounts
{
    public const string INVITE = 'servicedesk.portal.invite';

    public function __construct(private ContactDirectory $contacts, private CompanyDirectory $companies, private RoleManager $roles, private ExternalSharing $sharing, private PlanLimit $plan, private Sessions $sessions, private PasswordTokens $tokens, private TenantLanguages $languages, private AuditLog $audit) {}

    /**
     * Contacts of a customer with the state of their account.
     *
     * @return list<array{contact_id: string|null, name: string, email: string|null, state: string, account: array{id: string, email: string, sees_all: bool, invited_at: string, closed_at: string|null}|null, other_address: bool, open_requests: int}>
     */
    public function of(string $companyId): array
    {
        $contacts = $this->contacts->of($companyId);
        $ties = PortalAccount::query()->where('company_id', $companyId)->with('user')->orderBy('id')->get();
        // The latest tie of a contact counts: another address of a contact makes another account.
        $by = $ties->sortBy(fn (PortalAccount $t): string => ($t->closed_at === null ? '1' : '0').$t->id)->keyBy('contact_id');
        $open = ServiceRequest::query()->where('company_id', $companyId)->where('public_status', '!=', 'solved')->selectRaw('contact_id, count(*) as open')->groupBy('contact_id')->pluck('open', 'contact_id');
        $rows = [];
        foreach ($contacts as $c) {
            $rows[] = $this->row($c['id'], $c['name'], $c['email'], $by->get($c['id']), $open->get($c['id']));
        }
        // An account whose contact was removed opens nothing any more, and can be closed.
        foreach ($ties->whereNull('closed_at')->whereNotIn('contact_id', array_column($contacts, 'id')) as $tie) {
            $rows[] = $this->row(null, $tie->user->name ?? '', null, $tie, $open->get($tie->contact_id));
        }

        return $rows;
    }

    /**
     * Invites a contact, sends the link again, or opens a closed account again.
     *
     * @throws ValidationException
     */
    public function invite(string $contactId, bool $seesAll, User $actor): PortalAccount
    {
        $refuse = fn (string $why): never => throw ValidationException::withMessages(['contact' => __("servicedesk:errors.{$why}")]);
        $contact = $this->contacts->find($contactId) ?? abort(404);
        $this->companies->isActive($contact['company_id']) || $refuse('company_archived');
        $email = $contact['email'] ?? $refuse('no_address');
        // Before anything is saved, so that a refusal is kept.
        $this->sharing->ensure([$email], 'portal_invitation', $actor, 'contact');
        $this->plan->ensureMails('contact');

        [$tie, $new] = DB::transaction(function () use ($contact, $email, $seesAll, $actor, $refuse): array {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            // Whether somebody of the company has this address is no secret inside the company.
            $user === null || $user->user_type === UserType::Portal || $refuse('address_of_staff');
            $tie = $user === null ? null : PortalAccount::query()->where('user_id', $user->id)->where('company_id', $contact['company_id'])->first();
            if ($tie !== null && $tie->closed_at === null && $tie->confirmed_at !== null) {
                $refuse('already_active');
            }
            // Whoever works in the portal of another customer keeps the password and only confirms.
            $works = $user !== null && $user->deactivated_at === null && PortalAccount::query()->where('user_id', $user->id)->whereNull('closed_at')->whereNotNull('confirmed_at')->exists();
            $user ??= $this->account($contact['name'], $email, $contact['company_id']);
            if (! $works) {
                // An account that was closed starts again: the password of then opens nothing.
                $user->forceFill(['deactivated_at' => null, 'password' => Str::random(64)])->save();
            }
            $values = ['contact_id' => $contact['id'], 'sees_all' => $seesAll, 'invited_by' => $actor->id, 'invited_at' => now(), 'confirmed_at' => null, 'closed_at' => null];
            $tie === null ? $tie = PortalAccount::query()->create([...$values, 'user_id' => $user->id, 'company_id' => $contact['company_id']]) : $tie->update($values);
            // The address of the contact changed: the account with the old one ends for this customer.
            foreach (PortalAccount::query()->where('company_id', $contact['company_id'])->where('contact_id', $contact['id'])->whereKeyNot($tie->id)->whereNull('closed_at')->get() as $old) {
                $this->end($old, $actor);
            }
            $this->audit->record('servicedesk.portal_invited', $tie, ['company_id' => $tie->company_id, 'contact_id' => $tie->contact_id, 'user_id' => $user->id, 'sees_all' => $seesAll], $actor);

            return [$tie->setRelation('user', $user), ! $works];
        }, 3);
        $this->send($tie, $new, $actor, $refuse);

        return $tie;
    }

    /** The person behind the address set a password by the link of an invitation. */
    public function accepted(User $user): void
    {
        if ($user->user_type === UserType::Portal) {
            foreach (PortalAccount::query()->where('user_id', $user->id)->whereNull('confirmed_at')->whereNull('closed_at')->get() as $tie) {
                $this->confirm($tie, $user);
            }
        }
    }

    public function confirm(PortalAccount $tie, User $user): void
    {
        abort_if($tie->user_id !== $user->id || $tie->closed_at !== null || ! $this->companies->isActive($tie->company_id), 404);
        if ($tie->confirmed_at === null) {
            $tie->update(['confirmed_at' => now()]);
            $this->audit->record('servicedesk.portal_confirmed', $tie, ['company_id' => $tie->company_id, 'invited_by' => $tie->invited_by], $user);
        }
    }

    public function seeAll(PortalAccount $tie, bool $all, User $actor): void
    {
        if ($tie->sees_all !== $all) {
            $tie->update(['sees_all' => $all]);
            $this->audit->record('servicedesk.portal_sees_changed', $tie, ['company_id' => $tie->company_id, 'user_id' => $tie->user_id, 'from' => $all ? 'own' : 'all', 'to' => $all ? 'all' : 'own'], $actor);
        }
    }

    /** Closes the account for this customer; open requests go to another contact of the customer if one is named. */
    public function close(PortalAccount $tie, ?string $newContactId, User $actor): void
    {
        if ($newContactId !== null && ($newContactId === $tie->contact_id || ($this->contacts->find($newContactId)['company_id'] ?? null) !== $tie->company_id)) {
            throw ValidationException::withMessages(['contact_id' => __('servicedesk:errors.contact')]);
        }
        DB::transaction(function () use ($tie, $newContactId, $actor): void {
            $locked = PortalAccount::query()->lockForUpdate()->findOrFail($tie->id);
            if ($locked->closed_at !== null) {
                return;
            }
            $this->end($locked, $actor);
            if ($newContactId !== null) {
                $moved = ServiceRequest::query()->where('company_id', $locked->company_id)->where('public_status', '!=', 'solved')
                    ->where(fn ($q) => $q->where('contact_id', $locked->contact_id)->orWhere(fn ($w) => $w->whereNull('contact_id')->where('requester_id', $locked->user_id)))->get();
                foreach ($moved as $request) {
                    $request->update(['contact_id' => $newContactId]);
                    app(History::class)->add($request, 'contact_changed', $actor);
                }
            }
        }, 3);
    }

    /** All accounts of a customer the company no longer works with. */
    public function closeAll(string $companyId, User $actor): void
    {
        foreach (PortalAccount::query()->where('company_id', $companyId)->whereNull('closed_at')->get() as $tie) {
            $this->end($tie, $actor);
        }
    }

    /** @return array{0: string|null, 1: string|null, 2: bool} address, language and whether the person has an account that works, for a mail about a request; no address: nobody to write to */
    public function recipient(ServiceRequest $request): array
    {
        $tie = PortalAccount::query()->where('company_id', $request->company_id)
            ->where(fn ($q) => $request->contact_id === null ? $q->where('user_id', $request->requester_id) : $q->where('contact_id', $request->contact_id))
            ->with('user')->orderByRaw('case when closed_at is null then 0 else 1 end')->orderByDesc('id')->first();
        if ($tie?->closed_at !== null) {
            return [null, null, false];
        }
        if ($tie?->confirmed_at !== null && $tie->user !== null) {
            return [$tie->user->email, $tie->user->preferredLocale(), true];
        }
        $contact = $request->contact_id === null ? null : $this->contacts->find($request->contact_id);

        return [$contact['email'] ?? null, $this->language($request->company_id), false];
    }

    private function end(PortalAccount $tie, User $actor): void
    {
        $tie->update(['closed_at' => now()]);
        $user = User::query()->lockForUpdate()->findOrFail($tie->user_id);
        if (PortalAccount::query()->where('user_id', $user->id)->whereNull('closed_at')->doesntExist() && $user->deactivated_at === null) {
            // Ends every session, and signing in answers as to a wrong password.
            $user->forceFill(['deactivated_at' => now()])->save();
            $this->sessions->endAll($user);
            $this->tokens->forget($user);
        }
        $this->audit->record('servicedesk.portal_closed', $tie, ['company_id' => $tie->company_id, 'contact_id' => $tie->contact_id, 'user_id' => $user->id, 'account_closed' => $user->deactivated_at !== null], $actor);
    }

    private function account(string $name, string $email, string $companyId): User
    {
        $user = User::query()->forceCreate(['name' => $name, 'email' => $email, 'password' => Str::random(64), 'email_verified_at' => now(), 'user_type' => UserType::Portal, 'locale' => $this->language($companyId)]);
        $this->roles->assign($user, Role::query()->where('key', 'customer')->firstOrFail());
        app(Permissions::class)->flush();

        return $user;
    }

    /** Pages and mails start in the language of the documents of the customer (S-1975). */
    private function language(string $companyId): ?string
    {
        $locale = $this->companies->billing($companyId, now()->toDateString())['document_locale'] ?? null;

        return $locale === null ? null : $this->languages->official($locale);
    }

    /** @param callable(string): never $refuse */
    private function send(PortalAccount $tie, bool $new, User $actor, callable $refuse): void
    {
        $user = $tie->user ?? throw new \LogicException('A tie has an account.');
        $company = $this->companies->names([$tie->company_id])[$tie->company_id] ?? '';
        if (! $new) {
            $user->notify(new PortalInvitation(null, $actor->name, $company, route('portal.confirm.show', $tie->id, false)));

            return;
        }
        $status = Password::broker('invites')->sendResetLink(['email' => $user->email], fn (User $to, string $token) => $to->notify(new PortalInvitation($token, $actor->name, $company)));
        if ($status !== Password::RESET_LINK_SENT) {
            $refuse($status === Password::RESET_THROTTLED ? 'invited_just_now' : 'mail_failed');
        }
    }

    /** @return array{contact_id: string|null, name: string, email: string|null, state: string, account: array{id: string, email: string, sees_all: bool, invited_at: string, closed_at: string|null}|null, other_address: bool, open_requests: int} */
    private function row(?string $contactId, string $name, ?string $email, ?PortalAccount $tie, mixed $open): array
    {
        $address = $tie->user->email ?? '';

        return [
            'contact_id' => $contactId, 'name' => $name, 'email' => $email,
            'state' => match (true) {
                $tie === null => 'none',
                $tie->closed_at !== null => 'closed',
                $tie->confirmed_at !== null => 'active',
                default => 'invited',
            },
            'account' => $tie === null ? null : ['id' => $tie->id, 'email' => $address, 'sees_all' => $tie->sees_all, 'invited_at' => $tie->invited_at->toIso8601String(), 'closed_at' => $tie->closed_at?->toIso8601String()],
            // The account keeps its address; whether the new one is invited is up to a person.
            'other_address' => $contactId !== null && $tie !== null && $tie->closed_at === null && $email !== null && $email !== $address,
            'open_requests' => is_numeric($open) ? (int) $open : 0,
        ];
    }
}
