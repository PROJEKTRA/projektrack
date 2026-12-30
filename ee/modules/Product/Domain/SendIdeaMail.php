<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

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
use Throwable;

/** Mails one answer to one contact (S-2072): the title, what became of it and the answer, nothing else. */
class SendIdeaMail implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(private readonly string $tenantId, private readonly string $mailId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId);
        $tenants->run($tenant, function () use ($tenant): void {
            $mail = IdeaMail::query()->find($this->mailId);
            $idea = $mail === null ? null : Idea::query()->find($mail->idea_id);
            if ($mail === null || $idea === null || $mail->status !== 'queued') {
                return;
            }
            // The policy for addresses outside may have changed while the mail waited (BL-061).
            try {
                app(ExternalSharing::class)->ensure([$mail->recipient], 'idea_answer', User::query()->find($mail->actor_id));
            } catch (ValidationException) {
                $mail->update(['status' => 'failed']);

                return;
            }
            $strings = app(Strings::class);
            $plain = ['title' => $mail->title ?? $idea->title, 'company' => $tenant->name];
            $safe = AppNotice::escapeMarkdown($plain);
            $message = (new MailMessage)
                ->subject($strings->get('product:mail.subject', $plain, $mail->locale))
                ->greeting($strings->get('product:mail.greeting', [], $mail->locale))
                ->line($strings->get("product:mail.state.{$mail->state}", $safe, $mail->locale));
            foreach (preg_split('/\R+/u', (string) $mail->answer, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                $message->line(AppNotice::escapeMarkdown(['line' => $line])['line']);
            }
            app(PlanLimit::class)->ensureMails('mails');
            Notification::route('mail', $mail->recipient)->notifyNow(new AnswerMail($message->salutation((string) $safe['company'])));
            $mail->update(['status' => 'sent']);
        });
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => IdeaMail::query()->whereKey($this->mailId)->update(['status' => 'failed']));
    }
}
