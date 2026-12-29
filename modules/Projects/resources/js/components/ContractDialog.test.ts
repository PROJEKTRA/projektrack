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
                clearErrors: () => (form.errors = {}),
                setError: (errors: object) => (form.errors = errors),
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

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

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

function show(
    money: boolean,
    existing: boolean,
    currency: string | null = null,
) {
    return mount(ContractDialog, {
        props: {
            projectId: 'p1',
            types: ['time_and_material'],
            money,
            currency,
            open: true,
            contract: existing ? contract : null,
            clientRounding: { rounding: 30, minimum: 45 },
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

    it('sends money only for who may see values, and the warnings as numbers (S-1826)', async () => {
        const without = show(true, true);
        expect(without.find('input[name="budget_minor"]').exists()).toBe(false);
        await without.find('form').trigger('submit');
        expect(sent[0]).not.toHaveProperty('budget_minor');
        expect(sent[0].budget_warnings).toEqual([70, 90, 100]);

        const w = show(true, true, 'EUR');
        await w.find('input[name="budget_minor"]').setValue('12000,50');
        await w.find('input[name="budget_warnings"]').setValue(' 50, 80;x ');
        await w.find('form').trigger('submit');
        expect(sent[1]).toMatchObject({
            budget_minor: 1200050,
            budget_warnings: [50, 80, 'x'],
        });
        await w.find('input[name="budget_warnings"]').setValue('');
        await w.find('form').trigger('submit');
        expect(sent[2].budget_warnings).toEqual([]);
    });

    it('refuses what cannot be read at its field and sends nothing (S-1944)', async () => {
        const w = show(true, true, 'BAM');
        await w.find('input[name="budget_minor"]').setValue('12345678901');
        await w.find('input[name="budget_minutes"]').setValue('100000');
        await w.find('form').trigger('submit');
        expect(sent).toHaveLength(0);
        expect(w.findAll('input[aria-invalid="true"]')).toHaveLength(2);

        await w.find('input[name="budget_minor"]').setValue('1500');
        await w.find('input[name="budget_minutes"]').setValue('120');
        await w.find('form').trigger('submit');
        expect(sent[0]).toMatchObject({
            budget_minor: 150000,
            budget_minutes: 7200,
        });
    });

    it('makes a new contract as the client and keeps what one from before says (S-1836)', async () => {
        const fresh = show(false, false);
        await fresh.find('form').trigger('submit');
        expect(sent[0]).toMatchObject({
            rounding_minutes: '',
            minimum_minutes: '',
        });

        const old = show(false, true);
        await old.find('form').trigger('submit');
        expect(sent[1]).toMatchObject({
            rounding_minutes: '15',
            minimum_minutes: '0',
        });
    });
});
