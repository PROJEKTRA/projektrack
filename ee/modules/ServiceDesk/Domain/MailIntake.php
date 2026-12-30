<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Files\FileStore;
use Illuminate\Support\Facades\Date;
use Modules\EinvoiceInbound\Contracts\Imap;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\EinvoiceInbound\Contracts\MailboxUnreachable;
use Throwable;

/** Reads the mailboxes for requests (S-1976, S-1901). One that does not answer, or a mail that breaks, stops no other. */
final readonly class MailIntake
{
    /** One sender with hundreds of mails must not keep those of the others waiting: the time below ends a check, seldom this number. */
    private const int PER_RUN = 500;

    private const int MAX_MAIL = 15 * 1024 * 1024;

    /** The mailbox is another one by now: nobody has to hear of that. */
    private const string CHANGED = 'changed';

    /** Seconds for each mailbox; what is left waits for the next check. */
    private const int SECONDS = 40;

    public function __construct(private ImapServer $server, private RequestMailboxes $mailboxes, private IncomingMails $mails, private Robot $robot, private FileStore $files, private Limits $limits) {}

    /** @return int mails read */
    public function check(): int
    {
        $this->mails->clean();
        $count = 0;
        // Who waited longest comes first.
        foreach (ServiceMailbox::query()->orderBy('id')->get()->sortBy(fn (ServiceMailbox $m): int => (int) $m->checked_at?->getTimestamp()) as $mailbox) {
            try {
                [$read, $error] = $this->read($mailbox);
                $count += $read;
            } catch (MailboxUnreachable $e) {
                $error = $e->getMessage();
            } catch (Throwable $e) {
                IncomingMails::tell($e);
                $error = 'mail_failed';
            }
            $this->mailboxes->checked($mailbox, $error);
        }

        return $count;
    }

    /** @return array{0: int, 1: string|null} mails read, and why it stopped before the last one */
    private function read(ServiceMailbox $mailbox): array
    {
        $until = microtime(true) + self::SECONDS;
        $imap = $this->server->open($mailbox->host);
        $imap->login($mailbox->username, $mailbox->password);
        $inbox = $imap->inbox();
        if ($inbox['validity'] === $mailbox->uid_validity) {
            $uids = $imap->after($mailbox->last_uid);
        } else {
            // The server numbered its mails anew: those since the last check are looked through, and each known one is passed over.
            $uids = $imap->since((int) ($mailbox->checked_at ?? $mailbox->reads_from)->getTimestamp());
            if (! self::mark($mailbox, ($uids[0] ?? $inbox['next']) - 1, $inbox['validity'])) {
                return [0, null];
            }
        }
        $count = 0;
        $error = null;
        foreach (array_slice($uids, 0, self::PER_RUN) as $uid) {
            if ($count > 0 && microtime(true) >= $until) {
                break;
            }
            $error = $this->one($imap, $mailbox, $uid);
            if ($error !== null) {
                break;
            }
            $count++;
        }
        $imap->close();

        return [$count, $error === self::CHANGED ? null : $error];
    }

    /** @return string|null why the mail stays in the mailbox for now, and those after it */
    private function one(Imap $imap, ServiceMailbox $mailbox, int $uid): ?string
    {
        $at = $imap->arrivedAt($uid);
        $raw = $imap->mail($uid, self::MAX_MAIL);
        if ($raw !== null && (! $this->files->hasRoom($this->robot->account(), strlen($raw)) || ! $this->limits->hasRoom(strlen($raw)))) {
            return 'mail_quota';
        }
        $head = $raw === null ? (string) $imap->head($uid) : '';
        // First the mark, then the work: a mail that breaks something is not tried again and again, but shown.
        $before = $mailbox->last_uid;
        if (! self::mark($mailbox, $uid)) {
            return self::CHANGED;
        }
        $arrived = $at === null ? now() : Date::createFromTimestampUTC($at);
        if ($arrived->lt($mailbox->reads_from)) {
            return null;
        }
        if (! $this->mails->take($mailbox, $uid, $raw, $head, $arrived)) {
            self::mark($mailbox, $before);

            return 'mail_scan';
        }

        return null;
    }

    /** Up to where it is read. Somebody may have changed the mailbox meanwhile: the number of one server says nothing at another. */
    private static function mark(ServiceMailbox $mailbox, int $uid, ?int $validity = null): bool
    {
        $values = ['last_uid' => $uid, 'uid_validity' => $validity ?? $mailbox->uid_validity];
        $same = ServiceMailbox::query()->whereKey($mailbox->id)->where('host', $mailbox->host)->where('username', $mailbox->username)->where('uid_validity', $mailbox->uid_validity);
        // Asked and not counted: a database can count only rows that got another value.
        if ((clone $same)->doesntExist()) {
            return false;
        }
        $same->update($values);
        $mailbox->forceFill($values)->syncOriginalAttributes(array_keys($values));

        return true;
    }
}
