<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Audit;

use App\I18n\Strings;
use App\Models\AuditEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reading the audit log of the current tenant (BL-004): newest first,
 * filtered by period (days in the time zone of the reader), actor and
 * action, as a page or as a CSV or XLSX file. Entries are only read here;
 * AuditLog stays their only writer.
 *
 * @phpstan-type Row array{seq: int, occurred_at: string, actor: array{type: string, id: string|null, name: string|null}, action: string, subject: array{type: string, id: string|null}|null}
 */
final class AuditBrowser
{
    public const int PER_PAGE = 50;

    /** The most entries one export holds; narrow the filter for more. */
    public const int EXPORT_LIMIT = 50_000;

    /** XLSX is built in memory, so it holds fewer (SEC-33). */
    public const int XLSX_LIMIT = 10_000;

    /** Seconds between two manual chain checks of a tenant (SEC-33). */
    public const int VERIFY_COOLDOWN = 60;

    public const string RUNNING = 'running';

    public const string COOLDOWN = 'cooldown';

    /** The columns an export reads; never the context or the address. */
    private const array EXPORT_SELECT = ['seq', 'occurred_at', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id'];

    public const array FORMATS = ['csv', 'xlsx'];

    private const array COLUMNS = ['time', 'actor', 'action', 'object', 'object_id'];

    public function __construct(
        private readonly Strings $strings,
        private readonly AuditLog $audit,
        private readonly ChainVerifier $verifier,
    ) {}

    /**
     * The export as a download, for the screen and the API alike. The export
     * itself is audited, with its filters and the number of entries.
     */
    public function download(Request $request, User $actor, string $timezone): SymfonyResponse
    {
        $request->validate(['format' => ['required', 'in:'.implode(',', self::FORMATS)]]);
        $format = $request->string('format')->toString();
        $filters = $this->filters($request);
        $limit = $format === 'xlsx' ? self::XLSX_LIMIT : self::EXPORT_LIMIT;

        // Tenant scope applied now: a streamed file is written after the request
        // has left the controller. Entries newer than this moment, the record of
        // this export among them, stay out.
        $base = $this->query($filters, $timezone)->toBase();
        $upTo = (clone $base)->max('seq');
        $base->where('seq', '<=', is_numeric($upTo) ? (int) $upTo : 0);
        $count = min((clone $base)->count(), $limit);
        $names = $this->names((clone $base)->reorder()->distinct()->pluck('actor_id')->all());
        $rows = (clone $base)->select(self::EXPORT_SELECT)->limit($limit);
        $this->audit->record('audit.exported', null, ['format' => $format, 'count' => $count, ...$filters], $actor);

        $head = array_map(fn (string $column): string => $this->strings->get("core:audit.column.{$column}"), self::COLUMNS);
        $headers = [
            'Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="audit-'.now()->format('Ymd-His').'.'.$format.'"',
            'Cache-Control' => 'private, no-store',
        ];

        if ($format === 'xlsx') {
            return response($this->xlsx($head, iterator_to_array($this->lines($rows, $names, $timezone), false)), 200, $headers);
        }

        // Streamed row by row from a cursor, never the whole list in memory (SEC-33).
        return new StreamedResponse(function () use ($head, $rows, $names, $timezone): void {
            echo "\xEF\xBB\xBF".self::csvLine($head);
            foreach ($this->lines($rows, $names, $timezone) as $line) {
                echo self::csvLine($line);
            }
        }, 200, $headers);
    }

    /**
     * A manual chain check, audited as audit.verified with its result (SEC-34).
     * The scheduled check is not audited here; it reports to the operator.
     */
    public function verify(string $tenantId, User $actor): VerificationResult|string
    {
        // One check per tenant at a time, at most one a minute (SEC-33).
        $lock = Cache::lock('audit-verify:'.$tenantId, 600);
        if (! $lock->get()) {
            return self::RUNNING;
        }
        try {
            if (! Cache::add('audit-verify-cooldown:'.$tenantId, true, self::VERIFY_COOLDOWN)) {
                return self::COOLDOWN;
            }
            $result = $this->verifier->verify($tenantId);
            $this->audit->record('audit.verified', null, ['intact' => $result->intact, 'checked' => $result->checked, 'broken_at_seq' => $result->brokenAtSeq], $actor);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{from: string|null, to: string|null, actor: string|null, action: string|null}
     */
    public function filters(Request $request): array
    {
        /** @var array{from?: string|null, to?: string|null, actor?: string|null, action?: string|null} $data */
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'actor' => ['nullable', 'string', 'regex:/^(system|guest|[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26})$/'],
            'action' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9_.]+$/'],
        ]);

        return [
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'actor' => isset($data['actor']) ? strtolower($data['actor']) : null,
            'action' => $data['action'] ?? null,
        ];
    }

    /**
     * @param  array{from: string|null, to: string|null, actor: string|null, action: string|null}  $filters
     * @return LengthAwarePaginator<int, Row>
     */
    public function page(array $filters, string $timezone): LengthAwarePaginator
    {
        $page = $this->query($filters, $timezone)->paginate(self::PER_PAGE)->withQueryString();
        $names = $this->names($page->getCollection()->pluck('actor_id')->all());

        return $page->through(fn (AuditEntry $entry): array => $this->row($entry, $names));
    }

    /**
     * Actions and actors that occur in the tenant's log, for the filters.
     *
     * @return array{actions: list<string>, actors: list<array{id: string, name: string}>}
     */
    public function choices(): array
    {
        $actions = array_values(array_filter(AuditEntry::query()->distinct()->orderBy('action')->pluck('action')->all(), is_string(...)));
        $ids = array_values(array_filter(AuditEntry::query()->whereNotNull('actor_id')->distinct()->pluck('actor_id')->all(), is_string(...)));
        $actors = [];
        foreach ($this->names($ids) as $id => $name) {
            $actors[] = ['id' => $id, 'name' => $name];
        }
        usort($actors, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return ['actions' => $actions, 'actors' => $actors];
    }

    /**
     * The result of the last check of the tenant's chain, null before the first.
     *
     * @return array{intact: bool, checked: int, broken_at_seq: int|null, verified_at: string}|null
     */
    public function integrity(string $tenantId): ?array
    {
        $head = DB::table('audit_chain_heads')->where('tenant_id', $tenantId)->first(['verified_at', 'verified_seq', 'broken_at_seq']);
        if ($head === null || ! is_string($head->verified_at ?? null)) {
            return null;
        }
        $broken = is_numeric($head->broken_at_seq ?? null) ? (int) $head->broken_at_seq : null;

        return [
            'intact' => $broken === null,
            'checked' => is_numeric($head->verified_seq ?? null) ? (int) $head->verified_seq : 0,
            'broken_at_seq' => $broken,
            'verified_at' => CarbonImmutable::parse($head->verified_at, 'UTC')->toIso8601ZuluString(),
        ];
    }

    /**
     * The export lines, newest first, times in the reader's time zone, one
     * entry at a time from a cursor.
     *
     * @param  array<string, string>  $names
     * @return \Generator<int, list<string>>
     */
    private function lines(QueryBuilder $rows, array $names, string $timezone): \Generator
    {
        foreach ($rows->cursor() as $entry) {
            $actorId = is_string($entry->actor_id ?? null) ? $entry->actor_id : null;
            yield [
                CarbonImmutable::parse(is_string($entry->occurred_at ?? null) ? $entry->occurred_at : 'now', 'UTC')->setTimezone($timezone)->toIso8601String(),
                ($actorId !== null ? ($names[$actorId] ?? null) : null) ?? (is_string($entry->actor_type ?? null) ? $entry->actor_type : ''),
                is_string($entry->action ?? null) ? $entry->action : '',
                is_string($entry->subject_type ?? null) ? $entry->subject_type : '',
                is_scalar($entry->subject_id ?? null) ? (string) $entry->subject_id : '',
            ];
        }
    }

    /**
     * @param  array{from: string|null, to: string|null, actor: string|null, action: string|null}  $filters
     * @return Builder<AuditEntry>
     */
    private function query(array $filters, string $timezone): Builder
    {
        $query = AuditEntry::query()->orderByDesc('seq');

        if ($filters['from'] !== null) {
            $query->where('occurred_at', '>=', self::utc($filters['from'], $timezone));
        }
        if ($filters['to'] !== null) {
            $query->where('occurred_at', '<', self::utc($filters['to'], $timezone, 1));
        }
        if ($filters['actor'] === 'system' || $filters['actor'] === 'guest') {
            $query->where('actor_type', $filters['actor'])->whereNull('actor_id');
        } elseif ($filters['actor'] !== null) {
            $query->where('actor_id', $filters['actor']);
        }
        if ($filters['action'] !== null) {
            $query->where('action', $filters['action']);
        }

        return $query;
    }

    /** Start of a day in the time zone, as stored (UTC). */
    private static function utc(string $day, string $timezone, int $plusDays = 0): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, $timezone)?->addDays($plusDays)->utc()->format('Y-m-d H:i:s.u') ?? '';
    }

    /**
     * @param  array<string, string>  $names
     * @return Row
     */
    private function row(AuditEntry $entry, array $names): array
    {
        return [
            'seq' => $entry->seq,
            'occurred_at' => CarbonImmutable::parse($entry->occurred_at, 'UTC')->toIso8601ZuluString(),
            'actor' => ['type' => $entry->actor_type, 'id' => $entry->actor_id, 'name' => $entry->actor_id !== null ? ($names[$entry->actor_id] ?? null) : null],
            'action' => $entry->action,
            'subject' => $entry->subject_type !== null ? ['type' => $entry->subject_type, 'id' => $entry->subject_id] : null,
        ];
    }

    /**
     * Names of the actors of this tenant; an actor not found stays without one.
     *
     * @param  array<mixed>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, is_string(...))));
        $names = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (User::query()->whereIn('id', $chunk)->get(['id', 'name']) as $user) {
                $names[$user->id] = $user->name;
            }
        }

        return $names;
    }

    /** @param  list<string>  $row */
    private static function csvLine(array $row): string
    {
        return implode(';', array_map(fn (string $value): string => '"'.str_replace('"', '""', self::cell($value)).'"', $row))."\r\n";
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     */
    private function xlsx(array $head, array $rows): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        foreach ([$head, ...$rows] as $r => $row) {
            foreach ($row as $c => $value) {
                // Always text: nothing in the log is run as a formula.
                $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }
        foreach (['A' => 28, 'B' => 28, 'C' => 32, 'D' => 20, 'E' => 30] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A2');

        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = (string) tempnam($folder, 'audit');
        try {
            (new Xlsx($book))->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
            $book->disconnectWorksheets();
        }
    }

    /** Text that a spreadsheet would run as a formula stays text. */
    private static function cell(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
