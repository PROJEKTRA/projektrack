<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Crm\Contracts\CompanyDirectory;
use RuntimeException;
use Throwable;

/**
 * Mails the approved reports of one customer to one address, with the PDFs
 * stored at their approval (S-1837). What was allowed at the send is checked
 * again here, as the mail may have waited.
 */
class SendReports implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    /**
     * By their ids, never by the address: the message of a failed query names what it was asked with.
     *
     * @param  list<string>  $deliveryIds  the reports of one mail to one address
     */
    public function __construct(private readonly string $tenantId, private readonly array $deliveryIds)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $rows = ReportDelivery::query()->whereIn('id', $this->deliveryIds)->where('status', 'queued')->get();
            $first = $rows->first();
            if ($first === null) {
                return;
            }
            $sender = User::query()->find($first->sent_by);
            $reports = ServiceReport::query()->whereIn('id', $rows->pluck('service_report_id'))->orderBy('number')->get();
            try {
                $company = $sender === null ? null : $this->customer($reports, $sender, $first->recipient);
                if ($sender === null || $company === null) {
                    $this->mark('failed');

                    return;
                }
                // Other mails of the day may have gone out before this one.
                app(PlanLimit::class)->ensureMails('mails');
                Notification::route('mail', $first->recipient)->notifyNow(new ReportMail($this->message($reports, $company, $sender)));
            } catch (Throwable $e) {
                // The class only: the message of a transport may name the address.
                Log::warning('A mail with service reports failed.', ['exception' => $e::class]);
                // With a queue it is tried again; without one the other mails of this send still have to go.
                if (config('queue.default') !== 'sync') {
                    throw new RuntimeException('The mail with service reports could not be sent.');
                }
                $this->mark('failed');

                return;
            }
            $this->mark('sent');
        });
    }

    /**
     * The customer all of these reports may still go to, or null.
     *
     * @param  Collection<int, ServiceReport>  $reports
     */
    private function customer(Collection $reports, User $sender, string $recipient): ?string
    {
        $mails = app(ReportMails::class);
        $company = $reports->first() === null ? null : $mails->companyOf($reports->first());
        if ($company === null || $sender->deactivated_at !== null || ! in_array($recipient, app(CompanyDirectory::class)->contactAddresses($company), true)) {
            return null;
        }
        // The policy for external sharing may have changed while the mail waited (BL-061).
        if (! app(ExternalSharing::class)->allows($recipient)) {
            return null;
        }

        return $reports->every(fn (ServiceReport $r): bool => $mails->companyOf($r) === $company && app(ReportAccess::class)->sees($sender, $r) && $mails->reason($r, $company, $sender) === null) ? $company : null;
    }

    /** @param Collection<int, ServiceReport> $reports */
    private function message(Collection $reports, string $company, User $sender): MailMessage
    {
        $locale = app(TenantLanguages::class)->official(app(CompanyDirectory::class)->billing($company, now()->toDateString())['document_locale'] ?? 'bs');
        $strings = app(Strings::class);
        $formatLocale = Formats::defaultFor($locale);
        $format = new RegionalFormat($formatLocale, 'UTC', Formats::datePattern($formatLocale));
        $period = ['from' => $format->day((string) $reports->min(fn (ServiceReport $r): string => $r->period_from->toDateString())), 'to' => $format->day((string) $reports->max(fn (ServiceReport $r): string => $r->period_to->toDateString()))];
        $values = [...$period, 'count' => $reports->count()];
        $mail = (new MailMessage)->subject($strings->get('service_reports:mail.subject', $values, $locale))
            ->greeting($strings->get('service_reports:mail.greeting', [], $locale))
            ->line($strings->get('service_reports:mail.body', AppNotice::escapeMarkdown($values), $locale))
            ->line($strings->get('service_reports:mail.numbers', AppNotice::escapeMarkdown(['numbers' => $reports->map(fn (ServiceReport $r): string => $r->label())->implode(', ')]), $locale))
            ->line($strings->get('service_reports:mail.sent_by', AppNotice::escapeMarkdown(['name' => $sender->name]), $locale))
            ->salutation($strings->get('service_reports:mail.salutation', [], $locale));
        foreach ($reports as $report) {
            $mail->attachData(app(ReportFiles::class)->bytes($report, 'pdf', $sender), $report->fileName('pdf'), ['mime' => 'application/pdf']);
        }

        return $mail;
    }

    private function mark(string $status): void
    {
        ReportDelivery::query()->whereIn('id', $this->deliveryIds)->where('status', 'queued')->update(['status' => $status]);
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => $this->mark('failed'));
    }
}
