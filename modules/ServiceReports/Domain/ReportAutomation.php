<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Automation\AutomationSource;
use App\Automation\Done;
use App\Automation\Happened;
use App\I18n\Formats;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Service reports in rules: with a schedule, the reports of a month are made
 * by themselves and wait for the project leads (PRD-REP-08). Approval stays
 * with a person.
 */
final class ReportAutomation extends AutomationSource
{
    private const array PERIODS = ['month', 'quarter', 'week'];

    /** Projects with a problem named in the log of the rule. */
    private const int NAMED = 5;

    public function __construct(
        private readonly ReportBatch $batch,
        private readonly Permissions $permissions,
        private readonly ProjectMemberships $memberships,
        private readonly TenantContext $tenant,
        private readonly Formats $formats,
    ) {}

    public function answers(): array
    {
        return ['reports.count', 'reports.period'];
    }

    public function actions(User $user, ?string $projectId): array
    {
        if (! in_array('service_reports.generate', $this->permissions->anywhere($user), true)) {
            return [];
        }

        return [['key' => 'service_reports.make', 'label' => 'service_reports:auto.make', 'items' => null, 'settings' => [
            ['key' => 'period', 'label' => 'service_reports:field.period', 'kind' => 'choice', 'required' => true, 'options' => self::options('period', self::PERIODS)],
            ['key' => 'amounts', 'label' => 'service_reports:auto.amounts', 'kind' => 'choice', 'required' => true, 'options' => self::options('auto.amounts', ['without', 'with'])],
            ['key' => 'tell', 'label' => 'service_reports:auto.tell', 'kind' => 'choice', 'required' => true, 'options' => self::options('auto.tell', ['leads', 'nobody'])],
        ]]];
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{value: string, text: string}>
     */
    private static function options(string $group, array $keys): array
    {
        return array_map(fn (string $k): array => ['value' => $k, 'text' => (string) __("service_reports:{$group}.{$k}")], $keys);
    }

    public function reads(string $action): array
    {
        return ['right' => 'service_reports.view', 'label' => 'service_reports:auto.make'];
    }

    public function act(string $action, array $settings, Happened $happened, User $as, bool $trial): Done
    {
        if ($action !== 'service_reports.make') {
            return parent::act($action, $settings, $happened, $as, $trial);
        }
        [$from, $to] = $this->period($settings['period'] ?? null);
        $format = $this->formats->for(null);
        $period = $format->day($from).' - '.$format->day($to);
        if ($trial) {
            return new Done((string) __('service_reports:auto.would', ['period' => $period]), values: ['reports.count' => '0', 'reports.period' => $period]);
        }
        $result = $this->batch->generate($from, $to, ($settings['amounts'] ?? null) === 'with', $as, $happened->projectId);
        if (($settings['tell'] ?? null) === 'leads') {
            $this->tell($result['created'], $from, $to, $as);
        }
        $did = (string) __('service_reports:auto.did', ['count' => count($result['created']), 'period' => $period]);
        foreach (array_slice($result['failed'], 0, self::NAMED) as $failed) {
            $did .= " {$failed['project']}: {$failed['reason']}";
        }

        // Many projects: the rest in a job of its own, so each one ends in time.
        return new Done($did, $result['left'] > 0 ? [['do' => $action, 'settings' => $settings]] : [], $result['left'] > 0 ? CarbonImmutable::now() : null, values: ['reports.count' => (string) count($result['created']), 'reports.period' => $period]);
    }

    /** @return array{0: string, 1: string} the last whole month, quarter or week of the company */
    private function period(mixed $which): array
    {
        $today = CarbonImmutable::now($this->tenant->current()->timezone);
        $start = match ($which) {
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY)->subWeek(),
            'quarter' => $today->startOfQuarter()->subMonthsNoOverflow(3),
            default => $today->startOfMonth()->subMonthNoOverflow(),
        };
        $end = match ($which) {
            'week' => $start->addDays(6),
            'quarter' => $start->endOfQuarter(),
            default => $start->endOfMonth(),
        };

        return [$start->toDateString(), $end->toDateString()];
    }

    /**
     * One message for each person with all projects of that person; the owner
     * of the rule gets the reports nobody in the project may approve.
     *
     * @param  list<ServiceReport>  $reports
     */
    private function tell(array $reports, string $from, string $to, User $owner): void
    {
        $counts = [];
        $people = [];
        foreach ($reports as $report) {
            $users = User::query()->whereIn('id', $this->memberships->membersOf($report->projectIds()))->get()->filter(fn (User $u): bool => $this->permissions->allows($u, 'service_reports.approve', $report->project_id)
                && (! $report->with_amounts || $this->permissions->allows($u, 'service_reports.view_amounts', $report->project_id)));
            foreach ($users->isEmpty() ? [$owner] : $users as $user) {
                $people[$user->id] = $user;
                $counts[$user->id] = ($counts[$user->id] ?? 0) + 1;
            }
        }
        foreach ($people as $id => $user) {
            $format = $this->formats->for($user);
            $user->notify(new ReportsReady($counts[$id], $format->day($from), $format->day($to)));
        }
    }
}
