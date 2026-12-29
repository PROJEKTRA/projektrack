/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import Margin from '../../../modules/Rates/resources/js/pages/Margin.vue';
import Rates from '../../../modules/Rates/resources/js/pages/Rates.vue';

/*
 * BL-038 and S-0950: the rate of one entry before its approval, the end of a
 * job role, and the source of a frozen rate.
 */

type Form = Record<string, unknown> & { url?: string; sent?: unknown };

const forms: Form[] = [];

// Stand-ins for the Inertia components, not components of the app.
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent: define, reactive } = await import('vue');

    return {
        Head: define({ render: () => null }),
        Link: define({ render: () => null }),
        usePage: () => ({ props: { auth: { permissions: ['rates.manage'] } } }),
        router: { get: vi.fn(), post: vi.fn() },
        useForm: (data: Record<string, unknown>) => {
            const form: Form = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                reset: vi.fn(),
                transform: () => form,
                post(url: string) {
                    form.url = url;
                    form.sent = Object.fromEntries(
                        Object.keys(data).map((k) => [k, form[k]]),
                    );
                },
            });
            forms.push(form);

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({
    t: (id: string) => id,
    useStrings: () => ({ locale: ref('en') }),
}));
vi.mock('@/i18n/formats', () => ({
    formatsMeta: () => ({
        locale: 'en-GB',
        timeZone: 'UTC',
        datePattern: null,
    }),
    formatDay: (date: string) => date,
    formatNumber: (value: number, digits: number) => value.toFixed(digits),
    numberLocale: () => 'en-GB',
    formatMoney: (minor: number, currency: string) => `${minor} ${currency}`,
}));

/** The dialog without its portal: open shows the fields and a save button. */
const FormDialogStub = defineComponent({
    props: { open: Boolean, title: { type: String, default: '' } },
    emits: ['submit', 'update:open'],
    setup:
        (props, { slots, emit }) =>
        () =>
            props.open
                ? h('form', { 'data-dialog': props.title }, [
                      slots.default?.(),
                      h('button', {
                          type: 'button',
                          'data-test': 'dialog-save',
                          onClick: () => emit('submit'),
                      }),
                  ])
                : null,
});

let wrapper: VueWrapper | null = null;

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    forms.length = 0;
});

const global = {
    mocks: { $t: (id: string) => id },
    stubs: { FormDialog: FormDialogStub },
};

function formOf(field: string): Form {
    return forms.find((f) => field in f)!;
}

describe('the margin page', () => {
    const base = {
        from: '2026-11-01',
        to: '2026-11-30',
        can: true,
        rows: [],
    };

    it('names the source of each frozen sales rate', () => {
        wrapper = mount(Margin, {
            props: {
                ...base,
                entries: [
                    {
                        id: 'e1',
                        date: '2026-11-03',
                        user: 'Ana',
                        project: 'P-00001',
                        currency: 'EUR',
                        minutes: 60,
                        sales_minor: 9500,
                        cost_minor: 6000,
                        margin_minor: 3500,
                        source: 'contract',
                    },
                    {
                        id: 'e2',
                        date: '2026-11-04',
                        user: 'Ana',
                        project: 'P-00001',
                        currency: 'EUR',
                        minutes: 60,
                        sales_minor: null,
                        cost_minor: 6000,
                        margin_minor: null,
                        source: null,
                    },
                ],
            },
            global,
        });

        expect(
            wrapper.findAll('[data-test="source"]').map((s) => s.text()),
        ).toEqual(['rates:scope.contract', '']);
        expect(wrapper.find('[data-test="open"]').exists()).toBe(false);
    });

    it('sets the rate of an entry not approved yet with a reason', async () => {
        wrapper = mount(Margin, {
            props: {
                ...base,
                canOverride: true,
                open: [
                    {
                        id: 'o1',
                        date: '2026-11-05',
                        user: 'Ana',
                        project: 'P-00001',
                        currency: 'EUR',
                        minutes: 90,
                        status: 'submitted',
                        rate: null,
                        rate_currency: null,
                        reason: null,
                    },
                    {
                        id: 'o2',
                        date: '2026-11-06',
                        user: 'Ana',
                        project: 'P-00001',
                        currency: 'EUR',
                        minutes: 30,
                        status: 'draft',
                        rate: '150.0000',
                        rate_currency: 'BAM',
                        reason: 'Agreed special rate.',
                    },
                ],
            },
            global,
        });

        expect(wrapper.find('[data-test="rate-o1"]').text()).toBe(
            'rates:open.none',
        );
        expect(wrapper.find('[data-test="rate-o2"]').text()).toBe('150.00 BAM');

        // An existing rate opens with its values.
        await wrapper.find('[data-test="set-rate-o2"]').trigger('click');
        const form = formOf('reason');
        expect([form.rate, form.currency, form.reason]).toEqual([
            '150.0000',
            'BAM',
            'Agreed special rate.',
        ]);

        // A new one starts in the currency of the project.
        await wrapper.find('[data-test="set-rate-o1"]').trigger('click');
        expect([form.rate, form.currency, form.reason]).toEqual([
            '',
            'EUR',
            '',
        ]);
        await wrapper.find('input[name="rate"]').setValue('120,50');
        await wrapper
            .find('input[name="reason"]')
            .setValue('Agreed with the customer for the night shift.');
        await wrapper.find('[data-test="dialog-save"]').trigger('click');

        expect(form.url).toBe('/rates/entries/o1');
        expect(form.sent).toEqual({
            rate: '120.50',
            currency: 'EUR',
            reason: 'Agreed with the customer for the night shift.',
        });
    });

    it('shows that everything is approved', () => {
        wrapper = mount(Margin, {
            props: { ...base, canOverride: true, open: [] },
            global,
        });

        expect(wrapper.find('[data-test="open"]').text()).toContain(
            'rates:open.empty',
        );
    });
});

describe('the job roles of people', () => {
    const base = {
        rules: [],
        exchange: [],
        kinds: ['sales'],
        scopes: ['tenant'],
        choices: { job_role: [], user: [] },
        currency: 'EUR',
        today: '2026-11-05',
    };

    it('ends an open job role or brings a later end forward, never a past one', async () => {
        wrapper = mount(Rates, {
            props: {
                ...base,
                assignments: [
                    {
                        id: 'a1',
                        user: 'Ana',
                        role: 'Senior',
                        valid_from: '2026-01-01',
                        valid_to: null,
                    },
                    {
                        id: 'a2',
                        user: 'Ben',
                        role: 'Junior',
                        valid_from: '2026-01-01',
                        valid_to: '2026-12-31',
                    },
                    {
                        id: 'a3',
                        user: 'Ana',
                        role: 'Junior',
                        valid_from: '2025-01-01',
                        valid_to: '2025-12-31',
                    },
                ],
            },
            global,
        });

        expect(wrapper.find('[data-test="assignments"]').text()).toContain(
            'Senior',
        );
        expect(wrapper.find('[data-test="end-role-a2"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="end-role-a3"]').exists()).toBe(false);

        await wrapper.find('[data-test="end-role-a1"]').trigger('click');
        await wrapper
            .find('[data-dialog="rates:role.end"] input[name="valid_to"]')
            .setValue('2026-11-30');
        await wrapper
            .find('[data-dialog="rates:role.end"] [data-test="dialog-save"]')
            .trigger('click');

        const sent = forms.find((f) => f.url === '/rates/job-roles/a1/end');
        expect(sent?.sent).toEqual({ valid_to: '2026-11-30' });
    });

    it('says when nobody has a job role', () => {
        wrapper = mount(Rates, { props: { ...base, assignments: [] }, global });

        expect(wrapper.find('[data-test="assignments"]').text()).toContain(
            'rates:role.empty',
        );
    });

    it('says why the role buttons are off and keeps the one new-rate action in the empty card', () => {
        wrapper = mount(Rates, { props: { ...base, assignments: [] }, global });

        expect(wrapper.find('[data-test="role-needed"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="role-needed-project"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test="new-rate"]')).toHaveLength(1);
        expect(
            wrapper
                .get('[data-slot="empty-state"]')
                .find('[data-test="new-rate"]')
                .exists(),
        ).toBe(true);
    });
});

describe('missing values on the margin page', () => {
    it('says a missing value once in a banner and shows a dash in the cells', () => {
        wrapper = mount(Margin, {
            props: {
                from: '2026-11-01',
                to: '2026-11-30',
                can: true,
                rows: [],
                entries: [
                    {
                        id: 'e2',
                        date: '2026-11-04',
                        user: 'Ana',
                        project: 'P-00001',
                        currency: 'EUR',
                        minutes: 60,
                        sales_minor: null,
                        cost_minor: 6000,
                        margin_minor: null,
                        source: null,
                    },
                ],
            },
            global,
        });

        expect(wrapper.findAll('[data-test="missing-value"]')).toHaveLength(1);
        expect(wrapper.text()).not.toContain('rates:margin.unknown');
        expect(
            wrapper
                .findAll('[data-test="entries"] tbody td')
                .map((c) => c.text()),
        ).toContain('-');
    });
});

describe('the form of a new rate', () => {
    // S-1719: a general rate of a level hides the role rates of the levels below.
    it('says so for a client, project and contract, and not once a role is chosen', async () => {
        wrapper = mount(Rates, {
            props: {
                rules: [],
                exchange: [],
                kinds: ['sales'],
                scopes: ['tenant', 'company', 'project', 'contract'],
                choices: {
                    job_role: [{ value: 'r1', text: 'Senior' }],
                    user: [],
                    company: [],
                    project: [],
                    contract: [],
                },
                assignments: [],
                currency: 'EUR',
                today: '2026-11-05',
            },
            global,
        });
        await wrapper.get('[data-test="new-rate"]').trigger('click');
        const form = formOf('scope');
        const said = () =>
            wrapper!.find('[data-test="everybody-wins"]').exists();

        expect(said()).toBe(false);
        for (const scope of ['company', 'project', 'contract']) {
            form.scope = scope;
            await wrapper.vm.$nextTick();
            expect(said(), scope).toBe(true);
        }
        form.job_role_id = 'r1';
        await wrapper.vm.$nextTick();
        expect(said()).toBe(false);
    });
});
