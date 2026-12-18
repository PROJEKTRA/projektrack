/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AbsenceTabs from '../../../modules/Absences/resources/js/components/AbsenceTabs.vue';
import YearSwitch from '../../../modules/Absences/resources/js/components/YearSwitch.vue';

// Stand-in for the Inertia link, not a component of the app.
vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

describe('year switch', () => {
    it('shows the year between a step back and a step forward', () => {
        const w = mount(YearSwitch, {
            props: { year: 2026, href: (y: number) => `/year/${y}` },
            global: { mocks: { $t: (id: string) => id } },
        });

        expect(w.get('[data-test="year-shown"]').text()).toBe('2026');
        expect(w.get('[data-test="year-before"]').attributes('href')).toBe(
            '/year/2025',
        );
        expect(w.get('[data-test="year-after"]').attributes('href')).toBe(
            '/year/2027',
        );
    });
});

describe('absence tabs', () => {
    it('always has a tab for the page shown, so one is marked current', () => {
        const w = mount(AbsenceTabs, {
            props: {
                tabs: { request: true, approve: false, manage: false },
                current: 'overtime',
            },
            global: { mocks: { $t: (id: string) => id } },
        });

        expect(w.get('[aria-current="page"]').text()).toBe(
            'absences:tab.overtime',
        );
    });
});
