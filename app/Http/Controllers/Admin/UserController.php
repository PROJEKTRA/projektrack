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
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\InvitationLink;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use App\Users\UserLinks;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Users (S-0931): invite people with roles, change their roles. Nobody
 * hands out or takes away a role that holds more than they hold themselves.
 */
class UserController extends Controller
{
    public function __construct(private readonly ChangeableUsers $users) {}

    public function index(Request $request, LoginThrottle $throttle, UserLinks $links): Response
    {
        $actor = $this->currentUser($request);
        $roles = $this->roles();
        $held = DB::table('user_roles')->where('tenant_id', $actor->tenant_id)->get(['user_id', 'role_id'])->groupBy('user_id');
        // Invitations not used yet, open or past their 7 days (BL-071).
        $invited = DB::table('invitation_tokens')->where('tenant_id', $actor->tenant_id)->pluck('email')->flip();

        $page = User::query()->orderBy('name')->orderBy('id')->paginate(100);
        // The last sign-in of each person on the page, from the audit log.
        $lastLogin = AuditEntry::query()->where('action', 'auth.login')->whereIn('actor_id', $page->getCollection()->pluck('id')->all())
            ->groupBy('actor_id')->selectRaw('actor_id, max(occurred_at) as at')->pluck('at', 'actor_id');

        return Inertia::render('admin/Users', [
            'users' => $page->through(fn (User $u): array => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'type' => $u->user_type->value, 'two_factor' => $u->two_factor_confirmed_at !== null, 'portal' => $u->user_type === UserType::Portal,
                'active' => $u->deactivated_at === null,
                // Seconds left of a sign-in lock after failed attempts (BL-005); 0 when none.
                'locked_seconds' => $throttle->availableIn($u->email),
                'invitation_open' => $invited->has($u->email),
                'last_login' => is_string($lastLogin->get($u->id)) ? CarbonImmutable::parse($lastLogin->get($u->id), 'UTC')->toIso8601ZuluString() : null,
                'roles' => $held->get($u->id)?->pluck('role_id')->all() ?? [],
                // Links of modules, such as the hourly rate (BL-071); none for portal users or leavers.
                'links' => $u->user_type !== UserType::Portal && $u->deactivated_at === null ? $links->for($actor, $u) : [],
            ]),
            'roles' => $roles->map(fn (Role $r): array => ['value' => $r->id, 'text' => $r->name_string !== null ? __($r->name_string) : $r->key, 'allowed' => $this->mayHandOut($actor, $r)])->all(),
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
        abort_unless($tokens->invitationOpen($person), 403);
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

    public function update(Request $request, string $user, RoleManager $manager): RedirectResponse
    {
        $actor = $this->currentUser($request);
        $person = User::query()->findOrFail($user);
        abort_if($person->id === $actor->id || $person->user_type === UserType::Portal, 403);
        /** @var array{roles: list<string>} $data */
        $data = Validator::make($request->all(), ['roles' => ['present', 'list', 'max:10'], 'roles.*' => ['ulid', 'distinct']])->validate();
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
            if ($locked->deactivated_at === null) {
                return;
            }
            $locked->forceFill(['deactivated_at' => null])->save();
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
