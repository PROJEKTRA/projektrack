/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';

const sent: Record<string, unknown>[] = [];
const forms: { errors: Record<string, string> }[] = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { render: () => null },
    usePage: () => ({ props: { errors: {} } }),
    useForm: (data: Record<string, unknown>) => {
        let change = () => ({});
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            transform: (f: () => Record<string, unknown>) => {
                change = f;

                return form;
            },
            post: () => sent.push(change()),
            clearErrors: () => {},
        });
        forms.push(form as never);

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatDay: (day: string) => day }));
vi.mock('@/lib/chart', () => ({ hoursMinutes: String }));
vi.mock('@/lib/months', () => ({ monthChoices: () => [] }));

import Reports from './Reports.vue';

const Field = {
    props: ['name', 'modelValue', 'options'],
    emits: ['update:modelValue'],
    template: '<i :data-field="name" />',
};

describe('a report over several projects (S-1827)', () => {
    it('asks for a customer instead of a project and sends no project', async () => {
        const dates = { from: '2026-05-01', to: '2026-05-31' };
        const w = mount(Reports, {
            props: {
                reports: [],
                invoiceUrl: null,
                templatesUrl: null,
                filters: {},
                choices: { companies: [], projects: [] },
                saved: {
                    list: 'service_reports',
                    home: '',
                    tiles: true,
                    views: [],
                    opened: null,
                },
                today: '2026-06-05',
                maySend: false,
                projects: [
                    {
                        value: 'p1',
                        text: 'P-1',
                        company_id: 'c2',
                        amounts: true,
                        packages: [],
                        contracts: [],
                        people: [],
                    },
                ],
                companies: [
                    { value: 'c1', text: 'Muster' },
                    { value: 'c2', text: 'Beispiel' },
                ],
                looks: {
                    c2: {
                        columns: ['role'],
                        group: 'package',
                        order: 'date_desc',
                        locale: 'en',
                    },
                },
                languages: [{ value: 'en', text: 'English' }],
                people: [{ value: 'u1', text: 'Emir' }],
                ...dates,
                periods: { week: dates, month: dates, quarter: dates },
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: {
                    FormDialog: {
                        emits: ['submit'],
                        template:
                            '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                    },
                    Dialog: true,
                    Heading: true,
                    EmptyState: true,
                    PdfPreview: true,
                    TextField: true,
                    SelectField: Field,
                },
            },
        });
        const field = (name: string) =>
            w.findAllComponents(Field).find((f) => f.props('name') === name);

        expect(field('project_id')).toBeDefined();
        // The look kept for the customer of the project (S-1840); with amounts the package stays.
        const box = (name: string) =>
            w.find(`[data-test="${name}"]`).element as HTMLInputElement;
        expect(field('look.group')?.props('modelValue')).toBe('package');
        expect(field('look.locale')?.props('modelValue')).toBe('en');
        expect([
            box('look-user').checked,
            box('look-role').checked,
            box('look-package').checked,
            box('look-package').disabled,
        ]).toEqual([false, true, true, true]);
        // By person only while the names are there.
        const groups = () =>
            field('look.group')
                ?.props('options')
                .map((o: { value: string }) => o.value);
        expect(groups()).not.toContain('user');
        await w.find('[data-test="look-user"]').setValue(true);
        expect(groups()).toContain('user');
        expect(groups()).not.toContain('project');
        await w.find('[data-test="keep-look"]').setValue(true);
        field('scope')?.vm.$emit('update:modelValue', 'company');
        await nextTick();
        await nextTick();
        expect(field('project_id')).toBeUndefined();
        expect(field('scope_id')?.props('options')).toEqual([
            { value: 'c1', text: 'Muster' },
            { value: 'c2', text: 'Beispiel' },
        ]);
        await w.findAll('form')[1].trigger('submit');
        expect(sent[0]).toMatchObject({
            project_id: null,
            scope: 'company',
            scope_id: 'c1',
            with_amounts: true,
            // Another customer: its own look, and nothing to keep.
            look: {
                columns: ['user', 'package'],
                group: null,
                order: 'date',
                locale: null,
            },
            keep_look: false,
        });

        // Amounts one may not see in every project are refused, and it says so.
        forms.forEach((form) => (form.errors = { with_amounts: 'Not here' }));
        await nextTick();
        expect(w.text()).toContain('Not here');

        // Sending chooses its own reports: a filter that finds none hides nothing (QA of 0.28, L3).
        await w.setProps({ maySend: true });
        expect(w.find('[data-test="send-reports"]').exists()).toBe(false);
        await w.setProps({ filters: { status: 'draft' } });
        expect(w.find('[data-test="send-reports"]').exists()).toBe(true);
    });
});
