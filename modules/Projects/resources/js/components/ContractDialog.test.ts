/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ContractDialog from './ContractDialog.vue';

const sent = vi.hoisted(() => [] as Record<string, unknown>[]);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: Record<string, unknown>) => data;
            const send = () => {
                const data = Object.fromEntries(
                    Object.keys(values).map((key) => [key, form[key]]),
                );
                sent.push(shape(data));
            };
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                processing: false,
                defaults: () => undefined,
                reset: () => undefined,
                clearErrors: () => undefined,
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                post: send,
                put: send,
            });

            return form;
        },
    };
});

const contract = {
    id: 'k1',
    number: 'SOW-1',
    contract_type: 'time_and_material',
    status: 'active',
    start_date: null,
    end_date: null,
    rounding_minutes: 15,
    minimum_minutes: 0,
};

function show(money: boolean, existing: boolean) {
    return mount(ContractDialog, {
        props: {
            projectId: 'p1',
            types: ['time_and_material'],
            money,
            open: true,
            contract: existing ? contract : null,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    emits: ['submit', 'update:open'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
                SelectField: true,
            },
        },
    });
}

describe('contract dialog and the hour budget (BL-124)', () => {
    beforeEach(() => {
        sent.length = 0;
    });

    it.each([
        [false, true, false],
        [true, true, true],
        [false, false, true],
    ])(
        'money %s, existing contract %s: sends the hour budget %s',
        async (money, existing, expected) => {
            const w = show(money, existing);

            expect(w.find('input[name="budget_minutes"]').exists()).toBe(
                expected,
            );
            await w.find('form').trigger('submit');
            expect('budget_minutes' in sent[0]).toBe(expected);
        },
    );
});
