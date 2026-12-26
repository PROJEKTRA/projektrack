<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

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
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Throwable;

/** Mails one request with a link made for this mail, so the secret is never stored. */
class SendRequest implements ShouldBeEncrypted, ShouldQueue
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
            $delivery = SignoffDelivery::query()->findOrFail($this->deliveryId);
            if ($delivery->status !== 'queued') {
                return;
            }
            $request = SignoffRequest::query()->findOrFail($delivery->signoff_request_id);
            $reports = app(ReportDocuments::class);
            $report = $reports->find($request->report_id);
            // Answered, withdrawn or replaced while it waited.
            if ($request->status !== 'open' || $report === null || ! $report['current']) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            // The policy for external sharing may have changed while the mail waited (BL-061).
            try {
                app(ExternalSharing::class)->ensure([$delivery->recipient], 'signoff_mail', User::query()->find($delivery->sent_by));
            } catch (ValidationException) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            $made = app(Signoffs::class)->link($request, User::query()->findOrFail($delivery->sent_by), $delivery->recipient);
            $delivery->update(['shared_link_id' => $made['link']->id]);
            $strings = app(Strings::class);
            $locale = app(TenantLanguages::class)->official($report['locale']);
            $seller = $reports->page($report['id'])['seller'];
            $args = AppNotice::escapeMarkdown(['number' => $report['label'], 'seller' => $seller]);
            $mail = (new MailMessage)
                ->subject($strings->get('signoff:mail.subject', ['number' => $report['label']], $locale))
                ->greeting($strings->get('signoff:mail.greeting', [], $locale))
                ->line($strings->get('signoff:mail.body', $args, $locale))
                ->action($strings->get('signoff:mail.open', [], $locale), $made['url'])
                ->salutation(is_string($args['seller']) ? $args['seller'] : '');
            // Other mails of the day may have gone out before this one.
            app(PlanLimit::class)->ensureMails('mails');
            Notification::route('mail', $delivery->recipient)->notifyNow(new RequestMail($mail));
            $delivery->update(['status' => 'sent']);
        });
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => SignoffDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed']));
    }
}
