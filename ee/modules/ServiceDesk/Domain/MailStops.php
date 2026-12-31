<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

/** Who wants no mails about requests (S-1974), with an account or without one. */
final class MailStops
{
    public const array KINDS = ['receipt', 'answer', 'solved'];

    /** The question how satisfied somebody is (S-1906): declined on its own page, not among the kinds of mails in the portal. */
    public const string RATING = 'rating';

    /** The address does not take mails: a person confirms it, not the settings of the portal (S-1902). */
    public const string BOUNCED = 'bounced';

    /** The address of the page that stops mails. It belongs to one mail and cannot be guessed. */
    public static function key(ServiceMail $mail): string
    {
        return substr(hash_hmac('sha256', "service-mail|{$mail->id}|{$mail->recipient}", config()->string('app.key')), 0, 40);
    }

    public static function find(string $mail, string $key): ServiceMail
    {
        $found = ServiceMail::query()->find($mail);
        abort_if($found === null || ! hash_equals(self::key($found), $key), 404);

        return $found;
    }

    public static function stopped(string $recipient, string $requestId, string $kind): bool
    {
        return MailStop::query()->where('recipient', mb_strtolower($recipient))->whereIn('service_request_id', ['', $requestId])->whereIn('kind', ['', $kind, self::BOUNCED])->exists();
    }

    /** Whether the address declined this one kind, whatever else it gets. */
    public static function declined(string $recipient, string $kind): bool
    {
        return MailStop::query()->where('recipient', mb_strtolower($recipient))->where('service_request_id', '')->where('kind', $kind)->exists();
    }

    public static function stop(string $recipient, string $requestId = '', string $kind = ''): void
    {
        MailStop::query()->firstOrCreate(['recipient' => mb_strtolower($recipient), 'service_request_id' => $requestId, 'kind' => $kind]);
    }

    /** @return list<string> kinds the address gets */
    public static function wanted(string $recipient): array
    {
        $stopped = MailStop::query()->where('recipient', mb_strtolower($recipient))->where('service_request_id', '')->pluck('kind')->all();

        return in_array('', $stopped, true) ? [] : array_values(array_filter(self::KINDS, fn (string $kind): bool => ! in_array($kind, $stopped, true)));
    }

    /** @param list<string> $kinds what the address wants from now on; single requests stay as they were stopped */
    public static function want(string $recipient, array $kinds): void
    {
        MailStop::query()->where('recipient', mb_strtolower($recipient))->where('service_request_id', '')->whereNotIn('kind', [self::BOUNCED, self::RATING])->delete();
        foreach (array_diff(self::KINDS, $kinds) as $kind) {
            self::stop($recipient, kind: $kind);
        }
    }

    public static function bounced(string $recipient): bool
    {
        return MailStop::query()->where('recipient', mb_strtolower($recipient))->where('kind', self::BOUNCED)->exists();
    }

    /** @return int how many stops ended */
    public static function confirm(string $recipient): int
    {
        return MailStop::query()->where('recipient', mb_strtolower($recipient))->where('kind', self::BOUNCED)->toBase()->delete();
    }

    /** Whether staff read on the request that its contact gets no mails about it. */
    public static function silent(string $recipient, string $requestId): bool
    {
        return MailStop::query()->where('recipient', mb_strtolower($recipient))->where('kind', '')->whereIn('service_request_id', ['', $requestId])->exists();
    }
}
