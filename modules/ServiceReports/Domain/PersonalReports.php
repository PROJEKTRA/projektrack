<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\PersonalRecords;
use Illuminate\Database\Eloquent\Builder;
use Modules\Timesheets\Contracts\ApprovedTime;

/** The reports a person made or approved, and work of the person no client got a report of (R21-7). */
final readonly class PersonalReports implements PersonalRecords
{
    public function __construct(private ApprovedTime $time, private TenantModules $modules) {}

    public function area(): string
    {
        return 'service_reports';
    }

    public function export(User $person): array
    {
        return ['service_reports' => array_values(ServiceReport::query()->where('created_by', $person->id)->orWhere('approved_by', $person->id)->orWhere(fn (Builder $q) => $q->whereIn('scope', ['user', 'person'])->where('scope_id', $person->id))->orderBy('id')->get()->map(fn (ServiceReport $r): array => [
            'number' => $r->number, 'made' => $r->created_by === $person->id ? $r->created_at?->toIso8601ZuluString() : null, 'approved' => $r->approved_by === $person->id ? $r->approved_at?->toIso8601ZuluString() : null,
            // Reports on the time of the person, whoever made them (S-1827).
            'about' => in_array($r->scope, ['user', 'person'], true) && $r->scope_id === $person->id,
        ])->all())];
    }

    public function open(User $person): array
    {
        $left = $this->modules->isEnabled('service_reports') ? $this->time->billableOf($person->id) : [];
        if ($left !== []) {
            foreach (ServiceReport::query()->whereNotNull('approved_at')->where('scope', '!=', 'person')->select(['id', 'tenant_id', 'entries'])->lazyById(200) as $report) {
                $left = array_diff_key($left, array_flip($report->entryIds() ?? []));
            }
            // Time corrected to nothing before any report has nothing to tell a client.
            $sums = [];
            foreach ($left as $entry) {
                $sums[$entry['of']] = ($sums[$entry['of']] ?? 0) + $entry['minutes'];
            }
            $left = array_filter($left, fn (array $entry): bool => $sums[$entry['of']] !== 0);
        }

        return $left === [] ? [] : [['text' => __('service_reports:privacy.unreported', ['count' => count($left)]), 'waits' => false]];
    }

    public function forget(User $person, string $former): void
    {
        // Approved reports stay as issued; the names of the rest are read when they are made.
    }
}
