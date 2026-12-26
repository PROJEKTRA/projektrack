/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { dayPattern, parseDay } from './dates';
import type { FormatsMeta } from './formats';
import { formatDay } from './formats';

/** Every format a person can choose (config/i18n.php). */
const FORMATS = [
    'bs-BA',
    'hr-HR',
    'sr-Latn-BA',
    'de-DE',
    'de-AT',
    'de-CH',
    'en-GB',
    'en-US',
    'fr-FR',
    'es-ES',
    'ar-SA',
    'fa-IR',
    'ar-SA-u-nu-latn',
    'ar-SA-u-ca-islamic-umalqura',
    'ar-SA-u-ca-islamic-umalqura-nu-latn',
    'fa-IR-u-nu-latn',
    'fa-IR-u-ca-persian',
    'fa-IR-u-ca-persian-nu-latn',
];
const meta = (locale: string): FormatsMeta => ({
    locale,
    timeZone: 'America/Los_Angeles',
    datePattern: locale.startsWith('bs') ? 'dd.MM.yyyy' : null,
});

describe('days as people write them (S-1807)', () => {
    it.each(FORMATS)('reads back every day of %s as it shows it', (locale) => {
        const format = meta(locale);
        const wrong: string[] = [];

        // With the leap days of 2024 and 2028 and the ends of all months.
        for (
            let at = Date.UTC(2023, 11, 1);
            at < Date.UTC(2029, 2, 5);
            at += 86_400_000
        ) {
            const day = new Date(at).toISOString().slice(0, 10);

            if (parseDay(formatDay(day, format), false, format) !== day) {
                wrong.push(day);
            }
        }

        expect(wrong).toEqual([]);
        // The international form is understood everywhere.
        expect(parseDay('2028-02-29', false, format)).toBe('2028-02-29');
    });

    it('reads the order of the format, not of the browser', () => {
        expect(parseDay('05.02.2027', false, meta('de-DE'))).toBe('2027-02-05');
        expect(parseDay('5. 2. 2027.', false, meta('hr-HR'))).toBe(
            '2027-02-05',
        );
        expect(parseDay('05/02/2027', false, meta('en-GB'))).toBe('2027-02-05');
        expect(parseDay('05/02/2027', false, meta('en-US'))).toBe('2027-05-02');
        // Dots mean the day first nearly everywhere: with the month first it is not guessed (L5).
        expect(parseDay('05.02.2027', true, meta('en-US'))).toBeNull();
        expect(parseDay('۱۴۰۵/۱۱/۱۶', false, meta('fa-IR-u-ca-persian'))).toBe(
            '2027-02-05',
        );
        expect(parseDay('1405/11/16', false, meta('fa-IR-u-ca-persian'))).toBe(
            '2027-02-05',
        );
    });

    it('never moves a day that does not exist', () => {
        for (const text of [
            '31.02.2027',
            '29.02.2027',
            '32.01.2027',
            '01.13.2027',
            '00.01.2027',
            '1.2',
            '1.2.202',
            '1.2.20277',
            '0202-02-02',
            '2027-02-30',
            '2027-13-01',
            'tomorrow',
            '',
        ]) {
            expect([text, parseDay(text, true, meta('de-DE'))]).toEqual([
                text,
                null,
            ]);
        }

        // Esfand has 30 days only in a leap year.
        expect(
            parseDay('1405/12/30', false, meta('fa-IR-u-ca-persian')),
        ).toBeNull();
        expect(parseDay('1408/12/30', false, meta('fa-IR-u-ca-persian'))).toBe(
            '2030-03-20',
        );
    });

    it('takes a short year only when the person is done', () => {
        expect(parseDay('5.2.27', false, meta('de-DE'))).toBeNull();
        expect(parseDay('5.2.27', true, meta('de-DE'))).toBe('2027-02-05');
        expect(parseDay('05/11/16', true, meta('fa-IR-u-ca-persian'))).toBe(
            '2027-02-05',
        );
    });

    it('takes no year of another calendar and no letters (F4 to F6)', () => {
        const persian = meta('fa-IR-u-ca-persian');
        expect(parseDay('2027/02/05', true, persian)).toBeNull();
        expect(parseDay('1405/11/16', true, meta('fa-IR'))).toBeNull();
        expect(parseDay('2648-01-01', true, meta('de-DE'))).toBeNull();
        expect(parseDay('1899-12-31', true, meta('de-DE'))).toBeNull();
        expect(parseDay('5.2.2027abc', true, meta('de-DE'))).toBeNull();
        // The nearer century, not always this one.
        expect(parseDay('31.12.99', true, meta('de-DE'))).toBe('1999-12-31');
        expect(parseDay('31.12.45', true, meta('de-DE'))).toBe('2045-12-31');
    });

    it('writes the format in letters', () => {
        const letters = { d: 'dd', m: 'mm', y: 'yyyy' };
        expect(dayPattern(letters, meta('bs-BA'))).toBe('dd.mm.yyyy');
        expect(dayPattern(letters, meta('en-US'))).toBe('mm/dd/yyyy');
        expect(dayPattern(letters, meta('fa-IR-u-ca-persian'))).toBe(
            'yyyy/mm/dd',
        );

        for (const locale of FORMATS) {
            expect(dayPattern(letters, meta(locale))).toMatch(
                /^[\P{L}]*(dd|mm|yyyy)[\P{L}]+(dd|mm|yyyy)[\P{L}]+(dd|mm|yyyy)[\P{L}]*$/u,
            );
        }
    });
});
