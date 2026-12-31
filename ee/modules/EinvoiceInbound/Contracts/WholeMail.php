<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Contracts;

/**
 * A mail with its words, its files and what its headers say of it (S-1901). Everything here is a claim of whoever
 * sent it: the sender proves nothing, a passed check neither. Text is plain text, HTML is turned into it and nothing
 * is loaded from outside. Depth, parts, files and bytes have the limits of MailMessage.
 */
final class WholeMail
{
    /** Bytes of all text; the rest of a longer one stays in the mailbox. */
    private const int MAX_TEXT = 1024 * 1024;

    private const array ENDINGS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf', 'text/calendar' => 'ics', 'text/csv' => 'csv', 'application/ms-tnef' => 'dat'];

    /** Signatures of a mail say nothing to a person. */
    private const array NO_FILES = ['application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature'];

    /** The one address it says it is from; null when it names none or several. */
    public private(set) ?string $from = null;

    public private(set) string $name = '';

    public private(set) string $subject = '';

    public private(set) ?string $id = null;

    /** @var list<string> ids of earlier mails it names, the nearest first */
    public private(set) array $answersTo = [];

    public private(set) string $text = '';

    /** Text was longer than what is read. */
    public private(set) bool $cut = false;

    /** Headers and text of the mail that came back, only of a notice of a mail server. */
    public private(set) string $returned = '';

    /** @var list<array{name: string, content: string}> */
    public private(set) array $files = [];

    /** @var list<string> names of files beyond the limit */
    public private(set) array $more = [];

    /** person, machine, reply (a machine answers), list or returned. */
    public private(set) string $kind = 'person';

    /** What the mail server that took it in says about the check of the sender, only when it is bad: whoever sends a mail can write a good one. */
    public private(set) string $check = '';

    public private(set) bool $checkFailed = false;

    private int $parts = 0;

    private int $left = MailMessage::MAX_BYTES;

    private int $textLeft = self::MAX_TEXT;

    /** @var array<string, list<string>> */
    private array $headers = [];

    private function __construct() {}

    public static function read(string $raw): self
    {
        $mail = new self;
        $mail->headers = self::headers($raw);
        [$mail->from, $mail->name] = self::sender($mail->headers['from'] ?? []);
        $mail->subject = MailMessage::text(self::utf8($mail->header('subject')));
        $mail->id = self::ids($mail->header('message-id'))[0] ?? null;
        // The nearest one first: what it answers, then the line of mails before it, backwards.
        $mail->answersTo = array_values(array_unique([...self::ids($mail->header('in-reply-to')), ...array_reverse(self::ids($mail->header('references')))]));
        $mail->kind = $mail->kind();
        [$mail->check, $mail->checkFailed] = self::check($mail->headers);
        $mail->text = self::clean($mail->walk($raw, 0)[1]);

        return $mail;
    }

    /** What makes a mail this one: its id with its content, as some programs give every mail the same id. */
    public static function fingerprint(string $raw): string
    {
        [$headers, $body] = MailMessage::split($raw);

        return hash('sha256', implode("\n", [$headers['message-id'] ?? '', $headers['from'] ?? '', $headers['date'] ?? '', $headers['subject'] ?? '', hash('sha256', $body)]));
    }

    private function header(string $name): string
    {
        return $this->headers[$name][0] ?? '';
    }

    /** @return array<string, list<string>> every header of the mail itself, the first above */
    private static function headers(string $raw): array
    {
        $end = preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($raw);
        $headers = [];
        foreach (preg_split('/\r?\n/', (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($raw, 0, min($end, 262_144)))) ?: [] as $line) {
            $pair = explode(':', $line, 2);
            if (count($pair) === 2) {
                $headers[strtolower(trim($pair[0]))][] = trim($pair[1]);
            }
        }

        return $headers;
    }

    /**
     * Read before any word of it is decoded: a name can hold an address of its own.
     *
     * @param  list<string>  $given
     * @return array{0: string|null, 1: string}
     */
    private static function sender(array $given): array
    {
        $line = $given[0] ?? '';
        $bare = (string) preg_replace(['/"(?:[^"\\\\]|\\\\.)*"/', '/\([^()]*\)/'], ' ', $line);
        $found = preg_match_all('/<([^<>]*)>/', $bare, $m);
        $address = mb_strtolower(trim($found === 1 ? $m[1][0] : ($found === 0 ? $bare : '')));
        $valid = count($given) === 1 && strlen($address) <= 191 && ! str_contains($found === 1 ? (string) strstr($bare, '<', true) : '', ',')
            && filter_var($address, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
        $name = MailMessage::text(self::utf8(trim((string) preg_replace('/<[^<>]*>/', '', $line), " \t\"'")));

        return [$valid ? $address : null, $name !== '' && $name !== $address ? $name : ''];
    }

    /** @return list<string> without the angle brackets; only what may stand in a header again */
    private static function ids(string $header): array
    {
        preg_match_all('/<([\x21-\x3b\x3d\x3f-\x7e]{1,250})>/', substr($header, 0, 32_768), $m);

        return array_slice($m[1], 0, 100);
    }

    private function kind(): string
    {
        $type = strtolower($this->header('content-type'));
        $auto = strtolower($this->header('auto-submitted'));
        $precedence = strtolower($this->header('precedence'));
        $report = str_starts_with($type, 'multipart/report');
        $system = str_starts_with((string) $this->from, 'mailer-daemon@');
        if (($report && str_contains($type, 'delivery-status')) || $system || $this->header('return-path') === '<>' && $report) {
            return 'returned';
        }
        // Receipts of reading, notices of absence and everything else that answers by itself.
        if ($report || str_starts_with($auto, 'auto-replied') || $precedence === 'auto_reply' || isset($this->headers['x-autoreply']) || isset($this->headers['x-autorespond']) || isset($this->headers['x-auto-reply'])) {
            return 'reply';
        }
        $machine = ($auto !== '' && ! str_starts_with($auto, 'no')) || $this->header('return-path') === '<>' || in_array($precedence, ['bulk', 'junk'], true);
        if ($machine) {
            return $this->answersTo === [] ? 'machine' : 'reply';
        }

        return isset($this->headers['list-id']) || isset($this->headers['list-unsubscribe']) || $precedence === 'list' ? 'list' : 'person';
    }

    /**
     * The mail server writes its verdict above everything the sender wrote. So a good word counts only in the first
     * line, and only against a bad one of the same check; a bad one counts in every line of that server. The older
     * header Received-SPF stands for itself: where only that one is written, the first line can be of the sender.
     *
     * @param  array<string, list<string>>  $headers
     * @return array{0: string, 1: bool}
     */
    private static function check(array $headers): array
    {
        $all = $headers['authentication-results'] ?? [];
        $by = fn (string $line): string => strtolower(trim(explode(';', $line, 2)[0]));
        $server = $by($all[0] ?? '');
        $of = function (string $method, string $line): array {
            $line = (string) preg_replace('/\([^()]*\)/', ' ', strtolower($line));

            return preg_match_all("/(?:^|[;\\s]){$method}\\s*=\\s*([a-z]{1,20})/", $line, $m) > 0 ? $m[1] : [];
        };
        $said = implode(' ', array_filter($all, fn (string $line): bool => $by($line) === $server));
        $bad = fn (string $method): bool => array_intersect(['fail', 'hardfail'], $of($method, $said)) !== [];
        // An address of the sender can stand in quotes and say anything there: up to their end, or to the end of the line, no good word counts.
        // Quotes go first: a bracket inside them ends no remark.
        $first = (string) preg_replace(['/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+(?:"|\\\\?\z)/s', '/\([^()]*\)/'], ' ', $all[0] ?? '');
        $good = fn (string $method): bool => in_array('pass', $of($method, $first), true);
        $words = array_filter(['dmarc', 'spf', 'dkim'], $bad);
        $failed = $bad('dmarc') || (! $good('dmarc') && (($bad('spf') && ! $good('dkim')) || ($bad('dkim') && ! $good('dkim') && ! $good('spf'))));
        if (preg_match('/^\s*(?:hard)?fail\b/i', $headers['received-spf'][0] ?? '') === 1) {
            $failed = true;
            $words = array_unique([...$words, 'spf']);
        }

        return [$failed ? implode(', ', array_map(fn (string $method): string => "{$method}=fail", $words)) : '', $failed];
    }

    /** @return array{0: 'plain'|'html'|'', 1: string} the words of a part; its files are kept on the way */
    private function walk(string $part, int $depth): array
    {
        $this->left -= strlen($part);
        if ($depth > MailMessage::MAX_DEPTH || $this->left < 0 || ++$this->parts > MailMessage::MAX_PARTS) {
            $this->cut = true;

            return ['', ''];
        }
        [$headers, $body] = MailMessage::split($part);
        $header = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $header)[0]));
        if (str_starts_with($type, 'multipart/')) {
            return $this->several($type, $header, $body, $depth);
        }
        $content = MailMessage::decoded($body, $headers['content-transfer-encoding'] ?? '');
        if (in_array($type, ['message/delivery-status', 'text/rfc822-headers'], true) || ($type === 'message/rfc822' && $this->kind === 'returned')) {
            $this->returned .= "\n".substr($content, 0, 65_536);

            return ['', ''];
        }
        if ($type === 'message/rfc822') {
            // A mail that was sent along: its words belong to what the customer says.
            $inner = MailMessage::split($content)[0];
            $words = trim($this->walk($content, $depth + 1)[1]);
            $line = fn (string $name): string => MailMessage::text(self::utf8($inner[$name] ?? ''));

            return ['plain', trim("---------- {$line('subject')} ----------\n{$line('from')}\n\n{$words}")];
        }
        $name = $this->fileName($headers, $header);
        if (in_array($type, ['text/plain', 'text/html'], true) && $name === '' && ! str_starts_with(strtolower($headers['content-disposition'] ?? ''), 'attachment')) {
            $words = substr($content, 0, max(0, $this->textLeft));
            $this->cut = $this->cut || strlen($words) < strlen($content);
            $this->textLeft -= strlen($words);
            $words = self::utf8($words, MailMessage::parameter($header, 'charset'));

            return $type === 'text/html' ? ['html', MailHtml::text($words)] : ['plain', $words];
        }
        if (in_array($type, self::NO_FILES, true) || $content === '') {
            return ['', ''];
        }
        $name = $name !== '' ? $name : 'file.'.(self::ENDINGS[$type] ?? 'bin');
        if (count($this->files) >= MailMessage::MAX_FILES) {
            count($this->more) >= MailMessage::MAX_PARTS || $this->more[] = $name;
        } else {
            $this->files[] = ['name' => $name, 'content' => $content];
        }

        return ['', ''];
    }

    /** @return array{0: 'plain'|'html'|'', 1: string} */
    private function several(string $type, string $header, string $body, int $depth): array
    {
        $boundary = MailMessage::parameter($header, 'boundary');
        $found = [];
        if ($boundary !== '') {
            foreach (array_slice(explode("\n--{$boundary}", "\n".$body, MailMessage::MAX_PARTS + 2), 1) as $piece) {
                if (str_starts_with($piece, '--')) {
                    break;
                }
                $found[] = $this->walk((string) preg_replace('/^[ \t]*\r?\n/', '', str_ends_with($piece, "\r") ? substr($piece, 0, -1) : $piece), $depth + 1);
            }
        }
        $found = array_values(array_filter($found, fn (array $f): bool => trim($f[1]) !== ''));
        if ($found === []) {
            return ['', ''];
        }
        if ($type === 'multipart/alternative') {
            // The same words twice: the plain ones, else the last ones, which are the best by the standard.
            return array_find($found, fn (array $f): bool => $f[0] === 'plain') ?? $found[count($found) - 1];
        }

        return [$found[0][0], implode("\n\n", array_map(fn (array $f): string => trim($f[1], "\r\n"), $found))];
    }

    /** @param array<string, string> $headers */
    private function fileName(array $headers, string $type): string
    {
        $name = MailMessage::parameter($headers['content-disposition'] ?? '', 'filename');

        return MailMessage::text(self::utf8($name !== '' ? $name : MailMessage::parameter($type, 'name')));
    }

    /** Whatever the mail says it is written in; without a word that helps, the letters of Central Europe. */
    private static function utf8(string $bytes, string $charset = ''): string
    {
        $charset = strtolower(trim($charset, " \t\"'"));
        $plain = in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true) || preg_match('/^[a-z0-9._:-]{1,40}\z/', $charset) !== 1;
        if ($plain && mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $text = $plain ? false : @iconv($charset, 'UTF-8//IGNORE', $bytes);
        $text = $text === false && ! mb_check_encoding($bytes, 'UTF-8') ? @iconv('CP1250', 'UTF-8//IGNORE', $bytes) : $text;

        return mb_scrub($text === false ? $bytes : $text, 'UTF-8');
    }

    /** No control characters, and none that turn the direction of a line around. */
    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{a0}"], ["\n", "\n", ' '], $text);

        return trim((string) preg_replace('/[^\P{Cc}\n\t]|[\x{200B}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text), "\n ");
    }
}
