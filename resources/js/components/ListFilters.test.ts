// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import ListFilters from './ListFilters.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

it('offers the direction of the order, and validity only where entries have one', () => {
    const names = (validity: boolean) => {
        const list = shallowMount(ListFilters, {
            props: {
                url: '/quotes',
                exportUrl: '/quotes/export',
                filters: {},
                statuses: [],
                companies: [],
                sorts: [],
                validity,
            },
            global: { mocks: { $t: (key: string) => key } },
        });

        return [
            ...list.findAllComponents(SelectField),
            ...list.findAllComponents(TextField),
        ].map(
            (field) =>
                field.attributes('name') ??
                (field.props() as { name?: string }).name,
        );
    };

    expect(names(true)).toEqual(
        expect.arrayContaining(['dir', 'valid_from', 'valid_to']),
    );
    expect(names(false)).toContain('dir');
    expect(names(false)).not.toContain('valid_from');
});

it('is not shown over a list that has nothing in it, unless a filter is in use (so it can be cleared)', () => {
    const form = (empty: boolean, filters: Record<string, string>) =>
        shallowMount(ListFilters, {
            props: {
                url: '/quotes',
                exportUrl: '/quotes/export',
                filters,
                statuses: [],
                companies: [],
                sorts: [],
                empty,
            },
            global: { mocks: { $t: (key: string) => key } },
        }).find('form');

    expect(form(true, {}).exists()).toBe(false);
    expect(form(true, { q: 'x' }).exists()).toBe(true);
    expect(form(false, {}).exists()).toBe(true);
});

it('sits in a card, as the brand wants for a box on a page', () => {
    const form = shallowMount(ListFilters, {
        props: {
            url: '/quotes',
            exportUrl: '/quotes/export',
            filters: {},
            statuses: [],
            companies: [],
            sorts: [],
        },
        global: { mocks: { $t: (key: string) => key } },
    }).find('form');

    expect(form.classes()).toContain('bg-card');
});
