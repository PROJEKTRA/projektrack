<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Auth\LoginThrottle;
use App\Auth\PasswordTokens;
use App\Auth\Sessions;
use App\Authorization\ChangeableUsers;
use App\Authorization\InvalidRoleChange;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EmailWasChanged;
use App\Notifications\InvitationLink;
use App\Notifications\PasswordWasSet;
use App\SharedLinks\SharedLinks;
use App\Support\Lists;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use App\Users\PersonReturned;
use App\Users\UserLinks;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Admin > Users (S-0931): invite people with roles, change their roles. Nobody
 * hands out or takes away a role that holds more than they hold themselves.
 */
class UserController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly ChangeableUsers $users) {}

    public function index(Request $request, LoginThrottle $throttle, UserLinks $links): Response
    {
        $actor = $this->currentUser($request);
        $roles = $this->roles();
        $allowed = $this->users->handOut($actor, Lists::strings($roles->pluck('id')));
        $held = DB::table('user_roles')->where('tenant_id', $actor->tenant_id)->get(['user_id', 'role_id'])->groupBy('user_id');
        // Invitations not used yet, open or past their 7 days (BL-071).
        $invited = DB::table('invitation_tokens')->where('tenant_id', $actor->tenant_id)->pluck('email')->flip();

        $page = User::query()->orderBy('name')->orderBy('id')->paginate(100);
        $ids = array_values(array_filter($page->getCollection()->pluck('id')->all(), is_string(...)));
        // The last sign-in of each person on the page, from the audit log.
        $lastLogin = AuditEntry::query()->where('action', 'auth.login')->whereIn('actor_id', $ids)
            ->groupBy('actor_id')->selectRaw('actor_id, max(occurred_at) as at')->pluck('at', 'actor_id');
        // Invited, but never acted themselves: the invitation is unused even after its link ran out (QA-61).
        $unused = array_flip($this->unusedInvitations($ids));

        return Inertia::render('admin/Users', [
            'users' => $page->through(fn (User $u): array => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'type' => $u->user_type->value, 'two_factor' => $u->two_factor_confirmed_at !== null, 'portal' => $u->user_type === UserType::Portal,
                'active' => $u->deactivated_at === null,
                'anonymous' => $u->anonymized_at !== null,
                // Seconds left of a sign-in lock after failed attempts (BL-005); 0 when none.
                'locked_seconds' => $throttle->accountLock($u->email),
                'invitation_open' => $invited->has($u->email) || isset($unused[$u->id]),
                'last_login' => is_string($lastLogin->get($u->id)) ? CarbonImmutable::parse($lastLogin->get($u->id), 'UTC')->toIso8601ZuluString() : null,
                'roles' => $held->get($u->id)?->pluck('role_id')->all() ?? [],
                // Links of modules, such as the hourly rate (BL-071); none for portal users or leavers.
                'links' => $u->user_type !== UserType::Portal && $u->deactivated_at === null ? $links->for($actor, $u) : [],
            ]),
            'roles' => $roles->map(fn (Role $r): array => ['value' => $r->id, 'text' => $r->name_string !== null ? __($r->name_string) : $r->key, 'allowed' => in_array($r->id, $allowed, true)])->all(),
        ]);
    }

    public function store(Request $request, RoleManager $manager, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $actor = $this->currentUser($request);
        // As sign-in compares it.
        $request->merge(['email' => Str::lower(trim($request->string('email')->toString()))]);
        /** @var array{name: string, email: string, roles: list<string>} $data */
        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'max:254', 'email:rfc', Rule::unique('users', 'email')->where('tenant_id', $tenant->id())],
            'roles' => ['required', 'list', 'min:1', 'max:10'],
            'roles.*' => ['ulid', 'distinct'],
        ])->validate();
        $roles = $this->chosen($actor, $data['roles']);

        $user = DB::transaction(function () use ($data, $roles, $manager, $audit, $actor): User {
            app(PlanLimit::class)->ensureRoom();
            app(PlanLimit::class)->ensureMails('email');
            // No usable password: the person sets one through the mailed link,
            // which only reaches this address, so the address counts as verified.
            $user = User::query()->forceCreate(['name' => $data['name'], 'email' => $data['email'], 'password' => Hash::make(Str::random(64)), 'email_verified_at' => now()]);
            foreach ($roles as $role) {
                $manager->assign($user, $role, $actor);
            }
            $audit->record('users.invited', $user, ['roles' => $roles->pluck('key')->all()], $actor);

            return $user;
        });
        $sent = $this->invite($user, $actor);
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($sent ? 'core:users.invited' : 'core:users.invited_no_mail')]);

        return to_route('admin.users.index');
    }

    /**
     * A new invitation, for example after the 7 days of the first one passed
     * (BL-071). Never to a deactivated person; audited.
     */
    public function reinvite(Request $request, string $user, AuditLog $audit, PasswordTokens $tokens): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);
        abort_if($person->deactivated_at !== null || $person->user_type === UserType::Portal, 403);
        // Only while the invitation is not used: never a 7 day link for an account with a password (SEC-39).
        abort_unless($tokens->invitationOpen($person) || $this->unusedInvitations([$person->id]) !== [], 403);
        app(PlanLimit::class)->ensureMails('email');
        $status = $this->send($person, $actor);
        $sent = $status === Password::RESET_LINK_SENT;
        $audit->record('users.invited_again', $person, ['sent' => $sent], $actor);
        $message = match (true) {
            $sent => 'core:users.invited',
            $status === Password::RESET_THROTTLED => 'core:users.invite_throttled',
            default => 'core:users.invited_no_mail',
        };
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($message)]);

        return to_route('admin.users.index');
    }

    /**
     * People invited here who never acted themselves (no sign-in, no accepted
     * invitation, no password reset): the audit log records every such step
     * with the person as actor. Their link may have run out and been deleted.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function unusedInvitations(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $invited = array_filter(AuditEntry::query()->where('action', 'users.invited')->where('subject_type', 'users')->whereIn('subject_id', $ids)->pluck('subject_id')->all(), is_string(...));
        $acted = array_filter(AuditEntry::query()->whereIn('actor_id', $invited)->distinct()->pluck('actor_id')->all(), is_string(...));
        // A password an administrator set ends the invitation too (QA-62).
        $set = array_filter(AuditEntry::query()->where('action', 'users.password_set')->where('subject_type', 'users')->whereIn('subject_id', $invited)->pluck('subject_id')->all(), is_string(...));

        return array_values(array_diff(array_unique($invited), $acted, $set));
    }

    /** The invitation mail with a link of 7 days, from its own token table (S-0931, BL-071). */
    private function invite(User $person, User $actor): bool
    {
        return $this->send($person, $actor) === Password::RESET_LINK_SENT;
    }

    /** The broker's status: sent, throttled (one a minute per person, SEC-42) or not sent. */
    private function send(User $person, User $actor): string
    {
        $roles = Role::query()->whereIn('id', DB::table('user_roles')->where('tenant_id', $person->tenant_id)->where('user_id', $person->id)->pluck('role_id'))->orderBy('id')->get()
            ->map(fn (Role $r): string => $r->name_string ?? $r->key)->all();
        $roles = array_values($roles);

        return Password::broker('invites')->sendResetLink(['email' => $person->email], function (User $user, string $token) use ($actor, $roles): void {
            $user->notify(new InvitationLink($token, $actor->name, $roles));
        });
    }

    public function update(Request $request, string $user, RoleManager $manager, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = User::query()->findOrFail($user);
        abort_if($person->id === $actor->id || $person->user_type === UserType::Portal || $person->anonymized_at !== null, 403);
        if ($request->has('email')) {
            // As sign-in compares it.
            $request->merge(['email' => Str::lower(trim($request->string('email')->toString()))]);
        }
        /** @var array{roles: list<string>, name?: string, email?: string} $data */
        $data = Validator::make($request->all(), [
            'roles' => ['present', 'list', 'max:10'], 'roles.*' => ['ulid', 'distinct'],
            // Name and address are optional, so a change of roles alone keeps working (QA-61).
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'email' => ['sometimes', 'required', 'string', 'max:254', 'email:rfc', Rule::unique('users', 'email')->where('tenant_id', $tenant->id())->ignore($person->id)],
        ])->validate();
        if (isset($data['name']) || isset($data['email'])) {
            $this->changeDetails($this->changeable($actor, $person->id), $data, $actor, $audit);
        }
        $held = array_values(array_filter(DB::table('user_roles')->where('tenant_id', $actor->tenant_id)->where('user_id', $person->id)->pluck('role_id')->all(), is_string(...)));
        $add = $this->chosen($actor, array_values(array_diff($data['roles'], $held)));
        $remove = $this->chosen($actor, array_values(array_diff($held, $data['roles'])));

        try {
            DB::transaction(function () use ($add, $remove, $person, $manager, $actor): void {
                foreach ($add as $role) {
                    $manager->assign($person, $role, $actor);
                }
                foreach ($remove as $role) {
                    $manager->revoke($person, $role, $actor);
                }
            });
        } catch (InvalidRoleChange) {
            throw ValidationException::withMessages(['roles' => __('core:users.last_admin')]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.saved')]);

        return to_route('admin.users.index');
    }

    /**
     * Name and address of a person (QA-61). A new address ends the open links
     * of the old one (User model), must be confirmed again unless the
     * invitation is still unused, and the old address hears of it.
     *
     * @param  array{name?: string, email?: string}  $data
     */
    private function changeDetails(User $person, array $data, User $actor, AuditLog $audit): void
    {
        $former = $person->email;
        $person->fill(array_intersect_key($data, ['name' => true, 'email' => true]));
        if ($person->isDirty('email')) {
            $person->email_verified_at = $this->unusedInvitations([$person->id]) !== [] ? Carbon::now() : null;
        }
        // Field names only, never the old or new values.
        $changed = array_values(array_intersect(['name', 'email'], array_keys($person->getDirty())));
        if ($changed === []) {
            return;
        }
        DB::transaction(function () use ($person, $changed, $actor, $audit): void {
            abort_if(User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail()->anonymized_at !== null, 403);
            $person->save();
            $audit->record('users.updated', $person, ['fields' => $changed], $actor);
        });
        if ($person->email !== $former) {
            try {
                Notification::route('mail', $former)->notify(new EmailWasChanged($person));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * A link to set a new password, as "Forgot password" sends it (QA-61). The
     * administrator never sees the password. Audited.
     */
    public function passwordLink(Request $request, string $user, AuditLog $audit): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);
        abort_if($person->deactivated_at !== null || $person->user_type === UserType::Portal, 403);
        $status = Password::broker('users')->sendResetLink(['email' => $person->email]);
        $sent = $status === Password::RESET_LINK_SENT;
        $audit->record('users.password_link_sent', $person, ['sent' => $sent], $actor);
        $message = match (true) {
            $sent => 'core:users.password_link_sent',
            $status === Password::RESET_THROTTLED => 'core:users.invite_throttled',
            default => 'core:users.password_link_failed',
        };
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($message)]);

        return to_route('admin.users.index');
    }

    /**
     * Set a temporary password (QA-62), for a person whose invitation did not
     * reach them. The account is active at once; the invitation and every link
     * end, as do the person's sessions. At the next sign-in the person chooses
     * an own password before anything else. Audited without the password.
     */
    public function setPassword(Request $request, string $user, AuditLog $audit, Sessions $sessions): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);
        abort_if($person->deactivated_at !== null || $person->user_type === UserType::Portal, 403);
        $request->validate(['password' => $this->passwordRules()]);
        $password = $request->string('password')->toString();
        // Only an invitation nobody used confirms the address; an account in
        // use keeps its state (an address changed and not yet confirmed).
        $invited = $this->unusedInvitations([$person->id]) !== [];

        DB::transaction(function () use ($person, $password, $invited, $audit, $actor, $sessions): void {
            $person->forceFill([
                'password' => $password,
                'must_change_password' => true,
                'email_verified_at' => $person->email_verified_at ?? ($invited ? Carbon::now() : null),
            ])->save();
            $sessions->endAll($person);
            $audit->record('users.password_set', $person, [], $actor);
        });
        // The person always hears of it, so a password set behind their back
        // does not go unnoticed (credential change notice).
        try {
            $person->notify(new PasswordWasSet($person));
        } catch (Throwable $e) {
            report($e);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.password_set')]);

        return to_route('admin.users.index');
    }

    /**
     * Delete a person (QA-61), for example an invitation sent to a wrong
     * address. Booked time and issued documents keep their people: such a
     * person is refused and can be deactivated instead.
     */
    public function destroy(Request $request, string $user, RoleManager $manager, AuditLog $audit, PasswordTokens $tokens): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);

        try {
            DB::transaction(function () use ($person, $manager, $audit, $actor, $tokens): void {
                if ($manager->isOnlyAdministrator($person)) {
                    throw ValidationException::withMessages(['user' => __('core:users.last_admin')]);
                }
                $tokens->forget($person);
                $audit->record('users.deleted', $person, [], $actor);
                $person->delete();
            });
        } catch (QueryException) {
            throw ValidationException::withMessages(['user' => __('core:users.in_use')]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.deleted')]);

        return to_route('admin.users.index');
    }

    /**
     * A leaver (BL-033): no sign-in from now on; every session, API token and
     * shared link of the person ends at once. The data stays, and the license
     * no longer counts the person (ADR-0003).
     */
    public function deactivate(Request $request, string $user, RoleManager $manager, Sessions $sessions, SharedLinks $links, AuditLog $audit): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);

        DB::transaction(function () use ($person, $manager, $sessions, $links, $audit, $actor): void {
            $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            if ($locked->deactivated_at !== null) {
                return;
            }
            if ($manager->isOnlyAdministrator($locked)) {
                throw ValidationException::withMessages(['user' => __('core:users.last_admin')]);
            }
            $locked->forceFill(['deactivated_at' => now()])->save();
            $sessions->endAll($locked);
            $links->revokeAllBy($locked, $actor);
            $audit->record('users.deactivated', $locked, [], $actor);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.deactivated')]);

        return to_route('admin.users.index');
    }

    public function reactivate(Request $request, string $user, AuditLog $audit): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);

        DB::transaction(function () use ($person, $audit, $actor): void {
            $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            // Made anonymous at the same moment: nobody comes back from that (S-1766).
            abort_if($locked->anonymized_at !== null, 403);
            if ($locked->deactivated_at === null) {
                return;
            }
            app(PlanLimit::class)->ensureRoom();
            $left = $locked->deactivated_at;
            $locked->forceFill(['deactivated_at' => null])->save();
            event(new PersonReturned($locked, $left, $actor));
            $audit->record('users.reactivated', $locked, [], $actor);
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.reactivated')]);

        return to_route('admin.users.index');
    }

    /**
     * Lift the sign-in lock after failed attempts (BL-005), as
     * `projektrack:auth:unlock` does. Audited with the actor, never the address.
     */
    public function unlock(Request $request, string $user, LoginThrottle $throttle, AuditLog $audit): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = $this->changeable($actor, $user);
        $throttle->lift($person->email);
        $audit->record('auth.unlocked', $person, [], $actor);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.unlocked')]);

        return to_route('admin.users.index');
    }

    /** Never the own account, and nobody whose roles hold more than the actor holds. */
    private function changeable(User $actor, string $id): User
    {
        return $this->users->find($actor, $id);
    }

    /** @return Collection<int, Role> */
    private function roles(): Collection
    {
        return Role::query()->where('is_portal', false)->orderBy('id')->get();
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Role>
     */
    private function chosen(User $actor, array $ids): Collection
    {
        $roles = $this->roles()->whereIn('id', $ids)->values();
        abort_if($roles->count() !== count($ids), 404);
        abort_if($roles->contains(fn (Role $r): bool => ! $this->mayHandOut($actor, $r)), 403);

        return $roles;
    }

    private function mayHandOut(User $actor, Role $role): bool
    {
        return $this->users->mayHandOut($actor, $role);
    }
}
