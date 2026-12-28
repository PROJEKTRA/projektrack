/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { expect, it } from 'vitest';

const pages = import.meta.glob(
    [
        './pages/**/*.vue',
        '../../modules/*/resources/js/pages/**/*.vue',
        '../../ee/modules/*/resources/js/pages/**/*.vue',
    ],
    { query: '?raw', import: 'default', eager: true },
) as Record<string, string>;

// A page prop of the same name replaces what every page shares: the accounting page lost its
// date fields when its list of file types was called `formats` (staging walk of 0.29.0).
it('keeps what all pages share out of the props of a page', () => {
    const middleware = readFileSync(
        'app/Http/Middleware/HandleInertiaRequests.php',
        'utf8',
    );
    const shared = new Set(
        [
            ...middleware
                .slice(middleware.indexOf('...parent::share($request)'))
                .matchAll(/^ {12}'(\w+)' =>/gm),
        ].map((match) => match[1]!),
    );
    // Keys of the array within `strings`, and the country of the company, which a page may repeat.
    ['locale', 'dir', 'version', 'url', 'country'].forEach((key) =>
        shared.delete(key),
    );
    expect(shared).toContain('formats');
    expect(Object.keys(pages).length).toBeGreaterThan(80);

    const taken = Object.entries(pages).flatMap(([file, source]) => {
        const props =
            /defineProps<\{([\s\S]*?)\n\}>\(\)/.exec(source)?.[1] ?? '';

        return [...props.matchAll(/^ {4}(\w+)\??:/gm)]
            .map((match) => match[1]!)
            .filter((name) => shared.has(name))
            .map((name) => `${file}: ${name}`);
    });

    expect(taken).toEqual([]);
});
