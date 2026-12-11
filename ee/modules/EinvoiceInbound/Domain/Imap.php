<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

/**
 * The few commands of IMAP (RFC 3501) it takes to read new mails. Reads only:
 * nothing in the mailbox is changed, marked or deleted. Every answer has a
 * limit in size and the whole connection one in time.
 */
final class Imap
{
    private const int MAX_LINE = 65_536;

    private const int MAX_LINES = 5000;

    private const int SECONDS = 120;

    private int $tag = 0;

    private readonly int $until;

    /** @param resource $stream */
    public function __construct(private $stream)
    {
        stream_set_timeout($stream, 20);
        $this->until = (int) hrtime(true) + self::SECONDS * 1_000_000_000;
        if (! str_starts_with($this->line(), '* OK')) {
            throw new MailboxUnreachable('mail_protocol');
        }
    }

    public function login(string $user, string $password): void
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

    /** @return array{validity: int, next: int} of the inbox, opened for reading only */
    public function inbox(): array
    {
        $text = implode("\n", $this->command('EXAMINE INBOX')['lines']);
        if (preg_match('/\[UIDVALIDITY (\d{1,10})\]/i', $text, $validity) !== 1 || preg_match('/\[UIDNEXT (\d{1,10})\]/i', $text, $next) !== 1) {
            throw new MailboxUnreachable('mail_protocol');
        }

        return ['validity' => (int) $validity[1], 'next' => (int) $next[1]];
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

        return $this->command("UID FETCH {$uid} (BODY.PEEK[])", $limit)['literal'];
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
        while (count($lines) < self::MAX_LINES) {
            $line = $this->line();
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
        $this->inTime();
        $line = fgets($this->stream, self::MAX_LINE);
        if ($line === false || ! str_ends_with($line, "\n")) {
            throw new MailboxUnreachable('mail_protocol');
        }

        return rtrim($line, "\r\n");
    }

    private function bytes(int $count): string
    {
        $bytes = '';
        while (strlen($bytes) < $count) {
            $this->inTime();
            $part = fread($this->stream, max(1, min(65_536, $count - strlen($bytes))));
            if ($part === false || $part === '') {
                throw new MailboxUnreachable('mail_protocol');
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    private function inTime(): void
    {
        if (hrtime(true) > $this->until) {
            throw new MailboxUnreachable('mail_connect');
        }
    }
}
