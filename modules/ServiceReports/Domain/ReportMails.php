<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\Support\Lists;
use App\Tenancy\PlanLimit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Throwable;

/**
 * Sends the approved reports of a period to the contacts of their customers,
 * one mail for each customer and address (S-1837, PRD-REP-07). Only the last,
 * approved version goes out, and only to contacts of the customer it names. The
 * audit log holds numbers and counts, never addresses.
 *
 * @phpstan-type Sent array{to: string, at: string, status: string}
 * @phpstan-type Offer array{id: string, label: string, project: string, from: string, to: string, with_amounts: bool, sent: list<Sent>, chosen: bool}
 * @phpstan-type Customer array{id: string, name: string, contacts: list<string>, chosen: list<string>, reports: list<Offer>}
 * @phpstan-type LeftOut array{label: string, project: string, reason: string}
 */
final class ReportMails
{
    /** Addresses of one customer in one send. */
    public const int RECIPIENTS = 5;

    /** Reports looked at for one period; a shorter one has fewer. */
    public const int REPORTS = 300;

    /** Mails of one person within a day. */
    public const int PER_USER_A_DAY = 200;

    /** The same report goes to the same address only once within this time. */
    public const int REPEAT_MINUTES = 10;

    /** Together the files of one mail; more is refused by many mail servers. */
    public const int MAIL_BYTES = 10 * 1024 * 1024;

    /** What is read of many reports at once; the content and the entries are large. */
    private const array COLUMNS = ['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'scope', 'scope_id', 'period_from', 'period_to', 'with_amounts', 'approved_at', 'outdated_at'];

    /** @var array<string, array{active: bool, name: string}> what is known of each customer on a day, for this request */
    private array $known = [];

    public function __construct(
        private readonly ReportAccess $access,
        private readonly CompanyDirectory $companies,
        private readonly ProjectDirectory $projects,
        private readonly ExternalSharing $sharing,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Who would get what: the last version of every report inside the period the person sees, and why some stay here.
     *
     * @return array{customers: list<Customer>, left_out: list<LeftOut>}
     */
    public function plan(string $from, string $to, User $user): array
    {
        $last = [];
        foreach (ServiceReport::query()->select(self::COLUMNS)->whereDate('period_from', '>=', $from)->whereDate('period_to', '<=', $to)->orderBy('number')->orderBy('version')->get() as $report) {
            $last[$report->number] = $report;
        }
        $reports = array_values(array_filter($last, fn (ServiceReport $r): bool => $this->access->sees($user, $r)));
        if (count($reports) > self::REPORTS) {
            throw ValidationException::withMessages(['period_to' => __('service_reports:errors.send_many', ['max' => self::REPORTS])]);
        }
        $projects = $this->projects->projects(array_values(array_unique(array_merge([], ...array_map(fn (ServiceReport $r): array => $r->projectIds(), $reports)))));
        $sent = $this->sentTo(array_map(fn (ServiceReport $r): string => $r->id, $reports));
        $customers = [];
        $offers = [];
        $left = [];
        foreach ($reports as $report) {
            $company = $this->companyOf($report, $projects);
            $project = $report->project_id === null ? '' : trim(($projects[$report->project_id]['number'] ?? '').' '.($projects[$report->project_id]['name'] ?? ''));
            $reason = $this->reason($report, $company, $user, true);
            if ($reason === null && $company !== null) {
                $customers[$company] ??= $this->customer($company);
                $reason = $customers[$company]['reason'];
            }
            if ($reason !== null || $company === null) {
                $left[] = ['label' => $report->label(), 'project' => $project, 'reason' => (string) $reason];

                continue;
            }
            $went = $sent[$report->id] ?? [];
            $offers[$company][] = [
                'id' => $report->id, 'label' => $report->label(), 'project' => $project, 'from' => $report->period_from->toDateString(), 'to' => $report->period_to->toDateString(), 'with_amounts' => $report->with_amounts,
                'sent' => $went, 'chosen' => array_all($went, fn (array $s): bool => $s['status'] === 'failed'),
            ];
        }
        $result = [];
        foreach ($offers as $company => $of) {
            $c = $customers[$company];
            $result[] = ['id' => $c['id'], 'name' => $c['name'], 'contacts' => $c['contacts'], 'chosen' => $c['chosen'], 'reports' => $of];
        }
        usort($result, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return ['customers' => $result, 'left_out' => $left];
    }

    /**
     * @param  list<array{company_id: string, recipients: list<string>, report_ids: list<string>}>  $mails  one for each customer
     * @return int the number of mails queued
     */
    public function send(array $mails, User $actor): int
    {
        if (count(array_merge([], ...array_column($mails, 'report_ids'))) > self::REPORTS) {
            throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_too_many', ['max' => self::REPORTS])]);
        }
        $count = 0;
        foreach ($mails as $key => $mail) {
            $mails[$key]['recipients'] = array_values(array_unique(array_map(fn (string $address): string => mb_strtolower(trim($address)), $mail['recipients'])));
            if (array_diff($mails[$key]['recipients'], $this->companies->contactAddresses($mail['company_id'])) !== []) {
                throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_recipients')]);
            }
            $count += count($mails[$key]['recipients']);
        }
        // The tenant's policy for external sharing (BL-061), before anything is counted or queued, so the refusal is audited.
        $this->sharing->ensure(array_merge([], ...array_column($mails, 'recipients')), 'service_report', $actor, 'mails');
        app(PlanLimit::class)->ensureMails('mails', $count);
        // Counted before it is checked, so parallel requests cannot all pass; given back when nothing was sent.
        $limit = "service-report-mail:{$actor->tenant_id}:{$actor->id}";
        if (RateLimiter::increment($limit, 86_400, $count) > self::PER_USER_A_DAY) {
            RateLimiter::decrement($limit, 86_400, $count);
            throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_a_day', ['max' => self::PER_USER_A_DAY])]);
        }
        $ids = [];
        try {
            DB::transaction(function () use ($mails, $actor, &$ids): void {
                // One send at a time for each report, in one order: a double click finds what the first one made.
                $reports = ServiceReport::query()->whereIn('id', array_merge([], ...array_column($mails, 'report_ids')))->orderBy('id')->lockForUpdate()->get(self::COLUMNS)->keyBy('id');
                foreach ($mails as $mail) {
                    $ids[] = $this->queue($mail, $reports, $actor);
                }
            });
        } catch (Throwable $e) {
            if ($ids === [] || ! ReportDelivery::query()->whereIn('mail_id', $ids)->where('status', 'sent')->exists()) {
                RateLimiter::decrement($limit, 86_400, $count);
            }
            throw $e;
        }

        return $count;
    }

    /**
     * @param  array{company_id: string, recipients: list<string>, report_ids: list<string>}  $mail
     * @param  Collection<string, ServiceReport>  $reports
     */
    private function queue(array $mail, Collection $reports, User $actor): string
    {
        $company = $this->companies->names([$mail['company_id']])[$mail['company_id']] ?? '';
        foreach ($mail['report_ids'] as $id) {
            $report = $reports->get($id);
            // Hidden reports look like missing ones.
            abort_if($report === null || ! $this->access->sees($actor, $report), 404);
            $of = $this->companyOf($report);
            if ($of !== $mail['company_id'] || $this->reason($report, $of, $actor) !== null) {
                throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_changed', ['number' => $report->label()])]);
            }
        }
        if ((int) ServiceReportFile::query()->whereIn('service_report_id', $mail['report_ids'])->where('format', 'pdf')->sum('size_bytes') > self::MAIL_BYTES) {
            throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_large', ['customer' => $company, 'max' => intdiv(self::MAIL_BYTES, 1024 * 1024)])]);
        }
        $before = fn (string $status): Builder => ReportDelivery::query()->whereIn('service_report_id', $mail['report_ids'])->whereIn('recipient', $mail['recipients'])->where('status', $status);
        // A slow queue is no reason for a second one.
        if ($before('queued')->exists()) {
            throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_waiting', ['customer' => $company])]);
        }
        if ($before('sent')->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))->exists()) {
            throw ValidationException::withMessages(['mails' => __('service_reports:errors.send_recent', ['customer' => $company, 'minutes' => self::REPEAT_MINUTES])]);
        }
        $mailId = (string) Str::ulid();
        $deliveries = [];
        foreach ($mail['report_ids'] as $id) {
            foreach ($mail['recipients'] as $address) {
                $deliveries[$address][] = ReportDelivery::query()->create(['mail_id' => $mailId, 'service_report_id' => $id, 'recipient' => $address, 'status' => 'queued', 'sent_by' => $actor->id])->id;
            }
            $report = $reports->get($id);
            $this->audit->record('service_reports.sent', $report, ['number' => $report?->number, 'version' => $report?->version, 'with_amounts' => $report?->with_amounts, 'recipients' => count($mail['recipients'])], $actor);
        }
        foreach ($deliveries as $ids) {
            SendReports::dispatch($actor->tenant_id, $ids);
        }

        return $mailId;
    }

    /**
     * Why a report stays here, or null. Its content is read last: it is large.
     *
     * @param  bool  $isLast  known to be the last version
     */
    public function reason(ServiceReport $report, ?string $company, User $user, bool $isLast = false): ?string
    {
        return match (true) {
            $report->scope === 'person' || $company === null => 'inside',
            $report->outdated_at !== null => 'outdated',
            $report->approved_at === null => 'draft',
            ! $isLast && ServiceReport::query()->where('number', $report->number)->where('version', '>', $report->version)->exists() => 'outdated',
            ! $this->access->allows($user, 'service_reports.send', $report) => 'no_right',
            ! $this->known($company, $report->period_to->toDateString())['active'] => 'inactive',
            // The project can have gone to another customer since: a report never reaches somebody it does not name.
            ! $this->isFor($report, $company) => 'other_customer',
            default => null,
        };
    }

    /** By the customer in its content; one from before that was kept has only the name, which must then belong to one customer alone. */
    private function isFor(ServiceReport $report, string $company): bool
    {
        $content = ServiceReport::query()->findOrFail($report->id)->content();
        if (isset($content['company_id'])) {
            return $content['company_id'] === $company;
        }
        $name = $this->known($company, $report->period_to->toDateString())['name'];

        return ($content['company'] ?? null) === $name && $this->companies->find('', $name) === $company;
    }

    /** @param array<string, array{company_id: string}>|null $projects those read already */
    public function companyOf(ServiceReport $report, ?array $projects = null): ?string
    {
        return $report->project_id === null ? ($report->scope === 'company' ? $report->scope_id : null) : ($projects ?? $this->projects->projects([$report->project_id]))[$report->project_id]['company_id'] ?? null;
    }

    /** @return array{active: bool, name: string} */
    private function known(string $company, string $day): array
    {
        return $this->known["{$company}|{$day}"] ??= ['active' => $this->companies->isActive($company), 'name' => $this->companies->billing($company, $day)['name'] ?? ''];
    }

    /** @return array{id: string, name: string, contacts: list<string>, chosen: list<string>, reason: string|null} */
    private function customer(string $id): array
    {
        $known = $this->companies->contactAddresses($id);
        $contacts = array_values(array_filter($known, fn (string $address): bool => $this->sharing->allows($address)));
        // As last time; else who gets the invoices, else the only one there is.
        $chosen = array_values(array_intersect($this->lastTime($id), $contacts)) ?: array_values(array_intersect($this->companies->invoiceRecipients($id), $contacts));

        return [
            'id' => $id, 'name' => $this->companies->names([$id])[$id] ?? '', 'contacts' => $contacts, 'chosen' => array_slice($chosen === [] && count($contacts) === 1 ? $contacts : $chosen, 0, self::RECIPIENTS),
            'reason' => $contacts !== [] ? null : ($known === [] ? 'no_contact' : 'not_allowed'),
        ];
    }

    /** @return list<string> the addresses of the last mail with reports to this customer */
    private function lastTime(string $companyId): array
    {
        $projects = array_column(array_filter($this->projects->all(), fn (array $p): bool => $p['company_id'] === $companyId), 'id');
        $mail = ReportDelivery::query()->whereIn('status', ['queued', 'sent'])->whereIn('service_report_id', ServiceReport::query()->select('id')
            ->where(fn (Builder $q) => $q->whereIn('project_id', $projects)->orWhere(fn (Builder $q) => $q->where('scope', 'company')->where('scope_id', $companyId))))->orderByDesc('id')->first();

        return $mail === null ? [] : array_values(array_unique(Lists::strings(ReportDelivery::query()->where('mail_id', $mail->mail_id)->pluck('recipient'))));
    }

    /**
     * To whom each report went, the last state for each address.
     *
     * @param  list<string>  $reportIds
     * @return array<string, list<Sent>>
     */
    public function sentTo(array $reportIds): array
    {
        $result = [];
        foreach (ReportDelivery::query()->whereIn('service_report_id', $reportIds)->orderBy('id')->get() as $d) {
            $result[$d->service_report_id][$d->recipient] = ['to' => $d->recipient === ReportDelivery::ERASED ? '' : $d->recipient, 'at' => (string) $d->created_at?->toIso8601ZuluString(), 'status' => $d->status];
        }

        return array_map(array_values(...), $result);
    }
}
