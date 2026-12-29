<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\I18n\Strings;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * The own DOCX templates of the company (S-1850): which one a report takes, and what one has to hold.
 */
final readonly class ReportTemplates
{
    /** Placeholder => whether a template has to have it: without it the file would say less than the PDF. */
    public const array PLACEHOLDERS = [
        'number' => true, 'title' => false, 'seller' => false, 'customer' => true, 'project' => true, 'period' => true,
        'hours' => false, 'amount' => false, 'rows' => true, 'sums' => true, 'signature' => false,
    ];

    /** Paragraphs and tables of the program: they stand on a line of their own. */
    private const array BLOCKS = ['rows', 'sums', 'signature'];

    public function __construct(
        private FileStore $files,
        private AuditLog $audit,
        private Strings $strings,
        private ProjectDirectory $projects,
        private TenantContext $tenant,
        private Pdf $pdf,
    ) {}

    /** The customer a report is for; null for one on a person. */
    public function customerOf(ServiceReport $report): ?string
    {
        $content = $report->content();

        return match (true) {
            self::inside($content) => null,
            is_string($content['company_id'] ?? null) => $content['company_id'],
            $report->scope === 'company' => $report->scope_id,
            $report->project_id === null => null,
            default => $this->projects->projects([$report->project_id])[$report->project_id]['company_id'] ?? null,
        };
    }

    /**
     * The nearest template: of the customer in this language, of the customer, of the language, of the company. A report
     * on a person is for the inside and never takes one.
     */
    public function for(ServiceReport $report): ?DocxTemplate
    {
        $all = ReportTemplate::query()->with('file')->get()->keyBy('place');
        if ($all->isEmpty()) {
            return null;
        }
        if (self::inside($report->content())) {
            return null;
        }
        $company = $this->customerOf($report);
        foreach ([...($company === null ? [] : [self::place($company, $report->locale), self::place($company, null)]), self::place(null, $report->locale), self::place(null, null)] as $place) {
            $template = $all->get($place);
            if ($template !== null) {
                return $this->open($template->file);
            }
        }

        return null;
    }

    public function save(UploadedFile $upload, ?string $companyId, ?string $locale, User $actor): ReportTemplate
    {
        self::check((string) $upload->getContent());

        return DB::transaction(function () use ($upload, $companyId, $locale, $actor): ReportTemplate {
            // One at a time: two at once for the same place would both find it free.
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $place = self::place($companyId, $locale);
            $old = ReportTemplate::query()->with('file')->where('place', $place)->first();
            $file = $this->files->store($upload, 'report_templates', $actor);
            if ($old !== null) {
                $this->drop($old, $actor);
            }
            $template = ReportTemplate::query()->create(['company_id' => $companyId, 'locale' => $locale, 'place' => $place, 'file_id' => $file->id, 'created_by' => $actor->id]);
            $this->audit->record('service_reports.template_saved', $template, ['company_id' => $companyId, 'locale' => $locale, 'sha256' => $file->sha256, 'replaces' => $old?->file->sha256], $actor);

            return $template;
        });
    }

    public function remove(ReportTemplate $template, User $actor): void
    {
        DB::transaction(function () use ($template, $actor): void {
            $this->audit->record('service_reports.template_removed', $template, ['company_id' => $template->company_id, 'locale' => $template->locale, 'sha256' => $template->file->sha256], $actor);
            $this->drop($template, $actor);
        });
    }

    /** The template of a file; an infected, lost or changed one stops the document instead of quietly giving another. */
    public function open(StoredFile $file): DocxTemplate
    {
        $bytes = $file->isInfected() ? null : Storage::disk($file->disk)->get($file->storage_key);
        if ($bytes === null || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw ValidationException::withMessages(['report' => __('service_reports:template.unusable')]);
        }

        return DocxTemplate::open($bytes, 'report');
    }

    /** A report with invented data, to look at a template. Nothing of it is kept. */
    public function sample(string $locale): ServiceReport
    {
        $say = fn (string $key): string => $this->strings->get("service_reports:template.sample_{$key}", [], $locale);
        $currency = $this->tenant->current()->base_currency;
        [$from, $to] = [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()];
        $line = fn (int $day, string $package, int $minutes, string $text): array => [
            'date' => $from->copy()->addDays($day)->toDateString(), 'user' => $say('person'), 'package' => $say($package), 'role' => '', 'category' => '', 'minutes' => $minutes, 'description' => $say($text), 'correction' => false,
            'rate' => '100.00', 'currency' => $currency, 'amount_minor' => Amount::time($minutes, '100.00', $currency),
        ];
        $lines = [$line(2, 'package', 90, 'text'), $line(3, 'package', 60, 'text_2'), $line(9, 'package_2', 150, 'text_3')];
        $snapshot = json_encode([
            'number' => 'SR-0000-0000', 'seller' => $say('seller'), 'company' => $say('customer'), 'project' => $say('project'), 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'lines' => $lines, 'totals' => ['package' => [$say('package') => 150, $say('package_2') => 150], 'user' => [$say('person') => 300]], 'minutes' => 300,
            'amounts' => [$currency => array_sum(array_column($lines, 'amount_minor'))], 'unvalued' => 0, 'format' => $this->pdf->format($locale)->locale,
            'scope' => ['kind' => 'project', 'name' => ''], 'contracts' => [['number' => 'C-0000']],
        ], JSON_THROW_ON_ERROR);

        return new ServiceReport(['number' => 'SR-0000-0000', 'version' => 1, 'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(), 'locale' => $locale, 'with_amounts' => true, 'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'scope' => 'project']);
    }

    /** @param array<mixed> $content of a report */
    public static function inside(array $content): bool
    {
        return is_array($content['scope'] ?? null) && ($content['scope']['kind'] ?? null) === 'person';
    }

    private static function place(?string $companyId, ?string $locale): string
    {
        return ($companyId ?? '-').':'.($locale ?? '-');
    }

    /** @throws ValidationException naming what is wrong with the file */
    private static function check(string $bytes): void
    {
        $template = DocxTemplate::open($bytes);
        // Named only here: of a template from before it is left out when it is filled, so no report has to wait for a new file (S-1947).
        foreach ($template->unseen as [$why, $what]) {
            throw ValidationException::withMessages(['file' => __("service_reports:template.refused_{$why}", ['what' => $what])]);
        }
        $found = $template->placeholders();
        if (array_sum(array_column($found, 'times')) > DocxTemplate::MAX_PLACEHOLDERS) {
            throw ValidationException::withMessages(['file' => __('service_reports:template.many', ['count' => DocxTemplate::MAX_PLACEHOLDERS])]);
        }
        $wrong = array_filter([
            'unknown' => array_diff(array_map(strval(...), array_keys($found)), array_keys(self::PLACEHOLDERS)),
            // In the header alone it could be on no page, or only on the first.
            'missing' => array_keys(array_diff_key(array_filter(self::PLACEHOLDERS), array_filter(array_map(fn (array $of): bool => $of['shown'], $found)))),
            'not_alone' => array_filter(self::BLOCKS, fn (string $block): bool => ($found[$block]['alone'] ?? true) === false),
            'twice' => array_filter(self::BLOCKS, fn (string $block): bool => ($found[$block]['times'] ?? 0) > 1),
        ]);
        foreach ($wrong as $why => $names) {
            // A text of any length can stand between the braces.
            $named = array_map(fn (string $name): string => '${'.mb_strimwidth($name, 0, 40, '…').'}', array_slice($names, 0, 20));
            throw ValidationException::withMessages(['file' => __("service_reports:template.{$why}", ['names' => implode(', ', $named)])]);
        }
    }

    /** Whether the file nowhere asks for the name of the company: it may stand in the letterhead as plain text. */
    public static function unnamed(DocxTemplate $template): bool
    {
        return array_intersect_key($template->placeholders(), ['seller' => 1, 'signature' => 1]) === [];
    }

    private function drop(ReportTemplate $template, User $actor): void
    {
        $template->delete();
        $this->files->delete($template->file, $actor);
    }
}
