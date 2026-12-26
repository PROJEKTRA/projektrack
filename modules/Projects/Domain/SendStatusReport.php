<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\Support\MailText;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use RuntimeException;
use Throwable;

/**
 * Mails one approved status report to one address, with its PDF made now from
 * the sealed text and figures. The texts are in the document language of the
 * customer. What was allowed at the send is checked again here, as the mail may
 * have waited: the delivery must still be queued, the address still a contact
 * of an active customer, the sender still active and still allowed to send, the
 * policy for sharing still met and the sealed report still as it was sealed.
 */
class SendStatusReport implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $tenantId, private readonly string $deliveryId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $delivery = StatusReportDelivery::query()->findOrFail($this->deliveryId);
            if ($delivery->status !== 'queued') {
                return;
            }
            $report = StatusReport::query()->findOrFail($delivery->report_id);
            $project = Project::query()->findOrFail($report->project_id);
            $sender = User::query()->find($delivery->sent_by);
            if ($sender === null || ! $this->allowed($delivery, $report, $project, $sender)) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            try {
                $mail = $this->message($delivery, $report, $project, $sender);
                // Other mails of the day may have gone out before this one.
                app(PlanLimit::class)->ensureMails('mails');
                Notification::route('mail', $delivery->recipient)->notifyNow(new StatusReportMail($mail));
            } catch (Throwable $e) {
                // The class only: the message of a transport may name the address.
                Log::warning('A status report mail failed.', ['exception' => $e::class]);
                // With a queue it is tried again, with a message that says nothing; without one the other mails of this send still have to go.
                if (config('queue.default') !== 'sync') {
                    throw new RuntimeException('The status report mail could not be sent.');
                }
                $delivery->update(['status' => 'failed']);

                return;
            }
            $delivery->update(['status' => 'sent']);
        });
    }

    private function allowed(StatusReportDelivery $delivery, StatusReport $report, Project $project, User $sender): bool
    {
        if ($sender->deactivated_at !== null || ! $sender->can('projects.view', $project) || ! $sender->can('projects.reports.send', $project)) {
            return false;
        }
        $companies = app(CompanyDirectory::class);
        if ($report->status !== 'approved' || ! $companies->isActive($project->company_id) || ! in_array($delivery->recipient, $companies->contactAddresses($project->company_id), true)) {
            return false;
        }
        // The policy for external sharing may have changed while the mail waited (BL-061).
        try {
            app(ExternalSharing::class)->ensure([$delivery->recipient], 'status_report_mail', $sender);
        } catch (ValidationException) {
            return false;
        }
        // Null is a report sealed before the seal existed, which cannot be checked.
        try {
            $intact = app(StatusReports::class)->intact($report);
        } catch (Throwable) {
            $intact = false;
        }
        if ($intact === false) {
            Log::warning('A status report mail was not sent: the sealed report does not match its seal.');

            return false;
        }

        return true;
    }

    private function message(StatusReportDelivery $delivery, StatusReport $report, Project $project, User $sender): MailMessage
    {
        $locale = app(TenantLanguages::class)->official(app(CompanyDirectory::class)->billing($project->company_id, now()->toDateString())['document_locale'] ?? 'bs');
        $strings = app(Strings::class);
        // The days as the PDF shows them, in the format of the document language.
        $formatLocale = Formats::defaultFor($locale);
        $format = new RegionalFormat($formatLocale, 'UTC', Formats::datePattern($formatLocale));
        $period = $strings->get('projects:reports.period', ['from' => $format->day($report->period_from->toDateString()), 'to' => $format->day($report->period_to->toDateString())], $locale);
        // One line in the subject: a break would start a new mail header.
        $name = trim((string) preg_replace('/\s+/u', ' ', $project->name));
        $args = AppNotice::escapeMarkdown(['project' => $name, 'period' => $period]);
        $mail = (new MailMessage)->subject($strings->get('projects:reports.mail.subject', ['project' => $name, 'period' => $period], $locale))
            ->greeting($strings->get('projects:reports.mail.greeting', [], $locale))
            ->line($strings->get('projects:reports.mail.body', [...$args, 'version' => $report->version], $locale))
            ->line($strings->get('projects:reports.mail.sent_by', AppNotice::escapeMarkdown(['name' => $sender->name]), $locale));
        if ($delivery->note !== null) {
            $mail->line($strings->get('projects:reports.mail.note', [], $locale));
            foreach (preg_split('/\R/u', $delivery->note) ?: [] as $line) {
                if (trim($line) !== '') {
                    $mail->line(MailText::line($line));
                }
            }
        }

        return $mail->salutation($strings->get('projects:reports.mail.salutation', [], $locale))
            ->attachData(app(StatusReportPdf::class)->render($project, $report, $locale, $formatLocale), StatusReportPdf::fileName($project, $report), ['mime' => 'application/pdf']);
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => StatusReportDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed']));
    }
}
