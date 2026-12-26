<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Audit\AuditLog;
use App\Authorization\ProjectMemberships;
use App\Authorization\UserType;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\OwnApprovalEnded;
use App\Settings\Settings;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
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

    /** Whether the person may decide on what is their own; the right to approve is asked besides. */
    public function on(User $user): bool
    {
        return $this->settings()->get(self::SETTING) === true && $this->alone($user);
    }

    /** @param  array<string, mixed>  $values  the settings about to be stored */
    public function check(array $values, User $actor): void
    {
        if (($values['own_approval'] ?? false) === true && ! $this->alone($actor)) {
            throw ValidationException::withMessages(['own_approval' => __('core:admin_settings.own_approval.not_alone')]);
        }
    }

    /** A person came or got a role: once more than one could approve it ends, and both sides are told. */
    public function secondPerson(User $came): void
    {
        if ($this->settings()->get(self::SETTING) !== true) {
            return;
        }
        $before = $this->others($came)->get();
        if ($before->isEmpty() || $before->every(fn (User $user): bool => $this->alone($user))) {
            return;
        }
        // Of two people who come at once one ends it.
        if (Setting::query()->where('scope_type', 'tenant')->where('scope_id', '')->where('key', self::SETTING)->toBase()->delete() === 0) {
            return;
        }
        $this->settings()->forget();
        $this->audit->record('settings.changed', null, ['component' => 'core', 'keys' => ['own_approval'], 'changes' => ['own_approval' => ['from' => true, 'to' => false]], 'because_of' => $came->id]);
        // Only once it is stored, and no trouble with a mail server keeps anybody out.
        DB::afterCommit(function () use ($before, $came): void {
            $before->each(fn (User $user) => rescue(fn () => $user->notify(new OwnApprovalEnded($came->name))));
            rescue(fn () => $came->notify(new OwnApprovalEnded($before->implode('name', ', '), before: true)));
        });
    }

    /** Lives for one request only. */
    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
