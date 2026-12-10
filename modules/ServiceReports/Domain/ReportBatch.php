<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\ApprovedTime;
use RuntimeException;
use ZipArchive;

/**
 * All reports of a period at once (PRD-REP-07): generated for every project of
 * the person with approved time, and downloaded as one ZIP.
 */
final class ReportBatch
{
    /** Reports per step, so plain hosting ends in time; the next step goes on where this one stopped. */
    public const int AT_ONCE = 40;

    public function __construct(
        private readonly Reports $reports,
        private readonly ReportFiles $files,
        private readonly ApprovedTime $time,
        private readonly ProjectDirectory $projects,
        private readonly Permissions $permissions,
        private readonly AuditLog $audit,
    ) {}

    /**
     * A report of the whole project for each project that has none for exactly
     * this period. Amounts only where the person may see them.
     *
     * @return array{created: list<ServiceReport>, failed: list<array{project: string, reason: string}>, left: int}
     */
    public function generate(string $from, string $to, bool $withAmounts, User $actor): array
    {
        $result = ['created' => [], 'failed' => [], 'left' => 0];
        $mine = array_filter(array_keys($this->time->sums($from, $to)), fn (string $id): bool => $this->permissions->allows($actor, 'service_reports.generate', $id));
        $there = ServiceReport::query()->where('scope', 'project')->whereDate('period_from', $from)->whereDate('period_to', $to)->whereNull('outdated_at')->get(['id', 'tenant_id', 'project_id'])->map(fn (ServiceReport $r): string => $r->project_id)->all();
        $names = $this->projects->projects(array_values(array_diff($mine, $there)));
        uasort($names, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));
        foreach ($names as $id => $project) {
            if (count($result['created']) >= self::AT_ONCE) {
                $result['left']++;

                continue;
            }
            try {
                $result['created'][] = $this->reports->generate($id, $from, $to, $withAmounts && $this->permissions->allows($actor, 'service_reports.view_amounts', $id), $actor);
            } catch (ValidationException $e) {
                // One project with a problem does not stop the others.
                $result['failed'][] = ['project' => "{$project['number']} {$project['name']}", 'reason' => $e->getMessage()];
            }
        }

        return $result;
    }

    /**
     * The last version of every report inside the period the person may see,
     * outdated ones left out.
     *
     * @return list<ServiceReport>
     */
    public function of(string $from, string $to, User $user): array
    {
        $last = [];
        $rows = ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'with_amounts', 'outdated_at'])->whereDate('period_from', '>=', $from)->whereDate('period_to', '<=', $to)->orderBy('number')->orderBy('version')->get();
        foreach ($rows as $report) {
            $last[$report->number] = $report;
        }

        return array_values(array_filter($last, fn (ServiceReport $r): bool => $r->outdated_at === null && $this->permissions->allows($user, 'service_reports.view', $r->project_id)
            && (! $r->with_amounts || $this->permissions->allows($user, 'service_reports.view_amounts', $r->project_id))));
    }

    public function zip(string $from, string $to, string $format, User $user): string
    {
        $reports = $this->of($from, $to, $user);
        if ($reports === []) {
            throw ValidationException::withMessages(['period_from' => __('service_reports:errors.batch_empty')]);
        }
        if (count($reports) > self::AT_ONCE) {
            throw ValidationException::withMessages(['period_from' => __('service_reports:errors.batch_too_many', ['count' => count($reports), 'limit' => self::AT_ONCE])]);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'reports');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The ZIP of the reports cannot be written.');
            }
            foreach ($reports as $row) {
                // One at a time: snapshots are large.
                $report = ServiceReport::query()->findOrFail($row->id);
                $zip->addFromString($report->fileName($format), $this->files->bytes($report, $format, $user));
            }
            if (! $zip->close()) {
                throw new RuntimeException('The ZIP of the reports cannot be written.');
            }
            $bytes = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $this->audit->record('service_reports.batch_downloaded', null, ['from' => $from, 'to' => $to, 'as' => $format, 'numbers' => array_map(fn (ServiceReport $r): string => $r->label(), $reports)], $user);

        return $bytes;
    }
}
