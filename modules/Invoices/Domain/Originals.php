<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;

/**
 * The files of issued documents, stored unchanged when they are issued and
 * served from then on (S-0972, GoBD): the PDF, and the XML of an e-invoice.
 * Private disk, one folder per tenant, a random name that says nothing about
 * the document. Nothing here deletes a stored original; only the file of a
 * transaction that was rolled back goes again.
 */
final class Originals
{
    public const string DISK = 'local';

    public function __construct(
        private readonly InvoicePdf $pdf,
        private readonly AuditLog $audit,
        private readonly TenantContext $tenant,
        private readonly Settings $settings,
    ) {}

    /** At issue, inside the transaction that seals the document. */
    public function keep(Invoice $invoice, ?User $actor): void
    {
        $this->store($invoice, 'pdf', $this->pdf->render($invoice), $actor);
        $xml = $invoice->content()['xml'] ?? null;
        if (is_string($xml)) {
            $this->store($invoice, 'xml', $xml, $actor);
        }
    }

    public function pdf(Invoice $invoice, ?User $actor = null): string
    {
        return $this->read($invoice, 'pdf', fn (): string => $this->pdf->render($invoice), $actor);
    }

    /** @return string|null null when the document has no XML */
    public function xml(Invoice $invoice, ?User $actor = null): ?string
    {
        $xml = $invoice->content()['xml'] ?? null;

        return is_string($xml) ? $this->read($invoice, 'xml', fn (): string => $xml, $actor) : null;
    }

    /**
     * The stored bytes, checked against their hash. A document issued before
     * originals were stored gets its original now, once.
     *
     * @param  Closure(): string  $render
     */
    private function read(Invoice $invoice, string $kind, Closure $render, ?User $actor): string
    {
        $original = $this->find($invoice, $kind) ?? DB::transaction(function () use ($invoice, $kind, $render, $actor): InvoiceOriginal {
            Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            return $this->find($invoice, $kind) ?? $this->store($invoice, $kind, $render(), $actor);
        }, 3);
        $bytes = Storage::disk($original->disk)->get($original->path);
        if ($bytes === null || ! hash_equals($original->sha256, hash('sha256', $bytes))) {
            throw new LogicException("The archived {$kind} of {$invoice->number} is missing or was changed.");
        }

        return $bytes;
    }

    private function find(Invoice $invoice, string $kind): ?InvoiceOriginal
    {
        return InvoiceOriginal::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->first();
    }

    private function store(Invoice $invoice, string $kind, string $bytes, ?User $actor): InvoiceOriginal
    {
        $path = 'invoices/'.$invoice->tenant_id.'/'.bin2hex(random_bytes(20));
        if (! Storage::disk(self::DISK)->put($path, $bytes, ['visibility' => 'private'])) {
            throw new RuntimeException("The original of {$invoice->number} could not be stored.");
        }
        // A file whose row is rolled back is no original: removed, so a retried transaction leaves one file per original.
        DB::afterRollBack(fn () => Storage::disk(self::DISK)->delete($path));
        $content = $invoice->content();
        $seller = is_array($content['seller'] ?? null) ? $content['seller'] : [];
        $country = is_string($seller['country'] ?? null) ? $seller['country'] : $this->tenant->current()->country_code;
        $issued = is_string($content['issue_date'] ?? null) ? $content['issue_date'] : (string) $invoice->issue_date?->toDateString();
        $original = InvoiceOriginal::query()->create([
            'invoice_id' => $invoice->id, 'kind' => $kind, 'disk' => self::DISK, 'path' => $path,
            'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes), 'retain_until' => Retention::end($country, $issued, is_int($start = $this->settings->get('core.fiscal_year_start')) ? $start : 1),
        ]);
        $this->audit->record('invoices.archived', $invoice, ['number' => $invoice->number, 'kind' => $kind, 'sha256' => $original->sha256, 'bytes' => $original->size_bytes, 'retain_until' => $original->retain_until->toDateString()], $actor);

        return $original;
    }
}
