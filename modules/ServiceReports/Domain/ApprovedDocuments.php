<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Documents\Pdf;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\ServiceReports\Contracts\ReportDocuments;

/**
 * @phpstan-import-type ReportDocument from ReportDocuments
 */
final class ApprovedDocuments implements ReportDocuments
{
    public function __construct(
        private readonly ReportAccess $access,
        private readonly Strings $strings,
        private readonly TenantContext $tenant,
        private readonly ReportFiles $files,
    ) {}

    public function approved(User $user, string $permission): array
    {
        // Filtered before the limit, so reports of other projects do not push the own ones out. A report on a person stays inside (S-1827).
        $reports = $this->access->visible(ServiceReport::query()->select(['id', 'tenant_id', 'number', 'version', 'project_id', 'project_ids', 'scope', 'scope_id', 'period_from', 'period_to', 'locale', 'with_amounts', 'content_hash', 'approved_at', 'outdated_at']), $user, $permission)
            ->whereNotNull('approved_at')->where('scope', '!=', 'person')->orderByDesc('approved_at')->orderByDesc('id')->limit(self::LIMIT)->get();
        $last = [];
        foreach (ServiceReport::query()->whereIn('number', $reports->pluck('number')->unique()->values()->all())->get(['id', 'tenant_id', 'number', 'version']) as $v) {
            $last[$v->number] = max($last[$v->number] ?? 0, $v->version);
        }

        return array_values($reports->map(fn (ServiceReport $r): array => self::describe($r, $last[$r->number] ?? $r->version))->all());
    }

    public function get(string $reportId, User $user, string $permission): array
    {
        $report = ServiceReport::query()->whereNotNull('approved_at')->where('scope', '!=', 'person')->find($reportId);
        // Hidden reports look like missing ones.
        abort_if($report === null || ! $this->access->sees($user, $report), 404);
        abort_unless($this->access->allows($user, $permission, $report), 403);

        return self::describe($report);
    }

    public function find(string $reportId, bool $lock = false): ?array
    {
        $query = ServiceReport::query()->whereKey($reportId)->whereNotNull('approved_at')->where('scope', '!=', 'person');
        $report = ($lock ? $query->lockForUpdate() : $query)->first();

        return $report === null ? null : self::describe($report);
    }

    public function page(string $reportId): array
    {
        $report = ServiceReport::query()->findOrFail($reportId);
        $r = $report->content();
        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $labels = is_array($r['labels'] ?? null) ? $r['labels'] : [];
        $t = fn (string $id): string => is_string($labels[$id] ?? null) ? $labels[$id] : $this->strings->get($id, [], $report->locale);
        $counted = fn (string $id, int $count): string => is_string($labels[$id] ?? null) ? ($this->strings->format($id, $labels[$id], ['count' => $count], $report->locale) ?? '') : $this->strings->get($id, ['count' => $count], $report->locale);
        // What the report does not show (S-1827): time without a rate, and projects its author may not use.
        $missing = array_filter(['unvalued' => $report->with_amounts ? $r['unvalued'] ?? 0 : 0, (is_array($r['scope'] ?? null) && ($r['scope']['kind'] ?? null) === 'person' ? 'left_out_person' : 'left_out') => $r['left_out'] ?? 0], fn (mixed $n): bool => is_int($n) && $n > 0);
        $format = $text($r['format'] ?? '') === '' ? Formats::defaultFor($report->locale) : $text($r['format'] ?? '');
        $format = new RegionalFormat($format, $this->tenant->current()->timezone, Formats::datePattern($format));
        $hours = fn (mixed $minutes): string => is_int($minutes) ? ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.sprintf('%02d', abs($minutes) % 60) : '';
        $columns = ReportLook::columns($r);
        $rows = [];
        foreach (is_array($r['lines'] ?? null) ? $r['lines'] : [] as $line) {
            if (! is_array($line)) {
                continue;
            }
            $rows[] = [
                $format->day($text($line['date'] ?? '')), ...array_map(fn (string $c): string => $text($line[$c] ?? ''), $columns),
                trim((($line['correction'] ?? false) ? $t('service_reports:document.correction') : '').' '.$text($line['description'] ?? '')), $hours($line['minutes'] ?? null),
                ...($report->with_amounts ? [
                    is_string($line['rate'] ?? null) ? Pdf::decimal($line['rate'], 2, $format->locale) : '',
                    is_int($line['amount_minor'] ?? null) ? $format->money($line['amount_minor'], $text($line['currency'] ?? '')) : '',
                ] : []),
            ];
        }
        $totals = [['label' => $t('service_reports:document.total'), 'value' => $hours($r['minutes'] ?? null)]];
        foreach ($report->with_amounts && is_array($r['amounts'] ?? null) ? $r['amounts'] : [] as $currency => $minor) {
            $totals[] = ['label' => $t('service_reports:document.amount'), 'value' => $format->money(is_int($minor) ? $minor : 0, (string) $currency)];
        }

        foreach ($missing as $what => $count) {
            $totals[] = ['label' => $counted("service_reports:document.{$what}", $count), 'value' => ''];
        }

        return [
            'title' => $t('service_reports:document.title').' '.$report->label(), 'seller' => $text($r['seller'] ?? ''), 'buyer' => $text($r['company'] ?? ''),
            'facts' => [
                ['label' => $t('service_reports:document.project'), 'value' => $text($r['project'] ?? '') ?: implode(', ', array_map(strval(...), array_keys(is_array($r['totals'] ?? null) && is_array($r['totals']['project'] ?? null) ? $r['totals']['project'] : [])))],
                ['label' => $t('service_reports:document.period'), 'value' => $format->day($report->period_from->toDateString()).' - '.$format->day($report->period_to->toDateString())],
            ],
            'columns' => array_map(fn (string $c): array => ['label' => $t("service_reports:column.{$c}"), 'number' => in_array($c, ['hours', 'rate', 'amount'], true)], ['date', ...$columns, 'description', 'hours', ...($report->with_amounts ? ['rate', 'amount'] : [])]),
            'rows' => $rows, 'totals' => $totals,
        ];
    }

    public function pdf(string $reportId): array
    {
        $report = ServiceReport::query()->whereNotNull('approved_at')->findOrFail($reportId);

        return ['name' => $report->fileName('pdf'), 'bytes' => $this->files->bytes($report, 'pdf')];
    }

    /** @return ReportDocument */
    private static function describe(ServiceReport $report, ?int $last = null): array
    {
        $isLast = $last === null ? ! ServiceReport::query()->where('number', $report->number)->where('version', '>', $report->version)->exists() : $last === $report->version;

        return [
            'id' => $report->id, 'label' => $report->label(), 'project_ids' => $report->projectIds(), 'company_id' => $report->scope === 'company' ? $report->scope_id : null, 'from' => $report->period_from->toDateString(), 'to' => $report->period_to->toDateString(),
            'locale' => $report->locale, 'with_amounts' => $report->with_amounts, 'hash' => $report->content_hash, 'current' => $report->outdated_at === null && $isLast,
        ];
    }
}
