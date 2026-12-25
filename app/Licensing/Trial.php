<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Licensing;

use App\Modules\Edition;
use App\Modules\ModuleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 30 days of Business, once per installation (PRD-LIC-10). Started here without
 * asking anybody: nothing is sent, and after the end the commercial functions
 * are read-only like after any license. A license that is installed counts
 * instead of the trial, and an installation that had one gets no trial.
 */
final class Trial
{
    public const int DAYS = 30;

    private bool $loaded = false;

    private ?CarbonImmutable $ends = null;

    /** The latest time this installation has seen: a clock turned back does not prolong the trial. */
    private ?CarbonImmutable $latest = null;

    public function __construct(private readonly InstanceId $instance, private readonly ModuleRegistry $modules) {}

    /** Null when no trial was ever started. */
    public function endsAt(): ?CarbonImmutable
    {
        if (! $this->loaded) {
            $row = DB::table('instance_state')->where('id', 1)->first(['trial_started_at', 'latest_time']);
            $this->ends = is_string($row?->trial_started_at) ? CarbonImmutable::parse($row->trial_started_at, 'UTC')->addDays(self::DAYS) : null;
            $this->latest = is_string($row?->latest_time) ? CarbonImmutable::parse($row->latest_time, 'UTC') : null;
            $this->loaded = true;
        }

        return $this->ends;
    }

    public function running(): bool
    {
        $ends = $this->endsAt();

        $now = CarbonImmutable::now('UTC');

        // Started with a clock that was ahead: it does not run before that day, give or take two.
        return $ends !== null && $now->max($this->latest) < $ends && $now->addDays(2) >= $ends->subDays(self::DAYS);
    }

    /** Only where there is something to try, and only once. */
    public function available(): bool
    {
        return $this->endsAt() === null
            && DB::table('instance_licenses')->doesntExist()
            && array_filter($this->modules->all(), fn ($module): bool => $module->edition === Edition::Business) !== [];
    }

    /**
     * Starts the trial; false when there is none to start.
     *
     * @throws InvalidLicense when the stored instance id is damaged
     */
    public function start(): bool
    {
        $this->instance->get();
        $this->loaded = false;
        // The condition makes two starts at once one.
        $started = $this->available()
            && DB::table('instance_state')->where('id', 1)->whereNull('trial_started_at')->update(['trial_started_at' => now(), 'latest_time' => now(), 'updated_at' => now()]) === 1;
        $this->loaded = false;

        return $started;
    }
}
