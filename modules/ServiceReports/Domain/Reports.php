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
    ) {}

    public function generate(string $projectId, string $from, string $to, bool $withAmounts, User $actor): ServiceReport
    {
        $project = $this->projects->projects([$projectId])[$projectId] ?? abort(404);
        $rows = $this->time->between($projectId, $from, $to);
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

        return DB::transaction(function () use ($locale, $labels, $project, $company, $from, $to, $withAmounts, $actor, $lines, $totals, $minutes, $amounts, $unvalued): ServiceReport {
            $number = $this->numbers->next('service_report', 'SR');
            $snapshot = CanonicalJson::encode([
                'number' => $number, 'seller' => $this->tenant->current()->name, 'company' => $company['name'] ?? '', 'project' => "{$project['number']} {$project['name']}",
                'from' => $from, 'to' => $to, 'lines' => $lines, 'totals' => $totals, 'minutes' => $minutes, 'amounts' => $amounts, 'unvalued' => $unvalued, 'labels' => $labels, 'format' => $this->pdf->format($locale)->locale,
            ]);
            $report = ServiceReport::query()->create([
                'number' => $number, 'project_id' => $project['id'], 'period_from' => $from, 'period_to' => $to, 'locale' => $locale,
                'with_amounts' => $withAmounts, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'created_by' => $actor->id,
            ]);
            $this->audit->record('service_reports.generated', $report, ['number' => $number, 'hash' => $report->content_hash], $actor);

            return $report;
        }, 3);
    }
}
