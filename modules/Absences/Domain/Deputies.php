<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\StandIn;
use App\Authorization\StandIns;
use App\Authorization\TwoFactorRequirement;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;

/**
 * A deputy decides on time and expenses for who is away, where the company wants it (S-1844): only while the
 * approved absence runs, and with the second factor where the person who is away needs one.
 */
final class Deputies implements StandIns
{
    public function __construct(
        private readonly Approvers $approvers,
        private readonly TenantModules $modules,
        private readonly Settings $settings,
        private readonly TwoFactorRequirement $twoFactor,
    ) {}

    public function of(User $deputy): array
    {
        return array_values(array_filter($this->all($deputy), fn (StandIn $s): bool => ! $this->asksSecondFactor($s, $deputy)));
    }

    public function behindSecondFactor(User $deputy): array
    {
        return array_values(array_filter($this->all($deputy), fn (StandIn $s): bool => $this->asksSecondFactor($s, $deputy)));
    }

    /** @return list<StandIn> also those the deputy decides for only after setting up a second factor */
    public function all(User $deputy): array
    {
        if (! $this->modules->isEnabled('absences') || $this->settings->get('absences.deputies_decide') !== true) {
            return [];
        }
        $until = [];
        foreach ($this->approvers->away()->where('deputy_id', $deputy->id)->where('user_id', '!=', $deputy->id)->get(['id', 'tenant_id', 'user_id', 'end_date']) as $absence) {
            $until[$absence->user_id] = max($until[$absence->user_id] ?? '', $absence->end_date->toDateString());
        }
        if ($until === []) {
            return [];
        }

        return array_values(User::query()->whereIn('id', array_keys($until))->whereNull('deactivated_at')->orderBy('name')->orderBy('id')->get()->map(fn (User $u): StandIn => new StandIn($u, $until[$u->id]))->all());
    }

    public function asksSecondFactor(StandIn $standIn, User $deputy): bool
    {
        return ! $deputy->hasEnabledTwoFactorAuthentication() && $this->twoFactor->isRequired($standIn->person);
    }
}
