<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\TableFile;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes the quantities, costs, prices and discounts of a changed costing sheet back into the quote (S-1849).
 * A sum of the file is never read: the program works them all out again. What the sheet said when it was
 * written is kept in it, so a change in the file is told from one made in the quote meanwhile.
 *
 * @phpstan-type Values array{quantity?: string, unit_cost?: string|null, unit_price?: string, discount_ppm: int}
 * @phpstan-type Change array{key: string, position: int|null, description: string, both: bool, taken: bool|null, fields: array<string, array{from: string|null, to: string|null}>}
 * @phpstan-type Result array{seen: string, version: int, changes: list<Change>, extra: list<string>, missing: list<string>, unreadable: list<array{row: int, description: string, fields: list<string>}>, net_minor: array{from: int, to: int}, cost_minor: array{from: int, to: int}, cost_missing: bool}
 */
final class CostingReader
{
    /** A quote has at most 200 lines; notes of a person below them are left alone, up to here. */
    private const int MAX_ROWS = 1000;

    /** The cells of the sheet that a person fills in: field => column, counted from 0. */
    private const array CELLS = ['quantity' => 4, 'unit_cost' => 6, 'unit_price' => 7, 'discount_ppm' => 8];

    public function __construct(private readonly Quotes $quotes, private readonly AuditLog $audit) {}

    /**
     * What the file would change. Nothing is saved.
     *
     * @param  array<string, string>  $take  key of a line changed in both => "file" or "quote"
     * @return Result
     */
    public function check(Quote $quote, string $content, array $take, User $actor): array
    {
        // Saved as "take over" would, read, and always taken back: the totals shown are those that come.
        $cells = self::cells($content);

        return $this->audit->rehearse(fn (): array => $this->take($quote, $content, $cells, $take, $actor, null));
    }

    /**
     * @param  array<string, string>  $take
     * @param  string  $seen  "seen" of the check, of the quote and of the file: what the person was shown is what is changed
     * @return Result
     */
    public function run(Quote $quote, string $content, array $take, User $actor, string $seen): array
    {
        // Before the lock: a file that takes its time holds nobody up.
        $cells = self::cells($content);

        return DB::transaction(function () use ($quote, $content, $cells, $take, $actor, $seen): array {
            // First of all: what was read before the lock would be read again the same after it, also when the quote was sent meanwhile.
            $quote = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $result = $this->take($quote, $content, $cells, $take, $actor, $seen);
            $lines = count(array_filter($result['changes'], fn (array $c): bool => $c['taken'] === true));
            $this->audit->record('quotes.costing_read', $quote, ['number' => $quote->number, 'version' => $result['version'], 'lines' => $lines], $actor);

            return $result;
        }, 3);
    }

    /** @return array<int, list<string>> */
    private static function cells(string $content): array
    {
        // A CSV file has lost what a number is in one country and a text in another.
        return str_starts_with($content, "PK\x03\x04") ? TableFile::cells($content) : throw ValidationException::withMessages(['file' => __('quotes:costing_read.not_ours')]);
    }

    /**
     * @param  array<int, list<string>>  $cells  of the file
     * @param  array<string, string>  $take
     * @param  string|null  $seen  null for a check
     * @return Result
     */
    private function take(Quote $quote, string $content, array $cells, array $take, User $actor, ?string $seen): array
    {
        $before = $quote->latest();
        $file = self::open($quote, $before, $cells);
        $lines = $before->lines()->get();
        $known = $lines->keyBy(fn (QuoteLine $l): string => $l->key());
        $result = ['extra' => $file['extra'], 'unreadable' => $file['unreadable'], 'changes' => []];
        $data = [];
        foreach ($file['rows'] as $key => $row) {
            $line = $known->get($key);
            if ($line === null && $key !== CostingSheet::TOTAL) {
                $result['extra'][] = $row['description'];

                continue;
            }
            /** @var Values $now */
            $now = $line === null ? ['discount_ppm' => $before->discount_ppm] : $line->only(array_keys(self::CELLS));
            $changed = array_filter($row['file'], fn (mixed $value, string $field): bool => $value !== ($row['base'][$field] ?? null) && $value !== ($now[$field] ?? null), ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                continue;
            }
            $both = $row['base'] !== $now;
            $taken = $both ? (isset($take[$key]) ? $take[$key] === 'file' : null) : true;
            if ($taken === true) {
                $data[$key] = $changed;
            }
            $result['changes'][$key] = ['key' => $key, 'position' => $line?->position, 'description' => $line === null ? '' : $line->description, 'both' => $both, 'taken' => $taken, 'fields' => self::fields($now, $changed)];
        }
        if ($seen !== null) {
            $this->ensureDecided($result['changes']);
        }
        $quoteSeen = $this->quotes->seen($quote, $before);
        $result['seen'] = hash('sha256', $quoteSeen.hash('sha256', $content));
        if ($seen !== null && ! hash_equals($result['seen'], $seen)) {
            throw ValidationException::withMessages(['quote' => __('quotes:costing_read.changed')]);
        }
        $after = $data === [] ? $before : $this->quotes->save($quote, [
            'title' => $quote->title, 'valid_until' => $before->valid_until->toDateString(), 'intro' => $before->intro, 'closing' => $before->closing,
            'discount_ppm' => $data[CostingSheet::TOTAL]['discount_ppm'] ?? $before->discount_ppm,
            'lines' => array_values($lines->map(fn (QuoteLine $l): array => [...self::line($l), ...($data[$l->key()] ?? [])])->all()),
        ], $actor, true, $quoteSeen);
        $saved = $after->lines()->get();
        foreach ($lines as $i => $line) {
            // A role that got a cost since gives it to a line without one, as every save does.
            if ($saved[$i]->unit_cost !== $line->unit_cost && ! isset($data[$line->key()]['unit_cost'])) {
                $change = $result['changes'][$line->key()] ?? ['key' => $line->key(), 'position' => $line->position, 'description' => $line->description, 'both' => false, 'taken' => true, 'fields' => []];
                $change['fields']['unit_cost'] = ['from' => $line->unit_cost, 'to' => $saved[$i]->unit_cost];
                $result['changes'][$line->key()] = $change;
            }
        }
        [$from, $to] = [self::sums($before, $lines), self::sums($after, $saved)];

        return [
            ...$result, 'version' => $after->version, 'changes' => array_values($result['changes']),
            'missing' => array_values($lines->reject(fn (QuoteLine $l): bool => in_array($l->key(), $file['keys'], true))->map(fn (QuoteLine $l): string => $l->position.'. '.$l->description)->all()),
            'net_minor' => ['from' => $from['net'], 'to' => $to['net']], 'cost_minor' => ['from' => $from['cost'], 'to' => $to['cost']], 'cost_missing' => $to['cost_missing'],
        ];
    }

    /** @param array<string, Change> $changes */
    private function ensureDecided(array $changes): void
    {
        $open = array_filter($changes, fn (array $c): bool => $c['taken'] === null);
        if ($open !== []) {
            throw ValidationException::withMessages(['take' => __('quotes:costing_read.decide', ['lines' => implode(', ', array_map(fn (array $c): string => $c['position'] === null ? __('quotes:costing.total_discount') : (string) $c['position'], $open))])]);
        }
        if (array_filter($changes, fn (array $c): bool => $c['taken'] === true) === []) {
            throw ValidationException::withMessages(['file' => __('quotes:costing_read.nothing')]);
        }
    }

    /**
     * @param  array<int, list<string>>  $cells  of the file
     *                                           The rows of the sheet by the key of their line.
     * @return array{rows: array<string, array{description: string, base: Values, file: Values}>, keys: list<string>, extra: list<string>, unreadable: list<array{row: int, description: string, fields: list<string>}>}
     */
    private static function open(Quote $quote, QuoteVersion $version, array $cells): array
    {
        $refuse = fn (string $why, int $number = 0) => throw ValidationException::withMessages(['file' => __("quotes:costing_read.{$why}", ['file' => $number, 'quote' => $version->version])]);
        if (preg_match('/^projektrack:([0-9a-z]{26}):(\d{1,6})\z/', $cells[1][CostingSheet::MARK] ?? '', $of) !== 1) {
            $refuse('not_ours');
        }
        if ($of[1] !== $quote->id) {
            $refuse('other_quote');
        }
        if ((int) $of[2] !== $version->version) {
            $refuse('other_version', (int) $of[2]);
        }
        unset($cells[1]);
        if (count($cells) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => __('core:table.too_many', ['max' => self::MAX_ROWS])]);
        }
        $result = ['rows' => [], 'keys' => [], 'extra' => [], 'unreadable' => []];
        foreach ($cells as $number => $row) {
            $mark = $row[CostingSheet::MARK] ?? '';
            $named = mb_substr($row[1] ?? '', 0, 200);
            if ($mark === CostingSheet::OWN || ($mark === '' && implode('', array_slice($row, 0, CostingSheet::MARK)) === '')) {
                continue;
            }
            [$key, $base] = self::marked($mark);
            // A row copied inside the sheet has the key of the first.
            if ($key === null || in_array($key, $result['keys'], true)) {
                $result['extra'][] = $named !== '' ? $named : (string) __('quotes:costing_read.row', ['row' => $number]);

                continue;
            }
            $result['keys'][] = $key;
            [$file, $wrong] = [$base, []];
            foreach (self::CELLS as $field => $column) {
                if (! array_key_exists($field, $base)) {
                    continue;
                }
                $cell = trim($row[$column] ?? '');
                if ($cell === '' && $field === 'unit_cost') {
                    // Nothing written about the cost says nothing: the one of the quote stays.
                    continue;
                }
                $value = self::number($cell, $field);
                if ($value === null) {
                    $wrong[] = $field;
                } else {
                    $file[$field] = $value;
                }
            }
            if ($wrong !== []) {
                $result['unreadable'][] = ['row' => $number, 'description' => $named, 'fields' => $wrong];

                continue;
            }
            /** @var Values $file */
            $result['rows'][$key] = ['description' => $named, 'base' => $base, 'file' => $file];
        }

        return $result;
    }

    /** @return array{string|null, Values} the key of the line and what the sheet said when it was written */
    private static function marked(string $mark): array
    {
        $parts = explode('|', $mark);
        if ($parts[0] === CostingSheet::TOTAL && count($parts) === 2 && ctype_digit($parts[1])) {
            return [CostingSheet::TOTAL, ['discount_ppm' => (int) $parts[1]]];
        }
        $number = '/^\d{1,10}\.\d{4}\z/';
        if (count($parts) !== 5 || preg_match('/^[0-9a-z]{26}\z/', $parts[0]) !== 1 || preg_match($number, $parts[1]) !== 1 || ($parts[2] !== '' && preg_match($number, $parts[2]) !== 1) || preg_match($number, $parts[3]) !== 1 || preg_match('/^\d{1,7}\z/', $parts[4]) !== 1) {
            return [null, ['discount_ppm' => 0]];
        }

        return [$parts[0], ['quantity' => $parts[1], 'unit_cost' => $parts[2] === '' ? null : $parts[2], 'unit_price' => $parts[3], 'discount_ppm' => (int) $parts[4]]];
    }

    /** What the form would take: four decimals at most, a discount in hundredths of a percent; null for anything else. */
    private static function number(string $cell, string $field): string|int|null
    {
        try {
            // A power of a thousand million would take the memory of the server before anybody could refuse it.
            $value = preg_match('/^\d{1,12}(\.\d{1,30})?([eE][+-]?\d{1,2})?\z/', $cell) !== 1 ? null : BigDecimal::of($cell)->toScale(4, RoundingMode::HalfUp);
        } catch (MathException) {
            $value = null;
        }
        if ($value === null || $value->isNegative() || $value->isGreaterThanOrEqualTo($field === 'discount_ppm' ? '1.0001' : '10000000000')) {
            return null;
        }

        return $field === 'discount_ppm' ? $value->multipliedBy(1_000_000)->toInt() : (string) $value;
    }

    /**
     * @param  Values  $now
     * @param  array<string, mixed>  $changed
     * @return array<string, array{from: string|null, to: string|null}>
     */
    private static function fields(array $now, array $changed): array
    {
        $fields = [];
        foreach ($changed as $field => $value) {
            $text = fn (mixed $v): ?string => is_int($v) ? (string) BigDecimal::ofUnscaledValue($v, 4)->strippedOfTrailingZeros() : (is_string($v) ? $v : null);
            $fields[$field === 'discount_ppm' ? 'discount' : $field] = ['from' => $text($now[$field] ?? null), 'to' => $text($value)];
        }

        return $fields;
    }

    /** @return array{id: string, kind: string, job_role_id: string|null, catalog_item_id: string|null, description: string, quantity: string, unit: string, unit_price: string, unit_cost: string|null, discount_ppm: int, rate_class: string, choice: string} */
    private static function line(QuoteLine $l): array
    {
        return [
            'id' => $l->id, 'kind' => $l->kind, 'job_role_id' => $l->job_role_id, 'catalog_item_id' => $l->catalog_item_id, 'description' => $l->description, 'quantity' => $l->quantity,
            'unit' => $l->unit, 'unit_price' => $l->unit_price, 'unit_cost' => $l->unit_cost, 'discount_ppm' => $l->discount_ppm, 'rate_class' => $l->rate_class, 'choice' => $l->choice,
        ];
    }

    /**
     * @param  Collection<int, QuoteLine>  $lines
     * @return array{net: int, cost: int, cost_missing: bool, ...}
     */
    private static function sums(QuoteVersion $version, Collection $lines): array
    {
        return Quotes::sums(Quotes::counting($lines), $version->discount_ppm);
    }
}
