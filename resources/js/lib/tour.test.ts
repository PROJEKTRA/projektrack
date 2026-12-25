/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import { TOURS } from './tour';

it('points only at elements that exist, with texts that exist', () => {
    const texts = JSON.parse(readFileSync('lang/en/core.json', 'utf8'));

    for (const tour of TOURS) {
        expect(texts).toHaveProperty([tour.title.replace('core:', '')]);

        for (const step of tour.steps) {
            const [module, page] = step.page.split('::');
            const folder = `modules/${module}/resources/js`;
            const source =
                readFileSync(`${folder}/pages/${page}.vue`, 'utf8') +
                (existsSync(`${folder}/components`)
                    ? readdirSync(`${folder}/components`)
                          .filter((name) => name.endsWith('.vue'))
                          .map((name) =>
                              readFileSync(
                                  `${folder}/components/${name}`,
                                  'utf8',
                              ),
                          )
                          .join('')
                    : '');
            const name = /"(.+)"/.exec(step.target)?.[1] ?? '?';
            expect(source).toMatch(
                new RegExp(
                    `data-test="\`?${name}${step.target.includes('^=') ? '' : '"'}`,
                ),
            );
            expect(texts).toHaveProperty([step.text.replace('core:', '')]);
        }
    }
});
