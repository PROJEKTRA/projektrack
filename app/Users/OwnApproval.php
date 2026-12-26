<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Audit\AuditLog;
use App\Authorization\ProjectMemberships;
use App\Authorization\UserType;
use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\OwnApprovalEnded;
use App\Settings\Settings;
use App\Support\Lists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A company of one person approves its own time and expenses (S-1822), since nobody else could and an
 * invoice takes approved time only. Off until the person switches it on, and off again for good once
 * somebody else is there who could approve, with whatever license and wherever the right comes from.
 */
final readonly class OwnApproval
{
    public const string SETTING = 'core.own_approval';

    /** Who holds one of them could look at the time or the expenses of somebody else. */
    private const array DECIDES = ['timesheets.approve', 'expenses.approve'];

    public function __construct(private AuditLog $audit, private ProjectMemberships $memberships) {}

    /** Whether nobody else in the company could decide, in the company or in a project. */
    public function alone(User $user): bool
    {
        return $this->others($user)->doesntExist();
    }

    /**
     * The others who could decide. A right of a module that is off counts too: it may be on tomorrow.
     *
     * @return Builder<User>
     */
    private function others(User $user): Builder
    {
        $giving = fn (string $table, string $role): array => Lists::strings(DB::table($table)->where('tenant_id', $user->tenant_id)->whereIn('permission_key', self::DECIDES)->distinct()->pluck($role));

        return User::query()->whereIn('user_type', [UserType::Full, UserType::Light])->whereNull('deactivated_at')->whereKeyNot($user->id)
            ->where(fn (Builder $q) => $q->whereIn('id', DB::table('user_roles')->where('tenant_id', $user->tenant_id)->whereIn('role_id', $giving('role_permissions', 'role_id'))->select('user_id'))
                ->orWhereIn('id', $this->memberships->holding(null, $giving('project_role_permissions', 'project_role_id'))));
    }

    /** Whether the person may decide on what is their own: who switched it on, nobody else. The right to approve is asked besides. */
    public function on(User $user): bool
    {
        return $this->settings()->get(self::SETTING) === true && $this->holder() === $user->id && $this->alone($user);
    }

    private function holder(): ?string
    {
        return $this->stored()->first()?->updated_by;
    }

    /** @return Builder<Setting> */
    private function stored(): Builder
    {
        return Setting::query()->where('scope_type', 'tenant')->where('scope_id', '')->where('key', self::SETTING);
    }

    /** @param  array<string, mixed>  $values  the settings about to be stored */
    public function check(array $values, User $actor): void
    {
        if (($values['own_approval'] ?? false) === true && ! $this->alone($actor)) {
            throw ValidationException::withMessages(['own_approval' => __('core:admin_settings.own_approval.not_alone')]);
        }
    }

    /**
     * Ends it once somebody besides the person it is for could decide, and tells both sides. Called after
     * somebody gets a right, and before somebody loses one: nothing left over may count again then.
     */
    public function settle(): bool
    {
        if ($this->settings()->get(self::SETTING) !== true) {
            return false;
        }
        $holder = User::query()->find($this->holder());
        $others = $holder === null ? new Collection : $this->others($holder)->get();
        if ($holder !== null && $others->isEmpty()) {
            return false;
        }
        // Of two people who come at once one ends it.
        if ($this->stored()->toBase()->delete() === 0) {
            return false;
        }
        $this->settings()->forget();
        $this->audit->record('settings.changed', null, ['component' => 'core', 'keys' => ['own_approval'], 'changes' => ['own_approval' => ['from' => true, 'to' => false]], 'because_of' => $others->modelKeys()]);
        if ($holder !== null) {
            $this->tell($holder, $others->implode('name', ', '));
            $others->each(fn (User $user) => $this->tell($user, $holder->name, before: true));
        }

        return true;
    }

    /** Somebody is back: told as well when it was on and off again while they were away. */
    public function returned(User $user, CarbonInterface $left): void
    {
        if ($this->settle()) {
            return;
        }
        $by = AuditEntry::query()->where('action', 'settings.changed')->where('occurred_at', '>=', $left)->whereNotNull('actor_id')->orderBy('seq')->get()
            ->first(fn (AuditEntry $e): bool => data_get($e->contextData(), 'changes.own_approval.to') === true)?->actor_id;
        $person = $by === null || $by === $user->id ? null : User::query()->find($by);
        if ($person !== null) {
            $this->tell($user, $person->name, before: true);
        }
    }

    /** Only once it is stored, and no trouble with a mail server keeps anybody out. */
    private function tell(User $user, string $name, bool $before = false): void
    {
        DB::afterCommit(fn () => rescue(fn () => $user->notify(new OwnApprovalEnded($name, $before))));
    }

    /** Lives for one request only. */
    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
