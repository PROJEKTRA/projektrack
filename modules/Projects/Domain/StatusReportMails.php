<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\PlanLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Throwable;

/**
 * Mails an approved status report to contacts of the customer (BL-060). Only
 * the addresses of the contacts of the project's customer are accepted; the
 * audit log holds counts, never addresses or the note. A report takes at
 * most 50 mails a day and one person 100 over all reports.
 */
final class StatusReportMails
{
    /** Mails of one report within a day: ten sends of five. */
    public const int PER_REPORT_A_DAY = 50;

    /** Mails of one person within a day, over all reports; as the quotes. */
    public const int PER_USER_A_DAY = 100;

    /** The same report goes to the same address only once within this time. */
    public const int REPEAT_MINUTES = 10;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly CompanyDirectory $companies,
        private readonly ExternalSharing $sharing,
    ) {}

    /**
     * @param  list<string>  $recipients  valid addresses, at most five
     * @return int the number of mails queued
     */
    public function send(Project $project, StatusReport $report, array $recipients, ?string $note, User $actor): int
    {
        $recipients = array_values(array_unique(array_map(fn (string $address): string => mb_strtolower(trim($address)), $recipients)));
        if (array_diff($recipients, $this->companies->contactAddresses($project->company_id)) !== []) {
            throw ValidationException::withMessages(['recipients' => __('projects:errors.report_recipients')]);
        }
        // The tenant's policy for external sharing (BL-061), before anything is counted or queued, so the refusal is audited.
        $this->sharing->ensure($recipients, 'status_report', $actor);
        // Mails are counted, not sends, so a stolen session cannot use the mail server of the company for long. Counted
        // before it is checked, so parallel requests cannot all pass; given back when nothing was sent.
        $count = count($recipients);
        app(PlanLimit::class)->ensureMails('recipients', $count);
        $counted = [];
        foreach (["status-report-mail:{$actor->tenant_id}:{$report->id}" => [self::PER_REPORT_A_DAY, 'report_mails_per_report'], "status-report-mail-user:{$actor->tenant_id}:{$actor->id}" => [self::PER_USER_A_DAY, 'report_mails_a_day']] as $key => [$max, $message]) {
            $counted[] = $key;
            if (RateLimiter::increment($key, 86_400, $count) > $max) {
                foreach ($counted as $used) {
                    RateLimiter::decrement($used, 86_400, $count);
                }
                throw ValidationException::withMessages(['recipients' => __("projects:errors.{$message}", ['max' => $max, 'count' => $max])]);
            }
        }
        $ids = [];
        try {
            DB::transaction(function () use ($project, $report, $recipients, $note, $actor, &$ids): void {
                // One send at a time per report (a retried call, a double click), then: not again to an address within ten minutes.
                StatusReport::query()->whereKey($report->id)->lockForUpdate()->first();
                if (StatusReportDelivery::query()->where('report_id', $report->id)->whereIn('recipient', $recipients)->whereIn('status', ['queued', 'sent'])->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))->exists()) {
                    throw ValidationException::withMessages(['recipients' => __('projects:errors.report_recent', ['minutes' => self::REPEAT_MINUTES])]);
                }
                foreach ($recipients as $address) {
                    $delivery = StatusReportDelivery::query()->create(['report_id' => $report->id, 'recipient' => $address, 'status' => 'queued', 'note' => $note, 'sent_by' => $actor->id]);
                    $ids[] = $delivery->id;
                    SendStatusReport::dispatch($actor->tenant_id, $delivery->id);
                }
                $this->audit->record('projects.status_report.sent', $report, ['project_id' => $project->id, 'period_from' => $report->period_from->toDateString(), 'period_to' => $report->period_to->toDateString(), 'version' => $report->version, 'recipients' => count($recipients)], $actor);
            });
        } catch (Throwable $e) {
            // A mail that went out stays counted; a send that was rolled back or never left the queue is given back.
            if ($ids === [] || ! StatusReportDelivery::query()->whereIn('id', $ids)->where('status', 'sent')->exists()) {
                foreach ($counted as $used) {
                    RateLimiter::decrement($used, 86_400, $count);
                }
            }
            throw $e;
        }

        return count($recipients);
    }
}
