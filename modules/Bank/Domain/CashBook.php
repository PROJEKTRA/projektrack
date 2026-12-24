<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Documents\Numbers;
use App\Documents\NumberSequence;
use App\Models\AuditEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The cash book of the company (S-1733), one book in one currency. Entries are only added. In the order of
 * day and recording the balance is never below zero, and nothing is dated into a sealed month or before it.
 */
final class CashBook
{
    public const string NUMBER_TYPE = 'cash_entry';

    public const string PREFIX = 'CB';

    /** The largest amount of one entry, in minor units. */
    public const int MAX_MINOR = 99_999_999_999;

    private const string FIRST_DAY = '2000-01-01';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Numbers $numbers,
        private readonly AuditLog $audit,
    ) {}

    public function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /** The currency the book was started in; an empty book takes the currency of the company. */
    public function currency(): string
    {
        $started = CashEntry::query()->value('currency');

        return is_string($started) ? $started : $this->tenant->current()->base_currency;
    }

    public function balance(): int
    {
        return (int) CashEntry::query()->sum('amount_minor');
    }

    /** @return list<string> the months from the first entry or sealed month to today, the latest first */
    public function months(): array
    {
        $current = substr($this->today(), 0, 7);
        $first = CashEntry::query()->orderBy('day')->first()?->day->format('Y-m');
        $sealed = CashMonth::query()->min('period');
        $from = $current;
        foreach ([$first, $sealed] as $earlier) {
            if (is_string($earlier) && $earlier < $from) {
                $from = $earlier;
            }
        }
        $months = [];
        for ($month = CarbonImmutable::parse("{$current}-01"); $month->format('Y-m') >= $from; $month = $month->subMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    /**
     * @param  array{day: string, amount_minor: int, description: string, reference: string|null}  $data  the amount is signed
     *
     * @throws ValidationException
     */
    public function enter(array $data, User $actor): CashEntry
    {
        return DB::transaction(function () use ($data, $actor): CashEntry {
            $this->lock();
            $entry = $this->add($data, $this->currency(), $actor);
            $this->refuseOverdrawn($data['day']);
            $this->audit->record('bank.cash_entered', $entry, ['amount_minor' => $entry->amount_minor, 'currency' => $entry->currency], $actor);

            return $entry;
        }, 3);
    }

    /**
     * Takes an entry back by a reversing entry and, when given, records the right one. The first stays.
     * The reversal carries the day of the first entry, or today when that day is in a sealed month.
     *
     * @param  array{day: string, amount_minor: int, description: string, reference: string|null}|null  $new
     *
     * @throws ValidationException
     */
    public function correct(string $entryId, string $reason, ?array $new, User $actor): void
    {
        DB::transaction(function () use ($entryId, $reason, $new, $actor): void {
            $this->lock();
            $original = CashEntry::query()->findOrFail($entryId);
            if ($original->reverses_id !== null) {
                throw $this->refused('entry', 'is_reversal');
            }
            if (CashEntry::query()->where('reverses_id', $original->id)->exists()) {
                throw $this->refused('entry', 'already_reversed');
            }
            $day = $original->day->toDateString();
            $closed = $this->sealedThrough();
            if ($closed !== null && $day <= $closed) {
                $day = $this->today();
                // Dated earlier, the right entry would count beside the wrong one until today.
                if ($new !== null && $new['day'] !== $day) {
                    throw $this->refused('day', 'replacement_today');
                }
            }
            $writes = ['reversal' => ['day' => $day, 'amount_minor' => -$original->amount_minor, 'description' => $original->description, 'reference' => $original->reference]];
            if ($new !== null) {
                $writes['replacement'] = $new;
            }
            // Money that comes in is written first, so the balance does not dip between the two.
            uasort($writes, fn (array $a, array $b): int => $b['amount_minor'] <=> $a['amount_minor']);
            $written = [];
            foreach ($writes as $kind => $data) {
                $written[$kind] = $this->add($data, $original->currency, $actor, $kind === 'reversal' ? $original->id : null, $kind === 'reversal' ? $reason : null);
            }
            $this->refuseOverdrawn(min(array_column($writes, 'day')));
            $replacement = $written['replacement'] ?? null;
            $this->audit->record('bank.cash_corrected', $original, [
                'amount_minor' => $original->amount_minor,
                'reversal' => $written['reversal']->id,
                'replacement' => $replacement?->id,
                'replacement_amount_minor' => $replacement?->amount_minor,
                'currency' => $original->currency,
            ], $actor);
        }, 3);
    }

    /**
     * Seals an ended month: opening balance, entries and closing balance are kept as they are, and nothing
     * is dated into the month or before it afterwards. Months with entries are sealed in their order.
     *
     * @throws ValidationException
     */
    public function seal(string $month, User $actor): CashMonth
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) !== 1 || $month < substr(self::FIRST_DAY, 0, 7) || $month >= substr($this->today(), 0, 7)) {
            throw $this->refused('month', 'month_not_over');
        }

        return DB::transaction(function () use ($month, $actor): CashMonth {
            $this->lock();
            if (CashMonth::query()->where('period', $month)->exists()) {
                throw $this->refused('month', 'month_sealed');
            }
            $first = "{$month}-01";
            $closed = $this->sealedThrough();
            if ($closed === null || $closed < $first) {
                $open = CashEntry::query()->whereDate('day', '<', $first)->when($closed !== null, fn ($q) => $q->whereDate('day', '>', $closed))->orderBy('day')->first();
                if ($open !== null) {
                    throw $this->refused('month', 'seal_earlier', ['month' => $open->day->format('Y-m')]);
                }
            }
            $report = $this->compute($month);
            $content = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $sealed = CashMonth::query()->create([
                'period' => $month, 'currency' => $report['currency'], 'opening_minor' => $report['opening_minor'], 'closing_minor' => $report['closing_minor'],
                'entry_count' => count($report['entries']), 'content' => $content, 'content_hash' => hash('sha256', $content), 'sealed_by' => $actor->id,
            ]);
            $this->audit->record('bank.cash_sealed', $sealed, ['month' => $month, 'entries' => $sealed->entry_count, 'opening_minor' => $sealed->opening_minor, 'closing_minor' => $sealed->closing_minor, 'currency' => $sealed->currency, 'hash' => $sealed->content_hash], $actor);

            return $sealed;
        }, 3);
    }

    /**
     * The report of a month: of a sealed one what was sealed, else the entries as they stand.
     *
     * @return array{month: string, company: string, currency: string, opening_minor: int, closing_minor: int, entries: list<array{id: string, number: string, day: string, amount_minor: int, balance_minor: int, description: string, reference: string|null, reverses: string|null, reason: string|null}>, sealed: bool, hash: string|null}
     */
    public function month(string $month): array
    {
        $sealed = CashMonth::query()->where('period', $month)->first();
        if ($sealed === null) {
            return [...$this->compute($month), 'sealed' => false, 'hash' => null];
        }
        // Content that no longer fits its hash was changed past the program: it is not shown as the report.
        abort_unless(hash_equals($sealed->content_hash, hash('sha256', $sealed->content)), 409);
        /** @var array{month: string, company: string, currency: string, opening_minor: int, closing_minor: int, entries: list<array{id: string, number: string, day: string, amount_minor: int, balance_minor: int, description: string, reference: string|null, reverses: string|null, reason: string|null}>} $report */
        $report = json_decode($sealed->content, true, 512, JSON_THROW_ON_ERROR);

        return [...$report, 'sealed' => true, 'hash' => $sealed->content_hash];
    }

    /** @return array{month: string, company: string, currency: string, opening_minor: int, closing_minor: int, entries: list<array{id: string, number: string, day: string, amount_minor: int, balance_minor: int, description: string, reference: string|null, reverses: string|null, reason: string|null}>} */
    private function compute(string $month): array
    {
        $first = "{$month}-01";
        $last = CarbonImmutable::parse($first)->endOfMonth()->toDateString();
        $balance = $opening = (int) CashEntry::query()->whereDate('day', '<', $first)->sum('amount_minor');
        $rows = self::inOrder($balance, CashEntry::query()->whereDate('day', '>=', $first)->whereDate('day', '<=', $last));
        $numbers = CashEntry::query()->whereIn('id', $rows->pluck('reverses_id')->filter()->values())->pluck('number', 'id');
        $entries = [];
        foreach ($rows as $row) {
            $balance += $row->amount_minor;
            $reversed = $row->reverses_id !== null ? $numbers->get($row->reverses_id) : null;
            $entries[] = [
                'id' => $row->id, 'number' => $row->number, 'day' => $row->day->toDateString(), 'amount_minor' => $row->amount_minor, 'balance_minor' => $balance,
                'description' => $row->description, 'reference' => $row->reference, 'reverses' => is_string($reversed) ? $reversed : null, 'reason' => $row->reason,
            ];
        }

        return ['month' => $month, 'company' => $this->tenant->current()->name, 'currency' => $this->currency(), 'opening_minor' => $opening, 'closing_minor' => $balance, 'entries' => $entries];
    }

    /**
     * What was changed past the program (BL-167): a number of the series that is missing or was never
     * given, and a sealed month that is gone or no longer says what was sealed.
     *
     * @return list<array{problem: 'gap'|'beyond'|'seal', number: string}>
     */
    public function problems(): array
    {
        $problems = [];
        $taken = [];
        foreach (CashEntry::query()->toBase()->get(['series_period', 'series_value']) as $row) {
            $taken[is_string($row->series_period) ? $row->series_period : ''][is_numeric($row->series_value) ? (int) $row->series_value : 0] = true;
        }
        $series = NumberSequence::query()->where('document_type', self::NUMBER_TYPE)->orderBy('period_key')->get();
        // Numbers of a year whose series is gone were never given, as far as the book can tell.
        foreach (array_diff_key($taken, $series->keyBy('period_key')->all()) as $period => $values) {
            foreach (array_keys($values) as $value) {
                $problems[] = ['problem' => 'beyond', 'number' => "{$period} {$value}"];
            }
        }
        foreach ($series as $sequence) {
            $values = $taken[$sequence->period_key] ?? [];
            for ($value = $sequence->first_value ?? 1; $value < $sequence->next_value; $value++) {
                if (! isset($values[$value])) {
                    $problems[] = ['problem' => 'gap', 'number' => "{$sequence->period_key} {$value}"];
                }
            }
            foreach (array_keys($values) as $value) {
                if ($value >= $sequence->next_value) {
                    $problems[] = ['problem' => 'beyond', 'number' => "{$sequence->period_key} {$value}"];
                }
            }
        }

        $months = CashMonth::query()->get()->keyBy('period');
        $sealed = [];
        foreach ($months as $month) {
            if (! hash_equals($month->content_hash, hash('sha256', $month->content)) || ! $this->stillSays($month)) {
                $sealed[$month->period] = true;
            }
        }
        // What the audit says was sealed is there, with the hash it was sealed with.
        foreach (AuditEntry::query()->where('action', 'bank.cash_sealed')->orderBy('seq')->lazy(200) as $entry) {
            $data = $entry->contextData();
            $period = is_string($data['month'] ?? null) ? $data['month'] : '';
            if ($months->get($period)?->content_hash !== ($data['hash'] ?? null)) {
                $sealed[$period] = true;
            }
        }
        foreach (array_keys($sealed) as $period) {
            $problems[] = ['problem' => 'seal', 'number' => (string) $period];
        }

        return $problems;
    }

    /** Whether the entries of a sealed month are still the sealed ones. The order within a day is not part of it. */
    private function stillSays(CashMonth $month): bool
    {
        $sealed = json_decode($month->content, true);
        if (! is_array($sealed) || ! is_array($sealed['entries'] ?? null)) {
            return false;
        }
        $now = $this->compute($month->period);
        $first = "{$month->period}-01";
        if (CashEntry::query()->whereDate('day', '>=', $first)->whereDate('day', '<=', CarbonImmutable::parse($first)->endOfMonth()->toDateString())->where('currency', '!=', $month->currency)->exists()) {
            return false;
        }
        $facts = function (array $entries): array {
            $rows = [];
            foreach ($entries as $e) {
                $rows[] = is_array($e) ? [$e['id'] ?? null, $e['number'] ?? null, $e['day'] ?? null, $e['amount_minor'] ?? null, $e['description'] ?? null, $e['reference'] ?? null, $e['reverses'] ?? null, $e['reason'] ?? null] : [];
            }
            sort($rows);

            return $rows;
        };

        return $facts($sealed['entries']) === $facts($now['entries'])
            && ($sealed['opening_minor'] ?? null) === $now['opening_minor'] && ($sealed['closing_minor'] ?? null) === $now['closing_minor'];
    }

    /** All writing of one company waits here, so the balance and the sealed months stay as they were checked. */
    private function lock(): void
    {
        Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
    }

    /** The last day of the latest sealed month, or null. */
    private function sealedThrough(): ?string
    {
        $month = CashMonth::query()->max('period');

        return is_string($month) ? CarbonImmutable::parse("{$month}-01")->endOfMonth()->toDateString() : null;
    }

    /** @param array{day: string, amount_minor: int, description: string, reference: string|null} $data */
    private function add(array $data, string $currency, User $actor, ?string $reverses = null, ?string $reason = null): CashEntry
    {
        $day = $data['day'];
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1]) || $day < self::FIRST_DAY) {
            throw $this->refused('day', 'day_invalid');
        }
        if ($day > $this->today()) {
            throw $this->refused('day', 'day_future');
        }
        $closed = $this->sealedThrough();
        if ($closed !== null && $day <= $closed) {
            throw $this->refused('day', 'day_sealed');
        }
        $amount = $data['amount_minor'];
        if ($amount === 0 || $amount > self::MAX_MINOR || $amount < -self::MAX_MINOR) {
            throw $this->refused('amount', 'amount');
        }
        $taken = $this->numbers->take(self::NUMBER_TYPE, self::PREFIX);

        return CashEntry::query()->create([
            'number' => $taken['number'], 'series_period' => $taken['series_period'], 'series_value' => $taken['series_value'],
            'day' => $day, 'amount_minor' => $amount, 'currency' => $currency, 'description' => $data['description'], 'reference' => $data['reference'],
            'reverses_id' => $reverses, 'reason' => $reason, 'created_by' => $actor->id,
        ]);
    }

    /**
     * By day, on one day as recorded. Only where that would show a shortage, the reversals that bring
     * money back into the box count first: a corrected payment does not look like one.
     *
     * @param  Builder<CashEntry>  $entries
     * @return Collection<int, CashEntry>
     */
    private static function inOrder(int $balance, Builder $entries): Collection
    {
        $days = $entries->orderBy('day')->orderBy('series_period')->orderBy('series_value')->get()->groupBy(fn (CashEntry $e): string => $e->day->toDateString());
        $ordered = [];
        foreach ($days as $day) {
            $running = $balance;
            $short = false;
            foreach ($day as $entry) {
                $running += $entry->amount_minor;
                $short = $short || $running < 0;
            }
            $balance = $running;
            array_push($ordered, ...($short ? $day->sortBy(fn (CashEntry $e): int => $e->reverses_id !== null && $e->amount_minor > 0 ? 0 : 1) : $day)->values()->all());
        }

        return new Collection($ordered);
    }

    /** Refuses, and so takes back everything just written, when a balance from this day on is below zero. */
    private function refuseOverdrawn(string $from): void
    {
        $balance = (int) CashEntry::query()->whereDate('day', '<', $from)->sum('amount_minor');
        foreach (self::inOrder($balance, CashEntry::query()->whereDate('day', '>=', $from)) as $row) {
            $balance += $row->amount_minor;
            if ($balance < 0) {
                throw $this->refused('amount', 'below_zero', ['day' => $row->day->toDateString()]);
            }
        }
    }

    /** @param array<string, string> $values */
    private function refused(string $field, string $reason, array $values = []): ValidationException
    {
        return ValidationException::withMessages([$field => __("bank:cash.refused.{$reason}", $values)]);
    }
}
