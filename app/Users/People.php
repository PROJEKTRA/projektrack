<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Audit\AuditLog;
use App\Auth\PasswordTokens;
use App\Auth\Sessions;
use App\Authorization\ChangeableUsers;
use App\Authorization\InvalidRoleChange;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EmailWasChanged;
use App\Notifications\InvitationLink;
use App\SharedLinks\SharedLinks;
use App\Support\Contains;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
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
use Throwable;

/**
 * The people of the company: invite, change, deactivate (S-0931). The page Admin > Users and the API do it
 * the same way. Nobody hands out or takes away a role that holds more than they hold themselves.
 */
final readonly class People
{
    public function __construct(
        private ChangeableUsers $users,
        private RoleManager $manager,
        private AuditLog $audit,
        private PlanLimit $plan,
        private TenantContext $tenant,
        private PasswordTokens $tokens,
        private Sessions $sessions,
        private SharedLinks $links,
        private InvitationChoices $choices,
    ) {}

    /** @return Collection<int, Role> the roles a person of the company can have */
    public function roles(): Collection
    {
        return Role::query()->where('is_portal', false)->orderBy('id')->get();
    }

    /**
     * Invite a person with roles, and with what modules add, such as projects (S-1789).
     *
     * @param  array<mixed>  $input
     * @return array{0: User, 1: bool} the person, and whether the mail was sent
     *
     * @throws ValidationException
     */
    public function invite(User $actor, array $input): array
    {
        [$user, $lines] = $this->create($actor, $input);

        return [$user, $this->send($user, $actor, $lines) === Password::RESET_LINK_SENT];
    }

    /**
     * Everything of an invitation besides the mail.
     *
     * @param  array<mixed>  $input
     * @return array{0: User, 1: list<array{0: string, 1: array<string, string>}>} the person, and the lines modules add to the mail
     *
     * @throws ValidationException
     */
    public function create(User $actor, array $input): array
    {
        $data = $this->checked($input);
        $roles = $this->chosen($actor, $data['roles']);

        return DB::transaction(function () use ($data, $roles, $actor, $input): array {
            $this->plan->ensureRoom();
            $this->plan->ensureMails('email');
            // No usable password: the person sets one through the mailed link,
            // which only reaches this address, so the address counts as verified.
            // The same random value for all of a list: nobody knows it, and each hash takes its time.
            static $password;
            $user = User::query()->forceCreate(['name' => $data['name'], 'email' => $data['email'], 'password' => $password ??= Hash::make(Str::random(64)), 'email_verified_at' => now(), 'asks_profile' => true]);
            foreach ($roles as $role) {
                $this->manager->assign($user, $role, $actor);
            }
            $this->audit->record('users.invited', $user, ['roles' => $roles->pluck('key')->all()], $actor);

            // One refusal there, and nobody is invited.
            return [$user, $this->choices->give($actor, $user, $input)];
        });
    }

    /**
     * What an invitation may say; whether the person may give the roles is asked when it is made.
     *
     * @param  array<mixed>  $input
     * @return array{name: string, email: string, roles: list<string>}
     *
     * @throws ValidationException
     */
    public function checked(array $input): array
    {
        /** @var array{name: string, email: string, roles: list<string>} $data */
        $data = Validator::make(self::lower($input), [
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'max:254', 'email:rfc', Rule::unique('users', 'email')->where('tenant_id', $this->tenant->id())],
            'roles' => ['required', 'list', 'min:1', 'max:10'],
            'roles.*' => ['ulid', 'distinct'],
        ])->validate();

        return $data;
    }

    /**
     * A new invitation, for example after the 7 days of the first one passed
     * (BL-071). Never to a deactivated person; audited.
     *
     * @return string the status of the password broker
     */
    public function inviteAgain(User $actor, string $id): string
    {
        $person = $this->users->find($actor, $id);
        abort_if($person->deactivated_at !== null || $person->user_type === UserType::Portal, 403);
        // Only while the invitation is not used: never a 7 day link for an account with a password (SEC-39).
        abort_unless($this->tokens->invitationOpen($person) || $this->unusedInvitations([$person->id]) !== [], 403);
        $this->plan->ensureMails('email');
        $status = $this->send($person, $actor);
        $this->audit->record('users.invited_again', $person, ['sent' => $status === Password::RESET_LINK_SENT], $actor);

        return $status;
    }

    /**
     * People invited here who never acted themselves (no sign-in, no accepted
     * invitation, no password reset): the audit log records every such step
     * with the person as actor. Their link may have run out and been deleted.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function unusedInvitations(array $ids): array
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

    /**
     * The invitation mail with a link of 7 days, from its own token table (S-0931, BL-071).
     *
     * @param  list<array{0: string, 1: array<string, string>}>  $lines  further lines: string and arguments
     * @return string the broker's status: sent, throttled (one a minute per person, SEC-42) or not sent
     */
    public function send(User $person, User $actor, array $lines = []): string
    {
        $roles = array_values(Role::query()->whereIn('id', DB::table('user_roles')->where('tenant_id', $person->tenant_id)->where('user_id', $person->id)->pluck('role_id'))->orderBy('id')->get()
            ->map(fn (Role $r): string => $r->name ?? $r->name_string ?? $r->key)->all());

        return Password::broker('invites')->sendResetLink(['email' => $person->email], function (User $user, string $token) use ($actor, $roles, $lines): void {
            $user->notify(new InvitationLink($token, $actor->name, $roles, $lines));
        });
    }

    /**
     * Roles, name and address of a person. Name and address are optional, so a change of roles alone
     * keeps working (QA-61).
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public function change(User $actor, string $id, array $input): User
    {
        $person = $this->known()->findOrFail($id);
        abort_if($person->id === $actor->id || $person->user_type === UserType::Portal || $person->anonymized_at !== null, 403);
        /** @var array{roles: list<string>, name?: string, email?: string} $data */
        $data = Validator::make(self::lower($input), [
            'roles' => ['present', 'list', 'max:10'], 'roles.*' => ['ulid', 'distinct'],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'email' => ['sometimes', 'required', 'string', 'max:254', 'email:rfc', Rule::unique('users', 'email')->where('tenant_id', $this->tenant->id())->ignore($person->id)],
        ])->validate();
        if (isset($data['name']) || isset($data['email'])) {
            $this->changeDetails($this->users->find($actor, $person->id), $data, $actor);
        }
        $held = array_values(array_filter(DB::table('user_roles')->where('tenant_id', $actor->tenant_id)->where('user_id', $person->id)->pluck('role_id')->all(), is_string(...)));
        $add = $this->chosen($actor, array_values(array_diff($data['roles'], $held)));
        $remove = $this->chosen($actor, array_values(array_diff($held, $data['roles'])));

        try {
            DB::transaction(function () use ($add, $remove, $person, $actor): void {
                foreach ($add as $role) {
                    $this->manager->assign($person, $role, $actor);
                }
                foreach ($remove as $role) {
                    $this->manager->revoke($person, $role, $actor);
                }
            });
        } catch (InvalidRoleChange) {
            throw ValidationException::withMessages(['roles' => __('core:users.last_admin')]);
        }

        return $person;
    }

    /**
     * The people in the order of their names, found by name, address, skill or language (S-1813).
     *
     * @return LengthAwarePaginator<int, User>
     */
    public function page(string $search, ?string $departmentId = null): LengthAwarePaginator
    {
        $query = $this->known()->when($departmentId !== null, fn (Builder $q) => $q->where('department_id', $departmentId))->orderBy('name')->orderBy('id');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                foreach (['name', 'email', 'skills', 'languages'] as $column) {
                    $q->orWhere(fn (Builder $or) => Contains::where($or, $column, $search));
                }
            });
        }

        return $query->paginate(100)->withQueryString();
    }

    /** @return Builder<User> people, without the accounts that belong to nobody (S-2006) */
    public function known(): Builder
    {
        return User::query()->where('user_type', '!=', UserType::Service);
    }

    /**
     * Skills and languages of a person (S-1813), also the own ones: they give no rights.
     *
     * @param  array<mixed>  $input  "skills" and "languages"; what is left out stays
     *
     * @throws ValidationException
     */
    public function describe(User $actor, string $id, array $input): User
    {
        $person = $this->known()->findOrFail($id);
        abort_if($person->user_type === UserType::Portal || $person->anonymized_at !== null, 403);
        $words = ['sometimes', 'list', 'max:30'];
        $word = ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'];
        /** @var array{skills?: list<string>, languages?: list<string>} $data */
        $data = Validator::make($input, ['skills' => $words, 'skills.*' => $word, 'languages' => $words, 'languages.*' => $word])->validate();
        foreach ($data as $field => $given) {
            $unique = [];
            foreach ($given as $one) {
                $unique[Str::lower(trim($one))] ??= trim($one);
            }
            $person->setAttribute($field, array_values($unique));
        }
        $changed = array_values(array_intersect(['skills', 'languages'], array_keys($person->getDirty())));
        if ($changed !== []) {
            DB::transaction(function () use ($person, $changed, $actor): void {
                // Made anonymous at the same moment: nothing comes back (S-1766).
                abort_if(User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail()->anonymized_at !== null, 403);
                $person->save();
                // Field names only, never the words.
                $this->audit->record('users.updated', $person, ['fields' => $changed], $actor);
            });
        }

        return $person;
    }

    /**
     * First and last day of a person in the company (S-2034), also the own ones: they give no rights and end no
     * account, they only say from when to when there are hours to work.
     *
     * @param  array<mixed>  $input  "first_day" and "last_day", empty for not known; what is left out stays
     *
     * @throws ValidationException
     */
    public function employ(User $actor, string $id, array $input): User
    {
        return DB::transaction(function () use ($actor, $id, $input): User {
            $person = User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($person->user_type === UserType::Portal || $person->anonymized_at !== null, 403);
            $day = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2100-01-01'];
            $given = array_intersect_key(Validator::make($input, ['first_day' => $day, 'last_day' => $day])->validate(), ['first_day' => true, 'last_day' => true]);
            $person->forceFill($given);
            if ($person->first_day !== null && $person->last_day !== null && $person->last_day->lessThan($person->first_day)) {
                throw ValidationException::withMessages(['last_day' => __('core:users.last_day_early')]);
            }
            $changed = array_values(array_intersect(['first_day', 'last_day'], array_keys($person->getDirty())));
            if ($changed !== []) {
                $person->save();
                // Field names only, never the days.
                $this->audit->record('users.updated', $person, ['fields' => $changed], $actor);
            }

            return $person;
        });
    }

    /** @return array{skills: list<string>, languages: list<string>} what is already used in the company, to choose from */
    public function words(): array
    {
        $used = ['skills' => [], 'languages' => []];
        foreach (User::query()->whereNull('anonymized_at')->where(fn (Builder $q) => $q->whereNotNull('skills')->orWhereNotNull('languages'))->get(['id', 'skills', 'languages']) as $person) {
            foreach (['skills' => $person->skills, 'languages' => $person->languages] as $kind => $words) {
                foreach ($words as $word) {
                    $used[$kind][Str::lower($word)] ??= $word;
                }
            }
        }
        ksort($used['skills']);
        ksort($used['languages']);

        return ['skills' => array_values($used['skills']), 'languages' => array_values($used['languages'])];
    }

    /**
     * Name and address of a person (QA-61). A new address ends the open links
     * of the old one (User model), must be confirmed again unless the
     * invitation is still unused, and the old address hears of it.
     *
     * @param  array{name?: string, email?: string}  $data
     */
    private function changeDetails(User $person, array $data, User $actor): void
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
        DB::transaction(function () use ($person, $changed, $actor): void {
            abort_if(User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail()->anonymized_at !== null, 403);
            $person->save();
            $this->audit->record('users.updated', $person, ['fields' => $changed], $actor);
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
     * A leaver (BL-033): no sign-in from now on; every session, API token and
     * shared link of the person ends at once. The data stays, and the license
     * no longer counts the person (ADR-0003).
     */
    public function deactivate(User $actor, string $id): void
    {
        $person = $this->users->find($actor, $id);

        DB::transaction(function () use ($person, $actor): void {
            $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            if ($locked->deactivated_at !== null) {
                return;
            }
            if ($this->manager->isOnlyAdministrator($locked)) {
                throw ValidationException::withMessages(['user' => __('core:users.last_admin')]);
            }
            // Nothing stored while two could approve comes back when one of them leaves (S-1822).
            app(OwnApproval::class)->settle();
            $locked->forceFill(['deactivated_at' => now()])->save();
            $this->sessions->endAll($locked);
            $this->links->revokeAllBy($locked, $actor);
            $this->audit->record('users.deactivated', $locked, [], $actor);
            event(new PersonLeft($locked, $actor));
        });
    }

    /** @throws ValidationException for the last administrator, and for whom booked time or a document names */
    public function delete(User $actor, string $id): void
    {
        $person = $this->users->find($actor, $id);

        try {
            DB::transaction(function () use ($person, $actor): void {
                if ($this->manager->isOnlyAdministrator($person)) {
                    throw ValidationException::withMessages(['user' => __('core:users.last_admin')]);
                }
                event(new PersonDeleting($person));
                $this->tokens->forget($person);
                $this->audit->record('users.deleted', $person, [], $actor);
                $person->delete();
            });
        } catch (QueryException) {
            throw ValidationException::withMessages(['user' => __('core:users.in_use')]);
        }
    }

    /** @throws ValidationException when the plan has no free place */
    public function reactivate(User $actor, string $id): void
    {
        $person = $this->users->find($actor, $id);

        DB::transaction(function () use ($person, $actor): void {
            $locked = User::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            // Made anonymous at the same moment: nobody comes back from that (S-1766).
            abort_if($locked->anonymized_at !== null, 403);
            if ($locked->deactivated_at === null) {
                return;
            }
            $this->plan->ensureRoom();
            $left = $locked->deactivated_at;
            $locked->forceFill(['deactivated_at' => null])->save();
            event(new PersonReturned($locked, $left, $actor));
            $this->audit->record('users.reactivated', $locked, [], $actor);
            app(OwnApproval::class)->returned($locked, $left);
        });
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Role>
     */
    private function chosen(User $actor, array $ids): Collection
    {
        $roles = $this->roles()->whereIn('id', $ids)->values();
        abort_if($roles->count() !== count($ids), 404);
        abort_if($roles->contains(fn (Role $r): bool => ! $this->users->mayHandOut($actor, $r)), 403);

        return $roles;
    }

    /**
     * The address as sign-in compares it.
     *
     * @param  array<mixed>  $input
     * @return array<mixed>
     */
    private static function lower(array $input): array
    {
        return is_string($input['email'] ?? null) ? [...$input, 'email' => Str::lower(trim($input['email']))] : $input;
    }
}
