<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\I18n\Strings;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppNotice;
use App\SharedLinks\ExternalSharing;
use App\SharedLinks\SharedLinks;
use App\Tenancy\PlanLimit;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantUrls;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Mails a question with a link made for this mail, so the secret is never stored (S-2000). */
class SendQuestion implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    /** Days a link still shows the outcome after the time to answer is over. */
    private const int READABLE = 30;

    public int $tries = 3;

    /** @var list<int> seconds, so that a short outage of the mail server does not end all tries */
    public array $backoff = [300, 1800];

    public function __construct(private readonly string $tenantId, private readonly string $questionId)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants, TenantUrls $urls): void
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId);
        $tenants->run($tenant, function () use ($tenant, $urls): void {
            $question = Question::query()->with('approval')->find($this->questionId);
            // Answered in the portal while the mail waited: the answer stands as it is.
            if ($question === null || $question->mail_status !== 'queued' || $question->approved !== null) {
                return;
            }
            $questions = app(Questions::class);
            $owner = User::query()->whereNull('deactivated_at')->find($question->approval->asked_by);
            // Begun anew, not a contact any more or not allowed any more while it waited.
            if ($owner === null || ! $questions->open($question, $question->approval) || ! $questions->stands($question) || ! app(ExternalSharing::class)->allows($question->recipient)) {
                self::unsent($question->id);

                return;
            }
            app(PlanLimit::class)->ensureMails('mails');
            $links = app(SharedLinks::class);
            // A try before this one may have made one already.
            $links->revokeAllFor(CustomerLink::TYPE, $question->id);
            $days = (int) ceil(max(0, now()->diffInDays($question->approval->due_at))) + self::READABLE;
            try {
                $token = $links->create($owner, CustomerLink::TYPE, $question->id, $question->recipient, ['view', 'approve', 'refuse'], $days)['token'];
            } catch (AuthorizationException) {
                self::unsent($question->id);

                return;
            }
            $mail = $urls->within($tenant, fn (): MailMessage => $this->build($question, $token));
            Notification::route('mail', $question->recipient)->notifyNow(new StepMail($mail));
            $question->update(['mail_status' => 'sent']);
            app(AuditLog::class)->record('automation_pro.question_sent', $question->approval, ['step' => $question->position, 'domain' => ExternalSharing::domainOf($question->recipient), 'hash' => $question->shown_hash], $owner);
        });
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->run(Tenant::query()->findOrFail($this->tenantId), fn () => self::unsent($this->questionId));
    }

    /** Silence counts as no, so the owner of the rule hears that a contact was never asked by mail. */
    private static function unsent(string $id): void
    {
        $question = Question::query()->with('approval')->find($id);
        if ($question === null || Question::query()->whereKey($id)->where('mail_status', 'queued')->update(['mail_status' => 'failed']) !== 1 || ! app(Questions::class)->open($question, $question->approval)) {
            return;
        }
        $owner = User::query()->whereNull('deactivated_at')->find($question->approval->written_by ?? $question->approval->asked_by);
        // Without the name: an erasure does not reach notices, and the approval says whose mail it was.
        $owner?->notify(new ApprovalNotice($question->approval->subject, $question->approval_id, 'unsent'));
    }

    private function build(Question $question, string $token): MailMessage
    {
        $safe = function (string $text): string {
            $escaped = AppNotice::escapeMarkdown(['text' => $text])['text'];

            return is_string($escaped) ? $escaped : '';
        };
        $mail = (new MailMessage)->subject(self::say($question, 'subject', ['seller' => $question->shown['seller']]))->greeting(self::say($question, 'hello'));
        foreach (preg_split('/\R/u', $question->shown['text']) ?: [] as $line) {
            $mail->line($safe($line));
        }

        return $mail->line($safe($question->shown['until']))->action(self::say($question, 'open'), route('shared.show', ['token' => $token]))->line(self::say($question, 'hint'))->salutation($safe($question->shown['seller']));
    }

    /** @param array<string, string> $with */
    private static function say(Question $question, string $key, array $with = []): string
    {
        return app(Strings::class)->get("automation_pro:customer.mail.{$key}", $with, $question->locale);
    }
}
