<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\I18n\Strings;
use Illuminate\Notifications\Messages\MailMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * What ties the mails of a request together (S-1902, S-1999). Each mail carries a key of its own in its id, and once
 * more among the mails it refers to, because some mail servers give a mail another id. An answer names both. The key
 * finds the request; whether the sender may write there is another question.
 */
final readonly class MailThread
{
    private const string KEY = '/\br[qk]-([a-f0-9]{64})@/';

    /** Each is looked up by itself, and a mail can name thousands that were made up. */
    private const int MAX_KEYS = 100;

    public function __construct(private Strings $strings) {}

    public static function key(string $mailId): string
    {
        return hash_hmac('sha256', "service-reply|{$mailId}", config()->string('app.key'));
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * The mail of ours that these ids or this text name.
     *
     * @param  list<string>  $where  the nearest first
     * @return array{0: bool, 1: ServiceMail|null} whether one is named, and which, if it is one of this company
     */
    public static function find(array $where): array
    {
        $keys = [];
        foreach ($where as $text) {
            preg_match_all(self::KEY, $text, $m);
            $keys = [...$keys, ...array_slice($m[1], 0, self::MAX_KEYS)];
        }
        foreach (array_slice(array_unique($keys), 0, self::MAX_KEYS) as $key) {
            $mail = ServiceMail::query()->where('reply_hash', self::hash($key))->first();
            if ($mail !== null) {
                return [true, $mail];
            }
        }

        return [$keys !== [], null];
    }

    /** One subject for all mails of a request, so that every mail program keeps them together. */
    public static function subject(ServiceRequest $request): string
    {
        return "[{$request->label()}] {$request->subject}";
    }

    /** Where answers go: the mailbox the request came through, else the first one. */
    public static function mailbox(ServiceRequest $request): ?ServiceMailbox
    {
        return ($request->mailbox_id === null ? null : ServiceMailbox::query()->find($request->mailbox_id)) ?? ServiceMailbox::query()->orderBy('id')->first();
    }

    public function address(MailMessage $message, ServiceMail $mail, ServiceRequest $request, string $locale, string $brand): void
    {
        $mailbox = self::mailbox($request);
        $mailbox === null || $message->replyTo($mailbox->address, $brand);
        $above = $mailbox === null ? null : '##- '.$this->strings->get('servicedesk:portal.mail.above', [], $locale).' -##';
        $earlier = $this->earlier($mail);
        $message->withSymfonyMessage(function (Email $email) use ($mail, $earlier, $above): void {
            $host = BlockedSender::domainOf($email->getFrom()[0]->getAddress());
            $key = self::key($mail->id);
            $ids = [...array_map(fn (string $id): string => str_contains($id, '@') ? $id : "rq-{$id}@{$host}", $earlier), "rk-{$key}@{$host}"];
            $headers = $email->getHeaders();
            $headers->remove('Message-ID');
            $headers->addIdHeader('Message-ID', "rq-{$key}@{$host}");
            $earlier === [] || $headers->addIdHeader('In-Reply-To', $ids[count($ids) - 2]);
            $headers->addIdHeader('References', $ids);
            // Nobody who is away answers by machine; and what no person wrote says so itself.
            $headers->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            $mail->kind === 'answer' || $headers->addTextHeader('Auto-Submitted', 'auto-generated');
            if ($above !== null) {
                $email->text($above."\n\n".$email->getTextBody());
                $email->html((string) preg_replace('/<body[^>]*>/i', '$0<div style="color:#71717a;font-size:12px;padding:8px;text-align:center">'.e($above).'</div>', (string) $email->getHtmlBody(), 1));
            }
        });
    }

    /**
     * What this mail follows: mails of the customer by their id, ours by their key; only those its reader knows.
     *
     * @return list<string> the oldest first
     */
    private function earlier(ServiceMail $mail): array
    {
        $found = [];
        foreach (ServiceMail::query()->where('service_request_id', $mail->service_request_id)->where('recipient', $mail->recipient)->where('status', 'sent')->whereKeyNot($mail->id)->orderByDesc('id')->limit(5)->get() as $sent) {
            $found["{$sent->created_at?->toIso8601String()} b{$sent->id}"] = self::key($sent->id);
        }
        foreach (ServiceMessage::query()->where('service_request_id', $mail->service_request_id)->where('author_email', $mail->recipient)->whereNotNull('mail_id')->orderByDesc('id')->limit(5)->get() as $message) {
            if (self::usable((string) $message->mail_id)) {
                $found["{$message->written_at->toIso8601String()} a{$message->id}"] = (string) $message->mail_id;
            }
        }
        ksort($found);

        return array_values($found);
    }

    /** An id of somebody else's program stands in our header only when it is one. */
    private static function usable(string $id): bool
    {
        try {
            return (new Address($id))->getAddress() === $id;
        } catch (Throwable) {
            return false;
        }
    }
}
