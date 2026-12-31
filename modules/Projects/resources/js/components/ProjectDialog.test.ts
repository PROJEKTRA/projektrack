/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ProjectDialog from './ProjectDialog.vue';

/** What the form would have sent: the data after the dialog's transform. */
const sent = vi.hoisted(
    () =>
        [] as { method: string; url: string; data: Record<string, unknown> }[],
);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: Record<string, unknown>) => data;
            const send = (method: string) => (url: string) => {
                const data = Object.fromEntries(
                    Object.keys(values).map((key) => [key, form[key]]),
                );
                sent.push({ method, url, data: shape(data) });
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
                post: send('post'),
                put: send('put'),
            });

            return form;
        },
    };
});

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const meta = {
    companies: [{ value: 'c1', text: 'Beispiel GmbH' }],
    billingModels: ['fixed_price'],
    statuses: ['active'],
    currency: 'EUR',
    fields: [
        {
            id: 'f1',
            name: 'Cost centre',
            type: 'text',
            options: [],
            required: true,
            restricted: false,
            in_list: false,
        },
    ],
    can: {
        edit: true,
        money: false,
        members: false,
        contracts: false,
        wbs: false,
    },
};

const template = {
    key: 'website',
    own: false,
    name: 'Website',
    description: '',
    category: 'customer',
    billing_model: 'fixed_price',
    packages: [],
    milestones: 0,
    tasks: 0,
    rules: 0,
    days: 0,
    team: [],
};

function show(withTemplate: boolean) {
    return mount(ProjectDialog, {
        props: {
            meta,
            open: true,
            ...(withTemplate ? { template } : {}),
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    emits: ['submit', 'update:open'],
                    template:
                        '<form data-test="dialog" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
                CurrencyField: true,
                SelectField: true,
            },
        },
    });
}

describe('project dialog', () => {
    beforeEach(() => {
        sent.length = 0;
    });

    it('asks the own fields of the company also for a project from a template, and sends them (BL-104)', async () => {
        const w = show(true);
        const input = w.find('input[name="fields.f1"]');

        expect(input.exists()).toBe(true);
        expect(input.attributes('required')).toBeDefined();
        await input.setValue('K-1');
        await w.find('form').trigger('submit');

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('website');
        expect(sent[0].data.fields).toEqual({ f1: 'K-1' });
    });

    it('asks them for a plain project as before', async () => {
        const w = show(false);

        expect(w.find('input[name="fields.f1"]').exists()).toBe(true);
        await w.find('form').trigger('submit');
        expect(sent[0].data.fields).toEqual({ f1: '' });
    });
});

const existing = {
    id: 'p1',
    name: 'Alpha',
    company_id: 'c1',
    status: 'active',
    billing_model: 'fixed_price',
    currency: 'EUR',
    amber_percent: 80,
    start_date: null,
    end_date: null,
    fields: {},
};

describe('project dialog and the hour budget (BL-124)', () => {
    beforeEach(() => {
        sent.length = 0;
    });

    it.each([
        [false, false],
        [true, true],
    ])(
        'sends the hour budget of an existing project only with the permission (%s)',
        async (money, expected) => {
            const w = mount(ProjectDialog, {
                props: {
                    meta: { ...meta, can: { ...meta.can, money } },
                    project: existing as never,
                    open: true,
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
                        CurrencyField: true,
                        SelectField: true,
                    },
                },
            });

            expect(w.find('input[name="budget_minutes"]').exists()).toBe(
                expected,
            );
            await w.find('form').trigger('submit');
            expect('budget_minutes' in sent[0].data).toBe(expected);

            if (money) {
                // Six digits are no hours, and never 100000 minutes (S-1944).
                await w.find('input[name="budget_minutes"]').setValue('100000');
                await w.find('form').trigger('submit');
                expect(sent).toHaveLength(1);
                expect(
                    w
                        .find('input[name="budget_minutes"]')
                        .attributes('aria-invalid'),
                ).toBe('true');
            }
        },
    );
});
