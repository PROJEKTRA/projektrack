<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Models\User;
use App\Notifications\AppNotice;
use Illuminate\Notifications\Messages\MailMessage;

/** A report that came at its time (S-1924): always a way to it, a file only for what may go into a mail, never an amount in the text. */
class ReportReady extends AppNotice
{
    /** @param array{name: string, mime: string, bytes: string}|null $file */
    public function __construct(private readonly string $report, private readonly string $kind, private readonly string $from, private readonly string $to, private readonly string $address, private readonly ?array $file) {}

    public function type(): string
    {
        return 'controlling.report';
    }

    public function message(): string
    {
        return match ($this->kind) {
            'file' => 'controlling:schedule.mail_file',
            'empty' => 'controlling:schedule.mail_empty',
            default => 'controlling:schedule.mail_link',
        };
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['report' => $this->report, 'from' => $this->from, 'to' => $this->to];
    }

    public function url(): string
    {
        return $this->address;
    }

    public function toMail(User $notifiable): MailMessage
    {
        $mail = parent::toMail($notifiable);

        return $this->file === null ? $mail : $mail->attachData($this->file['bytes'], $this->file['name'], ['mime' => $this->file['mime']]);
    }
}
