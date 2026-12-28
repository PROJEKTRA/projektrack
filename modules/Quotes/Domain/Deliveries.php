<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Audit\AuditLog;
use App\Documents\Numbers;
use App\Documents\Pdf;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Contracts\DeliveryStock;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;

/**
 * What of an accepted quote was handed over (S-1731). A delivery note names quantities, never prices;
 * the lines of a quote can be delivered in parts, never more than was agreed.
 */
final class Deliveries
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly Numbers $numbers,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly CompanyDirectory $companies,
        private readonly DocumentBasis $basis,
        private readonly Pdf $pdf,
        private readonly InvoiceDrafts $invoices,
        private readonly DeliveryStock $stock,
    ) {}

    /**
     * The lines of the accepted version still to deliver, with what is left of each.
     *
     * @return array<int, array{position: int, description: string, unit: string, remaining: string}> by position
     */
    public function open(Quote $quote): array
    {
        $version = $quote->versions()->where('status', 'accepted')->first();
        if ($version === null) {
            return [];
        }
        $delivered = [];
        foreach (DeliveryNote::query()->where('quote_id', $quote->id)->whereNull('cancelled_at')->get() as $note) {
            foreach ($note->lines() as $line) {
                $delivered[$line['position']] = BigDecimal::of($delivered[$line['position']] ?? '0')->plus($line['quantity']);
            }
        }
        $open = [];
        foreach (Quotes::counting($version->lines()->get()) as $line) {
            $left = BigDecimal::of((string) $line->quantity)->minus($delivered[$line->position] ?? '0');
            if ($left->isPositive()) {
                $open[$line->position] = ['position' => $line->position, 'description' => $line->description, 'unit' => $line->unit, 'remaining' => (string) $left->strippedOfTrailingZeros()];
            }
        }

        return $open;
    }

    /**
     * @param  array<int, string>  $quantities  by position; zero or empty leaves a line out
     *
     * @throws ValidationException
     */
    public function deliver(Quote $quote, array $quantities, User $actor): DeliveryNote
    {
        return DB::transaction(function () use ($quote, $quantities, $actor): DeliveryNote {
            $locked = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $version = $locked->versions()->where('status', 'accepted')->first();
            if ($version === null) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.delivery_not_accepted')]);
            }
            if (! $this->companies->isActive($locked->company_id) || $this->companies->isProspect($locked->company_id)) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.confirmation_company')]);
            }
            $open = $this->open($locked);
            $lines = [];
            foreach ($quantities as $position => $quantity) {
                $given = trim(str_replace(',', '.', $quantity));
                if ($given === '' || (preg_match('/^\d{1,10}(\.\d{1,4})?$/', $given) === 1 && BigDecimal::of($given)->isZero())) {
                    continue;
                }
                $line = $open[$position] ?? null;
                if ($line === null || preg_match('/^\d{1,10}(\.\d{1,4})?$/', $given) !== 1 || BigDecimal::of($given)->isGreaterThan($line['remaining'])) {
                    throw ValidationException::withMessages(["quantities.{$position}" => __('quotes:errors.delivery_quantity')]);
                }
                $lines[$position] = ['position' => $position, 'description' => $line['description'], 'quantity' => (string) BigDecimal::of($given)->strippedOfTrailingZeros(), 'unit' => $line['unit']];
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['quantities' => __('quotes:errors.delivery_empty')]);
            }
            ksort($lines);
            $content = $this->content($locked, $version, array_values($lines));
            $snapshot = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $note = DeliveryNote::query()->create([
                'quote_id' => $locked->id, 'number' => $content['number'], 'issued_on' => $content['date'],
                'snapshot' => $snapshot, 'content_hash' => hash('sha256', $snapshot), 'created_by' => $actor->id,
            ]);
            // Lines taken from the catalogue move the stock of their item (S-1741); a refusal takes the note back.
            $items = $version->lines()->get()->pluck('catalog_item_id', 'position');
            $moving = [];
            foreach ($lines as $position => $line) {
                if (is_string($items[$position] ?? null)) {
                    $moving[] = ['item' => $items[$position], 'quantity' => $line['quantity'], 'unit' => $line['unit']];
                }
            }
            $this->stock->deliver($note->id, $note->number, $moving, $actor);
            $this->audit->record('quotes.delivered', $locked, ['number' => $locked->number, 'delivery' => $note->number, 'hash' => $note->content_hash], $actor);

            return $note;
        }, 3);
    }

    /** Take a wrong note back with a reason: it stays, its quantities are open again. */
    public function cancel(Quote $quote, DeliveryNote $note, string $reason, User $actor): void
    {
        DB::transaction(function () use ($quote, $note, $reason, $actor): void {
            $current = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            // An invoice draft names its notes: discard it first, so no invoice cites a note taken back.
            if ($current->invoice_id !== null && $this->invoices->standing($current->invoice_id) !== null) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.delivery_invoiced')]);
            }
            $locked = DeliveryNote::query()->where('quote_id', $quote->id)->whereKey($note->id)->firstOrFail();
            if ($locked->cancelled_at !== null) {
                throw ValidationException::withMessages(['quote' => __('quotes:errors.delivery_cancelled')]);
            }
            $locked->update(['cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason]);
            $this->stock->takeBack($locked->id, $actor);
            $this->audit->record('quotes.delivery_cancelled', $quote, ['number' => $quote->number, 'delivery' => $locked->number, 'reason' => $reason], $actor);
        }, 3);
    }

    /**
     * What the note says: seller and buyer as of today, the quantities, no prices.
     *
     * @param  list<array{position: int, description: string, quantity: string, unit: string}>  $lines
     * @return array{number: string, date: string, locale: string, title: string, quote_number: string, seller: array<array-key, mixed>, buyer: array<array-key, mixed>, lines: list<array<string, int|string>>, labels: array<string, string>, colors: array<array-key, mixed>}
     */
    private function content(Quote $quote, QuoteVersion $version, array $lines): array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $company = $this->companies->billing($quote->company_id, $today);
        abort_if($company === null, 404);
        $sent = $version->content();
        $locale = is_string($sent['locale'] ?? null) ? $sent['locale'] : (string) $company['document_locale'];
        $prefix = $this->settings->get('quotes.delivery_number_prefix');

        return [
            'number' => $this->numbers->next('delivery_note', is_string($prefix) && $prefix !== '' ? $prefix : 'DN'),
            'date' => $today, 'locale' => $locale, 'title' => $quote->title, 'quote_number' => $quote->number,
            'seller' => $this->basis->seller(),
            'buyer' => ['name' => $company['name'], 'number' => $company['number'], 'address' => $company['address']],
            'lines' => $lines,
            'labels' => $this->pdf->labels(['quotes:document.', 'invoices:unit.'], $locale),
            'colors' => $this->basis->colors(companyId: $quote->company_id, lookId: $quote->document_look_id),
        ];
    }
}
