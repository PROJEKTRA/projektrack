<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Modules\EinvoiceInbound\Contracts\ImapServer;
use Modules\EinvoiceInbound\Contracts\MailHtml;
use Modules\EinvoiceInbound\Contracts\WholeMail;

/* S-1901, S-1902: what is read of a mail somebody unknown wrote, for the service desk. */

/** @param array<string, string> $headers */
function wmMail(string $body = 'Hello', array $headers = []): string
{
    $lines = '';
    foreach (['From' => 'Lena <lena@example.com>', 'Subject' => 'Printer', ...$headers] as $name => $value) {
        $lines .= $value === '' ? '' : "{$name}: {$value}\r\n";
    }

    return "{$lines}\r\n{$body}";
}

/** @param list<string> $parts */
function wmParts(string $type, array $parts, string $boundary = 'b1'): string
{
    return "Content-Type: {$type}; boundary=\"{$boundary}\"\r\n\r\n".implode('', array_map(fn (string $p): string => "--{$boundary}\r\n{$p}\r\n", $parts))."--{$boundary}--\r\n";
}

it('takes one address from the header, never from the words around it', function (string $from, ?string $address) {
    expect(WholeMail::read(wmMail(headers: ['From' => $from]))->from)->toBe($address);
})->with([
    'plain' => ['Lena@Example.com', 'lena@example.com'],
    'with a name' => ['"Lena, of Demo" <lena@example.com>', 'lena@example.com'],
    'an address as the name' => ['"lena@example.com" <x@evil.example>', 'x@evil.example'],
    'an address in an encoded name' => ['=?utf-8?Q?=3Clena=40example.com=3E?= <x@evil.example>', 'x@evil.example'],
    'an address in a comment' => ['x@evil.example (lena@example.com)', 'x@evil.example'],
    'two addresses' => ['<lena@example.com> <x@evil.example>', null],
    'a list of two' => ['lena@example.com, x@evil.example', null],
    'a list with one in brackets' => ['lena@example.com, <x@evil.example>', null],
    'none' => ['Lena', null],
    'a character without a sign' => ["lena\0@example.com", null],
]);

it('names nobody when the mail has two senders in two lines', function () {
    expect(WholeMail::read("From: lena@example.com\r\n".wmMail())->from)->toBeNull()->and(WholeMail::read("Subject: x\r\n\r\nHello")->from)->toBeNull();
});

it('reads letters in the character set of the mail, a wrong one and none', function (string $charset, string $bytes) {
    $mail = WholeMail::read(wmMail($bytes, ['Content-Type' => 'text/plain'.($charset === '' ? '' : "; charset={$charset}")]));
    expect($mail->text)->toBe('Štampač ćuti');
})->with([
    'windows-1250' => ['windows-1250', "\x8atampa\xe8 \xe6uti"],
    'iso-8859-2' => ['"ISO-8859-2"', "\xa9tampa\xe8 \xe6uti"],
    'none' => ['', "\x8atampa\xe8 \xe6uti"],
    'one nobody knows' => ['x-no-such-set', "\x8atampa\xe8 \xe6uti"],
    'no name of a set at all' => ["utf-8'//TRANSLIT", 'Štampač ćuti'],
    'it says utf-8 and is not' => ['utf-8', "\x8atampa\xe8 \xe6uti"],
]);

it('turns an HTML mail into words, without what it hides and without asking anybody', function () {
    $html = '<html><head><title>T</title><style>p{color:red}</style></head><body><!-- c --><div style="display: none">HIDDEN one</div><p hidden>HIDDEN two</p><span style="font-size:0px">HIDDEN three</span>'
        .'<script>alert("SCRIPT")</script><p>Printer &amp; scanner<br>do not print</p><img src="https://track.example.net/p.gif" alt="ALT"><ul><li>One</li><li>Two</li></ul>'
        .'<a href="https://evil.example/x">https://bank.example</a><a href="javascript:alert(1)">click</a><table><tr><td>A</td><td>B</td></tr></table><blockquote>Old words<br>of ours</blockquote></body></html>';
    $text = WholeMail::read(wmMail($html, ['Content-Type' => 'text/html; charset=utf-8']))->text;

    expect($text)->toBe("Printer & scanner\ndo not print\n\n- One\n- Two\n\nhttps://bank.example (https://evil.example/x)click\nA B\n\n> Old words\n> of ours");
});

it('reads HTML that nests without end', function () {
    expect(MailHtml::text(str_repeat('<div>', 60_000).'deep'.str_repeat('</div>', 60_000)))->toBe('deep')
        ->and(MailHtml::text(str_repeat('<b><i>', 5_000).'open'))->toBe('open')->and(MailHtml::text(''))->toBe('');
});

it('reads HTML that is made to take minutes in no time, with all its words', function (string $html) {
    $start = hrtime(true);
    expect(MailHtml::text($html))->toContain('First & last')->toContain("\nSecond")->not->toContain('SCRIPT')->not->toContain('<')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(10.0);
})->with([
    'bold in every paragraph' => ['<script>SCRIPT</script><p>First &amp; last</p><p>Second'.implode('', array_map(fn (int $i): string => "<b class={$i}>", range(1, 3_000))).str_repeat('</p><p>x', 3_000)],
    'nested' => ['<script>SCRIPT</script>'.str_repeat('<div>', 180_000).'First &amp; last<p>Second'],
    'attributes' => ['<p>First &amp; last</p><div '.implode(' ', array_map(fn (int $i): string => "a{$i}", range(1, 120_000))).'>Second</div>'],
    'attributes without spaces' => ['<p>First &amp; last</p><div '.implode('/', array_map(fn (int $i): string => "a{$i}", range(1, 120_000))).'>Second</div>'],
]);

it('reads a small mail that is made to take minutes in under two seconds', function (string $raw, string $words) {
    $start = hrtime(true);
    expect(WholeMail::read($raw)->text)->toBe($words)->and((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
})->with([
    'scripts that never end' => fn (): array => [wmMail('<p>First</p>'.str_repeat('<script>', 124_000), ['Content-Type' => 'text/html']), 'First'],
    'results that never end' => fn (): array => ['Authentication-Results: mx.example.net'.str_repeat(';', 130_000)."\r\n".str_repeat("Authentication-Results: x;\r\n", 5_000).wmMail(), 'Hello'],
]);

it('takes the plain words where a mail says the same twice, and every file beside them', function () {
    $alternative = wmParts('multipart/alternative', ["Content-Type: text/plain\r\n\r\nPlain words", "Content-Type: text/html\r\n\r\n<p>Other words</p>", "Content-Type: text/calendar; method=REQUEST\r\n\r\nBEGIN:VCALENDAR"], 'b2');
    $mail = WholeMail::read(wmMail('', ['Content-Type' => 'multipart/mixed; boundary="b1"']).implode('', array_map(fn (string $p): string => "--b1\r\n{$p}\r\n", [
        $alternative,
        "Content-Type: application/octet-stream; name=\"invoice.pdf.exe\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('MZ'),
        "Content-Type: application/ms-tnef; name=\"winmail.dat\"\r\n\r\nTNEF",
        "Content-Type: image/png\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('png'),
        "Content-Type: application/pgp-signature; name=\"signature.asc\"\r\n\r\nx",
        "Content-Type: text/plain\r\n\r\nAfter the picture",
    ])).'--b1--');

    expect($mail->text)->toBe("Plain words\n\nAfter the picture")->and(array_column($mail->files, 'name'))->toBe(['file.ics', 'invoice.pdf.exe', 'winmail.dat', 'file.png'])->and($mail->files[3]['content'])->toBe('png');
});

it('reads a mail that was sent along with its words and files', function () {
    $inner = "From: Mia <mia@example.com>\r\nSubject: Error 7\r\n".wmParts('multipart/mixed', ["Content-Type: text/plain\r\n\r\nIt says error 7", "Content-Type: text/csv; name=\"log.csv\"\r\n\r\na;b"], 'b2');
    $mail = WholeMail::read("From: lena@example.com\r\n".wmParts('multipart/mixed', ["Content-Type: text/plain\r\n\r\nSee below", "Content-Type: message/rfc822\r\n\r\n{$inner}"]));

    expect($mail->from)->toBe('lena@example.com')->and($mail->text)->toBe("See below\n\n---------- Error 7 ----------\nMia <mia@example.com>\n\nIt says error 7")->and(array_column($mail->files, 'name'))->toBe(['log.csv']);
});

it('ends at its limits of parts, files, depth and text, and says so', function () {
    $many = WholeMail::read("From: a@example.com\r\n".wmParts('multipart/mixed', array_fill(0, 5_000, "Content-Type: text/plain\r\n\r\nx")));
    expect(substr_count($many->text, 'x'))->toBeLessThanOrEqual(100);
    $files = WholeMail::read("From: a@example.com\r\n".wmParts('multipart/mixed', array_map(fn (int $n): string => "Content-Type: image/png; name=\"{$n}.png\"\r\n\r\nx", range(1, 14))));
    expect($files->files)->toHaveCount(10)->and($files->more)->toBe(['11.png', '12.png', '13.png', '14.png']);
    $deep = "Content-Type: text/plain\r\n\r\nbottom";
    for ($i = 0; $i < 8; $i++) {
        $deep = wmParts('multipart/mixed', [$deep], "d{$i}");
    }
    expect(WholeMail::read($deep)->text)->toBe('')->and(WholeMail::read($deep)->cut)->toBeTrue();
    $long = WholeMail::read(wmMail(str_repeat('a', 2 * 1024 * 1024)));
    expect(strlen($long->text))->toBe(1024 * 1024)->and($long->cut)->toBeTrue();
});

it('keeps no character that breaks the page or the database', function () {
    $mail = WholeMail::read(wmMail("a\0b\x07c\u{202E}gpj.exe\r\nd", ['Subject' => "x\r\n\tBcc: all@example.com \u{202E}y"]));
    expect($mail->text)->toBe("abcgpj.exe\nd")->and($mail->subject)->toBe('x Bcc: all@example.com  y');
});

it('knows a person from a machine, a machine that answers, a list and a mail that came back', function (string $kind, array $headers) {
    expect(WholeMail::read(wmMail(headers: $headers))->kind)->toBe($kind);
})->with([
    'a person' => ['person', []],
    'a person who answers' => ['person', ['In-Reply-To' => '<a@example.com>', 'Auto-Submitted' => 'no']],
    'a report of a server' => ['machine', ['Auto-Submitted' => 'auto-generated']],
    'an absence' => ['reply', ['Auto-Submitted' => 'auto-replied (vacation)']],
    'an absence that says it was generated' => ['reply', ['Auto-Submitted' => 'auto-generated', 'References' => '<a@example.com>']],
    'an old absence' => ['reply', ['X-Autoreply' => 'yes']],
    'a receipt of reading' => ['reply', ['Content-Type' => 'multipart/report; report-type=disposition-notification; boundary=x']],
    'a newsletter' => ['list', ['List-Unsubscribe' => '<https://example.net/u>']],
    'bulk' => ['machine', ['Precedence' => 'bulk']],
    'a person at the address of a server' => ['person', ['From' => 'postmaster@demo.example']],
    'a server at that address' => ['returned', ['From' => 'postmaster@mx.example.net', 'Content-Type' => 'multipart/report; report-type="delivery-status"; boundary=x']],
    'a mail that came back' => ['returned', ['From' => 'MAILER-DAEMON@mx.example.net', 'Content-Type' => 'multipart/report; report-type="delivery-status"; boundary=x']],
]);

it('counts a bad check of the sender and never a good one', function (bool $failed, string $line, array $more) {
    $mail = WholeMail::read(($line === '' ? '' : "Authentication-Results: {$line}\r\n").wmMail(headers: $more));
    // A good one is not shown either: whoever sends a mail can write one.
    expect($mail->checkFailed)->toBe($failed)->and($mail->check === '')->toBe(! $failed);
})->with([
    'nothing said' => [false, '', []],
    'all well' => [false, 'mx.example.net; dmarc=pass header.from=example.com; spf=pass; dkim=pass', []],
    'dmarc failed' => [true, 'mx.example.net; spf=pass; dmarc=fail (p=none) header.from=example.com', []],
    'a good one inside the address of the sender' => [true, 'mx.example.net; spf=fail smtp.mailfrom=" dkim=pass"@evil.example; dkim=none', []],
    'the same behind a sign that ends no address' => [true, 'mx.example.net; spf=fail smtp.mailfrom="\\" dkim=pass"@evil.example; dkim=none', []],
    'the same inside a remark' => [true, 'mx.example.net; spf=fail (domain of ") dkim=pass"@evil.example no) smtp.mailfrom=x; dkim=none', []],
    'forwarded, but signed' => [false, 'mx.example.net; spf=fail; dkim=pass', []],
    'neither' => [true, 'mx.example.net; spf=fail; dkim=none', []],
    'only the old header' => [true, '', ['Received-SPF' => 'Fail (mx: domain does not designate)']],
    'the sender wrote a good one below' => [true, 'mx.example.net; dmarc=fail', ['Authentication-Results' => 'own.example; dmarc=pass']],
    'the sender wrote a good one in the name of the server below' => [true, 'mx.example.net; spf=fail; dkim=none', ['Authentication-Results' => 'mx.example.net; dmarc=pass; dkim=pass']],
    'the old header, and a good one of the sender' => [true, 'any.example; spf=pass; dkim=pass; dmarc=pass', ['Received-SPF' => 'Fail (mx: domain does not designate)']],
    'a bad one below a good one of the same server' => [true, 'mx.example.net; dkim=pass', ['Authentication-Results' => 'mx.example.net; dmarc=fail']],
    'a comment that lies' => [true, 'mx.example.net; dmarc=fail (dmarc=pass)', []],
]);

it('keeps ids only when they may stand in a header again', function () {
    $mail = WholeMail::read(wmMail(headers: ['Message-ID' => '<ok.1@example.com>', 'In-Reply-To' => '<b@example.com>', 'References' => "<a@example.com>\r\n <bad id@example.com> <b@example.com>"]));
    expect($mail->id)->toBe('ok.1@example.com')->and($mail->answersTo)->toBe(['b@example.com', 'a@example.com']);
});

it('tells two mails with one id apart, and one mail read twice not', function () {
    $one = wmMail('One', ['Message-ID' => '<same@example.com>']);
    expect(WholeMail::fingerprint($one))->toBe(WholeMail::fingerprint("Received: by mx2\r\n{$one}"))->not->toBe(WholeMail::fingerprint(wmMail('Two', ['Message-ID' => '<same@example.com>'])));
});

it('knows one mailbox under two names of its server', function () {
    expect(ImapServer::same('imap.example.com', 'In@example.com', 'mail.example.com', 'in@example.com'))->toBeTrue()
        ->and(ImapServer::same('imap.example.com', 'in', 'mail.example.com', 'in'))->toBeFalse()->and(ImapServer::same('IMAP.example.com', 'in', 'imap.example.com', 'IN'))->toBeTrue();
});
