<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Tenancy\TenantContext;

/**
 * The quote for the page behind the link: everything already in the words and
 * formats of the document, because a guest has neither.
 */
final class QuotePage
{
    public function __construct(private readonly Strings $strings, private readonly TenantContext $tenant, private readonly Quotes $quotes, private readonly QuoteFiles $files) {}

    /**
     * @param  list<int>  $positions  optional and alternative lines ticked on the page
     * @return array<string, mixed>
     */
    public function props(QuoteVersion $version, string $here, array $positions = []): array
    {
        $chosen = array_values($version->lines()->where('chosen', true)->get()->map(fn (QuoteLine $l): int => $l->position)->all());
        $status = $version->shownStatus($this->quotes->today());
        // The total is that of the order: with what is ticked, and later with what was chosen.
        $q = $this->quotes->contentWith($version, $status === 'sent' ? $positions : $chosen);
        $text = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $locale = $text($q['locale'] ?? '');
        $currency = $text($q['currency'] ?? '');
        $format = new RegionalFormat($text($q['format'] ?? ''), $this->tenant->current()->timezone, Formats::datePattern($text($q['format'] ?? '')));
        $labels = is_array($q['labels'] ?? null) ? $q['labels'] : [];
        $t = function (string $id, array $args = []) use ($labels, $locale): string {
            /** @var array<string, mixed> $args */
            $sealed = $labels[$id] ?? null;

            return is_string($sealed) ? ($this->strings->format($id, $sealed, $args, $locale) ?? $sealed) : $this->strings->get($id, $args, $locale);
        };
        $money = fn (mixed $minor): string => $format->money(is_int($minor) ? $minor : 0, $currency);
        $percent = fn (mixed $ppm): string => Pdf::decimal(Amount::percent(is_int($ppm) ? $ppm : 0), 0, $format->locale).' %';
        $totals = [];
        if (($q['discount_minor'] ?? 0) !== 0) {
            $totals[] = ['label' => $t('quotes:document.subtotal'), 'value' => $money($q['subtotal_minor'] ?? 0)];
            $totals[] = ['label' => $t('quotes:document.discount', ['percent' => $percent($q['discount_ppm'] ?? 0)]), 'value' => $money(-(is_int($q['discount_minor']) ? $q['discount_minor'] : 0))];
        }
        $totals[] = ['label' => $t('quotes:document.net_total'), 'value' => $money($q['net_minor'] ?? 0)];
        if (($q['gross_minor'] ?? null) !== null) {
            foreach (is_array($q['groups'] ?? null) ? $q['groups'] : [] as $group) {
                if (is_array($group)) {
                    $totals[] = ['label' => $t('quotes:document.tax_on', ['rate' => $percent($group['rate_ppm'] ?? 0), 'net' => $money($group['net_minor'] ?? 0)]), 'value' => $money($group['tax_minor'] ?? 0)];
                }
            }
            $totals[] = ['label' => $t('quotes:document.gross_total'), 'value' => $money($q['gross_minor'])];
        }
        $words = [];
        foreach (['optional', 'alternative', 'not_in_total', 'position', 'description', 'quantity', 'unit_price', 'amount', 'accept', 'decline', 'your_name', 'your_note', 'download', 'binding', 'take', 'take_instead', 'taken'] as $word) {
            $words[$word] = $t("quotes:document.{$word}");
        }

        return [
            'locale' => $locale, 'dir' => $this->strings->direction($locale),
            'heading' => $t('quotes:document.quote').' '.$text($q['number'] ?? '').' v'.$version->version, 'title' => $text($q['title'] ?? ''),
            'seller' => $text(is_array($q['seller'] ?? null) ? ($q['seller']['name'] ?? '') : ''), 'buyer' => $text(is_array($q['buyer'] ?? null) ? ($q['buyer']['name'] ?? '') : ''),
            'facts' => [['label' => $t('quotes:document.date'), 'value' => $format->day($text($q['date'] ?? ''))], ['label' => $t('quotes:document.valid_until'), 'value' => $format->day($text($q['valid_until'] ?? ''))]],
            'intro' => $text($q['intro'] ?? ''), 'closing' => $text($q['closing'] ?? ''),
            'lines' => array_values(array_map(fn (array $l): array => [
                'position' => $l['position'] ?? 0, 'choice' => $l['choice'] ?? 'included', 'chosen' => in_array($l['position'] ?? 0, $chosen, true), 'replaces' => $l['replaces'] ?? null,
                'instead' => is_int($l['replaces'] ?? null) ? $t('quotes:document.replaces', ['position' => (string) $l['replaces']]) : '',
                'description' => $text($l['description'] ?? '').(is_int($l['discount_ppm'] ?? null) && $l['discount_ppm'] > 0 ? ' ('.$t('quotes:document.discount', ['percent' => $percent($l['discount_ppm'])]).')' : ''),
                'quantity' => Pdf::decimal($text($l['quantity'] ?? ''), 0, $format->locale).' '.$t('invoices:unit.'.$text($l['unit'] ?? '')),
                'price' => Pdf::decimal($text($l['unit_price'] ?? ''), 2, $format->locale), 'amount' => $money($l['net_minor'] ?? 0),
            ], array_filter(is_array($q['lines'] ?? null) ? $q['lines'] : [], is_array(...)))),
            'totals' => $totals, 'selected' => $status === 'sent' ? $positions : [],
            'notes' => array_values(array_filter([($q['gross_minor'] ?? null) === null ? $t('quotes:document.plus_tax') : '', ...(is_array($q['notices'] ?? null) ? $q['notices'] : [])])),
            'open' => $status === 'sent',
            'state' => $status === 'sent' ? '' : $t("quotes:document.state_{$status}", ['date' => $format->day((string) ($version->decided_on ?? $version->valid_until)->toDateString()), 'name' => $version->decided_name ?? $text(is_array($q['buyer'] ?? null) ? ($q['buyer']['name'] ?? '') : '')]),
            'words' => $words, 'here' => $here,
            'files' => ['title' => $t('quotes:files.on_document'), 'rows' => array_map(fn (int $n, array $f): array => ['n' => $n, 'name' => $f['name'], 'size' => $t('quotes:files.kb', ['kb' => (int) ceil($f['bytes'] / 1024)])], array_keys($offered = $this->files->offered($q)), $offered)],
        ];
    }
}
