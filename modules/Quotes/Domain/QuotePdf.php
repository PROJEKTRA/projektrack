<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Pdf;
use Modules\Invoices\Contracts\DocumentBasis;

final class QuotePdf
{
    public function __construct(private readonly Pdf $pdf, private readonly DocumentBasis $basis) {}

    /**
     * The quote as sent, or the preview of a draft.
     *
     * @param  array<array-key, mixed>  $content
     */
    public function render(array $content, bool $draft = false): string
    {
        $text = fn (string $key): string => is_string($content[$key] ?? null) ? $content[$key] : '';

        return $this->pdf->render('quotes::quote', ['q' => $content, 'draft' => $draft, 'logo' => $this->basis->logo()], $text('locale'), $text('number'), is_array($content['labels'] ?? null) ? $content['labels'] : [], $text('format'));
    }
}
