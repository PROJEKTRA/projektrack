/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { expect, it } from 'vitest';

const files = import.meta.glob(
    [
        './**/*.vue',
        '../../modules/*/resources/js/**/*.vue',
        '../../ee/modules/*/resources/js/**/*.vue',
    ],
    { query: '?raw', import: 'default', eager: true },
) as Record<string, string>;

const fields = Object.entries(files).flatMap(([file, source]) =>
    [...source.matchAll(/<TextField\b[\s\S]*?\/>/g)].map((match) => ({
        file,
        field: match[0],
        name: /\s:?name="([^"]*)"/.exec(match[0])?.[1] ?? '',
    })),
);

// "1.250" was read as 1.25 wherever a field for a number did not say that it is one (R30-89 to R30-100).
it('reads every amount, rate, price and quantity in the format of the person', () => {
    const amounts = fields.filter(
        ({ name, field }) =>
            /amount|price(?!_lock)|quantity|quantities|budget_minor|_cost|cost_|(^|_)(rate|net|gross|fee)$|^`lines\.\$\{l\.position\}`$/.test(
                name,
            ) && !field.includes('type="date"'),
    );
    expect(amounts.length).toBeGreaterThan(20);
    expect(
        amounts
            .filter(
                ({ field }) => !/inputmode="decimal"|\s:?decimal\b/.test(field),
            )
            .map(({ file, name }) => `${file}: ${name}`),
    ).toEqual([]);
});

it('knows an own field that holds a number', () => {
    const own = fields.filter(({ field }) =>
        /field\.(type|kind) === 'date' \? 'date' : 'text'/.test(field),
    );
    expect(own.length).toBeGreaterThan(4);
    expect(
        own
            .filter(
                ({ field }) =>
                    !/:decimal="field\.(type|kind) === 'number'"/.test(field),
            )
            .map(({ file }) => file),
    ).toEqual([]);
});
