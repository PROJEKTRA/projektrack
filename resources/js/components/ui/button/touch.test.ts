/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import { buttonVariants } from './index';

/*
 * docs/ux/brand.md section 8: 40 x 40 px on touch. Every size that is smaller on a mouse grows on a
 * finger (coarse pointer), so a tablet user never has to hit a 32 px button.
 */
describe('touch targets', () => {
    it.each(['default', 'sm', 'icon', 'icon-sm'] as const)(
        'the %s button is 40 px on a coarse pointer',
        (size) => {
            const classes = buttonVariants({ size });

            expect(classes).toMatch(/pointer-coarse:(h|size)-10/);
        },
    );

    it('the tabs of a module have room for a finger', () => {
        const tabs = readFileSync(
            'resources/js/components/ModuleTabs.vue',
            'utf8',
        );

        expect(tabs).toContain('pointer-coarse:py-3');
    });
});
