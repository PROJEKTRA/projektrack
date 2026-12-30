/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import PersonData from './PersonData.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    Head: { render: () => null },
}));

function page(left: string[], told: string[]) {
    return mount(PersonData, {
        props: {
            person: { id: 'p1', name: 'Lena', email: 'lena@example.com' },
            state: 'ready',
            open: [],
            left,
            told,
            keptUntil: null,
            reason: null,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

it('says what stays of a contact without calling it unfinished or asking for a reason (S-1982)', () => {
    const w = page([], ['The subject stays in time that was handed in.']);
    expect(w.find('[data-test="person-told"]').text()).toContain('handed in');
    expect(w.find('[data-test="person-left"]').exists()).toBe(false);
    expect(w.find('input[name="reason"]').exists()).toBe(false);
});

it('asks for a reason when something was left unfinished', () => {
    const w = page(['Not solved yet: R-1'], []);
    expect(w.find('[data-test="person-told"]').exists()).toBe(false);
    expect(w.find('input[name="reason"]').exists()).toBe(true);
});
