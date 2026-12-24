<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\StoredFile;
use App\Support\Iban;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use Illuminate\Support\Facades\Storage;

/**
 * The code to pay an invoice with a phone (S-1745): made from the invoice as the European
 * payment code (EPC069-12), or the company's own picture from its bank.
 */
final class PaymentQr
{
    /** Countries of the euro payment area outside the European Economic Area: a transfer there needs the bank code. */
    private const array BIC_REQUIRED = ['AD', 'CH', 'GB', 'MC', 'SM', 'VA'];

    /**
     * The words of the code, or null where it would not work: only an invoice in euros,
     * to an account of the euro payment area, with something to pay.
     *
     * @param  array<array-key, mixed>  $content
     */
    public static function payload(array $content): ?string
    {
        $seller = is_array($content['seller'] ?? null) ? $content['seller'] : [];
        $text = fn (string $key, int $most): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_string($seller[$key] ?? null) ? $seller[$key] : '')), 0, $most);
        $iban = Iban::plain(is_string($seller['iban'] ?? null) ? $seller['iban'] : '');
        $gross = $content['gross_minor'] ?? null;
        $number = $content['number'] ?? null;

        if (($content['kind'] ?? null) !== 'invoice' || ($content['currency'] ?? null) !== 'EUR' || ! is_int($gross) || $gross < 1 || $gross > 99_999_999_999
            || ! Iban::valid($iban) || ! in_array(substr($iban, 0, 2), Iban::SEPA, true) || $text('name', 70) === ''
            || (in_array(substr($iban, 0, 2), self::BIC_REQUIRED, true) && $text('bic', 11) === '')) {
            return null;
        }

        return implode("\n", ['BCD', '002', '1', 'SCT', Iban::plain($text('bic', 11)), $text('name', 70), $iban, sprintf('EUR%d.%02d', intdiv($gross, 100), $gross % 100), '', '', mb_substr(is_string($number) ? $number : '', 0, 140)]);
    }

    /**
     * The picture to print as a data URI, or null without one.
     *
     * @param  array<array-key, mixed>  $content
     * @param  array<array-key, mixed>  $design  as sealed with the invoice
     * @param  bool  $payable  false for a sample or a draft: a generated code then holds nothing to pay; the own
     *                         picture is shown as it is, so its place and look can be checked
     */
    public static function image(array $content, array $design, bool $payable = true): ?string
    {
        $choice = $design['payment_qr'] ?? null;
        if (($content['kind'] ?? null) !== 'invoice') {
            return null;
        }
        if ($choice === 'own') {
            return self::own($design['payment_qr_file'] ?? null);
        }
        $payload = $choice === 'generated' ? self::payload($content) : null;
        if ($payload === null) {
            return null;
        }
        // Error correction M and four modules of quiet zone, as the payment code asks; no character set
        // mark (ECI), which some banking apps cannot read: the second line of the code names UTF-8.
        $code = Encoder::encode($payable ? $payload : 'SAMPLE', ErrorCorrectionLevel::M(), 'UTF-8', null, false);
        $svg = (new ImageRenderer(new RendererStyle(300, 4), new SvgImageBackEnd))->render($code);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** The uploaded picture; only a file uploaded as a payment code, of this tenant. */
    public static function own(mixed $id): ?string
    {
        $file = is_string($id) ? StoredFile::query()->where('context', 'payment_qr')->find($id) : null;
        $bytes = $file === null || ! $file->isImage() || $file->isInfected() ? null : Storage::disk($file->disk)->get($file->storage_key);

        return $file === null || $bytes === null || $bytes === '' ? null : "data:{$file->mime_type};base64,".base64_encode($bytes);
    }
}
