/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import ChoiceFilters from './ChoiceFilters.vue';

const got = vi.hoisted(() => [] as unknown[][]);
vi.mock('@inertiajs/vue3', () => ({
    router: { get: (...args: unknown[]) => got.push(args.slice(0, 2)) },
}));

it('puts a choice beside the others in the address, takes it out again and clears all (S-1852)', async () => {
    const field = (name: string) => ({
        name,
        label: name,
        options: [
            { value: '', text: 'All' },
            { value: 'x', text: 'X' },
        ],
    });
    const w = mount(ChoiceFilters, {
        props: {
            url: '/list',
            filters: { month: 'last', person: 'x' },
            fields: [field('person'), field('state')],
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    await w.get('[name="filter_state"]').setValue('x');
    await w.get('[name="filter_person"]').setValue('');
    await w.get('[data-test="clear-filters"]').trigger('click');
    expect(got).toEqual([
        ['/list', { month: 'last', person: 'x', state: 'x' }],
        ['/list', { month: 'last' }],
        ['/list', {}],
    ]);

    await w.setProps({ filters: {} });
    expect(w.find('[data-test="clear-filters"]').exists()).toBe(false);
});
