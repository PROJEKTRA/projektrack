// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment node
import { existsSync, globSync, readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import { THINGS, whatIs } from './what';
import type { Thing } from './what';

const ALL = [
    'crm',
    'projects',
    'work',
    'timesheets',
    'planning',
    'rates',
    'quotes',
    'invoices',
    'expenses',
    'service_reports',
    'signoff',
    'dunning',
    'einvoice_inbound',
    'product',
    'servicedesk',
    'controlling',
    'automation_pro',
];
const things = Object.keys(THINGS) as Thing[];
/** The source of the Community edition has no commercial modules. */
const full = existsSync('ee/modules');
const texts = (locale: string): Record<string, string> =>
    Object.fromEntries(
        globSync([
            `lang/${locale}/*.json`,
            `modules/*/lang/${locale}/*.json`,
            `ee/modules/*/lang/${locale}/*.json`,
        ]).flatMap((file) =>
            Object.entries(
                JSON.parse(readFileSync(file, 'utf8')) as Record<
                    string,
                    string
                >,
            ).map(([key, text]) => [
                `${file.replace(/^.*[\\/]|\.json$/g, '')}:${key}`,
                text,
            ]),
        ),
    );

it('has a text for all it can say, in every language', () => {
    for (const locale of ['bs', 'en', 'de', 'fr', 'es', 'ar', 'fa']) {
        const known = texts(locale);

        for (const thing of things) {
            // With every module, and with only the one that has the thing.
            for (const on of [ALL, [THINGS[thing].module]]) {
                const { name, is, next, not } = whatIs(thing, on);

                if (
                    !full &&
                    !existsSync(`lang/${locale}/${name.split(':')[0]}.json`) &&
                    globSync(
                        `modules/*/lang/${locale}/${name.split(':')[0]}.json`,
                    ).length === 0
                ) {
                    continue;
                }

                for (const key of [name, is, ...(next ? [next] : []), ...not]) {
                    expect(known[key], `${locale} ${key}`).toBeTruthy();
                }
            }
        }
    }
});

it('names nothing of a module the company has switched off', () => {
    const without = (...off: string[]) => ALL.filter((m) => !off.includes(m));

    expect(whatIs('client', ALL).next).toBe('core:what.client.next_quotes');
    expect(whatIs('client', without('quotes')).next).toBe(
        'core:what.client.next_projects',
    );
    expect(whatIs('client', ['crm']).next).toBeNull();
    expect(whatIs('report', without('invoices'))).toMatchObject({
        next: 'core:what.report.next',
        not: [],
    });
    expect(whatIs('task', without('servicedesk', 'timesheets'))).toMatchObject({
        next: 'core:what.task.next',
        not: ['core:what.vs.package_task'],
    });
    expect(whatIs('project', without('product')).not).toEqual([]);
    expect(whatIs('expense', without('einvoice_inbound')).not).toEqual([]);
});

it('explains the thing of the main pages first in the guide, in each language', () => {
    const pages = globSync([
        'modules/*/resources/js/pages/*.vue',
        'ee/modules/*/resources/js/pages/*.vue',
    ]).flatMap((file) => {
        const [module, page] = file
            .replace(/\\/g, '/')
            .replace(/^ee\//, '')
            .replace(/^modules\/|\.vue$/g, '')
            .split('/resources/js/pages/');

        return [
            ...readFileSync(file, 'utf8').matchAll(
                /<(?:Heading|AboutThing)[^>]*?\s:?(?:about|thing)="([^"]+)"/g,
            ),
        ].flatMap(([, value]) =>
            // One name, or the names of a choice in quotes.
            (/'/.test(value)
                ? [...value.matchAll(/(?:\?|:)\s*'(\w+)'/g)].map((m) => m[1])
                : [value]
            ).map((thing) => ({ page: `${module}::${page}`, thing })),
        );
    });

    expect(new Set(pages.map((p) => p.page)).size).toBeGreaterThanOrEqual(
        full ? 18 : 12,
    );

    for (const locale of ['bs', 'en', 'de']) {
        const guide = readFileSync(`docs/user/${locale}/terms.md`, 'utf8');

        for (const { page, thing } of pages) {
            expect(things, page).toContain(thing);
            expect(guide).toMatch(
                new RegExp(`<!-- help: #${thing} [^>]*\\b${page}\\b[^>]*-->`),
            );
        }
    }
});
