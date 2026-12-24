<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\IsoCurrencyProvider;

/**
 * Reads a bank statement in the format MT940 (S-1727, slice B): the plain text file of the bank. The same
 * limits as for CAMT.053 hold (size, number of entries, period), amounts are read as decimal text and become
 * signed integer minor units, never floats. A statement that continues over several pages with the same
 * reference is not supported: such a file is refused as an overlap, the bank should give one statement per period.
 *
 * @phpstan-import-type Entry from Camt053
 * @phpstan-import-type Statement from Camt053
 *
 * @phpstan-type Row array{position: int, bank_ref: string|null, booked_on: string, value_on: string|null, amount_minor: int, currency: string, reversal: bool, counterparty_name: string|null, counterparty_iban: string|null, reference: string|null, customer_ref: string|null}
 * @phpstan-type Draft array{reference: string, sequence: string|null, iban: string|null, number: string|null, currency: string|null, opening: int|null, openingOn: string|null, closing: int|null, closingOn: string|null, entries: list<Row>}
 */
final class Mt940
{
    private const int MAX_ENTRIES = 20000;

    private const int MAX_STATEMENTS = 400;

    private const int MAX_DAYS = 400;

    /** @return list<Statement> */
    public static function parse(string $text): array
    {
        if ($text === '' || strlen($text) > Camt053::MAX_BYTES || str_contains($text, "\0")) {
            throw new StatementRefused('file_size');
        }
        // Line ends of any system; a line that starts with ":" and a tag begins a field, anything else continues the last one.
        $text = (string) preg_replace('/\r\n|\r/', "\n", $text);
        if (preg_match_all('/^:(\d{2}[A-Z]?):/m', $text, $found, PREG_OFFSET_CAPTURE) < 1) {
            throw new StatementRefused('not_mt940');
        }

        $fields = [];
        foreach ($found[1] as $i => [$tag, $at]) {
            $start = $found[0][$i][1] + strlen($found[0][$i][0]);
            $end = isset($found[0][$i + 1]) ? $found[0][$i + 1][1] : strlen($text);
            $fields[] = [$tag, rtrim(substr($text, $start, $end - $start), "\n -")];
        }

        $statements = [];
        /** @var Draft|null $current */
        $current = null;
        foreach ($fields as [$tag, $value]) {
            if ($tag === '20') {
                if ($current !== null) {
                    $statements[] = self::finish($current);
                    if (count($statements) > self::MAX_STATEMENTS) {
                        throw new StatementRefused('too_many_statements');
                    }
                }
                $current = ['reference' => trim($value), 'sequence' => null, 'iban' => null, 'number' => null, 'currency' => null, 'opening' => null, 'openingOn' => null, 'closing' => null, 'closingOn' => null, 'entries' => []];

                continue;
            }
            if ($current === null) {
                throw new StatementRefused('not_mt940');
            }
            match ($tag) {
                '25' => self::account($current, $value),
                '28C' => $current['sequence'] = trim($value),
                '60F', '60M' => self::balance($current, $value, true),
                '62F', '62M' => self::balance($current, $value, false),
                '61' => self::entry($current, $value),
                '86' => self::info($current, $value),
                default => null,
            };
        }
        if ($current !== null) {
            $statements[] = self::finish($current);
        }
        if ($statements === []) {
            throw new StatementRefused('not_mt940');
        }
        if (array_sum(array_map(static fn (array $s): int => count($s['entries']), $statements)) > self::MAX_ENTRIES) {
            throw new StatementRefused('too_many_entries');
        }

        return $statements;
    }

    /** @param Draft $s */
    private static function account(array &$s, string $value): void
    {
        $plain = strtoupper((string) preg_replace('/\s+/', '', $value));
        // "IBAN" alone, or a bank code and an account number as "37040044/532013000".
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $plain) === 1) {
            $s['iban'] = $plain;
        } else {
            $s['number'] = str_replace('/', '', $plain);
        }
    }

    /** @param Draft $s */
    private static function balance(array &$s, string $value, bool $opening): void
    {
        if (preg_match('/^([CD])(\d{6})([A-Z]{3})(\d+,\d{0,2})$/', trim($value), $m) !== 1) {
            throw new StatementRefused('balance_unreadable');
        }
        $day = self::day($m[2]) ?? throw new StatementRefused('balance_unreadable');
        $minor = self::minor($m[4], $m[3], $m[1] === 'C') ?? throw new StatementRefused('balance_unreadable');
        $s['currency'] ??= $m[3];
        if ($opening) {
            if ($s['opening'] === null) {
                [$s['opening'], $s['openingOn']] = [$minor, $day];
            }
        } else {
            [$s['closing'], $s['closingOn']] = [$minor, $day];
        }
    }

    /** @param Draft $s */
    private static function entry(array &$s, string $value): void
    {
        $position = count($s['entries']) + 1;
        $line = trim(str_replace("\n", '', $value));
        if (preg_match('/^(\d{6})(\d{4})?(R?[CD])[A-Z]?(\d+,\d{0,2})[A-Z][A-Z0-9]{3}(.*)$/', $line, $m) !== 1) {
            throw new StatementRefused('entry_amount', ['position' => $position]);
        }
        $currency = is_string($s['currency'] ?? null) ? $s['currency'] : '';
        $valueOn = self::day($m[1]) ?? throw new StatementRefused('entry_date', ['position' => $position]);
        $booked = $m[2] !== '' ? self::booked($valueOn, $m[2]) : $valueOn;
        // C and RD add to the account, D and RC take from it; R marks the reversal of an earlier entry.
        $credit = in_array($m[3], ['C', 'RD'], true);
        $minor = self::minor($m[4], $currency, $credit) ?? throw new StatementRefused('entry_amount', ['position' => $position]);
        [$customer, $bank] = array_pad(explode('//', $m[5], 2), 2, null);
        $bank = $bank !== null ? trim(explode("\n", $bank)[0]) : null;

        $s['entries'][] = [
            'position' => $position,
            'bank_ref' => $bank !== null && $bank !== '' ? mb_substr($bank, 0, 64) : null,
            'booked_on' => $booked,
            'value_on' => $valueOn,
            'amount_minor' => $minor,
            'currency' => $currency,
            'reversal' => str_starts_with($m[3], 'R'),
            'counterparty_name' => null,
            'counterparty_iban' => null,
            'reference' => null,
            // The customer reference is a fallback when the information field is missing.
            'customer_ref' => ($c = trim((string) $customer)) !== '' && $c !== 'NONREF' ? mb_substr($c, 0, 64) : null,
        ];
    }

    /**
     * The information field belongs to the entry before it: structured by "?NN" parts, or free text.
     *
     * @param  Draft  $s
     */
    private static function info(array &$s, string $value): void
    {
        $entries = $s['entries'];
        $last = array_key_last($entries);
        if ($last === null) {
            return;
        }
        $text = trim(str_replace("\n", '', $value));
        $parts = [];
        if (preg_match_all('/\?(\d{2})([^?]*)/', $text, $found, PREG_SET_ORDER) > 0) {
            foreach ($found as $part) {
                $parts[(int) $part[1]] = ($parts[(int) $part[1]] ?? '').trim($part[2]);
            }
            $reference = implode(' ', array_filter(array_map(static fn (int $n): string => $parts[$n] ?? '', range(20, 29)), static fn (string $x): bool => $x !== ''));
            $name = trim(($parts[32] ?? '').' '.($parts[33] ?? ''));
            $iban = isset($parts[31]) ? strtoupper((string) preg_replace('/\s+/', '', $parts[31])) : null;
        } else {
            [$reference, $name, $iban] = [$text, '', null];
        }
        $entry = $entries[$last];
        $entry['reference'] = $reference !== '' ? mb_substr($reference, 0, 280) : ($entry['customer_ref'] ?? null);
        $entry['counterparty_name'] = $name !== '' ? mb_substr($name, 0, 140) : null;
        $entry['counterparty_iban'] = $iban !== null && preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) === 1 ? $iban : null;
        $s['entries'][$last] = $entry;
    }

    /**
     * @param  Draft  $s
     * @return Statement
     */
    private static function finish(array $s): array
    {
        $entries = [];
        foreach ($s['entries'] as $entry) {
            $entry['reference'] ??= $entry['customer_ref'] ?? null;
            unset($entry['customer_ref']);
            $entries[] = $entry;
        }
        $currency = $s['currency'];
        $days = array_column($entries, 'booked_on');
        $from = $s['openingOn'] ?? ($days !== [] ? min($days) : $s['closingOn']);
        $to = $s['closingOn'] ?? ($days !== [] ? max($days) : $s['openingOn']);
        if (! is_string($currency) || $s['reference'] === '') {
            throw new StatementRefused('not_mt940');
        }
        if (! is_string($from) || ! is_string($to) || $from > $to || (strtotime($to) - strtotime($from)) / 86400 > self::MAX_DAYS || $from > date('Y-m-d', time() + 2 * 86400)) {
            throw new StatementRefused('statement_period');
        }
        foreach ($entries as $entry) {
            if ($entry['booked_on'] < $from || $entry['booked_on'] > $to) {
                throw new StatementRefused('entry_outside', ['position' => $entry['position']]);
            }
        }
        $id = trim($s['reference'].(is_string($s['sequence']) ? '/'.$s['sequence'] : ''));

        return [
            'statement_id' => mb_substr($id, 0, 64),
            'iban' => is_string($s['iban']) ? $s['iban'] : null,
            'account_number' => is_string($s['number']) ? $s['number'] : null,
            'currency' => $currency,
            'from_on' => $from,
            'to_on' => $to,
            'opening_minor' => is_int($s['opening']) ? $s['opening'] : null,
            'closing_minor' => is_int($s['closing']) ? $s['closing'] : null,
            'entries' => $entries,
        ];
    }

    /** YYMMDD: the century is the 2000s. */
    private static function day(string $yymmdd): ?string
    {
        $year = 2000 + (int) substr($yymmdd, 0, 2);
        $month = (int) substr($yymmdd, 2, 2);
        $day = (int) substr($yymmdd, 4, 2);

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** The booking day is given as MMDD; its year is the one of the value day, or next or last year at the turn of the year. */
    private static function booked(string $valueOn, string $mmdd): string
    {
        $year = (int) substr($valueOn, 0, 4);
        $valueMonth = (int) substr($valueOn, 5, 2);
        $month = (int) substr($mmdd, 0, 2);
        if ($month - $valueMonth > 6) {
            $year--;
        } elseif ($valueMonth - $month > 6) {
            $year++;
        }

        return checkdate($month, (int) substr($mmdd, 2, 2), $year) ? sprintf('%04d-%02d-%02d', $year, $month, (int) substr($mmdd, 2, 2)) : $valueOn;
    }

    /** "1234,5" to integer minor units; the sign is given by the caller; never a float. */
    private static function minor(string $amount, string $currency, bool $positive): ?int
    {
        $decimal = str_replace(',', '.', rtrim($amount, ','));
        if (preg_match('/^\d+(\.\d+)?$/', $decimal) !== 1) {
            return null;
        }
        try {
            $digits = IsoCurrencyProvider::getInstance()->getCurrency($currency)->getDefaultFractionDigits();
            $minor = BigDecimal::of($decimal)->withPointMovedRight($digits)->toScale(0, RoundingMode::Unnecessary)->toInt();
        } catch (MathException|UnknownCurrencyException) {
            return null;
        }

        return $positive ? $minor : -$minor;
    }
}
