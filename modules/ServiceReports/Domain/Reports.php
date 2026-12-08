<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\TimeApproved;
use Throwable;

/**
 * @phpstan-import-type ApprovedRow from ApprovedTime
 */
final class Reports
{
    private const int MAX_ROWS = 1500;

    public function __construct(
        private readonly ApprovedTime $time,
        private readonly TimeValues $values,
        private readonly ProjectDirectory $projects,
        private readonly CompanyDirectory $companies,
        private readonly TenantContext $tenant,
        private readonly Numbers $numbers,
        private readonly AuditLog $audit,
        private readonly Pdf $pdf,
        private readonly Strings $strings,
        private readonly ReportFiles $files,
    ) {}

    /** @param ServiceReport|null $previous the approved last version this one follows, under its number (S-0957) */
    public function generate(string $projectId, string $from, string $to, bool $withAmounts, User $actor, ?ServiceReport $previous = null): ServiceReport
    {
        $project = $this->projects->projects([$projectId])[$projectId] ?? abort(404);

        return DB::transaction(function () use ($project, $from, $to, $withAmounts, $actor, $previous): ServiceReport {
            // A correction of the time waits until the report stands, and the report waits for a correction: the outdated mark takes the same lock.
            $this->projects->lockForUpdate($project['id']);
            $rows = $this->time->between($project['id'], $from, $to);
            if (count($rows) > self::MAX_ROWS) {
                throw ValidationException::withMessages(['period_to' => __('service_reports:errors.too_long')]);
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['period_from' => __('service_reports:errors.empty')]);
            }
            $company = $this->companies->billing($project['company_id'], $to);
            $packages = $this->projects->workPackages(array_values(array_unique(array_column($rows, 'work_package_id'))));
            $values = $withAmounts ? $this->values->of(array_column($rows, 'id')) : [];
            $roles = $this->values->jobRoles(array_map(fn (array $r): array => ['user_id' => $r['user_id'], 'date' => $r['date']], $rows));
            $locale = $company['document_locale'] ?? $this->tenant->current()->default_locale;
            $labels = $this->pdf->labels(['service_reports:document.', 'service_reports:column.'], $locale);
            // Entries without a job role or service category form a group of their own.
            $none = fn (string $id): string => $labels[$id] ?? $this->strings->get($id, [], $locale);

            // Two people with the same name stay two.
            $people = [];
            $taken = [];
            foreach ($rows as $row) {
                if (! isset($people[$row['user_id']])) {
                    $taken[$row['user']] = ($taken[$row['user']] ?? 0) + 1;
                    $people[$row['user_id']] = $taken[$row['user']] === 1 ? $row['user'] : "{$row['user']} ({$taken[$row['user']]})";
                }
            }
            $lines = [];
            $totals = ['package' => [], 'user' => [], 'role' => [], 'category' => []];
            $minutes = 0;
            $amounts = [];
            $groups = [];
            $unvalued = 0;
            foreach ($rows as $row) {
                $package = trim(($packages[$row['work_package_id']]['code'] ?? '').' '.($packages[$row['work_package_id']]['name'] ?? ''));
                $value = $values[$row['id']] ?? null;
                $role = $roles[$row['user_id']][$row['date']] ?? $none('service_reports:document.no_role');
                $category = $packages[$row['work_package_id']]['category'] ?? null;
                $category = $category === null ? $none('service_reports:document.no_category') : $this->strings->get("projects:category.{$category}", [], $locale);
                $line = ['date' => $row['date'], 'user' => $people[$row['user_id']], 'package' => $package, 'role' => $role, 'category' => $category, 'minutes' => $row['billable_minutes'], 'description' => $row['description'], 'correction' => $row['correction']];
                foreach (['package' => $package, 'user' => $people[$row['user_id']], 'role' => $role, 'category' => $category] as $by => $key) {
                    $totals[$by][$key] = ($totals[$by][$key] ?? 0) + $row['billable_minutes'];
                }
                $minutes += $row['billable_minutes'];
                if ($withAmounts) {
                    $line += ['rate' => $value['rate'] ?? null, 'currency' => $value['currency'] ?? null, 'amount_minor' => $value['amount_minor'] ?? null];
                    if ($value === null) {
                        $unvalued += $row['billable_minutes'] === 0 ? 0 : 1;
                    } else {
                        // Rounded once per package and rate, as the invoice does.
                        $key = "{$package}|{$value['rate']}|{$value['currency']}";
                        $groups[$key] ??= ['rate' => $value['rate'], 'currency' => $value['currency'], 'minutes' => 0];
                        $groups[$key]['minutes'] += $value['minutes'];
                    }
                }
                $lines[] = $line;
            }

            // Added up exactly; a sum no amount holds is refused rather than turned into a float.
            $sums = [];
            foreach ($groups as $group) {
                try {
                    $sums[$group['currency']] = ($sums[$group['currency']] ?? BigInteger::zero())->plus(Amount::time($group['minutes'], $group['rate'], $group['currency']));
                } catch (MathException) {
                    $sums[$group['currency']] = BigInteger::of(PHP_INT_MAX);
                }
            }
            foreach ($sums as $currency => $sum) {
                if ($sum->abs()->isGreaterThan(Amount::MAX_MINOR)) {
                    throw ValidationException::withMessages(['period_from' => __('service_reports:errors.too_large')]);
                }
                $amounts[$currency] = $sum->toInt();
            }

            $entries = json_encode(self::billable($rows), JSON_THROW_ON_ERROR);
            $version = 1;
            if ($previous === null) {
                $number = $this->numbers->next('service_report', 'SR');
            } else {
                $number = $previous->number;
                $version = $this->nextVersion($previous);
            }
            $snapshot = CanonicalJson::encode([
                'number' => $version > 1 ? "{$number} v{$version}" : $number, 'seller' => $this->tenant->current()->name, 'company' => $company['name'] ?? '', 'project' => "{$project['number']} {$project['name']}",
                'from' => $from, 'to' => $to, 'lines' => $lines, 'totals' => $totals, 'minutes' => $minutes, 'amounts' => $amounts, 'unvalued' => $unvalued, 'labels' => $labels, 'format' => $this->pdf->format($locale)->locale,
            ]);
            $report = ServiceReport::query()->create([
                'number' => $number, 'version' => $version, 'project_id' => $project['id'], 'period_from' => $from, 'period_to' => $to, 'locale' => $locale,
                'with_amounts' => $withAmounts, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'entries' => $entries, 'created_by' => $actor->id,
            ]);
            $this->audit->record('service_reports.generated', $report, ['number' => $number, 'version' => $version, 'hash' => $report->content_hash], $actor);
            if ($previous !== null) {
                $this->audit->record('service_reports.version_created', $report, ['number' => $number, 'version' => $version, 'previous' => $previous->id, 'hash' => $report->content_hash], $actor);
            }

            return $report;
        }, 3);
    }

    /** Freeze an approved report: its files are rendered once and stored with their SHA-256 (S-0957). */
    public function approve(ServiceReport $report, User $actor): ServiceReport
    {
        // Files of an attempt that does not commit are deleted again.
        $written = [];
        try {
            return DB::transaction(function () use ($report, $actor, &$written): ServiceReport {
                $this->files->forget($written);
                $written = [];
                // The same lock as the generation and the outdated mark, taken first.
                $this->projects->lockForUpdate($report->project_id);
                $locked = ServiceReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
                if ($locked->approved_at !== null) {
                    throw ValidationException::withMessages(['report' => __('service_reports:errors.approved')]);
                }
                // Time of the period changed after the report was generated; reports from before the entries were kept are generated again.
                $entries = $locked->entryIds();
                if ($locked->outdated_at !== null || $entries === null || ! self::same($entries, self::billable($this->time->between($locked->project_id, $locked->period_from->toDateString(), $locked->period_to->toDateString())))) {
                    throw ValidationException::withMessages(['report' => __('service_reports:errors.outdated')]);
                }
                $locked->update(['approved_at' => now(), 'approved_by' => $actor->id]);
                $hashes = $this->files->keep($locked, $written);
                $this->audit->record('service_reports.approved', $locked, ['number' => $locked->number, 'version' => $locked->version, 'hash' => $locked->content_hash, 'entries' => hash('sha256', (string) $locked->entries), ...$hashes], $actor);

                return $locked;
            }, 3);
        } catch (Throwable $e) {
            $this->files->forget($written);
            throw $e;
        }
    }

    /** The same report generated again from the time as it is now, as the next version of its number. */
    public function newVersion(ServiceReport $report, User $actor): ServiceReport
    {
        return $this->generate($report->project_id, $report->period_from->toDateString(), $report->period_to->toDateString(), $report->with_amounts, $actor, $report);
    }

    /**
     * Listener of approved and corrected time: every report of the project
     * whose period holds the day no longer shows the time as it is.
     */
    public function outdate(TimeApproved $event): void
    {
        // Waits for a report that is being generated or approved, so it is marked as well.
        $this->projects->lockForUpdate($event->projectId);
        $reports = ServiceReport::query()->where('project_id', $event->projectId)->whereNull('outdated_at')
            ->whereDate('period_from', '<=', $event->date)->whereDate('period_to', '>=', $event->date)->lockForUpdate()->get();
        foreach ($reports as $report) {
            $report->update(['outdated_at' => now()]);
            if ($report->approved_at !== null) {
                $this->audit->record('service_reports.outdated', $report, ['number' => $report->number, 'version' => $report->version, 'entry' => $event->entryId]);
            }
        }
    }

    /** Only the approved last version of a number gets a next one; all versions of the number wait for each other. */
    private function nextVersion(ServiceReport $previous): int
    {
        // Locked row by row: some databases refuse a lock together with max().
        $versions = ServiceReport::query()->where('number', $previous->number)->lockForUpdate()->get(['id', 'tenant_id', 'version', 'approved_at']);
        $last = $versions->sortByDesc('version')->first();
        if ($last === null || $last->id !== $previous->id || $last->approved_at === null) {
            throw ValidationException::withMessages(['report' => __('service_reports:errors.not_last')]);
        }

        return $last->version + 1;
    }

    /**
     * @param  list<ApprovedRow>  $rows
     * @return list<string> ids of the entries with billable time
     */
    private static function billable(array $rows): array
    {
        return array_column(array_filter($rows, fn (array $r): bool => $r['billable_minutes'] !== 0), 'id');
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function same(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
