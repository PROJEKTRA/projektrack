/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import HealthBadge from './HealthBadge.vue';

/*
 * docs/ux/brand.md: a status is never colour alone, it has an icon and a label, and blue is the colour of a
 * link and of the selected item, not of a state.
 */
describe('health badge', () => {
    const badge = (health: 'green' | 'amber' | 'red') =>
        mount(HealthBadge, {
            props: { health },
            global: { mocks: { $t: (key: string) => key } },
        });

    it.each([
        ['green', 'text-success'],
        ['amber', 'text-warning'],
        ['red', 'text-danger'],
    ] as const)(
        'shows %s with an icon, its label and the colour of the state',
        (health, colour) => {
            const wrapper = badge(health);

            expect(wrapper.find('svg').exists()).toBe(true);
            expect(wrapper.text()).toBe(`projects:health.${health}`);
            expect(wrapper.classes().join(' ')).toContain(colour);
            expect(wrapper.classes().join(' ')).not.toContain('text-primary');
        },
    );
});
