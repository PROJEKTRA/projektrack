<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Numbers;
use App\I18n\Strings;
use App\Models\SharedLink;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinks;
use App\Support\MailText;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Mails one sent quote as a PDF with a link of its own to accept or decline
 * it. The link is made here, so its secret is only in the mail.
 */
class SendQuote implements ShouldBeEncrypted, ShouldQueue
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
            $delivery = QuoteDelivery::query()->findOrFail($this->deliveryId);
            $version = QuoteVersion::query()->findOrFail($delivery->quote_version_id);
            $quotes = app(Quotes::class);
            if ($delivery->status === 'sent') {
                return;
            }
            // Decided, replaced or expired while it waited.
            if ($version->shownStatus($quotes->today()) !== 'sent' || $version->quote->lastSent()?->id !== $version->id) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            // The policy for external sharing may have changed while the mail waited (BL-061).
            try {
                app(ExternalSharing::class)->ensure([$delivery->recipient], 'quote_mail', User::query()->find($delivery->sent_by));
            } catch (ValidationException) {
                $delivery->update(['status' => 'failed']);

                return;
            }
            $content = $version->content();
            // Only a recipient can accept; a copy is the document alone.
            $made = $delivery->kind === 'to' ? self::link($version, User::query()->findOrFail($delivery->sent_by), $delivery->recipient) : null;
            if ($made !== null) {
                $delivery->update(['shared_link_id' => $made['link']->id]);
            }
            $locale = is_string($content['locale'] ?? null) ? $content['locale'] : 'bs';
            $number = "{$version->quote->number} v{$version->version}";
            $strings = app(Strings::class);
            $values = ['number' => $number, 'title' => is_string($content['title'] ?? null) ? $content['title'] : $version->quote->title, 'seller' => is_array($content['seller'] ?? null) && is_string($content['seller']['name'] ?? null) ? $content['seller']['name'] : ''];
            $args = AppNotice::escapeMarkdown($values);
            $own = fn (string $text): string => strtr($text, ['{number}' => $values['number'], '{title}' => $values['title'], '{seller}' => $values['seller']]);
            $mail = (new MailMessage)->subject($delivery->subject !== null ? $own($delivery->subject) : $strings->get('quotes:send.subject', ['number' => $number], $locale));
            if ($delivery->message === null) {
                $mail->greeting($strings->get('quotes:send.greeting', [], $locale))
                    ->line($strings->get($made === null ? 'quotes:send.body_copy' : 'quotes:send.body', $args, $locale));
            } else {
                // The sender greets; their words are text, never Markdown.
                $mail->greeting($strings->get('quotes:send.greeting', [], $locale));
                foreach (preg_split('/\R/u', $own($delivery->message)) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $mail->line(MailText::line($line));
                    }
                }
            }
            $files = app(QuoteFiles::class);
            $offered = $files->offered($content);
            $fits = array_sum(array_column($offered, 'bytes')) <= QuoteFiles::MAIL_BYTES;
            if (! $fits) {
                $mail->line($strings->get($made === null ? 'quotes:send.files_left_out' : 'quotes:send.files_on_page', [], $locale));
            }
            if ($made !== null) {
                $mail->action($strings->get('quotes:send.open', [], $locale), $made['url']);
            }
            $mail->salutation(is_string($args['seller']) ? $args['seller'] : '')
                ->attachData(app(QuotePdf::class)->render($content), Numbers::fileName($version->quote->number)."-v{$version->version}.pdf", ['mime' => 'application/pdf']);
            foreach ($fits ? $offered : [] as $one) {
                $bytes = $files->bytes($one['file']);
                if ($bytes !== null) {
                    $mail->attachData($bytes, $one['name'], ['mime' => $one['file']->mime_type]);
                }
            }
            try {
                // Other mails of the day may have gone out before this one.
                app(PlanLimit::class)->ensureMails('mails');
                Notification::route('mail', $delivery->recipient)->notifyNow(new QuoteMail($mail));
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

    /**
     * A new link that lives as long as the offer, at most as long as the company allows;
     * its secret is shown nowhere else.
     *
     * @return array{url: string, link: SharedLink}
     */
    public static function link(QuoteVersion $version, User $user, ?string $recipient = null): array
    {
        $days = (int) ceil(now()->diffInDays($version->valid_until->endOfDay(), true)) + 1;
        $made = app(SharedLinks::class)->create($user, QuoteLink::TYPE, $version->id, $recipient, QuoteLink::ACTIONS, $days);

        return ['url' => route('shared.show', ['token' => $made['token']]), 'link' => $made['link']];
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => QuoteDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed']));
    }
}
