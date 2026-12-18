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
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\TimeApproved;
use Throwable;

/**
 * @phpstan-import-type ApprovedRow from ApprovedTime
 */
final class Reports
{
    private const int MAX_ROWS = 1500;

    /** Presets of a report inside its project (S-0953): all of it, a work package with the packages below, a contract, a person. */
    public const array SCOPES = ['project', 'work_package', 'contract', 'user'];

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

    /**
     * @param  ServiceReport|null  $previous  the approved last version this one follows, under its number (S-0957)
     * @param  string  $scope  one of SCOPES; $scopeId names the work package, contract or user
     */
    public function generate(string $projectId, string $from, string $to, bool $withAmounts, User $actor, ?ServiceReport $previous = null, string $scope = 'project', ?string $scopeId = null): ServiceReport
    {
        $project = $this->projects->projects([$projectId])[$projectId] ?? abort(404);
        $preset = $this->preset($project['id'], $scope, $scopeId, $previous !== null);

        return DB::transaction(function () use ($project, $from, $to, $withAmounts, $actor, $previous, $scope, $preset): ServiceReport {
            // A correction of the time waits until the report stands, and the report waits for a correction: the outdated mark takes the same lock.
            $this->projects->lockForUpdate($project['id']);
            $rows = $this->rows($project['id'], $from, $to, $preset);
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
            // The job an entry was booked in, else the job role its person had on the day (BL-113).
            $jobs = app(BookingRoles::class)->names(array_column($rows, 'job_role_id'));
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
                $role = $jobs[$row['job_role_id'] ?? ''] ?? $roles[$row['user_id']][$row['date']] ?? $none('service_reports:document.no_role');
                $category = $packages[$row['work_package_id']]['category'] ?? null;
                $category = $category === null ? $none('service_reports:document.no_category') : $this->strings->get("projects:category.{$category}", [], $locale);
                $line = ['date' => $row['date'], 'user' => $people[$row['user_id']], 'package' => $package, 'role' => $role, 'category' => $category, 'minutes' => $row['billable_minutes'], 'description' => $row['description'], 'correction' => $row['correction']];
                foreach (['package' => $package, 'user' => $people[$row['user_id']], 'role' => $role, 'category' => $category] as $by => $key) {
                    $totals[$by][$key] = ($totals[$by][$key] ?? 0) + $row['billable_minutes'];
                }
                $minutes += $row['billable_minutes'];
                if ($withAmounts) {
                    $surcharge = isset($value['surcharges']) ? $this->values->surchargeLabel($value['surcharges'], $locale) : null;
                    if ($surcharge !== null) {
                        $line['surcharge'] = $surcharge;
                        $line['description'] = trim("{$line['description']} ({$surcharge})");
                    }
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
                // The preset and the contracts of the rows with their hour budget at the end of the period (S-0953).
                'scope' => ['kind' => $scope, 'name' => $preset['name']], 'contracts' => $this->contracts($project['id'], $to, $rows),
            ]);
            $report = ServiceReport::query()->create([
                'number' => $number, 'version' => $version, 'project_id' => $project['id'], 'period_from' => $from, 'period_to' => $to, 'locale' => $locale,
                'with_amounts' => $withAmounts, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'entries' => $entries, 'created_by' => $actor->id,
                'scope' => $scope, 'scope_id' => $preset['id'],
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
                $now = fn (): array => self::billable($this->rows($locked->project_id, $locked->period_from->toDateString(), $locked->period_to->toDateString(), $this->preset($locked->project_id, $locked->scope, $locked->scope_id, true)));
                if ($locked->outdated_at !== null || $entries === null || ! self::same($entries, $now())) {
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
        return $this->generate($report->project_id, $report->period_from->toDateString(), $report->period_to->toDateString(), $report->with_amounts, $actor, $report, $report->scope, $report->scope_id);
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
        // Billable minutes are rounded per cell (one person, one package, one day): a correction of any entry of the
        // cell changes what the cell bills. Read within the correction, so the correction itself is among them (SEC-25).
        $cell = $event->corrects === null || $reports->isEmpty() ? [] : array_column(array_filter(
            $this->time->between($event->projectId, $event->date, $event->date),
            fn (array $r): bool => $r['user_id'] === $event->userId && $r['work_package_id'] === $event->workPackageId,
        ), 'id');
        foreach ($reports as $report) {
            // A report of a work package, contract or person holds only their time (S-0953); the time of a contract is
            // what was booked on it (P-4). A correction in a cell the report holds counts even when its package moved
            // or changed its contract since (SEC-22, SEC-25).
            $holds = array_intersect($cell, $report->entryIds() ?? []) !== [] || match ($report->scope) {
                'user' => $report->scope_id === $event->userId,
                'work_package' => in_array($event->workPackageId, $this->projects->packageTree((string) $report->scope_id), true),
                'contract' => $event->contractId === $report->scope_id,
                default => true,
            };
            if (! $holds) {
                continue;
            }
            $report->update(['outdated_at' => now()]);
            if ($report->approved_at !== null) {
                $this->audit->record('service_reports.outdated', $report, ['number' => $report->number, 'version' => $report->version, 'entry' => $event->entryId]);
            }
        }
    }

    /**
     * The preset of a report, checked against its project (S-0953).
     *
     * @param  bool  $existing  the preset of a report that exists already: approved or made a new version of
     * @return array{id: string|null, name: string, packages: list<string>|null, user: string|null, contract: string|null}
     *
     * @throws ValidationException
     */
    private function preset(string $projectId, string $scope, ?string $id, bool $existing = false): array
    {
        if (! in_array($scope, self::SCOPES, true)) {
            throw ValidationException::withMessages(['scope' => __('service_reports:errors.scope')]);
        }
        if ($scope === 'project') {
            return ['id' => null, 'name' => '', 'packages' => null, 'user' => null, 'contract' => null];
        }
        if ($id === null || $id === '') {
            self::refuse();
        }
        switch ($scope) {
            case 'work_package':
                $package = $this->projects->workPackages([$id])[$id] ?? null;
                if ($package === null || $package['project_id'] !== $projectId) {
                    self::refuse();
                }

                return ['id' => $id, 'name' => trim("{$package['code']} {$package['name']}"), 'packages' => $this->projects->packageTree($id), 'user' => null, 'contract' => null];
            case 'contract':
                $contract = $this->projects->contract($id);
                if ($contract === null || $contract['project_id'] !== $projectId) {
                    self::refuse();
                }

                // The time booked on the contract, wherever its work packages are now (P-4).
                return ['id' => $id, 'name' => $contract['number'], 'packages' => null, 'user' => null, 'contract' => $id];
            default:
                // Someone of this tenant who is a member of the project or has approved time in it; the report of
                // a person removed from the project since is still approved and gets new versions (SEC-23).
                $user = User::query()->find($id);
                if ($user === null || ! ($existing || in_array($id, $this->projects->outline([$projectId])[$projectId]['members'] ?? [], true) || $this->time->worked($projectId, $id))) {
                    self::refuse();
                }

                return ['id' => $id, 'name' => $user->name, 'packages' => null, 'user' => $id, 'contract' => null];
        }
    }

    private static function refuse(): never
    {
        throw ValidationException::withMessages(['scope_id' => __('service_reports:errors.scope')]);
    }

    /**
     * Approved time of the project in the period, only that of the preset.
     *
     * @param  array{id: string|null, name: string, packages: list<string>|null, user: string|null, contract: string|null}  $preset
     * @return list<ApprovedRow>
     */
    private function rows(string $projectId, string $from, string $to, array $preset): array
    {
        return array_values(array_filter(
            $this->time->between($projectId, $from, $to),
            fn (array $r): bool => ($preset['packages'] === null || in_array($r['work_package_id'], $preset['packages'], true)) && ($preset['user'] === null || $r['user_id'] === $preset['user'])
                && ($preset['contract'] === null || $r['contract_id'] === $preset['contract']),
        ));
    }

    /**
     * The contracts of the rows with their hour budget and what was used of it by the
     * end of the period: approved time booked on the contract, corrections included, as
     * the budget alerts and the contract totals count it (S-0941, P-4). Hours only;
     * money budgets are not shown.
     *
     * @param  list<ApprovedRow>  $rows
     * @return list<array{number: string, budget_minutes: int|null, used_minutes: int|null}> used minutes only with a budget
     */
    private function contracts(string $projectId, string $to, array $rows): array
    {
        $contracts = [];
        foreach (array_unique(array_column($rows, 'contract_id')) as $id) {
            $contract = $id === null || isset($contracts[$id]) ? null : $this->projects->contract($id);
            if ($contract !== null) {
                $contracts[$contract['id']] = $contract;
            }
        }
        $result = [];
        foreach ($contracts as $id => $contract) {
            // A budget of 0 is none, as for the budget alerts.
            $contract['budget_minutes'] = $contract['budget_minutes'] ?: null;
            $used = null;
            if ($contract['budget_minutes'] !== null) {
                // Added up by the database, not read entry by entry inside the lock of the project (SEC-24).
                $used = $this->time->contractMinutes($projectId, $id, $to);
            }
            $result[] = ['number' => $contract['number'], 'budget_minutes' => $contract['budget_minutes'], 'used_minutes' => $used];
        }
        usort($result, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));

        return $result;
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
