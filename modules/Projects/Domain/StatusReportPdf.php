<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use Carbon\CarbonImmutable;

/**
 * The PDF of an approved status report (BL-060): the sealed text and the sealed
 * figures, never the live ones. No money in it.
 */
final class StatusReportPdf
{
    public function __construct(private readonly Pdf $pdf, private readonly Brand $brand) {}

    public function render(Project $project, StatusReport $report, string $locale, string $formatLocale, bool $budget = true): string
    {
        /** @var array<string, mixed> $figures */
        $figures = $report->figures ?? [];
        $asOf = is_string($figures['as_of'] ?? null) ? CarbonImmutable::parse($figures['as_of']) : null;
        // The tenant logo as it is now, embedded: the PDF library never fetches a URL.
        $image = $this->brand->logoImage();
        $logo = $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);

        return $this->pdf->render('projects::status_report', [
            'project' => $project->only(['number', 'name']),
            'r' => [...$report->only(['version', 'health', 'highlights', 'risks', 'next_steps']), 'period_from' => $report->period_from->toDateString(), 'period_to' => $report->period_to->toDateString()],
            'approved_at' => $report->approved_at,
            // Without the permission the download has no budget line (BL-124); the mail to the customer keeps it.
            'f' => $budget ? $figures : array_diff_key($figures, ['budget_minutes' => true]),
            'as_of' => $asOf,
            'logo' => $logo,
        ], $locale, "{$project->number} {$report->period_from->toDateString()}", formatLocale: $formatLocale);
    }

    /** The name of the file from the project number and the period, never from text of a person. */
    public static function fileName(Project $project, StatusReport $report): string
    {
        $number = preg_replace('/[^A-Za-z0-9._-]/', '', $project->number);

        return "status-report-{$number}-{$report->period_from->toDateString()}-{$report->period_to->toDateString()}".($report->version > 1 ? "-v{$report->version}" : '').'.pdf';
    }
}
