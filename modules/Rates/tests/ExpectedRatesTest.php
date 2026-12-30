<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Modules\Rates\Contracts\ExpectedRates;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\UserJobRole;
use Modules\Rates\Domain\Valuation;
use Modules\Timesheets\Domain\TimeEntry;
use Tests\Support\WebsiteExample;

it('expects the same rate the approval fixes, for every kind of rule, with surcharges and in another currency', function () {
    $site = new WebsiteExample($this->tenant);
    $rates = app(Rates::class);
    $lead = JobRole::query()->create(['name' => 'Lead']);
    // Selma is lead until 5 March only.
    UserJobRole::query()->create(['user_id' => $site->selma->id, 'job_role_id' => $lead->id, 'valid_from' => '2026-01-01', 'valid_to' => '2027-03-05']);
    $rates->add('tenant', null, '120', 'BAM', '2026-02-01', $site->lejla, 'sales', $lead->id);
    $package = $site->package('Special');
    $rates->add('work_package', $package->id, '70', 'EUR', '2026-01-01', $site->lejla);
    $other = $site->project('P-00002', 'Shop');
    $rates->add('project', $other->id, '90', 'BAM', '2026-01-01', $site->lejla);
    SurchargeRule::query()->create(['kind' => 'saturday', 'scope' => 'tenant', 'scope_id' => null, 'mode' => 'percent', 'value' => '50', 'valid_from' => '2026-01-01']);

    foreach ([[$site->build, '2027-03-04', $site->emir], [$site->build, '2027-03-04', $site->selma], [$site->build, '2027-03-09', $site->selma], [$site->build, '2027-03-06', $site->emir], [$package, '2027-03-04', $site->selma], [$site->package('Work', project: $other), '2027-03-04', $site->emir]] as [$where, $day, $who]) {
        $site->time($where, $day, 60, $who);
    }
    $entries = TimeEntry::query()->orderBy('id')->get();
    $fixed = $entries->map(fn (TimeEntry $e): ?string => Valuation::query()->where('kind', 'sales')->where('time_entry_id', $e->id)->value('rate'))->all();
    $rows = $entries->map(fn (TimeEntry $e): array => ['id' => $e->id, 'user_id' => $e->user_id, 'project_id' => $e->project_id, 'work_package_id' => $e->work_package_id, 'contract_id' => $e->contract_id, 'job_role_id' => $e->job_role_id, 'date' => $e->work_date->toDateString()])->all();
    expect($fixed)->toHaveCount(6)->and(array_map(floatval(...), $fixed))->toBe([100.0, 120.0, 100.0, 150.0, 136.9081, 90.0])
        ->and(array_map(floatval(...), app(ExpectedRates::class)->expected($rows)))->toBe(array_map(floatval(...), $fixed));
});
