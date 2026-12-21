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
 * Reads a bank statement in the format CAMT.053 (S-1727). The file is read as a stream: a document type
 * declaration is refused at once (no entities, nothing is fetched from outside) and size, depth and the
 * number of entries are bounded. Amounts are read as decimal text and become signed integer minor units.
 *
 * @phpstan-type Entry array{position: int, bank_ref: string|null, booked_on: string, value_on: string|null, amount_minor: int, currency: string, reversal: bool, counterparty_name: string|null, counterparty_iban: string|null, reference: string|null}
 * @phpstan-type Statement array{statement_id: string, iban: string|null, currency: string, from_on: string, to_on: string, opening_minor: int|null, closing_minor: int|null, entries: list<Entry>}
 */
final class Camt053
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    private const int MAX_DEPTH = 24;

    private const int MAX_ENTRIES = 20000;

    /** @return list<Statement> */
    public static function parse(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw new StatementRefused('file_size');
        }

        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader;
        $statements = [];
        $entries = 0;
        try {
            if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new StatementRefused('not_camt');
            }
            while (@$reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new StatementRefused('doctype');
                }
                if ($reader->depth > self::MAX_DEPTH) {
                    throw new StatementRefused('too_deep');
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Stmt') {
                    $document = new DOMDocument;
                    $node = @$reader->expand($document);
                    if (! $node instanceof DOMElement) {
                        throw new StatementRefused('not_camt');
                    }
                    $statement = self::statement($document->appendChild($node));
                    $entries += count($statement['entries']);
                    if ($entries > self::MAX_ENTRIES) {
                        throw new StatementRefused('too_many_entries');
                    }
                    $statements[] = $statement;
                    $reader->next();
                }
            }
            if (libxml_get_errors() !== [] || $statements === []) {
                throw new StatementRefused('not_camt');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $statements;
    }

    /** @return Statement */
    private static function statement(DOMNode $node): array
    {
        $xp = new DOMXPath($node->ownerDocument ?? new DOMDocument);
        $text = static function (string $path, ?DOMNode $in = null) use ($xp, $node): ?string {
            $found = $xp->query($path, $in ?? $node);
            $first = $found !== false ? $found->item(0) : null;

            return $first instanceof DOMNode ? trim($first->textContent) : null;
        };
        $id = $text('*[local-name()="Id"]');
        $currency = $text('*[local-name()="Acct"]/*[local-name()="Ccy"]') ?? $text('*[local-name()="Bal"]/*[local-name()="Amt"]/@Ccy');
        if ($id === null || $id === '' || $currency === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new StatementRefused('not_camt');
        }
        $iban = $text('*[local-name()="Acct"]/*[local-name()="Id"]/*[local-name()="IBAN"]');

        $opening = $closing = null;
        $openingOn = $closingOn = null;
        foreach (self::all($xp, '*[local-name()="Bal"]', $node) as $balance) {
            $code = $text('*[local-name()="Tp"]/*[local-name()="CdOrPrtry"]/*[local-name()="Cd"]', $balance);
            $minor = self::signed($text('*[local-name()="Amt"]', $balance), $text('*[local-name()="CdtDbtInd"]', $balance), $currency);
            $day = $text('*[local-name()="Dt"]/*[local-name()="Dt"]', $balance) ?? $text('*[local-name()="Dt"]/*[local-name()="DtTm"]', $balance);
            if ($code === 'OPBD') {
                [$opening, $openingOn] = [$minor, self::day($day)];
            } elseif ($code === 'CLBD') {
                [$closing, $closingOn] = [$minor, self::day($day)];
            }
        }

        $entries = [];
        $position = 0;
        foreach (self::all($xp, '*[local-name()="Ntry"]', $node) as $entry) {
            $position++;
            $entryCurrency = $text('*[local-name()="Amt"]/@Ccy', $entry) ?? $currency;
            $booked = self::day($text('*[local-name()="BookgDt"]/*[local-name()="Dt"]', $entry) ?? $text('*[local-name()="BookgDt"]/*[local-name()="DtTm"]', $entry));
            $value = $text('*[local-name()="ValDt"]/*[local-name()="Dt"]', $entry) ?? $text('*[local-name()="ValDt"]/*[local-name()="DtTm"]', $entry);
            if ($booked === null) {
                throw new StatementRefused('entry_date', ['position' => $position]);
            }
            $credit = $text('*[local-name()="CdtDbtInd"]', $entry) === 'CRDT';
            // The other side: a debtor pays us, a creditor is paid by us.
            $party = $credit ? 'Dbtr' : 'Cdtr';
            $partyPath = '*[local-name()="NtryDtls"]/*[local-name()="TxDtls"]/*[local-name()="RltdPties"]';
            $remittance = [];
            foreach (self::all($xp, '*[local-name()="NtryDtls"]/*[local-name()="TxDtls"]/*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $entry) as $line) {
                $remittance[] = trim($line->textContent);
            }
            $reference = trim(implode(' ', array_filter($remittance, static fn (string $line): bool => $line !== ''))) ?: $text('*[local-name()="AddtlNtryInf"]', $entry);
            $entries[] = [
                'position' => $position,
                // Only the reference of the bank for the entry itself: an entry reference of a statement counts from 1 in each one.
                'bank_ref' => ($ref = $text('*[local-name()="AcctSvcrRef"]', $entry)) !== null && $ref !== '' ? mb_substr($ref, 0, 64) : null,
                'booked_on' => $booked,
                'value_on' => self::day($value),
                'amount_minor' => self::signed($text('*[local-name()="Amt"]', $entry), $credit ? 'CRDT' : 'DBIT', $entryCurrency) ?? throw new StatementRefused('entry_amount', ['position' => $position]),
                'currency' => $entryCurrency,
                'reversal' => $text('*[local-name()="RvslInd"]', $entry) === 'true',
                'counterparty_name' => $text("{$partyPath}/*[local-name()=\"{$party}\"]/*[local-name()=\"Nm\"]", $entry),
                'counterparty_iban' => $text("{$partyPath}/*[local-name()=\"{$party}Acct\"]/*[local-name()=\"Id\"]/*[local-name()=\"IBAN\"]", $entry),
                'reference' => $reference !== null && $reference !== '' ? mb_substr($reference, 0, 280) : null,
            ];
        }

        $days = array_column($entries, 'booked_on');
        $from = $openingOn ?? ($days !== [] ? min($days) : $closingOn);
        $to = $closingOn ?? ($days !== [] ? max($days) : $openingOn);
        if ($from === null || $to === null || $from > $to) {
            throw new StatementRefused('statement_period');
        }

        return [
            'statement_id' => mb_substr($id, 0, 64),
            'iban' => $iban !== null && $iban !== '' ? strtoupper((string) preg_replace('/\s+/', '', $iban)) : null,
            'currency' => $currency,
            'from_on' => $from,
            'to_on' => $to,
            'opening_minor' => $opening,
            'closing_minor' => $closing,
            'entries' => $entries,
        ];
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
