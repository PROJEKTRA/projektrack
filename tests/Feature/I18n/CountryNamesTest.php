<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\I18n\Countries;

/*
 * Palestine and Kosovo are states, named as such in the lists and on every
 * document, in every language (product owner, 10.12.2026, QA-68).
 */

it('names Palestine and Kosovo as states in every language', function (string $locale, string $palestine, string $kosovo) {
    expect(Countries::name('PS', $locale))->toBe($palestine)
        ->and(Countries::name('XK', $locale))->toBe($kosovo);
})->with([
    'bs' => ['bs', 'Palestina', 'Kosovo'],
    'en' => ['en', 'Palestine', 'Kosovo'],
    'de' => ['de', 'Palästina', 'Kosovo'],
    'en_GB' => ['en_GB', 'Palestine', 'Kosovo'],
]);

it('names every other country as the locale data does, and the code when unknown', function () {
    expect(Countries::name('DE', 'bs'))->toBe(Locale::getDisplayRegion('und-DE', 'bs'))
        ->and(Countries::name('BA', 'en'))->toBe('Bosnia & Herzegovina')
        ->and(Countries::name('', 'en'))->toBe('');
});

it('names countries on documents only through this one place', function () {
    foreach ([base_path('app/Documents/Pdf.php'), base_path('modules/Invoices/Domain/InvoiceDoc.php')] as $file) {
        expect((string) file_get_contents($file))->not->toContain('getDisplayRegion')->toContain('Countries::name(');
    }
});
