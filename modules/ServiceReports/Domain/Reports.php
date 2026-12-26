<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Authorization\Permissions;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Contracts\ServiceCategories;
use Modules\Rates\Contracts\TimeValues;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\TimeApproved;
use Throwable;

/**
 * @phpstan-import-type ApprovedRow from ApprovedTime
 * @phpstan-import-type Look from ReportLook
 *
 * @phpstan-type Subject array{project_id: string|null, project_ids: list<string>|null, left_out: int, company_id: string|null, scope: string, scope_id: string|null, name: string, project: string, labels: array<string, array{number: string, name: string}>|null, rows: list<ApprovedRow>}
 */
final class Reports
{
    private const int MAX_ROWS = 1500;

    /** Over several projects (S-1827). */
    private const int MAX_WIDE = 5000;

    /** Presets of a report inside its project (S-0953): all of it, a work package with the packages below, a contract, a person. */
    public const array SCOPES = ['project', 'work_package', 'contract', 'user'];

    /** Over several projects (S-1827): all of a customer, or all of a person, for the inside only. */
    public const array WIDE = ['company', 'person'];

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
        private readonly Permissions $permissions,
        private readonly ReportLook $looks,
    ) {}

    /**
     * @param  ServiceReport|null  $previous  the approved last version this one follows, under its number (S-0957)
     * @param  string  $scope  one of SCOPES; $scopeId names the work package, contract or user
     * @param  bool  $preview  only shown (S-1703): no number, no lock, nothing stored or recorded
     * @param  Look|null  $look  null: as the version before, else as kept for the customer (S-1840)
     */
    public function generate(string $projectId, string $from, string $to, bool $withAmounts, User $actor, ?ServiceReport $previous = null, string $scope = 'project', ?string $scopeId = null, bool $preview = false, ?array $look = null): ServiceReport
    {
        $project = $this->projects->projects([$projectId])[$projectId] ?? abort(404);
        $preset = $this->preset($project['id'], $scope, $scopeId, $previous !== null);

        return $this->make(function () use ($project, $from, $to, $scope, $preset, $preview): array {
            // A correction of the time waits until the report stands, and the report waits for a correction: the outdated mark takes the same lock.
            if (! $preview) {
                $this->projects->lockForUpdate($project['id']);
            }

            return [
                'project_id' => $project['id'], 'project_ids' => null, 'left_out' => 0, 'company_id' => $project['company_id'], 'scope' => $scope, 'scope_id' => $preset['id'], 'name' => $preset['name'],
                'project' => "{$project['number']} {$project['name']}", 'labels' => null, 'rows' => $this->rows($project['id'], $from, $to, $preset),
            ];
        }, $from, $to, $withAmounts, $actor, $previous, $preview, $look);
    }

    /**
     * A report over all projects of a customer, or on all time of a person (S-1827): of the projects in
     * which the author may make reports. The others that have time are counted; such a report is never approved.
     *
     * @param  Look|null  $look
     */
    public function across(string $scope, string $id, string $from, string $to, bool $withAmounts, User $actor, ?ServiceReport $previous = null, bool $preview = false, ?array $look = null): ServiceReport
    {
        $person = $scope === 'person' ? User::query()->find($id) : null;
        $name = $person === null ? $this->companies->names([$id])[$id] ?? null : $person->name;
        if ($name === null || ($scope === 'person') !== ($person !== null)) {
            throw ValidationException::withMessages(['scope_id' => __('service_reports:errors.wide')]);
        }

        // Who may make no report in any of its projects gets the answer of a customer without time, before anything is locked or loaded.
        if ($scope === 'company' && ! array_any($this->projectsOf($id), fn (string $project): bool => $this->permissions->allows($actor, 'service_reports.generate', $project))) {
            throw ValidationException::withMessages(['period_from' => __('service_reports:errors.empty')]);
        }
        // Read before the transaction: some databases show it everything as it was at its first plain read, and that has to come after the locks.
        $lock = $this->toLock($scope, $id, $previous?->projectIds() ?? []);

        return $this->make(function () use ($scope, $id, $name, $from, $to, $withAmounts, $actor, $previous, $preview, $lock): array {
            if (! $preview) {
                $this->lock($scope, $id, $lock);
            }
            $rows = $this->wideRows($scope, $id, $from, $to);
            $projects = $this->projects->projects(array_values(array_unique(array_column($rows, 'project_id'))));
            uasort($projects, fn (array $a, array $b): int => strnatcmp($a['number'], $b['number']));
            $mine = array_filter($projects, fn (array $p): bool => $this->permissions->allows($actor, 'service_reports.generate', $p['id']));
            // How many other projects a colleague worked in is not said (S-1827).
            $left = $scope === 'person' ? min(1, count($projects) - count($mine)) : count($projects) - count($mine);
            // The next version replaces the one before: with a project missing it could never be approved, and no other could follow.
            if ($previous !== null && $left > 0) {
                throw ValidationException::withMessages(['report' => __($scope === 'person' ? 'service_reports:errors.left_out_person' : 'service_reports:errors.left_out', ['count' => $left])]);
            }
            if ($withAmounts && ! array_all($mine, fn (array $p): bool => $this->permissions->allows($actor, 'service_reports.view_amounts', $p['id']))) {
                throw ValidationException::withMessages(['with_amounts' => __('service_reports:errors.amounts_somewhere')]);
            }
            // Project by project, each in the order of its days.
            $place = array_flip(array_keys($mine));
            $rows = array_values(array_filter($rows, fn (array $r): bool => isset($mine[$r['project_id']])));
            usort($rows, fn (array $a, array $b): int => $place[$a['project_id']] <=> $place[$b['project_id']]);

            return [
                'project_id' => null, 'project_ids' => array_keys($mine), 'left_out' => $left, 'company_id' => $scope === 'company' ? $id : null, 'scope' => $scope, 'scope_id' => $id, 'name' => $name,
                'project' => '', 'labels' => $mine, 'rows' => $rows,
            ];
        }, $from, $to, $withAmounts, $actor, $previous, $preview, $look);
    }

    /**
     * Seals what the closure reads, inside the transaction that took the locks.
     *
     * @param  Closure(): Subject  $read
     * @param  Look|null  $look
     */
    private function make(Closure $read, string $from, string $to, bool $withAmounts, User $actor, ?ServiceReport $previous, bool $preview, ?array $look): ServiceReport
    {
        return DB::transaction(function () use ($read, $from, $to, $withAmounts, $actor, $previous, $preview, $look): ServiceReport {
            $about = $read();
            $rows = $about['rows'];
            if (count($rows) > ($about['project_id'] === null ? self::MAX_WIDE : self::MAX_ROWS)) {
                throw ValidationException::withMessages(['period_to' => __('service_reports:errors.too_long')]);
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['period_from' => __('service_reports:errors.empty')]);
            }
            $company = $about['company_id'] === null ? null : $this->companies->billing($about['company_id'], $to);
            $packages = $this->projects->workPackages(array_values(array_unique(array_column($rows, 'work_package_id'))));
            $values = $withAmounts ? $this->values->of(array_column($rows, 'id')) : [];
            $roles = $this->values->jobRoles(array_map(fn (array $r): array => ['user_id' => $r['user_id'], 'date' => $r['date']], $rows));
            // The job an entry was booked in, else the job role its person had on the day (BL-113).
            $jobs = app(BookingRoles::class)->names(array_column($rows, 'job_role_id'));
            // An invoice is in the language of the customer and takes no report in another one: the next version is in that of the customer.
            $look = self::look($look ?? ($previous === null ? $this->looks->kept($about['company_id']) : [...ReportLook::of($previous->content()), ...($withAmounts ? ['locale' => null] : [])]), $about, $withAmounts);
            $locale = app(TenantLanguages::class)->official($look['locale'] ?? $company['document_locale'] ?? null);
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
            // What each row is called in the report, also what it is grouped by.
            $names = [];
            foreach ($rows as $row) {
                $package = trim(($packages[$row['work_package_id']]['code'] ?? '').' '.($packages[$row['work_package_id']]['name'] ?? ''));
                // Packages of the same name in two projects stay two: each is named with the number of its project.
                $of = $about['labels'][$row['project_id']] ?? null;
                $category = $packages[$row['work_package_id']]['category'] ?? null;
                $names[$row['id']] = [
                    ...($of === null ? [] : ['project' => "{$of['number']} {$of['name']}"]),
                    'package' => $of === null ? $package : "{$of['number']} {$package}",
                    'user' => $people[$row['user_id']],
                    'role' => $jobs[$row['job_role_id'] ?? ''] ?? $roles[$row['user_id']][$row['date']] ?? $none('service_reports:document.no_role'),
                    'category' => $category === null ? $none('service_reports:document.no_category') : app(ServiceCategories::class)->name($category, $locale) ?? $none('service_reports:document.no_category'),
                ];
            }
            // The rows of a report over several projects stay together by project; each sort keeps the order it finds.
            if ($look['order'] === 'date_desc') {
                $place = array_flip(array_values(array_unique(array_column($rows, 'project_id'))));
                usort($rows, fn (array $a, array $b): int => [$place[$a['project_id']], $b['date']] <=> [$place[$b['project_id']], $a['date']]);
            }
            $by = $look['group'];
            if ($by !== null && $by !== 'project') {
                usort($rows, fn (array $a, array $b): int => strnatcasecmp($names[$a['id']][$by], $names[$b['id']][$by]) ?: strcmp($names[$a['id']][$by], $names[$b['id']][$by]));
            }
            $named = in_array('user', $look['columns'], true);
            $lines = [];
            $totals = [...($about['labels'] === null ? [] : ['project' => []]), 'package' => [], ...($named ? ['user' => []] : []), 'role' => [], 'category' => []];
            $minutes = 0;
            $amounts = [];
            $groups = [];
            $unvalued = 0;
            foreach ($rows as $row) {
                ['package' => $package, 'user' => $user, 'role' => $role, 'category' => $category] = $names[$row['id']];
                $project = $names[$row['id']]['project'] ?? null;
                $value = $values[$row['id']] ?? null;
                // A name that is left out is not in what is sealed either.
                $line = ['date' => $row['date'], ...($named ? ['user' => $user] : []), 'package' => $package, 'role' => $role, 'category' => $category, 'minutes' => $row['billable_minutes'], 'description' => $row['description'], 'correction' => $row['correction']];
                if ($project !== null) {
                    $line['project'] = $project;
                }
                foreach ($names[$row['id']] as $of => $key) {
                    if ($of !== 'user' || $named) {
                        $totals[$of][$key] = ($totals[$of][$key] ?? 0) + $row['billable_minutes'];
                    }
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
                        $groups[$key] ??= ['rate' => $value['rate'], 'currency' => $value['currency'], 'minutes' => 0, 'project' => $project];
                        $groups[$key]['minutes'] += $value['minutes'];
                    }
                }
                $lines[] = $line;
            }

            // Added up exactly; a sum no amount holds is refused rather than turned into a float.
            $sums = [];
            $byProject = [];
            foreach ($groups as $group) {
                try {
                    $amount = Amount::time($group['minutes'], $group['rate'], $group['currency']);
                    $sums[$group['currency']] = ($sums[$group['currency']] ?? BigInteger::zero())->plus($amount);
                    if ($group['project'] !== null) {
                        $byProject[$group['project']][$group['currency']] = ($byProject[$group['project']][$group['currency']] ?? 0) + $amount;
                    }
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
            if ($preview) {
                // The word of a draft stands where the number will be.
                $number = $this->strings->get('service_reports:preview.mark', [], $locale);
            } elseif ($previous === null) {
                $number = $this->numbers->next('service_report', 'SR');
            } else {
                $number = $previous->number;
                $version = $this->nextVersion($previous);
            }
            $snapshot = CanonicalJson::encode([
                'number' => $version > 1 ? "{$number} v{$version}" : $number, 'seller' => $this->seller(), 'company' => $company['name'] ?? '', 'project' => $about['project'],
                // Two customers can have the same name (S-1837).
                ...($company === null ? [] : ['company_id' => $company['id']]),
                'from' => $from, 'to' => $to, 'lines' => $lines, 'totals' => $totals, 'minutes' => $minutes, 'amounts' => $amounts, 'unvalued' => $unvalued, 'labels' => $labels, 'format' => $this->pdf->format($locale)->locale,
                // The preset and the contracts of the rows (S-0953); no budget on a document for the customer (BL-124).
                'scope' => ['kind' => $about['scope'], 'name' => $about['scope'] === 'user' && ! $named ? $labels['service_reports:document.one_person'] ?? '' : $about['name']], 'contracts' => $this->contracts($rows),
                ...($about['labels'] === null ? [] : ['project_amounts' => $byProject, 'left_out' => $about['left_out']]),
                // Only a look of its own (S-1840).
                ...($look === ReportLook::USUAL ? [] : ['look' => $look]),
            ]);
            $report = new ServiceReport([
                'number' => $number, 'version' => $version, 'project_id' => $about['project_id'], 'project_ids' => $about['project_ids'], 'left_out' => $about['left_out'], 'period_from' => $from, 'period_to' => $to, 'locale' => $locale,
                'with_amounts' => $withAmounts, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'entries' => $entries, 'created_by' => $actor->id,
                'scope' => $about['scope'], 'scope_id' => $about['scope_id'],
            ]);
            if ($preview) {
                return $report;
            }
            $report->save();
            $this->audit->record('service_reports.generated', $report, ['number' => $number, 'version' => $version, 'hash' => $report->content_hash], $actor);
            if ($previous !== null) {
                $this->audit->record('service_reports.version_created', $report, ['number' => $number, 'version' => $version, 'previous' => $previous->id, 'hash' => $report->content_hash], $actor);
            }

            return $report;
        }, 3);
    }

    /**
     * What this report can do without: the amount is rounded per work package and rate, so with amounts the package
     * stays, and over several projects it names the project; a report on a person is about their name; one project is no group.
     *
     * @param  Look  $look
     * @param  Subject  $about
     * @return Look
     */
    private static function look(array $look, array $about, bool $withAmounts): array
    {
        $stays = [...($withAmounts || $about['labels'] !== null ? ['package'] : []), ...($about['scope'] === 'person' ? ['user'] : [])];

        return ReportLook::read(['columns' => [...$look['columns'], ...$stays], 'group' => $look['group'] === 'project' && $about['labels'] === null ? null : $look['group']] + $look);
    }

    /** Freeze an approved report: its files are rendered once and stored with their SHA-256 (S-0957). */
    public function approve(ServiceReport $report, User $actor): ServiceReport
    {
        $lock = $report->project_id === null ? $this->toLock($report->scope, (string) $report->scope_id, $report->projectIds()) : [];
        // Files of an attempt that does not commit are deleted again.
        $written = [];
        try {
            return DB::transaction(function () use ($report, $actor, $lock, &$written): ServiceReport {
                $this->files->forget($written);
                $written = [];
                // The same lock as the generation and the outdated mark, taken first.
                if ($report->project_id === null) {
                    $this->lock($report->scope, (string) $report->scope_id, $lock);
                } else {
                    $this->projects->lockForUpdate($report->project_id);
                }
                $locked = ServiceReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
                if ($locked->approved_at !== null) {
                    throw ValidationException::withMessages(['report' => __('service_reports:errors.approved')]);
                }
                if ($locked->left_out > 0) {
                    throw ValidationException::withMessages(['report' => __($locked->scope === 'person' ? 'service_reports:errors.left_out_person' : 'service_reports:errors.left_out', ['count' => $locked->left_out])]);
                }
                // Time of the period changed after the report was generated; reports from before the entries were kept are generated again.
                $entries = $locked->entryIds();
                [$from, $to] = [$locked->period_from->toDateString(), $locked->period_to->toDateString()];
                $now = fn (): array => self::billable($locked->project_id === null
                    ? $this->wideRows($locked->scope, (string) $locked->scope_id, $from, $to)
                    : $this->rows($locked->project_id, $from, $to, $this->preset($locked->project_id, $locked->scope, $locked->scope_id, true)));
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
        [$from, $to] = [$report->period_from->toDateString(), $report->period_to->toDateString()];

        return $report->project_id === null
            ? $this->across($report->scope, (string) $report->scope_id, $from, $to, $report->with_amounts, $actor, $report)
            : $this->generate($report->project_id, $from, $to, $report->with_amounts, $actor, $report, $report->scope, $report->scope_id);
    }

    /**
     * Listener of approved and corrected time: every report of the project
     * whose period holds the day no longer shows the time as it is.
     */
    public function outdate(TimeApproved $event): void
    {
        // Waits for a report that is being generated or approved, so it is marked as well.
        $this->projects->lockForUpdate($event->projectId);
        $company = $this->projects->projects([$event->projectId])[$event->projectId]['company_id'] ?? null;
        // Only the reports it can concern, without their content: every approval of time comes here, and a report over
        // several projects is large.
        $reports = ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'scope', 'scope_id', 'entries', 'approved_at', 'outdated_at'])
            ->where(fn (Builder $q) => $q->where('project_id', $event->projectId)
                ->orWhere(fn (Builder $person) => $person->where('scope', 'person')->where('scope_id', $event->userId))
                ->orWhere(fn (Builder $wide) => $wide->where('scope', 'company')->where(fn (Builder $of) => $of->where('scope_id', $company)->orWhere('project_ids', 'like', "%\"{$event->projectId}\"%"))))
            ->whereNull('outdated_at')->whereDate('period_from', '<=', $event->date)->whereDate('period_to', '>=', $event->date)->lockForUpdate()->get();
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
                // Also time of a project that had none, and of one that went to another customer since (S-1827).
                'company' => $report->scope_id === $company || in_array($event->projectId, $report->projectIds(), true),
                'person' => $report->scope_id === $event->userId,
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
     * Approved time over all projects of a customer or of a person, whoever asks.
     *
     * @return list<ApprovedRow>
     */
    private function wideRows(string $scope, string $id, string $from, string $to): array
    {
        return $scope === 'person' ? $this->time->ofPerson($id, $from, $to) : $this->time->ofProjects($this->projectsOf($id), $from, $to);
    }

    /** @return list<string> */
    private function projectsOf(string $companyId): array
    {
        return array_column(array_filter($this->projects->all(), fn (array $p): bool => $p['company_id'] === $companyId), 'id');
    }

    /**
     * What an approval or correction of time takes before it changes anything that belongs in the report:
     * the person, or each project of the customer, always in the same order.
     *
     * @param  list<string>  $projects  from toLock()
     */
    private function lock(string $scope, string $id, array $projects): void
    {
        if ($scope === 'person') {
            User::query()->whereKey($id)->lockForUpdate()->first(['id', 'tenant_id']);

            return;
        }
        foreach ($projects as $project) {
            $this->projects->lockForUpdate($project);
        }
    }

    /**
     * @param  list<string>  $held  projects the report holds already
     * @return list<string>
     */
    private function toLock(string $scope, string $id, array $held): array
    {
        if ($scope === 'person') {
            return [];
        }
        $projects = array_values(array_unique([...$this->projectsOf($id), ...$held]));
        sort($projects);

        return $projects;
    }

    /** Entries of the period that the report does not hold because nobody approved them yet: for a customer also those of a project left out. */
    public function open(ServiceReport $report): int
    {
        [$from, $to] = [$report->period_from->toDateString(), $report->period_to->toDateString()];
        if ($report->scope === 'person') {
            return $this->time->openOfPerson((string) $report->scope_id, $report->projectIds(), $from, $to);
        }
        $projects = $report->scope === 'company' ? $this->projectsOf((string) $report->scope_id) : $report->projectIds();

        return array_sum(array_map(fn (string $project): int => $this->time->openCount($project, $from, $to), $projects));
    }

    /** The legal name on the invoices of the company, as in the foot of the report; without one the name of the workspace (S-1752). */
    private function seller(): string
    {
        $legal = app(TenantModules::class)->isEnabled('invoices') ? app(DocumentBasis::class)->seller()['name'] : '';

        return $legal !== '' ? $legal : $this->tenant->current()->name;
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
     * The numbers of the contracts of the rows.
     *
     * @param  list<ApprovedRow>  $rows
     * @return list<array{number: string}>
     */
    private function contracts(array $rows): array
    {
        $result = [];
        foreach (array_unique(array_filter(array_column($rows, 'contract_id'))) as $id) {
            $contract = $this->projects->contract($id);
            if ($contract !== null) {
                $result[] = ['number' => $contract['number']];
            }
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
