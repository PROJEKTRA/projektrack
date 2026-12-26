<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Documents\Numbers;
use App\I18n\Strings;
use App\Models\StoredFile;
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
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Renders and mails one invoice. Texts are in the language of the document.
 */
class SendInvoice implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $deliveryId,
    ) {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $delivery = InvoiceDelivery::query()->findOrFail($this->deliveryId);
            if ($delivery->status === 'sent') {
                return;
            }
            // The policy for external sharing may have changed while the mail waited (BL-101).
            try {
                app(ExternalSharing::class)->ensure([$delivery->recipient], 'invoice_mail', User::query()->find($delivery->sent_by));
            } catch (ValidationException) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            $invoice = Invoice::query()->findOrFail($delivery->invoice_id);
            $content = $invoice->content();
            $strings = app(Strings::class);
            $args = AppNotice::escapeMarkdown(['number' => (string) $invoice->number, 'seller' => is_array($content['seller'] ?? null) && is_string($content['seller']['name'] ?? null) ? $content['seller']['name'] : '']);
            $values = ['{number}' => (string) $invoice->number, '{seller}' => is_array($content['seller'] ?? null) && is_string($content['seller']['name'] ?? null) ? $content['seller']['name'] : ''];
            $mail = (new MailMessage)
                ->subject($delivery->subject !== null ? strtr($delivery->subject, $values) : $strings->get('invoices:send.subject', ['number' => (string) $invoice->number], $invoice->locale))
                ->greeting($strings->get('invoices:send.greeting', [], $invoice->locale));
            if ($delivery->message === null) {
                $mail->line($strings->get('invoices:send.body', $args, $invoice->locale));
            } else {
                // The sender's words are text, never Markdown.
                foreach (preg_split('/\R/u', strtr($delivery->message, $values)) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $mail->line(MailText::line($line));
                    }
                }
            }
            $mail->salutation(is_string($args['seller']) ? $args['seller'] : '')
                ->attachData(app(Originals::class)->pdf($invoice), Numbers::fileName((string) $invoice->number).'.pdf', ['mime' => 'application/pdf']);
            // An XRechnung is the XML; the PDF is only its picture.
            if (is_string($content['xml'] ?? null) && is_array($content['buyer'] ?? null) && in_array($content['buyer']['einvoice_format'] ?? null, ['xrechnung_cii', 'xrechnung_ubl'], true)) {
                $mail->attachData($content['xml'], Numbers::fileName((string) $invoice->number).'.xml', ['mime' => 'application/xml']);
            }
            if ($delivery->attachment_file_id !== null) {
                $file = StoredFile::query()->findOrFail($delivery->attachment_file_id);
                // A file the virus scan found infected is never mailed.
                if ($file->isInfected()) {
                    $delivery->update(['status' => 'failed']);

                    return;
                }
                $mail->attachData((string) Storage::disk($file->disk)->get($file->storage_key), $file->original_name, ['mime' => $file->mime_type]);
            }
            try {
                // Other mails of the day may have gone out before this one.
                app(PlanLimit::class)->ensureMails('mails');
                Notification::route('mail', $delivery->recipient)->notifyNow(new InvoiceMail($mail));
            } catch (Throwable $e) {
                // Without a queue the other mails of this send still have to go; with one it is tried again.
                if (config('queue.default') !== 'sync') {
                    throw $e;
                }
                report($e);
                $delivery->update(['status' => 'failed']);

                return;
            }
            $delivery->update(['status' => 'sent']);
        });
    }

    public function failed(?Throwable $e): void
    {
        $tenants = app(TenantContext::class);
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), fn () => InvoiceDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed']));
    }
}
