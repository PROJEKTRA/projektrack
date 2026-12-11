<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\I18n\Strings;
use App\Models\Tenant;
use App\Notifications\AppNotice;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

/** Mails a license that was bought online to the buyer. It is bound to one installation, so it is no secret. */
class SendLicense implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public int $backoff = 300;

    public function __construct(private readonly string $tenantId, private readonly string $orderId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $order = LicenseOrder::query()->find($this->orderId);
            if ($order === null || $order->buyer_email === null || $order->token === null || $order->status !== 'active') {
                return;
            }
            $strings = app(Strings::class);
            $locale = $order->buyer_locale ?? 'en';
            $args = AppNotice::escapeMarkdown(['number' => $order->number, 'customer' => $order->customer_name]);
            $mail = (new MailMessage)
                ->subject($strings->get('licensing:mail.subject', ['number' => $order->number], $locale))
                ->greeting($strings->get('licensing:mail.greeting', [], $locale))
                ->line($strings->get('licensing:mail.body', $args, $locale))
                ->line($strings->get('licensing:mail.install', [], $locale))
                ->salutation($strings->get('licensing:mail.thanks', [], $locale))
                ->attachData($order->token, "{$order->number}-{$order->serial}.lic", ['mime' => 'text/plain']);
            Notification::route('mail', $order->buyer_email)->notifyNow(new LicenseMail($mail));
        });
    }
}
