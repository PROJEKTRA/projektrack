<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Documents;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Gapless numbers (ADR-0004 section 10): the number is taken in the same
 * transaction that issues the document, so a failure takes it back.
 */
final class Numbers
{
    /** The format without a chosen one, for example "INV-2026-0001". */
    public const string PATTERN = '{prefix}-{year}-{number:4}';

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * The next number, for example "INV-2026-0001", in the year of the tenant's today.
     * $start is the first number of $startYear, or without one of the very first year of
     * the type (taken over from an earlier system); every other year starts at 1.
     */
    public function next(string $documentType, string $prefix, int $start = 1, ?int $startYear = null, ?string $pattern = null): string
    {
        return $this->take($documentType, $prefix, $start, $startYear, $pattern)['number'];
    }

    /** @return array{number: string, series_period: string, series_value: int} as next(), with what the number counts */
    public function take(string $documentType, string $prefix, int $start = 1, ?int $startYear = null, ?string $pattern = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A number is only taken inside the transaction that uses it.');
        }
        // All numbering of a tenant waits here, also before its first row exists.
        Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();

        $year = now($this->tenant->current()->timezone)->format('Y');
        $sequence = NumberSequence::query()->where('document_type', $documentType)->where('period_key', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $starts = $startYear === null ? ! NumberSequence::query()->where('document_type', $documentType)->exists() : (int) $year === $startYear;
            $first = $starts ? max(1, $start) : 1;
            // The first number is kept, so the nightly check also finds a missing first document (BL-031).
            $sequence = NumberSequence::query()->create(['document_type' => $documentType, 'period_key' => $year, 'next_value' => $first, 'first_value' => $first]);
        }
        $value = $sequence->next_value;
        $sequence->update(['next_value' => $value + 1]);

        return ['number' => self::render($pattern ?? self::PATTERN, $prefix, $year, $value), 'series_period' => $year, 'series_value' => $value];
    }

    /** Whether a number of this type was taken in that year, or in any year: from then on its first number is fixed. */
    public function started(string $documentType, ?int $year = null): bool
    {
        return NumberSequence::query()->where('document_type', $documentType)->when($year !== null, fn ($query) => $query->where('period_key', (string) $year))->exists();
    }

    /**
     * Why a first number cannot be set as asked, or null: "taken" (a number of that year is
     * issued), "year" (a year that is neither this nor the next one never starts a series) or
     * "issued" (without a year of its own the number would do nothing, as numbers exist).
     */
    public function startRefusal(string $documentType, mixed $start, mixed $year, bool $startChanged, bool $yearChanged, string $timezone): ?string
    {
        if (is_int($year) && is_int($start) && ($startChanged || $yearChanged) && $this->started($documentType, $year)) {
            return 'taken';
        }
        if (is_int($year) && $yearChanged && ! in_array($year, [now($timezone)->year, now($timezone)->year + 1], true)) {
            return 'year';
        }

        return $year === null && is_int($start) && $startChanged && $this->started($documentType) ? 'issued' : null;
    }

    /** "{number:3}" is the running number with at least three digits. */
    public static function render(string $pattern, string $prefix, string $year, int $value): string
    {
        $text = strtr($pattern, ['{prefix}' => $prefix, '{year}' => $year, '{yy}' => substr($year, 2)]);

        return (string) preg_replace_callback('/\{number(?::(\d))?\}/', fn (array $m): string => str_pad((string) $value, (int) ($m[1] ?? 1), '0', STR_PAD_LEFT), $text);
    }

    /** A number as part of a file name: "3/2026" is "3-2026". */
    public static function fileName(string $number): string
    {
        return str_replace('/', '-', $number);
    }
}
