// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import FormDialog from '@/components/FormDialog.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import Invoice from './Invoice.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
    formatNumber: (v: number) => String(v),
}));
vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));

const invoice = {
    id: '01m9tesfy87850wf1hwsjbwp0w',
    number: 'INV-1',
    kind: 'invoice',
    status: 'finalized',
    company: 'Customer',
    currency: 'EUR',
    service_from: '2026-11-01',
    service_to: '2026-11-30',
    lines: [],
    groups: [],
    net_minor: 100,
    tax_minor: 0,
    gross_minor: 100,
    open_minor: 100,
    overdue_days: 0,
    problems: [],
    notices: [],
    cancels: null,
    cancelled_by: null,
    credits: null,
    credit_notes: [],
    discount_ppm: 0,
    discount_minor: 0,
    ship_to: null,
    payments: [],
};

it('starts every mail empty, so nothing abandoned is sent with the next one', async () => {
    const page = shallowMount(Invoice, {
        props: {
            invoice,
            today: '2026-12-01',
            currencies: ['EUR'],
            country: 'DE',
            confirmed: true,
            expenses: [],
            hasXml: false,
            cases: [],
            fields: [],
            fieldValues: {},
            sealedFields: [],
            recipients: [],
            deliveries: [],
            can: { create: true, finalize: true },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });
    const open = () =>
        page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'send')!
            .vm.$emit('click');
    const field = (name: string) =>
        page
            .findAllComponents(TextField)
            .find((f) => (f.attributes('name') ?? f.props('name')) === name)!;

    open();
    field('subject').vm.$emit('update:modelValue', 'Abandoned');
    field('cc').vm.$emit('update:modelValue', 'boss@client.example');
    await page.vm.$nextTick();
    expect(field('subject').props('modelValue')).toBe('Abandoned');

    open();
    await page.vm.$nextTick();
    expect(field('subject').props('modelValue')).toBe('');
    expect(field('cc').props('modelValue')).toBe('');
});

it('edits the fiscal receipt number of a draft in the editor, for who may issue', async () => {
    const mount = (finalize: boolean) =>
        shallowMount(Invoice, {
            props: {
                invoice: {
                    ...invoice,
                    status: 'draft',
                    number: null,
                    fiscal_reference: 'FR-TEST-1',
                },
                today: '2026-12-01',
                currencies: ['EUR'],
                country: 'DE',
                confirmed: false,
                expenses: [],
                hasXml: false,
                cases: [],
                fields: [],
                fieldValues: {},
                sealedFields: [],
                recipients: [],
                deliveries: [],
                can: { create: true, finalize },
            } as never,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { FormDialog: { template: '<div><slot /></div>' } },
            },
        });
    const field = (page: ReturnType<typeof mount>) =>
        page
            .findAllComponents(TextField)
            .filter(
                (f) =>
                    (f.attributes('name') ?? f.props('name')) ===
                    'fiscal_reference',
            );

    const issuer = mount(true);
    issuer
        .findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'edit-invoice')!
        .vm.$emit('click');
    await issuer.vm.$nextTick();
    // Once in the editor, once in the dialog of its own.
    expect(field(issuer).map((f) => f.props('modelValue'))).toContain(
        'FR-TEST-1',
    );
    expect(field(issuer)).toHaveLength(2);
    expect(field(mount(false))).toHaveLength(1);
});

it('sends the fiscal receipt number only when it was changed in the editor', async () => {
    const send = vi.spyOn(router, 'put').mockImplementation(() => {});
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                status: 'draft',
                number: null,
                fiscal_reference: 'FR-TEST-1',
            },
            today: '2026-12-01',
            currencies: ['EUR'],
            country: 'DE',
            confirmed: false,
            expenses: [],
            hasXml: false,
            cases: [],
            fields: [],
            fieldValues: {},
            sealedFields: [],
            recipients: [],
            deliveries: [],
            can: { create: true, finalize: true },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { FormDialog: { template: '<div><slot /></div>' } },
        },
    });
    const save = async (number?: string) => {
        page.findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'edit-invoice')!
            .vm.$emit('click');
        await page.vm.$nextTick();
        const editor = page
            .findAllComponents(FormDialog)
            .find(
                (d) =>
                    (d.attributes('title') ?? d.props('title')) ===
                    'invoices:edit',
            )!;
        if (number !== undefined) {
            editor
                .findAllComponents(TextField)
                .find(
                    (f) =>
                        (f.attributes('name') ?? f.props('name')) ===
                        'fiscal_reference',
                )!
                .vm.$emit('update:modelValue', number);
        }
        editor.vm.$emit('submit');

        return send.mock.calls.at(-1)![1] as Record<string, unknown>;
    };

    expect((await save()).fiscal_reference).toBeUndefined();
    expect((await save('FR-TEST-2')).fiscal_reference).toBe('FR-TEST-2');
});

it('shows the currency of a draft beside the amounts, with a notice when the client has another (S-1705)', async () => {
    const show = (more: Record<string, unknown>) =>
        shallowMount(Invoice, {
            props: {
                invoice: {
                    ...invoice,
                    status: 'draft',
                    number: null,
                    ...more,
                },
                today: '2026-12-01',
                currencies: ['EUR', 'BAM'],
                country: 'DE',
                confirmed: true,
                expenses: [],
                hasXml: false,
                cases: [],
                fields: [],
                fieldValues: {},
                sealedFields: [],
                recipients: [],
                deliveries: [],
                can: { create: true, finalize: true },
            } as never,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { FormDialog: { template: '<div><slot /></div>' } },
            },
        });
    const button = (page: ReturnType<typeof show>, id: string) =>
        page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === id);
    const choice = (page: ReturnType<typeof show>) =>
        page.findAll('select-field-stub[name="currency"]');

    const same = show({ currency_fixed: false, client_currency: null });
    expect(button(same, 'currency')).toBeDefined();
    expect(button(same, 'currency-convert')).toBeUndefined();

    const other = show({ currency_fixed: false, client_currency: 'BAM' });
    expect(other.find('[data-test="currency-notice"]').exists()).toBe(true);
    // Said again where the draft is checked before issuing, and tied to the button.
    expect(other.find('[data-test="warnings"]').text()).toContain(
        'invoices:currency_client',
    );
    expect(same.find('[data-test="warnings"]').exists()).toBe(false);
    expect(
        button(other, 'currency-convert')!.attributes('aria-describedby'),
    ).toBe(other.find('[data-test="currency-notice"]').attributes('id'));
    button(other, 'currency-convert')!.vm.$emit('click');
    await other.vm.$nextTick();
    expect(choice(other)[0].attributes('modelvalue')).toBe('BAM');
    // The dialog confirms a conversion by its name, not as "Save".
    expect(other.find('[save="invoices:currency_convert"]').exists()).toBe(
        true,
    );

    // A draft from time keeps the place, without a choice.
    const fixed = show({ currency_fixed: true, client_currency: null });
    expect(button(fixed, 'currency')).toBeDefined();
    expect(choice(fixed)).toHaveLength(0);
});

it('shows the second currency as saved when saving it did not happen', async () => {
    const send = vi.spyOn(router, 'put').mockImplementation(() => {});
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                status: 'draft',
                number: null,
                currency: 'BAM',
                second_currency: null,
                second_currency_offered: true,
            },
            today: '2026-12-01',
            currencies: ['BAM', 'EUR'],
            country: 'BA',
            confirmed: false,
            expenses: [],
            hasXml: false,
            cases: [],
            fields: [],
            fieldValues: {},
            sealedFields: [],
            recipients: [],
            deliveries: [],
            can: { create: true, finalize: true },
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
    const box = page.find<HTMLInputElement>('[data-test="second-currency"]');

    await box.setValue(true);
    expect(send.mock.calls.at(-1)![1]).toEqual({ second_currency: 'EUR' });
    // The request ends without a new saved value: offline, expired or refused.
    const options = send.mock.calls.at(-1)![2] as {
        onFinish: (visit: unknown) => void;
    };
    options.onFinish({});

    expect(box.element.checked).toBe(false);
    send.mockRestore();
});
