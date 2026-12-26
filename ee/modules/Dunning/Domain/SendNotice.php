<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Documents\Numbers;
use App\I18n\Strings;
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
use Modules\Invoices\Contracts\OpenInvoices;
use Throwable;

/**
 * Mails one reminder with the letter and the invoice, in the language of the
 * document.
 */
class SendNotice implements ShouldBeEncrypted, ShouldQueue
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
            $delivery = DunningDelivery::query()->findOrFail($this->deliveryId);
            if ($delivery->status === 'sent') {
                return;
            }
            $notice = DunningNotice::query()->findOrFail($delivery->dunning_notice_id);
            $invoices = app(OpenInvoices::class);
            // Paid, in full or in part, cancelled or put on hold while the mail waited.
            $dunning = app(Dunning::class);
            if ($invoices->overdue($dunning->today(), $notice->invoice_id) === [] || $dunning->changed($notice) || $dunning->held($notice->invoice_id)) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            // The policy for external sharing may have changed while the mail waited (BL-101).
            try {
                app(ExternalSharing::class)->ensure([$delivery->recipient], 'dunning_mail', User::query()->find($delivery->sent_by));
            } catch (ValidationException) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            $content = $notice->content();
            $locale = is_string($content['locale'] ?? null) ? $content['locale'] : 'bs';
            $title = is_string($content['title'] ?? null) ? $content['title'] : '';
            $strings = app(Strings::class);
            $args = AppNotice::escapeMarkdown(['number' => $notice->invoice_number, 'title' => $title, 'seller' => is_array($content['seller'] ?? null) && is_string($content['seller']['name'] ?? null) ? $content['seller']['name'] : '']);
            $mail = (new MailMessage)
                ->subject("{$title}: {$notice->invoice_number}")
                ->greeting($strings->get('dunning:mail.greeting', [], $locale))
                ->line($strings->get('dunning:mail.body', $args, $locale))
                ->salutation(is_string($args['seller']) ? $args['seller'] : '')
                ->attachData(app(NoticePdf::class)->render($notice), Numbers::fileName($notice->invoice_number)."-{$notice->level_no}.pdf", ['mime' => 'application/pdf'])
                ->attachData($invoices->pdf($notice->invoice_id), Numbers::fileName($notice->invoice_number).'.pdf', ['mime' => 'application/pdf']);
            // Other mails of the day may have gone out before this one.
            app(PlanLimit::class)->ensureMails('mails');
            Notification::route('mail', $delivery->recipient)->notifyNow(new NoticeMail($mail));
            $delivery->update(['status' => 'sent']);
        });
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => DunningDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed']));
    }
}
