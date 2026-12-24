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
use DateTimeImmutable;

/**
 * Reads the CSV file of a bank (S-1727, slice C) with the columns the person chose once. The file has no
 * balances, so it is kept as "unverified": no balance check, no chain. Amounts are read as decimal text and
 * become signed integer minor units, never floats; a day is read in one of a few formats and checked back.
 *
 * @phpstan-type Mapping array{date: int, amount: int|null, debit: int|null, credit: int|null, reference: int|null, counterparty: int|null, date_format: string, decimal: string, header: bool}
 *
 * @phpstan-import-type Statement from Camt053
 */
final class Csv
{
    public const array DATE_FORMATS = ['Y-m-d', 'd.m.Y', 'd/m/Y', 'm/d/Y'];

    private const int MAX_ENTRIES = 20000;

    private const int MAX_COLUMNS = 60;

    private const int MAX_DAYS = 400;

    /**
     * @param  array<array-key, mixed>  $mapping
     * @return Mapping
     *
     * @throws StatementRefused
     */
    public static function mapping(array $mapping): array
    {
        $col = static fn (mixed $v): ?int => is_int($v) && $v >= 0 && $v < self::MAX_COLUMNS ? $v : null;
        $date = $col($mapping['date'] ?? null);
        $amount = $col($mapping['amount'] ?? null);
        $debit = $col($mapping['debit'] ?? null);
        $credit = $col($mapping['credit'] ?? null);
        $format = $mapping['date_format'] ?? null;
        $decimal = $mapping['decimal'] ?? null;
        // The amount is one column, or a pair of columns for money out and money in.
        if ($date === null || ($amount === null && ($debit === null || $credit === null)) || ! is_string($format) || ! in_array($format, self::DATE_FORMATS, true) || ! in_array($decimal, [',', '.'], true)) {
            throw new StatementRefused('csv_mapping');
        }

        return ['date' => $date, 'amount' => $amount, 'debit' => $amount === null ? $debit : null, 'credit' => $amount === null ? $credit : null, 'reference' => $col($mapping['reference'] ?? null), 'counterparty' => $col($mapping['counterparty'] ?? null), 'date_format' => $format, 'decimal' => (string) $decimal, 'header' => ($mapping['header'] ?? true) === true];
    }

    /**
     * @param  Mapping  $mapping
     * @return list<Statement>
     *
     * @throws StatementRefused
     */
    public static function parse(string $content, array $mapping, string $currency): array
    {
        if (str_contains($content, "\0")) {
            throw new StatementRefused('not_csv');
        }
        $rows = self::rows($content);
        if ($mapping['header']) {
            array_shift($rows);
        }
        $entries = [];
        foreach ($rows as $row) {
            if (count(array_filter($row, static fn (?string $c): bool => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $position = count($entries) + 1;
            if ($position > self::MAX_ENTRIES) {
                throw new StatementRefused('too_many_entries');
            }
            $day = self::day(trim((string) ($row[$mapping['date']] ?? '')), $mapping['date_format']) ?? throw new StatementRefused('entry_date', ['position' => $position]);
            $minor = self::amount($row, $mapping, $currency) ?? throw new StatementRefused('entry_amount', ['position' => $position]);
            $reference = $mapping['reference'] !== null ? trim((string) ($row[$mapping['reference']] ?? '')) : '';
            $name = $mapping['counterparty'] !== null ? trim((string) ($row[$mapping['counterparty']] ?? '')) : '';
            $entries[] = [
                'position' => $position,
                // No reference of the bank: the line as the bank wrote it tells an entry that came twice,
                // whichever columns are chosen.
                'bank_ref' => 'csv:'.substr(hash('sha256', implode("\x1f", array_map(static fn (?string $cell): string => trim((string) $cell), $row))), 0, 40),
                'booked_on' => $day,
                'value_on' => null,
                'amount_minor' => $minor,
                'currency' => $currency,
                'reversal' => false,
                'counterparty_name' => $name !== '' ? mb_substr($name, 0, 140) : null,
                'counterparty_iban' => null,
                'reference' => $reference !== '' ? mb_substr($reference, 0, 280) : null,
            ];
        }
        if ($entries === []) {
            throw new StatementRefused('not_csv');
        }
        $days = array_column($entries, 'booked_on');
        $from = min($days);
        $to = max($days);
        if ($from < '2000-01-01' || (strtotime($to) - strtotime($from)) / 86400 > self::MAX_DAYS || $to > date('Y-m-d', time() + 2 * 86400)) {
            throw new StatementRefused('statement_period');
        }

        return [['statement_id' => 'csv-'.substr(hash('sha256', $content), 0, 24), 'iban' => null, 'account_number' => null, 'currency' => $currency, 'from_on' => $from, 'to_on' => $to, 'opening_minor' => null, 'closing_minor' => null, 'entries' => $entries]];
    }

    /**
     * The rows of the file, by the delimiter it uses. A file that is not UTF-8 is read as Windows-1250, the code page of the region.
     *
     * @return list<list<string|null>>
     */
    public static function rows(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            // mbstring does not know this code page everywhere, iconv does.
            $converted = function_exists('iconv') ? @iconv('CP1250', 'UTF-8', $content) : false;
            if ($converted === false) {
                throw new StatementRefused('not_csv');
            }
            $content = $converted;
        }
        $first = strtok($content, "\n") ?: '';
        $delimiter = ';';
        $best = -1;
        foreach ([';', ',', "\t"] as $candidate) {
            $count = substr_count($first, $candidate);
            if ($count > $best) {
                [$best, $delimiter] = [$count, $candidate];
            }
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new StatementRefused('not_csv');
        }
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if (count($row) > self::MAX_COLUMNS || count($rows) > self::MAX_ENTRIES + 1) {
                fclose($stream);
                throw new StatementRefused('too_many_entries');
            }
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    private static function day(string $text, string $format): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!'.$format, $text);

        return $date !== false && $date->format($format) === $text ? $date->format('Y-m-d') : null;
    }

    /**
     * @param  list<string|null>  $row
     * @param  Mapping  $mapping
     */
    private static function amount(array $row, array $mapping, string $currency): ?int
    {
        if ($mapping['amount'] !== null) {
            return self::minor((string) ($row[$mapping['amount']] ?? ''), $mapping['decimal'], $currency);
        }
        $in = trim((string) ($row[(int) $mapping['credit']] ?? ''));
        $out = trim((string) ($row[(int) $mapping['debit']] ?? ''));
        $a = $in === '' ? 0 : self::minor($in, $mapping['decimal'], $currency);
        $b = $out === '' ? 0 : self::minor($out, $mapping['decimal'], $currency);

        // Each has its own column. A minus in the money-in column is a reversal and stays one.
        return $a === null || $b === null || ($in === '' && $out === '') ? null : $a - abs($b);
    }

    private static function minor(string $text, string $decimal, string $currency): ?int
    {
        $text = trim(str_replace(["\xC2\xA0", ' '], '', $text));
        $thousands = $decimal === ',' ? '.' : ',';
        $brackets = str_starts_with($text, '(') || str_ends_with($text, ')');
        if ($brackets && ! (str_starts_with($text, '(') && str_ends_with($text, ')'))) {
            return null;
        }
        $minus = ($brackets ? 1 : 0) + (str_starts_with($text, '-') ? 1 : 0) + (str_ends_with($text, '-') ? 1 : 0) + (str_starts_with($text, '+') ? 1 : 0);
        if ($minus > 1) {
            return null;
        }
        $negative = $brackets || str_starts_with($text, '-') || str_ends_with($text, '-');
        $text = trim($text, '-+()');
        // Digits, the thousands mark only between groups of three, the decimal mark once at the end: anything else is no amount.
        $t = preg_quote($thousands, '/');
        $d = preg_quote($decimal, '/');
        if (preg_match("/^(\\d+|\\d{1,3}({$t}\\d{3})+)({$d}\\d+)?$/", $text) !== 1) {
            return null;
        }
        $text = str_replace($decimal, '.', str_replace($thousands, '', $text));
        try {
            $digits = IsoCurrencyProvider::getInstance()->getCurrency($currency)->getDefaultFractionDigits();
            $minor = BigDecimal::of($text)->withPointMovedRight($digits)->toScale(0, RoundingMode::Unnecessary)->toInt();
        } catch (MathException|UnknownCurrencyException) {
            return null;
        }

        return $negative ? -$minor : $minor;
    }
}
