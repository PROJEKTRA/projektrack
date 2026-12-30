<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Branding\Brand;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantUrls;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Mails one contact about a request (S-1974). What is written is read when it leaves: a text removed meanwhile is not in it. */
class SendCustomerMail implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    /** About half a day: a mail server that is down for a night loses nothing. */
    public int $tries = 9;

    /** @var list<int> seconds */
    public array $backoff = [60, 300, 900, 1800, 3600, 7200, 14400, 14400];

    public function __construct(private readonly string $tenantId, private readonly string $mailId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants, TenantUrls $urls): void
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId);
        $tenants->run($tenant, function () use ($tenant, $urls): void {
            $mail = ServiceMail::query()->findOrFail($this->mailId);
            if ($mail->status !== 'queued') {
                return;
            }
            $request = ServiceRequest::query()->findOrFail($mail->service_request_id);
            $message = $mail->service_message_id === null ? null : ServiceMessage::query()->find($mail->service_message_id);
            [$address, , $account] = app(PortalAccounts::class)->recipient($request);
            // The access of the person ended, or it was stopped, not allowed any more or removed while it waited.
            if ($address === null || mb_strtolower($address) !== $mail->recipient || MailStops::stopped($mail->recipient, $request->id, $mail->kind) || ! app(ExternalSharing::class)->allows($mail->recipient) || ($mail->kind === 'answer' && $message?->removed_at !== null)) {
                $mail->update(['status' => 'failed']);

                return;
            }
            app(PlanLimit::class)->ensureMails('mails');
            $built = $urls->within($tenant, fn (): MailMessage => $this->build($mail, $request, $message, $account));
            Notification::route('mail', $mail->recipient)->notifyNow((new CustomerMail($built))->locale($mail->locale));
            $mail->update(['status' => 'sent']);
        });
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => ServiceMail::query()->whereKey($this->mailId)->update(['status' => 'failed']));
    }

    private function build(ServiceMail $mail, ServiceRequest $request, ?ServiceMessage $message, bool $account): MailMessage
    {
        $strings = app(Strings::class);
        $locale = app(TenantLanguages::class)->official($mail->locale);
        $brand = app(Brand::class)->forCustomers()['name'];
        $words = ['number' => $request->label(), 'subject' => $request->subject, 'brand' => $brand];
        $safe = AppNotice::escapeMarkdown($words);
        $built = (new MailMessage)
            ->subject(MailThread::subject($request))
            ->greeting($strings->get('servicedesk:portal.mail.hello', [], $locale))
            ->line($strings->get("servicedesk:portal.mail.{$mail->kind}.body", $safe, $locale));
        if ($message !== null && $message->body !== null) {
            $name = app(Desk::class)->staffName($message->author_id === null || $message->rule !== null ? null : User::query()->find($message->author_id)?->name);
            $built->line(self::line("{$name}:"));
            foreach (preg_split('/\R/u', $message->body) ?: [] as $line) {
                $built->line(self::line($line));
            }
        }
        $rating = $mail->kind === Ratings::KIND ? ServiceRating::query()->where('service_request_id', $request->id)->whereNotNull('asked_at')->orderByDesc('closed_at')->first() : null;
        if ($rating !== null) {
            $built->action($strings->get('servicedesk:portal.mail.rating.action', [], $locale), route('service_desk.rating.show', ['rating' => $rating->id, 'key' => Ratings::key($rating)]));
        } elseif ($account) {
            $built->action($strings->get('servicedesk:portal.mail.open', [], $locale), route('portal.requests.show', $request->number));
        }

        app(MailThread::class)->address($built, $mail, $request, $locale, $brand);
        if (MailThread::mailbox($request) !== null) {
            $built->line($strings->get('servicedesk:portal.mail.answer_here', [], $locale));
        }

        return $built->line($strings->get('servicedesk:portal.mail.stop', ['url' => route('service_desk.stop.show', ['mail' => $mail->id, 'key' => MailStops::key($mail)])], $locale))
            ->salutation(self::line($brand));
    }

    private static function line(string $text): string
    {
        $safe = AppNotice::escapeMarkdown(['line' => $text])['line'];

        return is_string($safe) ? $safe : '';
    }
}
