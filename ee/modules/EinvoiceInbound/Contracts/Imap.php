<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

/**
 * The few commands of IMAP (RFC 3501) it takes to read new mails. Reads only:
 * nothing in the mailbox is changed, marked or deleted. Every answer has a
 * limit in size and the whole connection one in time.
 */
final class Imap
{
    /** Bytes of all lines of one answer. */
    private const int MAX_TEXT = 2 * 1024 * 1024;

    private const int SECONDS = 120;

    private int $tag = 0;

    private readonly int $until;

    /** Received and not read yet. */
    private string $buffer = '';

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        stream_set_timeout($stream, 20);
        $this->until = (int) hrtime(true) + self::SECONDS * 1_000_000_000;
        if (! str_starts_with($this->line(), '* OK')) {
            throw new MailboxUnreachable('mail_protocol');
        }
    }

    public function login(string $user, #[\SensitiveParameter] string $password): void
    {
        $tag = $this->next();
        // As literals: any character may stand in them, and none can start a command of its own.
        $this->write("{$tag} LOGIN {".strlen($user)."}\r\n");
        $this->ready();
        $this->write($user.' {'.strlen($password)."}\r\n");
        $this->ready();
        $this->write($password."\r\n");
        $this->answer($tag, 0, 'mail_login');
    }

    /** @return array{validity: int, next: int, mails: int} of the inbox, opened for reading only */
    public function inbox(): array
    {
        $text = implode("\n", $this->command('EXAMINE INBOX')['lines']);
        if (preg_match('/\[UIDVALIDITY (\d{1,10})\]/i', $text, $validity) !== 1 || preg_match('/\[UIDNEXT (\d{1,10})\]/i', $text, $next) !== 1) {
            throw new MailboxUnreachable('mail_protocol');
        }

        return ['validity' => (int) $validity[1], 'next' => (int) $next[1], 'mails' => preg_match('/^\* (\d{1,10}) EXISTS/mi', $text, $mails) === 1 ? (int) $mails[1] : 0];
    }

    /** @return list<int> the mails after this one, oldest first */
    public function after(int $uid): array
    {
        // "*" is the newest mail, also when it is older than the one asked for.
        return array_values(array_filter($this->search('UID '.($uid + 1).':*'), fn (int $found): bool => $found > $uid));
    }

    /** @return list<int> the mails since a day, oldest first */
    public function since(int $timestamp): array
    {
        return $this->search('SINCE '.gmdate('j-M-Y', $timestamp));
    }

    /** The whole mail, unread as before; null when it is gone or larger than the limit. */
    public function mail(int $uid, int $limit): ?string
    {
        $size = implode("\n", $this->command("UID FETCH {$uid} (RFC822.SIZE)")['lines']);
        if (preg_match('/RFC822\.SIZE (\d{1,12})/i', $size, $m) !== 1 || (int) $m[1] > $limit) {
            return null;
        }

        // The server may have said less than it holds: one byte more than the limit tells.
        $mail = $this->command("UID FETCH {$uid} (BODY.PEEK[]<0.".($limit + 1).'>)', $limit)['literal'];

        return $mail === null || strlen($mail) > $limit ? null : $mail;
    }

    /** The first lines above the text of a mail, for one that is too large to be read whole. */
    public function head(int $uid): ?string
    {
        return $this->command("UID FETCH {$uid} (BODY.PEEK[HEADER]<0.262144>)", 262_144)['literal'];
    }

    /** When the server took the mail in; null when it does not say. What the mail itself says is only a claim. */
    public function arrivedAt(int $uid): ?int
    {
        $text = implode("\n", $this->command("UID FETCH {$uid} (INTERNALDATE)")['lines']);
        $at = preg_match('/INTERNALDATE "([^"]{10,40})"/i', $text, $m) === 1 ? strtotime(trim($m[1])) : false;

        return $at === false ? null : $at;
    }

    public function close(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (MailboxUnreachable) {
            // Gone either way.
        }
        fclose($this->stream);
    }

    /** @return list<int> */
    private function search(string $what): array
    {
        $uids = [];
        foreach ($this->command("UID SEARCH {$what}")['lines'] as $line) {
            if (preg_match('/^\* SEARCH((?: \d{1,10})+)/i', $line, $m) === 1) {
                $uids = [...$uids, ...array_map(intval(...), explode(' ', trim($m[1])))];
            }
        }
        sort($uids);

        return $uids;
    }

    /** @return array{lines: list<string>, literal: string|null} */
    private function command(string $command, int $limit = 0): array
    {
        $tag = $this->next();
        $this->write("{$tag} {$command}\r\n");

        return $this->answer($tag, $limit, 'mail_protocol');
    }

    /** @return array{lines: list<string>, literal: string|null} */
    private function answer(string $tag, int $limit, string $refused): array
    {
        $lines = [];
        $literal = null;
        $left = self::MAX_TEXT;
        while ($left > 0) {
            $line = $this->line();
            // An empty line costs memory too.
            $left -= strlen($line) + 64;
            if (str_starts_with($line, $tag.' ')) {
                return stripos($line, "{$tag} OK") === 0 ? ['lines' => $lines, 'literal' => $literal] : throw new MailboxUnreachable($refused);
            }
            if (preg_match('/\{(\d{1,10})\}$/', $line, $m) === 1) {
                // RFC822.SIZE may differ a little from what the server sends.
                $literal = (int) $m[1] <= $limit + 65_536 ? $this->bytes((int) $m[1]) : throw new MailboxUnreachable('mail_protocol');
            }
            $lines[] = $line;
        }

        throw new MailboxUnreachable('mail_protocol');
    }

    /** Wait until the server takes the literal. */
    private function ready(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $line = $this->line();
            if (str_starts_with($line, '+')) {
                return;
            }
            if (! str_starts_with($line, '*')) {
                break;
            }
        }

        throw new MailboxUnreachable('mail_login');
    }

    private function next(): string
    {
        return 'A'.(++$this->tag);
    }

    private function write(string $bytes): void
    {
        if (@fwrite($this->stream, $bytes) !== strlen($bytes)) {
            throw new MailboxUnreachable('mail_connect');
        }
    }

    private function line(): string
    {
        $seen = 0;
        while (($end = strpos($this->buffer, "\n", $seen)) === false) {
            $seen = strlen($this->buffer);
            if ($seen > self::MAX_TEXT) {
                throw new MailboxUnreachable('mail_protocol');
            }
            $this->buffer .= $this->receive();
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 1);

        return rtrim($line, "\r");
    }

    private function bytes(int $count): string
    {
        while (strlen($this->buffer) < $count) {
            $this->buffer .= $this->receive();
        }
        $bytes = substr($this->buffer, 0, $count);
        $this->buffer = substr($this->buffer, $count);

        return $bytes;
    }

    /** What has arrived, at least one byte: the time is checked again after every piece, however small. */
    private function receive(): string
    {
        if (hrtime(true) > $this->until) {
            throw new MailboxUnreachable('mail_connect');
        }
        $part = @fread($this->stream, 65_536);

        return $part === false || $part === '' ? throw new MailboxUnreachable('mail_protocol') : $part;
    }
}
