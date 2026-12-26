<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\OwnApprovalEnded;
use App\Settings\Settings;
use Illuminate\Validation\ValidationException;

/**
 * A company of one person approves its own time and expenses (S-1822), since nobody else could and an
 * invoice takes approved time only. Off until the person switches it on, and off again for good once
 * another full user is there: guests and light users cannot approve, so they do not count.
 */
final readonly class OwnApproval
{
    public const string SETTING = 'core.own_approval';

    public function __construct(private AuditLog $audit) {}

    /** Whether nobody else could decide: the only active full user of the company. */
    public function alone(User $user): bool
    {
        return User::query()->where('user_type', UserType::Full)->whereNull('deactivated_at')->limit(2)->pluck('id')->all() === [$user->id];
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

    /** Another person came who could approve: it ends, and everybody it counted for is told. */
    public function secondPerson(User $came): void
    {
        if ($came->user_type !== UserType::Full || $came->deactivated_at !== null || $this->settings()->get(self::SETTING) !== true || $this->alone($came)) {
            return;
        }
        // Of two people who come at once one ends it.
        if (Setting::query()->where('scope_type', 'tenant')->where('scope_id', '')->where('key', self::SETTING)->toBase()->delete() === 0) {
            return;
        }
        $this->settings()->forget();
        $this->audit->record('settings.changed', null, ['component' => 'core', 'keys' => ['own_approval'], 'changes' => ['own_approval' => ['from' => true, 'to' => false]], 'because_of' => $came->id]);
        User::query()->where('user_type', UserType::Full)->whereNull('deactivated_at')->whereKeyNot($came->id)->get()->each(fn (User $user) => $user->notify(new OwnApprovalEnded($came->name)));
    }

    /** Lives for one request only. */
    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
