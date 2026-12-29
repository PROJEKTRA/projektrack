/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { formatsMeta, setFormats } from '@/i18n/formats';
import { readBudget } from './money';

vi.mock('@/i18n/strings', () => ({
    t: (key: string, args: Record<string, string>) => `${key} ${args.max}`,
}));

const usual = formatsMeta();
afterEach(() => setFormats(usual));

describe('a budget as typed (S-1944)', () => {
    it.each([
        ['1250', 'BAM', 125000],
        ['1250.5', 'EUR', 125050],
        // No yen has decimals, and a dinar of Kuwait has three.
        ['100000', 'JPY', 100000],
        ['1250.500', 'KWD', 1250500],
        ['9999999999.99', 'BAM', 999999999999],
        ['', 'BAM', null],
    ])('stores "%s" %s as %s', (typed, currency, stored) => {
        expect(readBudget({ budget_minor: typed }, currency)).toEqual({
            values: { budget_minor: stored },
            errors: {},
        });
    });

    it.each(['12345678901', '1.255', 'abc', '-5'])(
        'refuses the amount "%s" at its field and says the largest',
        (typed) => {
            const { values, errors } = readBudget(
                { budget_minor: typed },
                'BAM',
            );

            expect(values.budget_minor).toBeNull();
            expect(errors.budget_minor).toMatch(
                /^projects:errors\.budget_amount .*9\D999\D999\D999\D99/,
            );
        },
    );

    it('refuses more than the server keeps in a currency with three decimals, and names that limit', () => {
        const { values, errors } = readBudget(
            { budget_minor: '2000000000' },
            'KWD',
        );
        expect(values.budget_minor).toBeNull();
        expect(errors.budget_minor).toMatch(/1\D000\D000\D000\D000/);
        expect(
            readBudget({ budget_minor: '1000000000' }, 'KWD').values
                .budget_minor,
        ).toBe(1_000_000_000_000);
    });

    it.each([
        ['bs', '120', 7200],
        ['bs', '37:30', 2250],
        ['bs', '1,5', 90],
        ['bs', '1.500', 90000],
        ['bs', '1.500,00', 90000],
        ['en', '1,500', 90000],
        ['en', '1.5', 90],
        ['en', '99999', 5999940],
        ['en', '', null],
    ])('reads hours in %s: "%s" is %s minutes', (locale, typed, minutes) => {
        setFormats({ ...usual, locale });
        expect(readBudget({ budget_minutes: typed }, 'BAM')).toEqual({
            values: { budget_minutes: minutes },
            errors: {},
        });
    });

    it.each([
        ['en', '100000'],
        ['en', '1.500'],
        ['bs', '100.000'],
        ['bs', 'x'],
    ])(
        'refuses hours in %s: "%s", and never takes them as minutes',
        (locale, typed) => {
            setFormats({ ...usual, locale });
            const { values, errors } = readBudget(
                { budget_minutes: typed },
                'BAM',
            );

            expect(values.budget_minutes).toBeNull();
            expect(errors.budget_minutes).toMatch(
                /^projects:errors\.budget_hours 99.999$/,
            );
        },
    );
});
