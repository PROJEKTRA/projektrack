/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { beforeEach, expect, it, vi } from 'vitest';
import CostingDialog from './CostingDialog.vue';

const sent: {
    data: Record<string, unknown>;
    onSuccess: (p: unknown) => void;
}[] = [];

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        let change = (d: Record<string, unknown>) => d;
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            clearErrors: () => undefined,
            transform: (f: typeof change) => {
                change = f;

                return form;
            },
            post: (
                _: string,
                o: { onSuccess: (p: unknown) => Promise<void> },
            ) =>
                sent.push({
                    data: change({ file: form.file }),
                    onSuccess: o.onSuccess,
                }),
        });

        return form;
    },
}));
vi.mock('@/actions/Modules/Quotes/Http/QuoteController', () => ({
    default: { readCosting: { url: (id: string) => `/quotes/${id}/costing` } },
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string) => id,
    useStrings: () => ({ locale: 'en' }),
}));
vi.mock('@/i18n/formats', () => ({
    formatMoney: (minor: number) => `${minor / 100}`,
    formatNumber: (n: number, d: number) => n.toFixed(d),
}));

const change = (position: number, both: boolean) => ({
    key: `k${position}`,
    position,
    description: `Line ${position}`,
    both,
    taken: both ? null : true,
    fields: { unit_price: { from: '1.0000', to: '2.0000' } },
});
const answer = (changes: unknown[]) => ({
    flash: {
        costing: {
            seen: 'abc',
            version: 1,
            changes,
            extra: ['New work'],
            missing: [],
            unreadable: [],
            net_minor: { from: 100, to: 200 },
            cost_minor: { from: 0, to: 0 },
            cost_missing: false,
        },
    },
});

async function open() {
    const wrapper = mount(CostingDialog, {
        props: { open: true, quoteId: 'q', currency: 'EUR', version: 1 },
        global: {
            mocks: { $t: (id: string) => id },
            stubs: {
                FormDialog: {
                    props: ['save'],
                    emits: ['submit'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /><button>{{ save }}</button></form>',
                },
                FileDrop: {
                    emits: ['update:modelValue'],
                    template:
                        "<i data-file @click=\"$emit('update:modelValue', 'sheet')\" />",
                },
                SelectField: {
                    props: ['name'],
                    emits: ['update:modelValue'],
                    template:
                        '<i :data-select="name" @click="$emit(\'update:modelValue\', \'file\')" />',
                },
                InputError: true,
            },
        },
    });
    await wrapper.get('[data-file]').trigger('click');

    return wrapper;
}

beforeEach(() => {
    sent.length = 0;
});

it('shows the changes first and takes over what was shown', async () => {
    const wrapper = await open();
    await wrapper.get('form').trigger('submit');
    expect(sent[0].data).toEqual({ file: 'sheet', preview: true, take: {} });
    sent[0].onSuccess(answer([change(1, false)]));
    await flushPromises();
    expect(wrapper.get('[data-test="costing-change-1"]').text()).toContain(
        '2.00',
    );
    expect(wrapper.get('[data-test="costing-extra"]').text()).toContain(
        'New work',
    );
    await wrapper.get('form').trigger('submit');
    expect(sent[1].data).toEqual({
        file: 'sheet',
        preview: false,
        take: {},
        seen: 'abc',
    });
});

it('takes nothing over while a line changed in both is not decided', async () => {
    const wrapper = await open();
    await wrapper.get('form').trigger('submit');
    sent[0].onSuccess(answer([change(1, false), change(2, true)]));
    await flushPromises();
    await wrapper.get('form').trigger('submit');
    expect(sent[1].data.preview).toBe(true);
    // A choice asks for the totals that follow from it.
    await wrapper.get('[data-select="take.k2"]').trigger('click');
    expect(sent[2].data).toEqual({
        file: 'sheet',
        preview: true,
        take: { k2: 'file' },
    });
    await wrapper.get('form').trigger('submit');
    expect(sent[3].data.preview).toBe(false);
});
