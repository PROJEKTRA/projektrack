/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import ClientRounding from './ClientRounding.vue';

const put = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (values: Record<string, unknown>) =>
            reactive({ ...values, errors: {}, isDirty: true, put }),
    };
});

it('says what the company means and saves to the address of the server (S-1836)', async () => {
    const w = mount(ClientRounding, {
        props: {
            rounding: {
                rounding_minutes: 30,
                minimum_minutes: null,
                company: { rounding: 15, minimum: 20 },
                steps: [1, 15, 30],
                url: '/projects/rounding/c1',
            },
        },
        global: {
            mocks: {
                $t: (key: string, args?: { minutes: number }) =>
                    args ? `${key} ${args.minutes}` : key,
            },
            stubs: { FieldHint: true },
        },
    });
    const select = w.find('select');

    expect(select.element.value).toBe('30');
    expect(select.findAll('option').map((o) => o.text())).toEqual([
        'projects:rounding.as_company 15',
        '1',
        '15',
        '30',
    ]);
    expect(
        w.find('input[name="minimum_minutes"]').attributes('placeholder'),
    ).toBe('projects:rounding.as_company 20');
    await w.find('form').trigger('submit');
    expect(put.mock.calls[0][0]).toBe('/projects/rounding/c1');
});
