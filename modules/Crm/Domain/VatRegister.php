<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Settings\Settings;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Crm\Contracts\ClientTax;
use Throwable;

/**
 * Asks a public register about the VAT number of a client (S-1799). Only when the company switched it on
 * and a person clicked: never while saving, importing or issuing, never twice by itself. The answer is
 * proof, not a decision: the tax of a client never changes through it.
 *
 * A German company asks the Federal Central Tax Office, whose qualified answer also covers name and
 * address; everybody else the register of the European Union.
 */
final class VatRegister
{
    public const int FRESH_DAYS = 30;

    private const array ADDRESSES = [
        'vies' => 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number',
        'bzst' => 'https://api.evatr.vies.bzst.de/app/v1/abfrage',
    ];

    /** Answers of the German register: the number is valid, or is not valid today. Every other one says nothing. */
    private const array BZST = ['evatr-0000' => true, 'evatr-2008' => true, 'evatr-2001' => false, 'evatr-2002' => false, 'evatr-2006' => false];

    private const array BZST_FIELDS = ['name' => 'ergFirmenname', 'street' => 'ergStrasse', 'postal_code' => 'ergPlz', 'city' => 'ergOrt'];

    private const array LETTERS = ['A' => 'match', 'B' => 'differs', 'C' => 'not_asked', 'D' => 'not_told'];

    private const int MAX_ANSWER = 16_384;

    /** Questions of one company in a day, and of the whole installation in a minute. */
    private const int PER_DAY = 200;

    private const int PER_MINUTE = 60;

    public function __construct(
        private readonly Settings $settings,
        private readonly Companies $companies,
        private readonly ClientTax $tax,
        private readonly PublicAddress $addresses,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get('crm.vat_check') === true;
    }

    /**
     * What a check of this client would ask; null when there is no number of another EU country.
     *
     * @param  array{vat_id: string, country_code: string}|null  $tax  of another day than today
     * @return array{vat_id: string, own: string|null, register: string, qualified: bool, about: array{name: string|null, street: string|null, postal_code: string|null, city: string|null}}|null
     */
    public function question(Company $company, ?array $tax = null): ?array
    {
        $now = $this->companies->describe($company);
        $tax ??= is_array($now['tax']) ? $now['tax'] : [];
        $address = is_array($now['address']) ? $now['address'] : [];
        $vatId = self::text($tax, 'vat_id');
        $country = (string) self::text($tax, 'country_code');
        if ($vatId === null || $country === $this->tenant->current()->country_code || ! self::european($vatId, $country)) {
            return null;
        }
        $own = VatId::normalize($this->tax->ownVatId());
        $home = str_starts_with($own, 'EL') ? 'GR' : substr($own, 0, 2);
        $own = self::european($own, $home) ? $own : null;
        $register = $own !== null && $home === 'DE' && $country !== 'DE' ? 'bzst' : 'vies';
        $about = ['name' => $company->legal_name ?? $company->name, 'street' => self::text($address, 'line1'), 'postal_code' => self::text($address, 'postal_code'), 'city' => self::text($address, 'city')];

        return ['vat_id' => $vatId, 'own' => $own, 'register' => $register, 'qualified' => $register === 'bzst' && $about['city'] !== null, 'about' => $about];
    }

    /** The last answer to what would be asked today; with the number, name, address or the own number changed the client counts as not checked. */
    public function current(Company $company): ?VatIdValidation
    {
        return $this->answerTo($company, $this->question($company));
    }

    /** @param array{vat_id: string, own: string|null, register: string, qualified: bool, about: array{name: string|null, street: string|null, postal_code: string|null, city: string|null}}|null $question */
    private function answerTo(Company $company, ?array $question): ?VatIdValidation
    {
        $last = $question === null ? null : VatIdValidation::query()->where('company_id', $company->id)->where('vat_id', $question['vat_id'])->orderByDesc('checked_at')->orderByDesc('id')->first();

        return $last !== null && [$last->own_vat_id, $last->register, $last->qualified] === [$question['own'], $question['register'], $question['qualified']]
            // By name: a database may give the parts back in another order.
            && array_all($question['about'], fn (?string $value, string $part): bool => ($last->about[$part] ?? null) === $value) ? $last : null;
    }

    /**
     * What to say before an invoice without tax goes out that names this number, for a service of that day:
     * "invalid", "differs", "unchecked" or nothing. It never stops one.
     */
    public function hint(Company $company, string $vatId, string $country, string $day): ?string
    {
        $question = $this->question($company, ['vat_id' => $vatId, 'country_code' => $country]);
        $last = $this->answerTo($company, $question);

        return match (true) {
            $last !== null && ! $last->validOn($day) => 'invalid',
            $last !== null && $last->nameDiffers() => 'differs',
            $question !== null && $this->enabled() && ($last === null || self::old($last)) => 'unchecked',
            default => null,
        };
    }

    public static function old(VatIdValidation $answer): bool
    {
        return $answer->checked_at->isBefore(now()->subDays(self::FRESH_DAYS));
    }

    /**
     * One call for one click. Without a clear answer nothing is kept, because nothing is known.
     *
     * @return string "valid", "special", "differs", "invalid", "limited", "unavailable" or "own_number"
     */
    public function check(Company $company, User $actor): string
    {
        // Before anything else, so no name is even looked up while the check is off.
        abort_unless($this->enabled(), 404);
        $question = $this->question($company);
        abort_if($question === null, 422, __('crm:vat_check.nothing'));
        $one = Cache::lock("vat-check:{$company->id}", 30);
        abort_unless($one->get() === true, 429, '', ['Retry-After' => '5']);
        try {
            $raw = self::free($company->tenant_id) ? $this->ask($question) : null;
            $answer = $raw === null ? 'unavailable' : ($question['register'] === 'bzst' ? self::readBzst($raw) : self::readVies($raw, $question['vat_id']));
            $outcome = is_string($answer) ? $answer : self::outcome($answer);
            $proof = null;
            if (is_array($answer) && $raw !== null) {
                $proof = VatIdValidation::query()->create([
                    ...$answer, 'company_id' => $company->id, 'vat_id' => $question['vat_id'], 'own_vat_id' => $question['own'], 'register' => $question['register'], 'qualified' => $question['qualified'],
                    'about' => $question['about'], 'checked_by' => $actor->id, 'checked_at' => now(), 'answer' => $raw, 'answer_hash' => hash('sha256', $raw),
                ]);
            }
            // The numbers stay out of the log; they stand in the proof, and its hash here shows that it is still the same.
            $this->audit->record('crm.vat_id.checked', $company, ['number' => $company->number, 'register' => $question['register'], 'outcome' => $outcome, ...($proof === null ? [] : ['proof' => $proof->id, 'hash' => $proof->answer_hash])], $actor);

            return $outcome;
        } finally {
            $one->release();
        }
    }

    /** The registers see one address for all companies of an installation: none may use up what the others need. */
    private static function free(string $tenantId): bool
    {
        return RateLimiter::attempt("vat-check:{$tenantId}", self::PER_DAY, fn (): bool => true, 86400) === true && RateLimiter::attempt('vat-check', self::PER_MINUTE, fn (): bool => true) === true;
    }

    /** @param array{vat_id: string, own: string|null, register: string, qualified: bool, about: array{name: string|null, street: string|null, postal_code: string|null, city: string|null}} $question */
    private function ask(array $question): ?string
    {
        $url = self::ADDRESSES[$question['register']];
        $about = $question['about'];
        $body = $question['register'] === 'bzst'
            ? ['anfragendeUstid' => $question['own'], 'angefragteUstid' => $question['vat_id'], ...($question['qualified'] ? array_filter(['firmenname' => $about['name'], 'strasse' => $about['street'], 'plz' => $about['postal_code'], 'ort' => $about['city']]) : [])]
            : ['countryCode' => substr($question['vat_id'], 0, 2), 'vatNumber' => substr($question['vat_id'], 2), ...($question['own'] === null ? [] : ['requesterMemberStateCode' => substr($question['own'], 0, 2), 'requesterNumber' => substr($question['own'], 2)])];
        $status = null;
        try {
            $response = $this->addresses->client($url, 15)?->withOptions(['sink' => self::body()])->acceptJson()->asJson()->post($url, $body);
            $status = $response?->status();
            $raw = $response?->body();
            // Kept as text in the database, so only whole characters.
            if (is_string($raw) && $raw !== '' && strlen($raw) <= self::MAX_ANSWER && mb_check_encoding($raw, 'UTF-8') && ! str_contains($raw, "\0")) {
                return $raw;
            }
        } catch (Throwable) {
            // Not reached is the same as no answer; the message could hold what was sent.
        }
        Log::warning('VAT register gave no answer', ['register' => $question['register'], 'status' => $status]);

        return null;
    }

    /** @return array{valid: bool, reference: string|null, told: array<string, mixed>}|string */
    private static function readVies(string $raw, string $asked): array|string
    {
        $data = json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        if (! is_bool($data['valid'] ?? null) || ($data['actionSucceed'] ?? true) !== true || self::text($data, 'countryCode').self::text($data, 'vatNumber') !== $asked) {
            return str_contains($raw, 'INVALID_REQUESTER_INFO') ? 'own_number' : 'unavailable';
        }
        // Three dashes stand for what the country does not tell.
        $told = array_filter(['name' => self::text($data, 'name'), 'address' => self::text($data, 'address')], fn (?string $v): bool => $v !== null && trim($v, '- ') !== '');

        return ['valid' => $data['valid'], 'reference' => self::text($data, 'requestIdentifier'), 'told' => $told];
    }

    /** @return array{valid: bool, reference: string|null, told: array<string, mixed>}|string */
    private static function readBzst(string $raw): array|string
    {
        $data = json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        $status = (string) self::text($data, 'status');
        $valid = self::BZST[$status] ?? null;
        if ($valid === null) {
            return in_array($status, ['evatr-0004', 'evatr-2005'], true) ? 'own_number' : 'unavailable';
        }
        $matches = [];
        foreach (self::BZST_FIELDS as $field => $key) {
            $letter = self::LETTERS[(string) self::text($data, $key)] ?? null;
            if ($letter !== null) {
                $matches[$field] = $letter;
            }
        }

        // The days show that a number not valid today may have been so on the day of the service.
        $days = array_filter(array_map(fn (string $key): ?string => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) self::text($data, $key), $day) === 1 ? $day[0] : null, ['valid_from' => 'gueltigAb', 'valid_to' => 'gueltigBis']));

        return ['valid' => $valid, 'reference' => self::text($data, 'id'), 'told' => [...($matches === [] ? [] : ['matches' => $matches]), ...$days, ...($status === 'evatr-2008' ? ['special' => true] : [])]];
    }

    /** @param array{valid: bool, told: array<string, mixed>, ...} $answer */
    private static function outcome(array $answer): string
    {
        $told = $answer['told'];

        return match (true) {
            ! $answer['valid'] => isset($told['valid_from']) || isset($told['valid_to']) ? 'limited' : 'invalid',
            is_array($told['matches'] ?? null) && ($told['matches']['name'] ?? null) === 'differs' => 'differs',
            isset($told['special']) => 'special',
            default => 'valid',
        };
    }

    /** Keeps the answer up to a length: a longer one ends the call. */
    private static function body(): FnStream
    {
        $kept = Utils::streamFor('');
        $got = 0;

        return FnStream::decorate($kept, ['write' => static function (string $chunk) use ($kept, &$got): int {
            $got += strlen($chunk);

            return $got > self::MAX_ANSWER ? 0 : $kept->write($chunk);
        }]);
    }

    private static function european(string $vatId, string $country): bool
    {
        return in_array($country, VatId::euCountries(), true) && VatId::isValid($vatId, $country);
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): ?string
    {
        return is_string($data[$key] ?? null) && $data[$key] !== '' ? mb_substr($data[$key], 0, 1000) : null;
    }
}
