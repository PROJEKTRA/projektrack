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
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use XMLReader;

/**
 * Reads a bank statement in the format CAMT.053 (S-1727). The file is read as a stream, twice: first to
 * check it (a document type declaration is refused at once, nothing is fetched from outside, size, depth and
 * the number of statements and entries are bounded), then to read it, one small part at a time (the balances
 * and each entry on their own, never the whole statement as one tree). Amounts are read as decimal text and
 * become signed integer minor units.
 *
 * @phpstan-type Entry array{position: int, bank_ref: string|null, booked_on: string, value_on: string|null, amount_minor: int, currency: string, reversal: bool, counterparty_name: string|null, counterparty_iban: string|null, reference: string|null}
 * @phpstan-type Statement array{statement_id: string, iban: string|null, account_number: string|null, currency: string, from_on: string, to_on: string, opening_minor: int|null, closing_minor: int|null, entries: list<Entry>}
 */
final class Camt053
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    private const int MAX_DEPTH = 24;

    private const int MAX_ENTRIES = 20000;

    private const int MAX_STATEMENTS = 400;

    /** A statement of more than a year is not a statement of a period but a mistake that would block every later import. */
    private const int MAX_DAYS = 400;

    /** @return list<Statement> */
    public static function parse(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw new StatementRefused('file_size');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            self::guard($xml);
            $statements = self::read($xml);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $statements;
    }

    /** First pass: nothing is built, only the limits are checked. */
    private static function guard(string $xml): void
    {
        $reader = self::reader($xml);
        $entries = $statements = 0;
        try {
            while (@$reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new StatementRefused('doctype');
                }
                if ($reader->depth > self::MAX_DEPTH) {
                    throw new StatementRefused('too_deep');
                }
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $statements += $reader->localName === 'Stmt' ? 1 : 0;
                    $entries += $reader->localName === 'Ntry' ? 1 : 0;
                    if ($statements > self::MAX_STATEMENTS) {
                        throw new StatementRefused('too_many_statements');
                    }
                    if ($entries > self::MAX_ENTRIES) {
                        throw new StatementRefused('too_many_entries');
                    }
                }
            }
            if (libxml_get_errors() !== [] || $statements === 0) {
                throw new StatementRefused('not_camt');
            }
        } finally {
            $reader->close();
        }
    }

    /** @return list<Statement> */
    private static function read(string $xml): array
    {
        $reader = self::reader($xml);
        $statements = [];
        try {
            while (@$reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Stmt') {
                    $statements[] = self::statement($reader);
                }
            }
            if (libxml_get_errors() !== []) {
                throw new StatementRefused('not_camt');
            }
        } finally {
            $reader->close();
        }

        return $statements;
    }

    private static function reader(string $xml): XMLReader
    {
        $reader = new XMLReader;
        if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new StatementRefused('not_camt');
        }

        return $reader;
    }

    /**
     * Reads the children of one statement; the reader stands on its start.
     *
     * @return Statement
     */
    private static function statement(XMLReader $reader): array
    {
        $depth = $reader->depth;
        $id = $iban = $other = $currency = null;
        $opening = $closing = $openingOn = $closingOn = null;
        $entries = [];

        if ($reader->isEmptyElement) {
            throw new StatementRefused('not_camt');
        }
        // next() and part() leave the reader on the following sibling, so no read() follows them.
        $more = @$reader->read();
        while ($more && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                $more = @$reader->read();

                continue;
            }
            $name = $reader->localName;
            if (! in_array($name, ['Id', 'Acct', 'Bal', 'Ntry'], true)) {
                $more = @$reader->next();

                continue;
            }
            $part = self::part($reader);
            $xp = new DOMXPath($part->ownerDocument ?? new DOMDocument);
            if ($name === 'Id') {
                $id = self::value($xp, $part, '.');
            } elseif ($name === 'Acct') {
                $iban = self::value($xp, $part, '*[local-name()="Id"]/*[local-name()="IBAN"]');
                $other = self::value($xp, $part, '*[local-name()="Id"]/*[local-name()="Othr"]/*[local-name()="Id"]');
                $currency = self::value($xp, $part, '*[local-name()="Ccy"]');
            } elseif ($name === 'Bal') {
                $code = self::value($xp, $part, '*[local-name()="Tp"]/*[local-name()="CdOrPrtry"]/*[local-name()="Cd"]');
                if (in_array($code, ['OPBD', 'PRCD', 'CLBD'], true)) {
                    $minor = self::signed(self::value($xp, $part, '*[local-name()="Amt"]'), self::value($xp, $part, '*[local-name()="CdtDbtInd"]'), self::value($xp, $part, '*[local-name()="Amt"]/@Ccy') ?? $currency ?? '')
                        ?? throw new StatementRefused('balance_unreadable');
                    $day = self::day(self::value($xp, $part, '*[local-name()="Dt"]/*[local-name()="Dt"]') ?? self::value($xp, $part, '*[local-name()="Dt"]/*[local-name()="DtTm"]'));
                    if ($code === 'CLBD') {
                        [$closing, $closingOn] = [$minor, $day];
                    } elseif ($code === 'OPBD' || $opening === null) {
                        [$opening, $openingOn] = [$minor, $day];
                    }
                }
            } else {
                $entries[] = self::entry($xp, $part, count($entries) + 1, $currency);
            }
        }

        if ($id === null || $id === '' || $currency === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new StatementRefused('not_camt');
        }

        $days = array_column($entries, 'booked_on');
        $from = $openingOn ?? ($days !== [] ? min($days) : $closingOn);
        $to = $closingOn ?? ($days !== [] ? max($days) : $openingOn);
        if ($from === null || $to === null || $from > $to || (strtotime($to) - strtotime($from)) / 86400 > self::MAX_DAYS || $from > date('Y-m-d', time() + 2 * 86400)) {
            throw new StatementRefused('statement_period');
        }
        foreach ($entries as $entry) {
            if ($entry['booked_on'] < $from || $entry['booked_on'] > $to) {
                throw new StatementRefused('entry_outside', ['position' => $entry['position']]);
            }
        }

        return [
            'statement_id' => mb_substr($id, 0, 64),
            'iban' => $iban !== null && $iban !== '' ? strtoupper((string) preg_replace('/\s+/', '', $iban)) : null,
            'account_number' => $other !== null && $other !== '' ? preg_replace('/\s+/', '', $other) : null,
            'currency' => $currency,
            'from_on' => $from,
            'to_on' => $to,
            'opening_minor' => $opening,
            'closing_minor' => $closing,
            'entries' => $entries,
        ];
    }

    /** One child of a statement as a small tree of its own; the reader moves past it. */
    private static function part(XMLReader $reader): DOMNode
    {
        $document = new DOMDocument;
        $node = @$reader->expand($document);
        if (! $node instanceof DOMElement) {
            throw new StatementRefused('not_camt');
        }
        $document->appendChild($node);
        $reader->next();

        return $node;
    }

    /** @return Entry */
    private static function entry(DOMXPath $xp, DOMNode $entry, int $position, ?string $statementCurrency): array
    {
        $currency = self::value($xp, $entry, '*[local-name()="Amt"]/@Ccy') ?? $statementCurrency ?? '';
        $booked = self::day(self::value($xp, $entry, '*[local-name()="BookgDt"]/*[local-name()="Dt"]') ?? self::value($xp, $entry, '*[local-name()="BookgDt"]/*[local-name()="DtTm"]'));
        if ($booked === null) {
            throw new StatementRefused('entry_date', ['position' => $position]);
        }
        $value = self::value($xp, $entry, '*[local-name()="ValDt"]/*[local-name()="Dt"]') ?? self::value($xp, $entry, '*[local-name()="ValDt"]/*[local-name()="DtTm"]');
        $credit = self::value($xp, $entry, '*[local-name()="CdtDbtInd"]') === 'CRDT';
        // The other side: a debtor pays us, a creditor is paid by us.
        $party = $credit ? 'Dbtr' : 'Cdtr';
        $partyPath = '*[local-name()="NtryDtls"]/*[local-name()="TxDtls"]/*[local-name()="RltdPties"]';
        $remittance = [];
        foreach (self::all($xp, '*[local-name()="NtryDtls"]/*[local-name()="TxDtls"]/*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $entry) as $line) {
            $remittance[] = trim($line->textContent);
        }
        $reference = trim(implode(' ', array_filter($remittance, static fn (string $line): bool => $line !== ''))) ?: self::value($xp, $entry, '*[local-name()="AddtlNtryInf"]');
        $ref = self::value($xp, $entry, '*[local-name()="AcctSvcrRef"]');

        return [
            'position' => $position,
            // Only the reference of the bank for the entry itself: an entry reference of a statement counts from 1 in each one.
            'bank_ref' => $ref !== null && $ref !== '' ? mb_substr($ref, 0, 64) : null,
            'booked_on' => $booked,
            'value_on' => self::day($value),
            'amount_minor' => self::signed(self::value($xp, $entry, '*[local-name()="Amt"]'), $credit ? 'CRDT' : 'DBIT', $currency) ?? throw new StatementRefused('entry_amount', ['position' => $position]),
            'currency' => $currency,
            // A return may come without the flag, only with its reason.
            'reversal' => self::value($xp, $entry, '*[local-name()="RvslInd"]') === 'true' || self::value($xp, $entry, './/*[local-name()="RtrInf"]') !== null,
            'counterparty_name' => self::value($xp, $entry, "{$partyPath}/*[local-name()=\"{$party}\"]/*[local-name()=\"Nm\"]"),
            'counterparty_iban' => self::value($xp, $entry, "{$partyPath}/*[local-name()=\"{$party}Acct\"]/*[local-name()=\"Id\"]/*[local-name()=\"IBAN\"]"),
            'reference' => $reference !== null && $reference !== '' ? mb_substr($reference, 0, 280) : null,
        ];
    }

    private static function value(DOMXPath $xp, DOMNode $in, string $path): ?string
    {
        $found = $xp->query($path, $in);
        $first = $found !== false ? $found->item(0) : null;

        return $first instanceof DOMNode ? trim($first->textContent) : null;
    }

    /** @return list<DOMNode> */
    private static function all(DOMXPath $xp, string $path, DOMNode $in): array
    {
        $found = $xp->query($path, $in);
        $nodes = [];
        foreach ($found === false ? [] : $found as $node) {
            if ($node instanceof DOMNode) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /** A date or a date with a time of day: the day as written (a bank day has no time zone). */
    private static function day(?string $value): ?string
    {
        if ($value === null || preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m) !== 1 || ! checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))) {
            return null;
        }

        return $m[1];
    }

    /** Decimal text to integer minor units with the sign of the credit or debit mark; never a float. */
    private static function signed(?string $amount, ?string $mark, string $currency): ?int
    {
        if ($amount === null || preg_match('/^\d+(\.\d+)?$/', $amount) !== 1 || ! in_array($mark, ['CRDT', 'DBIT'], true)) {
            return null;
        }
        try {
            $digits = IsoCurrencyProvider::getInstance()->getCurrency($currency)->getDefaultFractionDigits();
            $minor = BigDecimal::of($amount)->withPointMovedRight($digits)->toScale(0, RoundingMode::Unnecessary)->toInt();
        } catch (MathException|UnknownCurrencyException) {
            return null;
        }

        return $mark === 'DBIT' ? -$minor : $minor;
    }
}
