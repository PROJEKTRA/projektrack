<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Models\User;
use App\Tenancy\PlanLimit;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\EinvoiceInbound\Contracts\MailboxUnreachable;
use Modules\EinvoiceInbound\Contracts\ReadsMailbox;
use Modules\EinvoiceInbound\Contracts\WholeMail;
use RuntimeException;
use Throwable;

/** Mailboxes for requests: set up, tested in both directions, and watched (S-1976). */
final readonly class RequestMailboxes implements ReadsMailbox
{
    public const string PERMISSION = 'servicedesk.mailboxes.manage';

    public const int LIMIT = 5;

    /** Somebody is told after so many minutes without a check that went well. */
    private const int PATIENCE = 30;

    public function __construct(private ImapServer $server, private AuditLog $audit, private Permissions $permissions, private PlanLimit $plan) {}

    public function reads(string $host, string $username): bool
    {
        return ServiceMailbox::query()->get()->contains(fn (ServiceMailbox $m): bool => ImapServer::same($m->host, $m->username, $host, $username));
    }

    /**
     * Signs in and looks, without taking or changing a mail.
     *
     * @return array{validity: int, next: int, mails: int, first: int|null} with the first mail since the day, if one was given
     *
     * @throws ValidationException
     */
    public function test(?ServiceMailbox $mailbox, string $host, string $username, #[\SensitiveParameter] string $password, ?string $from = null): array
    {
        $password = $this->password($mailbox, $host, $username, $password);
        if (ImapServer::taken($host, $username, self::class)) {
            throw ValidationException::withMessages(['username' => __('servicedesk:mailbox.error.mail_invoices')]);
        }
        if (ServiceMailbox::query()->when($mailbox, fn ($q) => $q->whereKeyNot($mailbox?->id))->get()->contains(fn (ServiceMailbox $m): bool => ImapServer::same($m->host, $m->username, $host, $username))) {
            throw ValidationException::withMessages(['username' => __('servicedesk:mailbox.error.mail_twice')]);
        }
        try {
            $imap = $this->server->open($host);
            $imap->login($username, $password);
            $inbox = $imap->inbox();
            $first = $from === null ? null : $imap->since(Date::parse($from, 'UTC')->getTimestamp())[0] ?? null;
            $imap->close();
        } catch (MailboxUnreachable $e) {
            throw ValidationException::withMessages([$e->getMessage() === 'mail_login' ? 'password' : 'host' => __("servicedesk:mailbox.error.{$e->getMessage()}")]);
        }

        return [...$inbox, 'first' => $first];
    }

    /**
     * Nothing is saved before signing in worked. Mails count from now on, or from the day somebody chose.
     *
     * @param  array{name: string, host: string, username: string, address: string, request_type_id: string|null}  $values
     *
     * @throws ValidationException
     */
    public function save(?ServiceMailbox $mailbox, array $values, #[\SensitiveParameter] string $password, ?string $from, User $actor): ServiceMailbox
    {
        if ($mailbox === null && ServiceMailbox::query()->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['name' => __('servicedesk:mailbox.error.mail_limit', ['count' => self::LIMIT])]);
        }
        $inbox = $this->test($mailbox, $values['host'], $values['username'], $password, $from);

        return DB::transaction(function () use ($mailbox, $values, $password, $inbox, $from, $actor): ServiceMailbox {
            $same = $from === null && $mailbox !== null && $mailbox->host === $values['host'] && $mailbox->username === $values['username'] && $mailbox->uid_validity === $inbox['validity'];
            $values = [
                ...$values, 'password' => $this->password($mailbox, $values['host'], $values['username'], $password), 'uid_validity' => $inbox['validity'],
                'last_uid' => $same ? $mailbox->last_uid : ($inbox['first'] ?? $inbox['next']) - 1,
                // Clocks differ a little; a day is meant in any time zone.
                'reads_from' => $same ? $mailbox->reads_from : ($from === null ? now()->subMinutes(5) : Date::parse($from, 'UTC')->subDay()), 'checked_at' => now(), 'error' => null, 'failing_since' => null, 'told_at' => null, 'set_up_by' => $actor->id,
            ];
            if ($mailbox === null) {
                $mailbox = ServiceMailbox::query()->create($values);
            } else {
                $mailbox->update($values);
            }
            $this->audit->record('servicedesk.mailbox_saved', $mailbox, ['host' => $mailbox->host, 'from' => $from], $actor);

            return $mailbox;
        });
    }

    /** Mails of it that wait stay, and so do its requests. */
    public function remove(ServiceMailbox $mailbox, User $actor): void
    {
        DB::transaction(function () use ($mailbox, $actor): void {
            $this->audit->record('servicedesk.mailbox_removed', $mailbox, ['host' => $mailbox->host], $actor);
            $mailbox->delete();
        });
    }

    /**
     * Sends a mail to the mailbox. When the next check finds it, both ways work.
     *
     * @throws ValidationException
     */
    public function sendTest(ServiceMailbox $mailbox): void
    {
        $this->plan->ensureMails('test');
        $word = 'tm-'.bin2hex(random_bytes(32));
        $mailbox->update(['test_hash' => hash('sha256', $word), 'test_sent_at' => now()]);
        try {
            Notification::route('mail', $mailbox->address)->notifyNow((new MailboxTest($mailbox->name, $word))->locale(app()->getLocale()));
        } catch (Throwable $e) {
            // Its text can hold addresses.
            report(new RuntimeException('The test mail of a mailbox could not be sent: '.$e::class));
            $mailbox->update(['test_hash' => null, 'test_sent_at' => null]);
            throw ValidationException::withMessages(['test' => __('servicedesk:mailbox.error.mail_send')]);
        }
    }

    /** Whether this mail is the one the test sent. A notice that it could not be delivered is not. */
    public function isTest(ServiceMailbox $mailbox, WholeMail $mail): bool
    {
        if ($mailbox->test_hash === null || $mail->kind === 'returned' || preg_match('/\btm-[a-f0-9]{64}\b/', $mail->subject, $m) !== 1 || ! hash_equals($mailbox->test_hash, hash('sha256', $m[0]))) {
            return false;
        }
        $mailbox->update(['test_hash' => null, 'tested_at' => now()]);

        return true;
    }

    /** What the last check came to. Whoever may change the mailbox hears once that it fails, and once that it works again. */
    public function checked(ServiceMailbox $mailbox, ?string $error): void
    {
        if ($error === null) {
            $told = $mailbox->told_at !== null;
            $mailbox->update(['checked_at' => now(), 'error' => null, 'failing_since' => null, 'told_at' => null]);
            $told && $this->tell('mailbox_works', $mailbox);

            return;
        }
        $since = $mailbox->failing_since ?? now();
        $tell = $mailbox->told_at === null && $since->lte(now()->subMinutes(self::PATIENCE));
        $mailbox->update(['error' => $error, 'failing_since' => $since, 'told_at' => $tell ? now() : $mailbox->told_at]);
        $tell && $this->tell('mailbox_fails', $mailbox);
    }

    private function tell(string $kind, ServiceMailbox $mailbox): void
    {
        foreach (User::query()->whereNull('deactivated_at')->whereNotIn('user_type', [UserType::Portal, UserType::Service])->get() as $person) {
            if ($this->permissions->allows($person, self::PERMISSION)) {
                $person->notify(new MailboxNotice($kind, $mailbox));
            }
        }
    }

    /** The stored password goes to no other server or account than the one it was entered for. */
    private function password(?ServiceMailbox $mailbox, string $host, string $username, #[\SensitiveParameter] string $password): string
    {
        if ($password !== '') {
            return $password;
        }

        return $mailbox !== null && $mailbox->host === $host && $mailbox->username === $username ? $mailbox->password : throw ValidationException::withMessages(['password' => __('servicedesk:mailbox.error.mail_password')]);
    }
}
