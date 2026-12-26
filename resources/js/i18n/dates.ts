/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { CalendarIdentifier } from '@internationalized/date';
import {
    CalendarDate,
    createCalendar,
    GregorianCalendar,
    parseDate,
    toCalendar,
} from '@internationalized/date';
import { formatDay, formatsMeta } from '@/i18n/formats';
import type { FormatsMeta } from '@/i18n/formats';

/*
 * Days as a person writes them (S-1807): the other way round of formatDay().
 * Pages and server know only calendar dates (Y-m-d); no time zone takes part.
 */

/** The calendar of the format: Gregorian unless it names another one. */
export function calendarOf(meta: FormatsMeta): CalendarIdentifier {
    return (/-ca-([a-z]+(?:-umalqura)?)/.exec(meta.locale)?.[1] ??
        'gregory') as CalendarIdentifier;
}

/** The locale with its calendar said aloud: ar-SA alone means another one to the browser. */
export function calendarLocale(locale: string): string {
    if (locale.includes('-ca-')) {
        return locale;
    }

    return `${locale}${locale.includes('-u-') ? '' : '-u'}-ca-gregory`;
}

/** Digits of every script as 0 to 9. */
function plainDigits(text: string): string {
    return text.replace(/[٠-٩۰-۹]/g, (digit) =>
        String((digit.codePointAt(0) ?? 0) & 0xf),
    );
}

/** Day, month and year in the order the format writes them. */
function order(meta: FormatsMeta): ('d' | 'm' | 'y')[] {
    // 3 February 2001 has three different numbers in every calendar offered.
    const day = '2001-02-03';
    const here = toCalendar(parseDate(day), createCalendar(calendarOf(meta)));

    return (plainDigits(formatDay(day, meta)).match(/\d+/g) ?? [])
        .slice(0, 3)
        .map((part) =>
            Number(part) === here.day
                ? 'd'
                : Number(part) === here.month
                  ? 'm'
                  : 'y',
        );
}

/** The format in letters, for example dd.mm.yyyy. */
export function dayPattern(
    letters: { d: string; m: string; y: string },
    meta: FormatsMeta = formatsMeta(),
): string {
    const parts = order(meta);
    let at = 0;

    return (
        plainDigits(formatDay('2001-02-03', meta))
            // Without the name of the era behind the year.
            .replace(/\s*\p{L}+\s*$/u, '')
            .replace(/\d+/g, () => letters[parts[at++] ?? 'y'])
    );
}

/**
 * The day (Y-m-d) that was typed, or null: only days that exist, never moved
 * to a near one. The international form (2026-12-31) is taken in every format.
 *
 * @param short  also take a year of two digits, once the person is done typing
 */
export function parseDay(
    text: string,
    short = false,
    meta: FormatsMeta = formatsMeta(),
): string | null {
    const typed = plainDigits(text).trim();

    if (/^(19|2\d)\d{2}-\d{2}-\d{2}$/.test(typed)) {
        return usual(existing(typed));
    }

    // Letters belong to no day, except the name of the era some formats write.
    const era: string[] = formatDay('2001-02-03', meta).match(/\p{L}+/gu) ?? [];

    if ((typed.match(/\p{L}+/gu) ?? []).some((word) => !era.includes(word))) {
        return null;
    }

    const parts = typed.match(/\d+/g) ?? [];
    const given = order(meta);

    // Dots mean the day first nearly everywhere: with the month first the two are not guessed.
    if (parts.length !== 3 || (given[0] === 'm' && typed.includes('.'))) {
        return null;
    }

    const numbers = Object.fromEntries(
        given.map((what, i) => [what, parts[i] ?? '']),
    );
    const year = numbers.y ?? '';
    const calendar = createCalendar(calendarOf(meta));

    if (
        !(year.length === 4 || (short && year.length === 2)) ||
        (numbers.d ?? '').length > 2 ||
        (numbers.m ?? '').length > 2
    ) {
        return null;
    }

    const [d, m] = [Number(numbers.d), Number(numbers.m)];
    let y = Number(year);

    if (year.length === 2) {
        const now = toCalendar(
            new CalendarDate(new Date().getFullYear(), 7, 1),
            calendar,
        ).year;
        y += Math.floor(now / 100) * 100;

        // 99 is the year that just passed, not one far ahead.
        if (y > now + 50) {
            y -= 100;
        }
    }

    const day = new CalendarDate(calendar, y, m, d);

    // The calendar moves 31.02. to a day that exists; that is not what was typed.
    if (day.day !== d || day.month !== m || day.year !== y || y < 1000) {
        return null;
    }

    return usual(toCalendar(day, new GregorianCalendar()).toString());
}

/** A year of another calendar is a slip: 2027 in the Persian one would be 2648 here. The server draws the same line. */
function usual(day: string | null): string | null {
    return day !== null && day >= '1900-01-01' && day < '2100-01-01'
        ? day
        : null;
}

function existing(day: string): string | null {
    try {
        return parseDate(day).toString();
    } catch {
        return null;
    }
}
