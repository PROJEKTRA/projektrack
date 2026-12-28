<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Auth\LoginThrottle;
use App\Auth\Passkeys\UserPasskey;
use App\Auth\PasswordTokens;
use App\Auth\Sessions;
use App\Authorization\ChangeableUsers;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PasswordWasSet;
use App\Support\Lists;
use App\Support\TableFile;
use App\Users\Departments;
use App\Users\InvitationChoices;
use App\Users\People;
use App\Users\PeopleList;
use App\Users\UserLinks;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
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

    public function __construct(private readonly ChangeableUsers $users, private readonly People $people) {}

    public function index(Request $request, LoginThrottle $throttle, UserLinks $links, InvitationChoices $choices, Departments $groups): Response|RedirectResponse
    {
        $actor = $this->currentUser($request);
        $roles = $this->people->roles();
        $allowed = $this->users->handOut($actor, Lists::strings($roles->pluck('id')));
        $held = DB::table('user_roles')->where('tenant_id', $actor->tenant_id)->get(['user_id', 'role_id'])->groupBy('user_id');
        // Invitations not used yet, open or past their 7 days (BL-071).
        $invited = DB::table('invitation_tokens')->where('tenant_id', $actor->tenant_id)->pluck('email')->flip();

        $search = $request->string('q')->trim()->limit(100, '')->toString();
        $departments = array_map(fn (array $d): array => ['id' => $d['id'], 'name' => $d['name']], $groups->all());
        $department = Departments::chosen($request->query('department_id'), $departments);
        $page = $this->people->page($search, $department);
        if ($page->isEmpty() && $page->currentPage() > 1) {
            // The last one of the page was deleted, or is no longer found.
            return redirect()->to($page->url($page->lastPage()));
        }
        $ids = array_values(array_map(fn (User $u): string => $u->id, $page->items()));
        // The last sign-in of each person on the page, from the audit log.
        $lastLogin = AuditEntry::query()->where('action', 'auth.login')->whereIn('actor_id', $ids)
            ->groupBy('actor_id')->selectRaw('actor_id, max(occurred_at) as at')->pluck('at', 'actor_id');
        // Invited, but never acted themselves: the invitation is unused even after its link ran out (QA-61).
        $unused = array_flip($this->people->unusedInvitations($ids));

        $passkeys = UserPasskey::query()->whereIn('user_id', $ids)->get(['user_id'])->keyBy('user_id');

        return Inertia::render('admin/Users', [
            'departments' => $departments,
            'department' => $department,
            'users' => $page->through(fn (User $u): array => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'type' => $u->user_type->value, 'two_factor' => $u->two_factor_confirmed_at !== null, 'passkeys' => $passkeys->has($u->id), 'portal' => $u->user_type === UserType::Portal, 'department_id' => $u->department_id,
                'active' => $u->deactivated_at === null,
                'anonymous' => $u->anonymized_at !== null,
                // Seconds left of a sign-in lock after failed attempts (BL-005); 0 when none.
                'locked_seconds' => $throttle->accountLock($u->email),
                'invitation_open' => $invited->has($u->email) || isset($unused[$u->id]),
                'last_login' => is_string($lastLogin->get($u->id)) ? CarbonImmutable::parse($lastLogin->get($u->id), 'UTC')->toIso8601ZuluString() : null,
                'roles' => $held->get($u->id)?->pluck('role_id')->all() ?? [],
                'skills' => $u->skills, 'languages' => $u->languages,
                // Links of modules, such as the hourly rate (BL-071); none for portal users or leavers.
                'links' => $u->user_type !== UserType::Portal && $u->deactivated_at === null ? $links->for($actor, $u) : [],
            ]),
            'roles' => $roles->map(fn (Role $r): array => ['value' => $r->id, 'text' => $r->label(), 'own' => ! $r->is_system, 'allowed' => in_array($r->id, $allowed, true)])->all(),
            'q' => $search,
            // Skills and languages already used, for the window that notes them (S-1813).
            'words' => Inertia::optional(fn (): array => $this->people->words()),
            // What modules add to an invitation, such as the projects (S-1789): asked for when its window opens, as there can be many.
            'choices' => Inertia::optional(fn (): array => $choices->offers($actor)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [, $sent] = $this->people->invite($this->currentUser($request), $request->all());
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($sent ? 'core:users.invited' : 'core:users.invited_no_mail')]);

        return self::toList();
    }

    /** What a list of people would do (S-1801); nothing is saved or sent. */
    public function checkList(Request $request, PeopleList $list): RedirectResponse
    {
        Inertia::flash('peopleList', $list->check($this->file($request), $this->currentUser($request)));

        return back();
    }

    public function storeList(Request $request, PeopleList $list): RedirectResponse
    {
        $result = $list->invite($this->file($request), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.list_done', ['count' => $result['new']])]);

        return self::toList();
    }

    private function file(Request $request): string
    {
        $request->validate(['file' => ['required', 'file', 'max:'.TableFile::MAX_KILOBYTES]]);
        $file = $request->file('file');

        return $file instanceof UploadedFile ? (string) $file->get() : '';
    }

    /** A new invitation, for example after the 7 days of the first one passed (BL-071). */
    public function reinvite(Request $request, string $user): RedirectResponse
    {
        $status = $this->people->inviteAgain($this->currentUser($request), $user);
        $sent = $status === Password::RESET_LINK_SENT;
        $message = match (true) {
            $sent => 'core:users.invited',
            $status === Password::RESET_THROTTLED => 'core:users.invite_throttled',
            default => 'core:users.invited_no_mail',
        };
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($message)]);

        return self::toList();
    }

    public function update(Request $request, string $user): RedirectResponse
    {
        $this->people->change($this->currentUser($request), $user, $request->all());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.saved')]);

        return self::toList();
    }

    /** Skills and languages (S-1813). */
    public function describe(Request $request, string $user): RedirectResponse
    {
        $this->people->describe($this->currentUser($request), $user, $request->all());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.saved')]);

        return self::toList();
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

        return self::toList();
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
        $invited = $this->people->unusedInvitations([$person->id]) !== [];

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

        return self::toList();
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

        return self::toList();
    }

    /** A leaver (BL-033): no sign-in from now on. */
    public function deactivate(Request $request, string $user): RedirectResponse
    {
        $this->people->deactivate($this->currentUser($request), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.deactivated')]);

        return self::toList();
    }

    public function reactivate(Request $request, string $user): RedirectResponse
    {
        $this->people->reactivate($this->currentUser($request), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:users.reactivated')]);

        return self::toList();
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

        return self::toList();
    }

    /** The list with the same search, department and page, else the whole one. */
    private static function toList(): RedirectResponse
    {
        $list = route('admin.users.index');

        return strtok(url()->previous(), '?') === $list ? back() : redirect()->to($list);
    }

    /** Never the own account, and nobody whose roles hold more than the actor holds. */
    private function changeable(User $actor, string $id): User
    {
        return $this->users->find($actor, $id);
    }
}
