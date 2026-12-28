/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const calls: { how: string; url: string; data?: unknown }[] = [];
const page = vi.hoisted(() => ({ props: { errors: {} as object } }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    usePage: () => page,
    useForm: (data: Record<string, unknown>) => {
        let change = (all: Record<string, unknown>) => all;
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            transform: (f: typeof change) => {
                change = f;

                return form;
            },
            post: (url: string) =>
                calls.push({
                    how: 'post',
                    url,
                    data: change({
                        file: form.file,
                        company_id: form.company_id,
                        locale: form.locale,
                    }),
                }),
            delete: (url: string) => calls.push({ how: 'delete', url }),
            reset: () => {},
        });

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({
    t: (key: string, values?: object) =>
        values ? `${key} ${JSON.stringify(values)}` : key,
}));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (at: string) => at }));

import Templates from './Templates.vue';

const Field = {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: '<i />',
};
const row = {
    id: '01k0000000000000000000000a',
    company: 'Muster GmbH',
    locale: 'de',
    name: 'ours.docx',
    usable: true,
    saved_at: null,
};
const show = (templates: (typeof row)[]) =>
    mount(Templates, {
        props: {
            templates,
            placeholders: [
                { name: '${number}', meaning: 'The number', required: true },
            ],
            companies: [{ value: 'c1', text: 'Muster GmbH' }],
            languages: [
                { value: 'bs', text: 'bosanski' },
                { value: 'de', text: 'Deutsch' },
            ],
            locale: 'bs',
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FileDrop: Field },
        },
    });

describe('own templates of service reports (S-1850)', () => {
    beforeEach(() => {
        calls.length = 0;
        page.props.errors = {};
    });

    it('says before a file is chosen that the PDF keeps the look of the program', () => {
        const w = show([]);
        expect(w.get('[data-test="pdf-note"]').text()).toBe(
            'service_reports:template.pdf',
        );
        expect(w.text()).toContain('${number}');
        expect(w.find('[data-test="template-row"]').exists()).toBe(false);
    });

    it('starts from a template in the chosen language', async () => {
        const w = show([]);
        const link = () => w.get('[data-test="template-starter"]');
        expect(link().attributes('href')).toMatch(/\/starter\/bs$/);
        await w.get('select[name="starter"]').setValue('de');
        expect(link().attributes('href')).toMatch(/\/starter\/de$/);
    });

    it('saves a file for one customer in every language, only once a file is there', async () => {
        const w = show([]);
        const save = () => w.get('[data-test="template-save"]');
        expect(save().attributes('disabled')).toBeDefined();
        const file = new File(['x'], 'ours.docx');
        w.getComponent(Field).vm.$emit('update:modelValue', file);
        await w.get('select[name="company_id"]').setValue('c1');
        expect(save().attributes('disabled')).toBeUndefined();
        await w.get('form').trigger('submit');
        expect(calls).toEqual([
            {
                how: 'post',
                url: '/service-reports/templates',
                data: { file, company_id: 'c1', locale: null },
            },
        ]);
    });

    it('names for whom a template is, and offers no sample of a locked one', async () => {
        page.props.errors = { report: 'cannot be used' };
        const w = show([row, { ...row, id: 'b', usable: false }]);
        const [first, locked] = w.findAll('[data-test="template-row"]');
        expect(first.text()).toContain('Muster GmbH');
        expect(first.text()).toContain('Deutsch');
        expect(
            first.get('[data-test="template-sample"]').attributes('href'),
        ).toBe(`/service-reports/templates/${row.id}/sample`);
        expect(locked.find('[data-test="template-sample"]').exists()).toBe(
            false,
        );
        expect(locked.text()).toContain('service_reports:template.unusable');
        expect(w.text()).toContain('cannot be used');
    });

    it('asks with the names of the file and the customer before a template goes (review of 0.29, L11)', async () => {
        const ask = vi.spyOn(window, 'confirm').mockReturnValueOnce(false);
        const w = show([row, { ...row, id: 'b', company: null as never }]);
        const [first, all] = w.findAll('[data-test="template-remove"]');
        await first.trigger('click');
        expect(ask.mock.calls[0][0]).toBe(
            'service_reports:template.remove_question {"name":"ours.docx","customer":"Muster GmbH"}',
        );
        await all.trigger('click');
        expect(ask.mock.calls[1]?.[0]).toContain(
            'service_reports:template.all_customers',
        );
        expect(calls).toEqual([]);

        ask.mockReturnValueOnce(true);
        await first.trigger('click');
        expect(calls).toEqual([
            { how: 'delete', url: `/service-reports/templates/${row.id}` },
        ]);
    });
});
