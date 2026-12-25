/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    formatDate,
    formatDateTime,
    formatDay,
    formatMoney,
    formatMonth,
    formatNumber,
    formatPlain,
    formatTime,
    formatsLocale,
    setFormats,
} from './formats';
import type { FormatsMeta } from './formats';
import { t, useBundle } from './strings';

/* S-0919: same output as App\I18n\RegionalFormat (tests/Feature/I18n/FormatsTest.php). */

type Case = {
    name: string;
    fn: 'date' | 'day' | 'time' | 'dateTime' | 'number' | 'money';
    locale: string;
    pattern: string | null;
    timeZone: string;
    input: string | number;
    decimals?: number;
    currency?: string;
    expect: string;
};

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');
const { cases } = JSON.parse(
    readFileSync(resolve(ROOT, 'tests/fixtures/i18n/formats.json'), 'utf8'),
) as { cases: Case[] };

/** ICU versions differ in narrow and normal no-break spaces. */
const spaces = (text: string): string => text.replace(/[\s ]+/g, ' ');

function run(test: Case): string {
    const meta: FormatsMeta = {
        locale: test.locale,
        timeZone: test.timeZone,
        datePattern: test.pattern,
    };

    switch (test.fn) {
        case 'date':
            return formatDate(String(test.input), meta);
        case 'day':
            return formatDay(String(test.input), meta);
        case 'time':
            return formatTime(String(test.input), meta);
        case 'dateTime':
            return formatDateTime(String(test.input), meta);
        case 'number':
            return formatNumber(Number(test.input), test.decimals ?? 0, meta);
        case 'money':
            return formatMoney(Number(test.input), test.currency ?? '', meta);
    }
}

describe('regional formats', () => {
    it.each(cases.map((test) => [test.name, test] as const))(
        '%s',
        (_name, test) => {
            expect(spaces(run(test))).toBe(spaces(test.expect));
        },
    );

    it('refuses amounts that are not integers in minor units', () => {
        const meta: FormatsMeta = {
            locale: 'bs-BA',
            timeZone: 'UTC',
            datePattern: null,
        };

        expect(() => formatMoney(12.5, 'EUR', meta)).toThrow(RangeError);
        expect(() => formatMoney(2 ** 52, 'EUR', meta)).toThrow(RangeError);
    });

    it('writes a month in numbers, as the date pattern without its day', () => {
        const at = (datePattern: string | null, locale = 'bs-BA') =>
            formatMonth('2026-03', { locale, timeZone: 'UTC', datePattern });

        expect(at('dd.MM.yyyy')).toBe('03.2026');
        expect(at('MM/dd/yyyy', 'en-US')).toBe('03/2026');
        expect(at('yyyy-MM-dd', 'en-CA')).toBe('2026-03');
        expect(at('d.M.yy')).toBe('3.26');
        expect(at(null, 'en-US')).toBe('03/2026');
        // A month of the books stays the Gregorian month it is (S-1772).
        expect(at(null, 'fa-IR-u-ca-persian-nu-latn')).toBe('2026/03');
        expect(() => formatMonth('2026-3')).toThrow(RangeError);
    });
});

it('writes plain counts in the digits of the person (S-1784, BL-180)', () => {
    const meta = (locale: string) =>
        ({ locale, timeZone: 'UTC' }) as FormatsMeta;
    expect(formatPlain(1234, meta('ar-EG-u-nu-arab'))).toBe('١٬٢٣٤');
    expect(formatPlain(3.5, meta('bs-BA'))).toBe('3,5');
    expect(formatPlain(28, meta('fa-IR-u-nu-latn'))).toBe('28');
});

describe('Bosnian in a browser without number data for it', () => {
    // Chrome and Edge 159 list bs as supported, but write its numbers the English way.
    const Real = Intl.NumberFormat;

    function likeChrome(): void {
        vi.spyOn(Intl, 'NumberFormat').mockImplementation(function (
            locale?: Intl.LocalesArgument,
            options?: Intl.NumberFormatOptions,
        ) {
            return new Real(
                /^bs/.test(String(locale)) ? 'en' : locale,
                options,
            );
        } as typeof Intl.NumberFormat);
    }

    afterEach(() => vi.restoreAllMocks());

    const meta: FormatsMeta = {
        locale: 'bs-BA',
        timeZone: 'UTC',
        datePattern: null,
    };

    it('writes amounts and numbers as on the server', () => {
        likeChrome();

        expect(spaces(formatMoney(111750, 'BAM', meta))).toBe('1.117,50 BAM');
        expect(formatNumber(1117.5, 2, meta)).toBe('1.117,50');
    });

    it('writes numbers inside texts and on the axis of a chart the same way', () => {
        likeChrome();
        setFormats(meta);
        useBundle({
            locale: 'bs',
            dir: 'ltr',
            version: 'test',
            messages: {
                'core:rows':
                    '{count, plural, one {# red} few {# reda} other {# redova}}',
            },
            sources: {},
            reserved: {},
        });

        expect(new Intl.NumberFormat(formatsLocale()).format(1117.5)).toBe(
            '1.117,5',
        );
        expect(t('core:rows', { count: 1200 })).toBe('1.200 redova');
        expect(t('core:rows', { count: 1202 })).toBe('1.202 reda');
    });
});
