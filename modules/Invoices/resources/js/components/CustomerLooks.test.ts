// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import CustomerLooks from './CustomerLooks.vue';

const { submit, remove } = vi.hoisted(() => ({
    submit: vi.fn(),
    remove: vi.fn(),
}));

vi.mock('@/i18n/strings', () => ({
    t: (key: string, values?: object) => `${key} ${JSON.stringify(values)}`,
}));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { delete: remove },
        useForm: (data: object) => {
            let shape = (values: object): object => values;
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: () => {},
                transform: (with_: typeof shape) => {
                    shape = with_;

                    return form;
                },
                submit: (target: { url: string }, options: object) =>
                    submit(target, shape(form), options, form),
            });

            return form;
        },
    };
});

const studio = {
    id: 'a1',
    name: 'Studio',
    customers: 3,
    layout: 'modern',
    color: '#112233',
    font: 'serif',
    size: null,
    logo_position: null,
    logo_size: null,
    header_line: 'North',
    footer_line: null,
};
const page = () =>
    mount(CustomerLooks, {
        props: {
            looks: [studio],
            layouts: [
                { value: 'classic', text: 'Classic' },
                { value: 'modern', text: 'Modern' },
            ],
            choices: {
                font: ['serif'],
                size: ['small'],
                logo_position: ['end'],
                logo_size: ['large'],
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

beforeEach(() => {
    submit.mockReset();
    remove.mockReset();
});

it('fills the form from the look that is changed, and sends empty choices as none (S-1853)', async () => {
    const w = page();
    expect(w.find('[data-test="look-form"]').exists()).toBe(false);
    await w.get('[data-test="look-edit-a1"]').trigger('click');
    expect(
        w.get<HTMLInputElement>('input[name="look_name"]').element.value,
    ).toBe('Studio');
    expect(w.get('a').attributes('href')).toContain('header_line=North');

    await w.get('[data-test="look-save"]').trigger('click');
    const [target, data, options] = submit.mock.calls[0];
    expect(target.url).toContain('/invoices/design/looks/a1');
    expect(data).toEqual({
        name: 'Studio',
        layout: 'modern',
        color: '#112233',
        font: 'serif',
        size: null,
        logo_position: null,
        logo_size: null,
        header_line: 'North',
        footer_line: null,
    });
    options.onSuccess();
    await flushPromises();
    expect(w.find('[data-test="look-form"]').exists()).toBe(false);
});

it('starts a new look empty, also after another was open (S-1853)', async () => {
    const w = page();
    await w.get('[data-test="look-edit-a1"]').trigger('click');
    submit.mockImplementation((_t, _d, options) => options.onSuccess());
    await w.get('[data-test="look-save"]').trigger('click');
    await w.get('[data-test="look-new"]').trigger('click');
    expect(
        w.get<HTMLInputElement>('input[name="look_name"]').element.value,
    ).toBe('');
    await w.get('input[name="look_name"]').trigger('keydown', { key: 'Enter' });
    expect(submit.mock.calls[1][0].url).toMatch(/\/invoices\/design\/looks$/);
    expect(submit.mock.calls[1][1]).toMatchObject({
        layout: 'classic',
        color: null,
    });
});

it('says how many customers have a look before it is deleted (S-1853)', async () => {
    const ask = vi.spyOn(window, 'confirm').mockReturnValueOnce(false);
    const w = page();
    await w.get('[data-test="look-delete-a1"]').trigger('click');
    expect(ask.mock.calls[0][0]).toContain('"count":3');
    expect(remove).not.toHaveBeenCalled();

    ask.mockReturnValueOnce(true);
    await w.get('[data-test="look-delete-a1"]').trigger('click');
    expect(remove.mock.calls[0][0]).toContain('/invoices/design/looks/a1');
});

it('closes the form of a look that is deleted, and keeps another one open (review of 0.29, L12)', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    remove.mockImplementation((_url, options) => options.onSuccess?.());
    const w = page();
    await w.get('[data-test="look-new"]').trigger('click');
    await w.get('[data-test="look-delete-a1"]').trigger('click');
    expect(w.find('[data-test="look-form"]').exists()).toBe(true);

    await w.get('[data-test="look-edit-a1"]').trigger('click');
    await w.get('[data-test="look-delete-a1"]').trigger('click');
    expect(w.find('[data-test="look-form"]').exists()).toBe(false);
});

it('sends a look once, however often Enter is pressed (review of 0.29, L12)', async () => {
    submit.mockImplementation((_target, _data, _options, form) => {
        form.processing = true;
    });
    const w = page();
    await w.get('[data-test="look-new"]').trigger('click');
    const name = w.get('input[name="look_name"]');
    await name.trigger('keydown', { key: 'Enter' });
    await name.trigger('keydown', { key: 'Enter' });
    expect(submit).toHaveBeenCalledTimes(1);
});
