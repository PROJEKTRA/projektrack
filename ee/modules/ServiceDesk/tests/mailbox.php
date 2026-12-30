<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Carbon\CarbonImmutable;
use Modules\EinvoiceInbound\Contracts\Imap;
use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\ServiceMailbox;

/* What the tests of mails share: a mail server that holds what a test says, and a mailbox that is set up. */

/** A connection that has its answers already and takes every word. In memory: a pair of sockets can stall on Windows. */
final class MbConnection
{
    public static string $answers = '';

    /** @var resource|null */
    public $context;

    private string $left = '';

    private int $at = 0;

    public function stream_open(): bool
    {
        [$this->left, self::$answers] = [self::$answers, ''];

        return true;
    }

    public function stream_set_option(): bool
    {
        return true;
    }

    public function stream_write(string $words): int
    {
        return strlen($words);
    }

    public function stream_read(int $count): string
    {
        $part = substr($this->left, $this->at, $count);
        $this->at += strlen($part);

        return $part;
    }

    public function stream_eof(): bool
    {
        return $this->at >= strlen($this->left);
    }
}

/** A mail server that answers one connection after the other with these words. */
function mbServer(string ...$answers): void
{
    in_array('mbanswers', stream_get_wrappers(), true) || stream_wrapper_register('mbanswers', MbConnection::class);
    app()->instance(ImapServer::class, new class(array_values($answers)) extends ImapServer
    {
        /** @param list<string> $answers */
        public function __construct(private array $answers) {}

        public function open(string $host): Imap
        {
            MbConnection::$answers = (string) array_shift($this->answers);

            return new Imap(fopen('mbanswers://x', 'r+') ?: throw new RuntimeException('no stream'));
        }
    });
}

/** Signing in and opening the inbox. */
function mbHello(int $next = 5, int $validity = 7, int $mails = 3): string
{
    return "* OK ready\r\n+ go\r\n+ go\r\nA1 OK\r\n* {$mails} EXISTS\r\n* OK [UIDVALIDITY {$validity}] ok\r\n* OK [UIDNEXT {$next}] next\r\nA2 OK\r\n";
}

/** @param array<int, string|array{0: string, 1: string}> $mails by their number: the mail, or its head when it is too large, with the time it arrived */
function mbTalk(array $mails, int $validity = 7): string
{
    $talk = mbHello($mails === [] ? 5 : max(array_keys($mails)) + 1, $validity).'* SEARCH '.implode(' ', array_keys($mails))."\r\nA3 OK\r\n";
    $tag = 4;
    foreach ($mails as $uid => $mail) {
        [$raw, $at] = is_array($mail) ? $mail : [$mail, now()->format('d-M-Y H:i:s O')];
        $large = str_starts_with($raw, 'LARGE');
        $raw = $large ? substr($raw, 5) : $raw;
        $size = strlen($raw);
        $talk .= "* 1 FETCH (UID {$uid} INTERNALDATE \"{$at}\")\r\nA".$tag++." OK\r\n* 1 FETCH (UID {$uid} RFC822.SIZE ".($large ? 99_000_000 : $size).")\r\nA".$tag++." OK\r\n* 1 FETCH (UID {$uid} BODY[".($large ? 'HEADER' : '')."] {{$size}}\r\n{$raw})\r\nA".$tag++." OK\r\n";
    }

    return "{$talk}A{$tag} OK bye\r\n";
}

/** @param array<string, mixed> $more */
function mbBox(array $more = []): ServiceMailbox
{
    return ServiceMailbox::query()->create([
        'name' => 'Support', 'host' => 'imap.example.com', 'username' => 'support@example.com', 'password' => 'secret', 'address' => 'support@example.com', 'uid_validity' => 7, 'last_uid' => 4,
        'reads_from' => CarbonImmutable::now()->subMinutes(5), 'checked_at' => now(), 'set_up_by' => test()->amra->id, ...$more,
    ]);
}

/** These mails arrive now, and all mailboxes are read. */
function mbArrive(string ...$mails): void
{
    $next = (int) ServiceMailbox::query()->max('last_uid') + 1;
    mbServer(mbTalk($mails === [] ? [] : array_combine(range($next, $next + count($mails) - 1), $mails)));
    app()->forgetScopedInstances();
    app(MailIntake::class)->check();
}

/** @param array<string, string> $headers */
function mbMail(string $text = 'It hums and stops.', array $headers = [], string $from = 'Lena Synthetic <lena@example.com>'): string
{
    static $count = 0;
    $lines = '';
    foreach (['From' => $from, 'To' => 'support@example.com', 'Subject' => 'Printer does not print', 'Message-ID' => '<mail'.++$count.'@example.com>', ...$headers] as $name => $value) {
        $lines .= $value === '' ? '' : "{$name}: {$value}\r\n";
    }

    return "{$lines}\r\n{$text}";
}

/**
 * A mail with files.
 *
 * @param  array<string, string>  $files  content by name
 * @param  array<string, string>  $headers
 */
function mbFiles(array $files, string $text = 'See the files', array $headers = [], string $from = 'Lena Synthetic <lena@example.com>'): string
{
    $body = $text === '' ? '' : "--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$text}\r\n";
    foreach ($files as $name => $content) {
        $body .= "--b1\r\nContent-Type: application/octet-stream; name=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($content));
    }

    return mbMail("{$body}--b1--\r\n", ['Content-Type' => 'multipart/mixed; boundary="b1"', ...$headers], $from);
}

function mbPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
}
