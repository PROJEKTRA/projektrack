<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
     * this period; an approved one that is out of date gets its next version.
     * Amounts only where the person may see them.
     *
     * @return array{created: list<ServiceReport>, failed: list<array{project: string, reason: string}>, left: int}
     */
    public function generate(string $from, string $to, bool $withAmounts, User $actor, ?string $projectId = null): array
    {
        $result = ['created' => [], 'failed' => [], 'left' => 0];
        $mine = array_filter(array_keys($this->time->sums($from, $to)), fn (string $id): bool => ($projectId === null || $id === $projectId) && $this->permissions->allows($actor, 'service_reports.generate', $id));
        $there = ServiceReport::query()->where('scope', 'project')->whereDate('period_from', $from)->whereDate('period_to', $to)->whereNull('outdated_at')->get(['id', 'tenant_id', 'project_id'])->map(fn (ServiceReport $r): string => $r->project_id)->all();
        $names = $this->projects->projects(array_values(array_diff($mine, $there)));
        uasort($names, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));
        foreach ($names as $id => $project) {
            if (count($result['created']) >= self::AT_ONCE) {
                $result['left']++;

                continue;
            }
            try {
                $report = $this->one($id, $from, $to, $withAmounts, $actor);
                if ($report !== null) {
                    $result['created'][] = $report;
                }
            } catch (ValidationException $e) {
                // One project with a problem does not stop the others.
                $result['failed'][] = ['project' => "{$project['number']} {$project['name']}", 'reason' => $e->getMessage()];
            }
        }

        return $result;
    }

    private function one(string $projectId, string $from, string $to, bool $withAmounts, User $actor): ?ServiceReport
    {
        return DB::transaction(function () use ($projectId, $from, $to, $withAmounts, $actor): ?ServiceReport {
            // Two people at once: the second one finds what the first one made.
            $this->projects->lockForUpdate($projectId);
            $last = ServiceReport::query()->where('project_id', $projectId)->where('scope', 'project')->whereDate('period_from', $from)->whereDate('period_to', $to)->orderByDesc('number')->orderByDesc('version')->first();
            if ($last !== null && $last->outdated_at === null) {
                return null;
            }
            $amounts = $this->permissions->allows($actor, 'service_reports.view_amounts', $projectId);
            if ($last?->approved_at === null) {
                return $this->reports->generate($projectId, $from, $to, $withAmounts && $amounts, $actor);
            }
            if (! $this->permissions->allows($actor, 'service_reports.approve', $projectId) || ($last->with_amounts && ! $amounts)) {
                throw ValidationException::withMessages(['report' => __('service_reports:errors.batch_version', ['number' => $last->label()])]);
            }

            return $this->reports->newVersion($last, $actor);
        }, 3);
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

    /** @param int|null $part which 40 of more than 40 reports, from 1 */
    public function zip(string $from, string $to, string $format, User $user, ?int $part = null): string
    {
        $reports = $this->of($from, $to, $user);
        // Left out before the parts are cut: stored files with an hour budget the person may not see (BL-124).
        $leftOut = null;
        if (in_array($format, ReportFiles::BUDGET_FORMATS, true)) {
            $closed = $this->files->closedTo($user, array_map(fn (ServiceReport $r): string => $r->id, $reports));
            $hidden = array_filter($reports, fn (ServiceReport $r): bool => isset($closed[$r->id]));
            // Named, so that nobody takes the ZIP for the whole period.
            if ($hidden !== []) {
                $text = __('service_reports:batch.budget_left_out', ['numbers' => implode(', ', array_map(fn (ServiceReport $r): string => $r->label(), $hidden))]);
                $leftOut = is_string($text) ? $text : null;
            }
            $reports = array_values(array_filter($reports, fn (ServiceReport $r): bool => ! isset($closed[$r->id])));
        }
        if ($reports === []) {
            throw ValidationException::withMessages(['period_from' => $leftOut ?? __('service_reports:errors.batch_empty')]);
        }
        $parts = array_chunk($reports, self::AT_ONCE);
        if ($part === null && count($parts) > 1) {
            throw ValidationException::withMessages(['part' => __('service_reports:errors.batch_too_many', ['count' => count($reports), 'limit' => self::AT_ONCE, 'parts' => count($parts)])]);
        }
        $reports = $parts[($part ?? 1) - 1] ?? throw ValidationException::withMessages(['part' => __('service_reports:errors.batch_part', ['parts' => count($parts)])]);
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
            if ($leftOut !== null) {
                $zip->addFromString('left-out.txt', $leftOut."\n");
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
