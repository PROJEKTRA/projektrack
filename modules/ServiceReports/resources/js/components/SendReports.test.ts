/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const posted: unknown[] = [];
vi.mock('@inertiajs/vue3', () => ({
    useForm: () => {
        let change = () => ({});
        const form: Record<string, unknown> = reactive({
            errors: {},
            processing: false,
            transform: (f: () => Record<string, unknown>) => {
                change = f;

                return form;
            },
            post: () => posted.push(JSON.parse(JSON.stringify(change()))),
            clearErrors: () => {},
        });

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({
    t: (key: string, values: object) => `${key} ${JSON.stringify(values)}`,
}));
vi.mock('@/i18n/formats', () => ({
    formatDay: (day: string) => day,
    formatDate: (at: string) => at.slice(0, 10),
}));

import SendReports from './SendReports.vue';

const report = (id: string, more: object = {}) => ({
    id,
    label: id.toUpperCase(),
    project: 'P-1',
    from: '2026-06-01',
    to: '2026-06-30',
    with_amounts: false,
    sent: [],
    chosen: true,
    ...more,
});
const plan = {
    customers: [
        {
            id: 'c1',
            name: 'Muster',
            contacts: [1, 2, 3, 4, 5, 6].map((n) => `a${n}@m.test`),
            chosen: ['a1@m.test'],
            reports: [
                report('r1', { with_amounts: true }),
                report('r2', {
                    chosen: false,
                    sent: [
                        {
                            to: 'a1@m.test',
                            at: '2026-07-01T09:00:00Z',
                            status: 'sent',
                        },
                        {
                            to: 'a2@m.test',
                            at: '2026-07-01T09:00:00Z',
                            status: 'failed',
                        },
                    ],
                }),
            ],
        },
        {
            id: 'c2',
            name: 'Else',
            contacts: ['x@e.test', 'y@e.test'],
            chosen: [],
            reports: [report('r3')],
        },
    ],
    left_out: [{ label: 'R4', project: '', reason: 'draft' }],
};
const answer = vi.fn();
const open = () =>
    mount(SendReports, {
        props: { open: true, from: '2026-06-01', to: '2026-06-30' },
        global: {
            mocks: {
                $t: (key: string, values?: object) =>
                    values ? `${key} ${JSON.stringify(values)}` : key,
            },
            stubs: {
                FormDialog: {
                    props: ['processing'],
                    emits: ['submit'],
                    template:
                        '<form :data-off="processing" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
                TextField: {
                    props: ['name', 'errors'],
                    emits: ['update:modelValue'],
                    template:
                        '<b :data-field="name" @click="$emit(\'update:modelValue\', \'2026-05-01\')">{{ errors[name] }}</b>',
                },
            },
        },
    });

beforeEach(() => {
    posted.length = 0;
    answer.mockReset().mockResolvedValue({
        ok: true,
        json: () => Promise.resolve(plan),
    });
    vi.stubGlobal('fetch', answer);
});

describe('sending the reports of a period (S-1837)', () => {
    it('shows who gets what and sends only what is ticked for a contact', async () => {
        const w = open();
        expect(w.find('form').attributes('data-off')).toBe('true');
        await flushPromises();
        const ticked = (test: string) =>
            (w.find(`[data-test="${test}"]`).element as HTMLInputElement)
                .checked;
        expect(ticked('report-r1')).toBe(true);
        expect(ticked('report-r2')).toBe(false);
        expect(ticked('contact-a1@m.test')).toBe(true);
        expect(w.text()).toContain('send.with_amounts');
        expect(w.findAll('[data-test="sent-to"]').map((s) => s.text())).toEqual(
            [
                'service_reports:send.sent {"date":"2026-07-01","addresses":"a1@m.test"}',
                'service_reports:send.failed {"date":"","addresses":"a2@m.test"}',
            ],
        );
        expect(w.find('[data-test="not-sent"]').text()).toContain(
            'service_reports:send.reason.draft',
        );

        // Nobody is proposed at the second customer: it says so and is not sent.
        expect(w.findAll('[data-test="no-recipient"]')).toHaveLength(1);
        expect(w.find('[data-test="send-summary"]').text()).toContain(
            '{"customers":1,"reports":1,"mails":1}',
        );
        await w.find('[data-test="contact-y@e.test"]').setValue(true);
        expect(w.find('[data-test="no-recipient"]').exists()).toBe(false);
        await w.find('form').trigger('submit');
        expect(posted).toEqual([
            {
                mails: [
                    {
                        company_id: 'c1',
                        recipients: ['a1@m.test'],
                        report_ids: ['r1'],
                    },
                    {
                        company_id: 'c2',
                        recipients: ['y@e.test'],
                        report_ids: ['r3'],
                    },
                ],
            },
        ]);
    });

    it('takes no sixth address and cannot send nothing', async () => {
        const w = open();
        await flushPromises();
        for (const n of [2, 3, 4, 5]) {
            await w.find(`[data-test="contact-a${n}@m.test"]`).setValue(true);
        }

        expect(
            w.find('[data-test="contact-a6@m.test"]').attributes('disabled'),
        ).toBeDefined();
        await w.find('[data-test="report-r1"]').setValue(false);
        expect(w.find('[data-test="send-summary"]').exists()).toBe(false);
        expect(w.find('form').attributes('data-off')).toBe('true');
    });

    it('asks again for another period, keeps only the last answer and shows a refusal at its field', async () => {
        const w = open();
        await flushPromises();
        let late: (value: unknown) => void = () => {};
        answer.mockReturnValueOnce(new Promise((done) => (late = done)));
        await w.find('[data-field="period_from"]').trigger('click');
        answer.mockResolvedValueOnce({
            ok: false,
            json: () =>
                Promise.resolve({ errors: { period_to: ['Too many'] } }),
        });
        await w.find('[data-field="period_to"]').trigger('click');
        await flushPromises();
        late({ ok: true, json: () => Promise.resolve(plan) });
        await flushPromises();
        expect(String(answer.mock.calls[1][0])).toContain('2026-05-01');
        expect(w.find('[data-field="period_to"]').text()).toBe('Too many');
        expect(w.find('[data-test="customer-c1"]').exists()).toBe(false);
    });
});
