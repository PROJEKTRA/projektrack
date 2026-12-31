<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Help\HelpLibrary;
use App\I18n\StringCatalog;
use Illuminate\Support\Facades\File;

/** The name a thing has in the program, which the title of its chapter carries (S-2115). */
const TERMS = [
    'prospect' => 'crm:kind.prospect', 'client' => 'crm:kind.customer', 'contact' => 'crm:assistant.contact', 'quote' => 'quotes:document.quote', 'confirmation' => 'quotes:document.confirmation',
    'contract' => 'projects:field.contract', 'budget' => 'projects:figures.budget', 'rate' => 'core:audit.object.rate_rules', 'project' => 'core:audit.object.projects',
    'package' => 'core:audit.object.work_packages', 'task' => 'core:audit.object.issues', 'product' => 'core:audit.object.products', 'expense' => 'core:audit.object.expenses',
    'absence' => 'core:audit.object.absence_requests', 'report' => 'service_reports:document.title', 'incoming' => 'core:audit.object.incoming_invoices', 'delivery' => 'quotes:document.delivery',
    'down_payment' => 'invoices:document.down_payment', 'invoice' => 'invoices:kind.invoice', 'cancellation' => 'invoices:document.cancellation',
    'credit_note' => 'invoices:document.credit_note', 'signoff' => 'signoff:title', 'request' => 'core:what.request.name', 'supplier' => 'crm:kind.supplier',
    'initiative' => 'product:initiative.title', 'target' => 'servicedesk:targets.list', 'approval' => 'automation_pro:approvals.title',
    'revenue' => 'controlling:revenue.title', 'margin' => 'rates:margin.title', 'earned' => 'controlling:earned.earned_value',
];

/** What is mixed up most: the same sentence stands in the chapters of both. */
const PAIRS = [
    'prospect_client' => ['prospect', 'client'], 'quote_confirmation' => ['quote', 'confirmation'], 'quote_contract' => ['quote', 'contract'],
    'project_product' => ['project', 'product'], 'package_task' => ['package', 'task'], 'task_request' => ['task', 'request'],
    'report_invoice' => ['report', 'invoice'], 'cancellation_credit' => ['cancellation', 'credit_note'], 'expense_incoming' => ['expense', 'incoming'],
    'budget_rate' => ['budget', 'rate'], 'goal_initiative' => ['initiative'], 'target_due' => ['target'], 'approval_signoff' => ['approval'],
    'revenue_payment' => ['revenue'], 'revenue_expected' => ['revenue'], 'revenue_margin' => ['margin'], 'earned_revenue' => ['earned'],
];

/** @return array<string, array{id: ?string, title: string, pages: list<string>, html: string, text: string}> */
function terms(string $locale): array
{
    $guide = app(HelpLibrary::class)->guides($locale, 'Firma Alfa')[0];
    expect($guide['key'])->toBe('terms');

    return collect($guide['topics'])->keyBy('id')
        ->map(fn (array $t): array => [...$t, 'text' => html_entity_decode(strip_tags($t['html']), ENT_QUOTES)])->all();
}

it('says what a thing is with the words of the box beside the title', function (string $locale) {
    $terms = terms($locale);
    $catalog = app(StringCatalog::class);
    $said = collect(json_decode(File::get(lang_path("{$locale}/core.json")), true))->filter(fn (string $text, string $key): bool => preg_match('/^what\.\w+\.is$/', $key) === 1);
    expect($said)->not->toBeEmpty();
    foreach ($said as $key => $text) {
        expect($terms[explode('.', $key)[1]]['text'])->toContain($text);
    }
    foreach (PAIRS as $pair => $things) {
        $sentence = $catalog->message($locale, "core:what.vs.{$pair}");
        expect($sentence)->not->toBeNull($pair);
        foreach ($things as $thing) {
            expect($terms[$thing]['text'])->toContain($sentence);
        }
    }
})->with(['bs', 'en', 'de']);

it('names things as the program does, always in the same form', function (string $locale) {
    $catalog = app(StringCatalog::class);
    $texts = collect([lang_path($locale), ...File::glob(base_path("modules/*/lang/{$locale}")), ...File::glob(base_path("ee/modules/*/lang/{$locale}"))])
        ->flatMap(fn (string $folder): array => File::glob("{$folder}/*.json"))
        ->flatMap(fn (string $file): array => array_values((array) json_decode(File::get($file), true)))->flip();
    $terms = terms($locale);
    foreach (TERMS as $thing => $key) {
        $name = $catalog->message($locale, $key);
        expect($name)->not->toBeNull($key)->and(mb_strtolower($terms[$thing]['title']))->toContain(mb_strtolower((string) $name));
    }
    $form = null;
    foreach ($terms as $id => $term) {
        preg_match_all('~<strong>(.+?)</strong>~', $term['html'], $bold);
        $labels = array_values(array_filter($bold[1], fn (string $b): bool => str_ends_with($b, ':')));
        if ($id !== 'way') {
            expect($labels)->toHaveCount(5, $id)->toBe($form ??= $labels, $id);
            // Short: at most about 90 words, without the labels and the amounts; English and German need a few more, for their articles.
            $words = preg_grep('/^(?!KM\b).*\p{L}/u', (array) preg_split('/\s+/', str_replace(array_map(fn (string $l): string => html_entity_decode($l, ENT_QUOTES), $labels), '', $term['text'])));
            expect(count((array) $words))->toBeLessThanOrEqual($locale === 'bs' ? 90 : 100, "{$locale} {$id}");
        }
        foreach (array_diff($bold[1], $labels) as $word) {
            expect($texts->has(html_entity_decode($word, ENT_QUOTES)))->toBeTrue("{$locale} {$id}: {$word}");
        }
    }
})->with(['bs', 'en', 'de'])->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');

it('counts right in the one example of the guide, in every language', function () {
    $amounts = fn (string $locale): array => collect(terms($locale))->map(function (array $t): array {
        preg_match_all('/([\d.,]+) KM/', $t['text'], $found);

        return array_map(fn (string $n): int => (int) preg_replace('/\D/', '', $n), $found[1]);
    })->all();
    $bs = $amounts('bs');
    expect($amounts('en'))->toBe($bs)->and($amounts('de'))->toBe($bs);

    [$rate, $net, $tax, $total] = $bs['quote'];
    expect($net)->toBe(20 * $rate)->and($tax * 100)->toBe($net * 17)->and($total)->toBe($net + $tax)
        ->and($bs['invoice'])->toBe([$rate, $net, $tax, $total, $total])
        ->and($bs['confirmation'])->toBe([$total])->and($bs['cancellation'])->toBe([$total])->and($bs['report'])->toBe([$net]);
    [$less, $lessTax, $lessTotal, $before, $left] = $bs['credit_note'];
    expect($lessTax * 100)->toBe($less * 17)->and($lessTotal)->toBe($less + $lessTax)->and($before)->toBe($total)->and($left)->toBe($total - $lessTotal);
    [$bought, $boughtTax, $boughtTotal] = $bs['incoming'];
    expect($boughtTax * 100)->toBe($bought * 17)->and($boughtTotal)->toBe($bought + $boughtTax);
});

it('finds the chapters that tell a cancellation and a credit note apart by the word storno', function () {
    $found = collect(terms('bs'))->filter(fn (array $t): bool => str_contains(mb_strtolower($t['title'].' '.$t['text']), 'storno'))->keys()->all();
    expect($found)->toContain('cancellation', 'credit_note');
});

it('has every thing of the guide in the glossary under the name of the program', function () {
    $rows = collect(explode("\n", File::get(base_path('docs/product/glossary.md'))))
        ->filter(fn (string $line): bool => str_starts_with($line, '| '))
        ->map(fn (string $line): array => array_map(mb_strtolower(...), array_map(trim(...), explode('|', $line))));
    foreach (TERMS as $thing => $key) {
        foreach (['en' => 1, 'bs' => 2, 'de' => 3] as $locale => $column) {
            $name = mb_strtolower((string) app(StringCatalog::class)->message($locale, $key));
            expect($rows->contains(fn (array $row): bool => str_contains($row[$column] ?? '', $name)))->toBeTrue("{$thing} {$locale}: {$name}");
        }
    }
})->skip(fn (): bool => ! is_dir(base_path('ee/modules')), 'Needs the commercial editions');
