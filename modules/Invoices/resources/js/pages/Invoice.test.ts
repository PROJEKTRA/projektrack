// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { requestJson } from '@/lib/requestJson';
import PdfPreview from '@/components/PdfPreview.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import DraftEditor from '../components/DraftEditor.vue';
import LiveLines from '../components/LiveLines.vue';
import Invoice from './Invoice.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatsMeta: () => ({
        locale: 'en-GB',
        timeZone: 'UTC',
        datePattern: null,
    }),
    formatDay: (v: string) => v,
    formatMoney: (v: number) => String(v),
    fractionDigits: () => 2,
    numberLocale: () => 'en-GB',
    formatNumber: (v: number, digits = 0) =>
        digits ? v.toFixed(digits).replace('.', ',') : String(v),
}));
vi.mock('@/lib/requestJson', () => ({
    requestJson: vi.fn(async () => ({ ok: false, message: null })),
    xsrfToken: () => '',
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
                stubs: {
                    FormDialog: { template: '<div><slot /></div>' },
                    DraftEditor: { template: '<div><slot /></div>' },
                },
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
    // Once in the editor, which stands in place of the draft, once in the dialog of its own.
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
            stubs: { DraftEditor: { template: '<div><slot /></div>' } },
        },
    });
    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'edit-invoice')!
        .vm.$emit('click');
    await page.vm.$nextTick();
    const editor = page.findComponent(DraftEditor);
    const save = async (number?: string) => {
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
        editor.vm.$emit('save');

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

    const same = show({ currency_kept: null, client_currency: null });
    expect(button(same, 'currency')).toBeDefined();
    expect(button(same, 'currency-convert')).toBeUndefined();

    const other = show({ currency_kept: null, client_currency: 'BAM' });
    expect(other.find('[data-test="currency-notice"]').exists()).toBe(true);
    // Said again where the draft is checked before issuing, and tied to the button.
    expect(other.find('[data-test="warnings"]').text()).toContain(
        'invoices:currency_client',
    );
    expect(same.find('[data-test="warnings"]').exists()).toBe(false);
    expect(
        button(other, 'currency-convert')!.attributes('aria-describedby'),
    ).toBe(other.find('[data-test="currency-notice"]').attributes('id'));
    vi.mocked(requestJson).mockResolvedValueOnce({
        ok: true,
        data: {
            currency: 'BAM',
            rate: {
                from: 'EUR',
                to: 'BAM',
                rate: '1.95583',
                date: '2026-12-01',
            },
            restored: 1,
            converted: 2,
            before: { currency: 'EUR', net_minor: 100, gross_minor: null },
            after: { currency: 'BAM', net_minor: 196, gross_minor: 230 },
        },
    });
    button(other, 'currency-convert')!.vm.$emit('click');
    await flushPromises();
    // What it does stands there before it is done (S-1830); without a decided tax the amount before tax.
    const words = other.find('[data-test="conversion"]').text();
    expect(words).toContain('invoices:currency_rate');
    expect(words).toContain('invoices:currency_restored');
    expect(words).toContain('100');
    expect(words).toContain('230');
    expect(choice(other)[0].attributes('modelvalue')).toBe('BAM');
    // The dialog confirms a conversion by its name, not as "Save".
    expect(other.find('[save="invoices:currency_convert"]').exists()).toBe(
        true,
    );

    // An agreed price is said in the question.
    expect(other.find('[data-test="agreed"]').exists()).toBe(false);
    const agreed = show({
        currency_kept: null,
        client_currency: null,
        agreed: true,
    });
    expect(agreed.find('[data-test="agreed"]').exists()).toBe(true);

    // A draft from time keeps the place, without a choice.
    const fixed = show({ currency_kept: 'Time', client_currency: null });
    expect(button(fixed, 'currency')).toBeDefined();
    expect(choice(fixed)).toHaveLength(0);
});

it('previews what is typed in the editor, without saving it (S-1703)', async () => {
    const send = vi.spyOn(router, 'put').mockImplementation(() => {});
    send.mockClear();
    const page = shallowMount(Invoice, {
        props: {
            invoice: { ...invoice, status: 'draft', number: null },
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
            stubs: {
                DraftEditor: {
                    template: '<div><slot /><slot name="preview" /></div>',
                },
            },
        },
    });
    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'edit-invoice')!
        .vm.$emit('click');
    await page.vm.$nextTick();
    const preview = () =>
        page.findAllComponents(PdfPreview).find((p) => p.props('body'))!;
    expect(preview().props('url')).toContain(`${invoice.id}/draft-preview`);

    page.findComponent(LiveLines).vm.$emit('update:modelValue', [
        { description: 'Changed line' },
    ]);
    await page.vm.$nextTick();

    expect(preview().props('body')).toMatchObject({
        service_from: '2026-11-01',
        lines: [{ description: 'Changed line' }],
        po_number: null,
        ship_to: null,
    });
    expect(send).not.toHaveBeenCalled();
});

it('leads each problem to where it is solved (S-1824)', async () => {
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                status: 'draft',
                number: null,
                problems: [
                    { text: 'At the customer', url: '/crm/x', edit: false },
                    {
                        text: 'On the draft',
                        url: null,
                        edit: true,
                        field: 'draft.lines',
                    },
                    {
                        text: 'The currency',
                        url: null,
                        edit: true,
                        field: 'draft.currency',
                    },
                    { text: 'Nowhere', url: null, edit: false },
                ],
            },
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
            stubs: { DraftEditor: { template: '<div><slot /></div>' } },
        },
    });
    expect(
        page.findAll('[data-test="problem-link"]').map((l) => l.attributes()),
    ).toEqual([expect.objectContaining({ href: '/crm/x' })]);
    expect(page.findComponent(DraftEditor).exists()).toBe(false);
    const [draft, currency] = page.findAll('[data-test="problem-edit"]');
    // The editor has no field for the currency: its own window opens.
    await currency.trigger('click');
    expect(page.findComponent(DraftEditor).exists()).toBe(false);
    expect((page.vm as unknown as { dialog: string }).dialog).toBe('currency');
    await draft.trigger('click');
    expect(page.findComponent(DraftEditor).exists()).toBe(true);
});

it('saves what was typed before "Finish" runs the issue flow, and asks nothing while something is missing (S-1742)', async () => {
    const send = vi.spyOn(router, 'put').mockImplementation(() => {});
    send.mockClear();
    const open = async (texts: string[]) => {
        const page = shallowMount(Invoice, {
            props: {
                invoice: {
                    ...invoice,
                    status: 'draft',
                    number: null,
                    problems: texts.map((text) => ({
                        text,
                        url: null,
                        edit: false,
                    })),
                },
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
                stubs: { DraftEditor: { template: '<div><slot /></div>' } },
            },
        });
        page.findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'edit-invoice')!
            .vm.$emit('click');
        await page.vm.$nextTick();

        return page;
    };
    const editor = (page: Awaited<ReturnType<typeof open>>) =>
        page.findComponent(DraftEditor);
    const asked = (page: Awaited<ReturnType<typeof open>>) =>
        page.find('[title="invoices:finalize"]').attributes('open');

    // Nothing typed: nothing to save, the confirmation comes at once.
    const clean = await open([]);
    expect(asked(clean)).toBe('false');
    editor(clean).vm.$emit('finish');
    await clean.vm.$nextTick();
    expect(send).not.toHaveBeenCalled();
    expect(editor(clean).exists()).toBe(false);
    expect(asked(clean)).toBe('true');

    // Something typed: saved first, and the question only after the save.
    const typed = await open([]);
    typed
        .findComponent(LiveLines)
        .vm.$emit('update:modelValue', [{ description: 'New' }]);
    editor(typed).vm.$emit('finish');
    await typed.vm.$nextTick();
    expect(send).toHaveBeenCalledTimes(1);
    expect(asked(typed)).toBe('false');
    await (
        send.mock.calls[0][2] as unknown as { onSuccess: () => Promise<void> }
    ).onSuccess();
    await typed.vm.$nextTick();
    expect(asked(typed)).toBe('true');

    const missing = await open(['Fiscal receipt number']);
    editor(missing).vm.$emit('finish');
    await missing.vm.$nextTick();
    expect(editor(missing).exists()).toBe(false);
    expect(asked(missing)).toBe('false');
});

it('shows the number field in the editor, with the ways to the numbering and the design for who may change them (S-1742)', async () => {
    const editor = async (design: boolean) => {
        const page = shallowMount(Invoice, {
            props: {
                invoice: { ...invoice, status: 'draft', number: null },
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
                can: { create: true, finalize: false, design },
            } as never,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { DraftEditor: { template: '<div><slot /></div>' } },
            },
        });
        page.findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'edit-invoice')!
            .vm.$emit('click');
        await page.vm.$nextTick();

        return page;
    };

    const admin = await editor(true);
    expect(admin.get('[data-test="draft-number"]').text()).toContain(
        'invoices:editor.number_later',
    );
    // In a new tab, so nothing typed in the editor is lost.
    const numbering = admin.get('[data-test="number-settings"]');
    expect(numbering.attributes('href')).toMatch(
        /admin\/settings#settings-invoices$/,
    );
    expect(numbering.attributes('target')).toBe('_blank');
    expect(admin.get('[data-test="editor-design"]').attributes('href')).toMatch(
        /invoices\/design$/,
    );

    const clerk = await editor(false);
    expect(clerk.find('[data-test="draft-number"]').exists()).toBe(true);
    expect(clerk.find('[data-test="number-settings"]').exists()).toBe(false);
    expect(clerk.find('[data-test="editor-design"]').exists()).toBe(false);
});

it('keeps the term of payment in days and the due day in step in the editor (S-1742)', async () => {
    const send = vi.spyOn(router, 'put').mockImplementation(() => {});
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                status: 'draft',
                number: null,
                payment_days: null,
                client_payment_days: 14,
            },
            today: '2026-12-23',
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
            stubs: { DraftEditor: { template: '<div><slot /></div>' } },
        },
    });
    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'edit-invoice')!
        .vm.$emit('click');
    await page.vm.$nextTick();
    const editor = page.findComponent(DraftEditor);
    const field = (name: string) =>
        editor
            .findAllComponents(TextField)
            .find((f) => (f.attributes('name') ?? f.props('name')) === name)!;
    const type = async (name: string, value: string | number) => {
        field(name).vm.$emit('update:modelValue', value);
        await page.vm.$nextTick();
    };
    const sent = () => {
        editor.vm.$emit('save');

        return (send.mock.calls.at(-1)![1] as Record<string, unknown>)
            .payment_days;
    };

    // Empty: the term of the client, counted from today.
    expect(field('payment_days').props('modelValue')).toBe('');
    expect(field('due_date').props('modelValue')).toBe('2027-01-06');
    expect(sent()).toBeNull();

    await type('due_date', '2026-12-30');
    expect(field('payment_days').props('modelValue')).toBe(7);
    expect(sent()).toBe(7);

    await type('payment_days', 0);
    expect(field('due_date').props('modelValue')).toBe('2026-12-23');
    expect(sent()).toBe(0);
});

it('shows quantity and price of a line in the format of the person', () => {
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                lines: [
                    {
                        id: '1',
                        position: 1,
                        description: 'Work',
                        minutes: null,
                        quantity: '1.5000',
                        unit: 'piece',
                        unit_price: '60.0000',
                        net_minor: 9000,
                        discount_ppm: 0,
                        expense_id: null,
                    },
                ],
            },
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

    expect(page.text()).toContain('60,00');
    expect(page.text()).toContain('1,5');
    expect(page.text()).not.toMatch(/60\.0|1\.5/);
});

it('takes a partial credit in the format of the person, so 1,250 is not 1.25', async () => {
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                lines: [
                    {
                        id: '1',
                        position: 1,
                        description: 'Work',
                        minutes: null,
                        quantity: '1.0000',
                        unit: 'piece',
                        unit_price: '1250.0000',
                        net_minor: 125000,
                        discount_ppm: 0,
                        expense_id: null,
                    },
                ],
            },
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
            stubs: {
                FormDialog: { template: '<form><slot /></form>' },
                TextField: false,
                Input: false,
            },
        },
    });
    const field = page.get<HTMLInputElement>('input[name="lines.1"]');
    await field.setValue('1,250');
    await field.trigger('change');
    expect(field.element.value).toBe('1250');
});

it.each([
    ['email', 'paper'],
    ['portal', 'portal'],
    ['paper', 'paper'],
])(
    'lets an issued invoice be handed over also when the customer gets %s (review of 0.26)',
    async (channel, way) => {
        const page = shallowMount(Invoice, {
            props: {
                invoice,
                channel,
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
                stubs: {
                    FormDialog: {
                        props: ['title'],
                        template: '<div>{{ title }}<slot /></div>',
                    },
                },
            },
        });
        const button = page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'hand-over');
        expect(button).toBeDefined();
        button!.vm.$emit('click');
        await page.vm.$nextTick();
        expect(page.text()).toContain(`invoices:handover.${way}`);
        expect(page.text()).not.toContain('invoices:handover.email');
    },
);

// S-1823
it('shows the whole, each down payment less and what is left, and sends the chosen ones', async () => {
    const advance = (number: string, taken: boolean) => ({
        id: `id-${number}`,
        number,
        date: '2026-11-05',
        net_minor: 300,
        tax_minor: 0,
        gross_minor: 300,
        open_minor: 0,
        taken,
    });
    const page = shallowMount(Invoice, {
        props: {
            invoice: {
                ...invoice,
                status: 'draft',
                number: null,
                service_from: '2026-11-01',
                net_minor: 700,
                gross_minor: 700,
                total: { groups: [], net_minor: 1000, gross_minor: 1000 },
                advances: [advance('A-1', true), advance('A-2', false)],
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
            catalog: [],
            textBlocks: [],
            can: { create: true, finalize: true },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: { template: '<div><slot /></div>' },
                DraftEditor: { template: '<div><slot /></div>' },
            },
        },
    });
    expect(page.find('[data-test=whole]').text()).toBe('1000');
    expect(page.findAll('[data-test=less-down-payment]')).toHaveLength(1);
    expect(page.find('[data-test=less-down-payment]').text()).toContain('-300');
    expect(page.find('[data-test=gross]').text()).toBe('700');

    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'edit-invoice')!
        .vm.$emit('click');
    await page.vm.$nextTick();
    const boxes = page.findAll<HTMLInputElement>(
        '[data-test=down-payments] input',
    );
    expect(boxes.map((b) => b.element.checked)).toEqual([true, false]);
    await boxes[1].setValue(true);
    expect(page.findComponent(LiveLines).props('body')).toMatchObject({
        down_payments: ['id-A-1', 'id-A-2'],
    });
});

it('asks for a look at an address that is new for the customer, again after it was changed', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    post.mockClear();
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
            recipients: ['ana@customer.example'],
            deliveries: [
                {
                    id: 'd1',
                    kind: 'to',
                    recipient: 'old@customer.example',
                    status: 'failed',
                    at: null,
                    on: null,
                    reference: null,
                    by: null,
                    cleared: true,
                },
            ],
            can: { create: true, finalize: true },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
    page.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'send')!
        .vm.$emit('click');
    const other = () =>
        page
            .findAllComponents(TextField)
            .find((f) => f.attributes('name') === 'recipients_other')!;
    const submit = async () => {
        await page
            .findAll('form')
            .find((f) => f.html().includes('recipients_other'))!
            .trigger('submit');

        return post.mock.calls.at(-1)! as unknown as [
            string,
            Record<string, unknown>,
            { onError: (e: Record<string, string>) => void },
        ];
    };

    other().vm.$emit('update:modelValue', 'new@customer.example');
    await page.vm.$nextTick();
    expect(page.find('[data-test="new-address"]').exists()).toBe(false);
    const [, first, visit] = await submit();
    expect(first.confirmed_recipients).toEqual([]);
    visit.onError({ confirmed_recipients: 'new@customer.example' });
    await page.vm.$nextTick();
    await page.find('[data-test="address-checked"]').setValue(true);
    expect((await submit())[1].confirmed_recipients).toEqual([
        'ana@customer.example',
        'new@customer.example',
    ]);

    other().vm.$emit('update:modelValue', 'else@customer.example');
    await page.vm.$nextTick();
    // The box named the address before: a tick there must not stand for this one (review M-2).
    expect(page.find('[data-test="new-address"]').exists()).toBe(false);
    expect((await submit())[1].confirmed_recipients).toEqual([]);

    // A mail without its words and file is not sent again.
    expect(page.text()).toContain('invoices:send.cleared');
    expect(page.find('[data-test="retry-send"]').exists()).toBe(false);
});
