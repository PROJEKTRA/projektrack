<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;
use Modules\Projects\Contracts\ProjectDirectory;

/** Job roles and rates kept for a person (S-1765, S-1766). The value of booked time rests on them, so they stay. */
final readonly class PersonalRates implements PersonalRecords
{
    public function __construct(private ProjectDirectory $projects) {}

    public function area(): string
    {
        return 'rates';
    }

    public function export(User $person): array
    {
        $held = UserJobRole::query()->where('user_id', $person->id)->orderBy('valid_from')->get();
        $rates = RateRule::query()->where('scope', 'user')->where('scope_id', $person->id)->orderBy('valid_from')->get();
        $inProjects = ProjectJobRole::query()->where('user_id', $person->id)->orderBy('id')->get();
        $names = JobRole::query()->whereIn('id', [...Lists::strings($held->pluck('job_role_id')), ...Lists::strings($rates->pluck('job_role_id')->filter()->values()), ...Lists::strings($inProjects->pluck('job_role_id'))])->pluck('name', 'id');
        $projects = $this->projects->projects(Lists::strings($inProjects->pluck('project_id')->unique()->values()));

        return [
            'job_roles' => array_values($held->map(fn (UserJobRole $h): array => ['role' => $names->get($h->job_role_id), 'from' => $h->valid_from->toDateString(), 'to' => $h->valid_to?->toDateString()])->all()),
            'job_roles_in_projects' => array_values($inProjects->map(fn (ProjectJobRole $j): array => ['project' => isset($projects[$j->project_id]) ? "{$projects[$j->project_id]['number']} {$projects[$j->project_id]['name']}" : null, 'role' => $names->get($j->job_role_id), 'to' => $j->removed_at?->toIso8601ZuluString()])->all()),
            'rates' => array_values($rates->map(fn (RateRule $r): array => ['kind' => $r->kind, 'rate_per_hour' => $r->rate, 'role' => $names->get($r->job_role_id ?? ''), 'currency' => $r->currency, 'from' => $r->valid_from->toDateString(), 'to' => $r->valid_to?->toDateString()])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void {}
}
