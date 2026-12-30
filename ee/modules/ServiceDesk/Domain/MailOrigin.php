<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\I18n\Formats;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/** What a request or a message has besides its words when it came by mail (S-1901, S-1999). */
final readonly class MailOrigin
{
    /**
     * @param  User  $keeper  the technical account that keeps the files
     * @param  string  $name  of the contact, else as the mail says it
     * @param  User|null  $by  who of the company decided on the mail; null when it went its way by itself
     * @param  bool  $receipt  whether the contact hears that it arrived
     */
    public function __construct(public InboundMail $mail, public User $keeper, public string $name, public ?string $email, public string $body, public string $quoted, public ?User $by, public bool $receipt) {}

    public function subject(): string
    {
        $subject = mb_substr(trim((string) $this->mail->subject), 0, 200);
        $company = app(TenantContext::class)->current();

        return $subject !== '' ? $subject : app(Strings::class)->get('servicedesk:mail.of_day', ['day' => app(Formats::class)->for(null)->date($this->mail->arrived_at->copy()->setTimezone($company->timezone))], $company->default_locale);
    }

    /** Neither words nor files nor a note about them: then there is no message. */
    public function isEmpty(): bool
    {
        return $this->body === '' && $this->mail->held_back === null && $this->mail->files()->doesntExist();
    }

    /** One mail makes one request or one message, however often it is tried. */
    public function key(): string
    {
        return sha1("mail|{$this->mail->id}");
    }

    /** @return array<string, mixed> */
    public function message(): array
    {
        return ['author_name' => $this->name, 'author_email' => $this->email, 'by_mail' => true, 'quoted' => $this->quoted === '' ? null : $this->quoted, 'held_back' => $this->mail->held_back, 'mail_id' => $this->mail->mail_id, 'written_at' => $this->mail->arrived_at];
    }

    /**
     * The mail is decided: its words stand in the request from now on, and nowhere else.
     *
     * @param  'request'|'message'  $as
     *
     * @throws ValidationException when somebody else was faster
     */
    public function done(ServiceRequest $request, string $as, ?ServiceMessage $message): void
    {
        $locked = InboundMail::query()->lockForUpdate()->findOrFail($this->mail->id);
        $locked->undecided() || throw ValidationException::withMessages(['mail' => __('servicedesk:mail.error.decided')]);
        foreach ($locked->files()->pluck('files.id') as $file) {
            $message === null || ServiceMessageFile::query()->create(['service_message_id' => $message->id, 'file_id' => $file]);
        }
        InboundFile::query()->where('service_inbound_mail_id', $locked->id)->delete();
        $locked->update(['status' => $as, 'service_request_id' => $request->id, 'decided_by' => $this->by?->id, 'sender' => null, 'subject' => null, 'body' => null, 'text_bytes' => 0, 'held_back' => null]);
    }
}
