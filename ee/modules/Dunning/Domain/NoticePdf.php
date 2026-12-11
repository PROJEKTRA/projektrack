<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Documents\Pdf;
use Modules\Invoices\Contracts\DocumentBasis;

final class NoticePdf
{
    public function __construct(private readonly Pdf $pdf, private readonly DocumentBasis $basis) {}

    public function render(DunningNotice $notice): string
    {
        $content = $notice->content();
        $text = fn (string $key): string => is_string($content[$key] ?? null) ? $content[$key] : '';

        return $this->pdf->render('dunning::notice', ['n' => $content, 'logo' => $this->basis->logo()], $text('locale'), $text('title').' '.$text('number'), is_array($content['labels'] ?? null) ? $content['labels'] : [], $text('format'));
    }
}
