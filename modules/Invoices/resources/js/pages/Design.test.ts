// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import PdfPreview from '@/components/PdfPreview.vue';
import { Button } from '@/components/ui/button';
import DocumentLook from '../components/DocumentLook.vue';
import Design from './Design.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
// The page head needs a running app.
vi.mock('@inertiajs/vue3', async (load) => ({
    ...(await load<object>()),
    Head: { render: () => null },
}));
// A tablet held upright: the sample is the second step.
vi.mock('@vueuse/core', async (load) => ({
    ...(await load<object>()),
    useMediaQuery: () => ({ value: false, __v_isRef: true }),
}));

const design = {
    layout: 'classic',
    color: null,
    font: null,
    size: null,
    logo_position: null,
    logo_size: null,
    address_position: null,
    payment_qr: null,
    columns: ['description', 'quantity', 'unit_price', 'tax_rate', 'net'],
    intro: null,
    outro: null,
    fields: [],
    versions: [] as object[],
};
const choices = {
    layouts: ['classic'],
    font: [],
    size: [],
    logo_position: [],
    logo_size: [],
    address_position: [],
    payment_qr: ['generated', 'own'],
    columns: design.columns,
    field_types: [],
};
const mountWith = (payment_qr: string | null, qrImage: string | null = null) =>
    shallowMount(Design, {
        props: { design: { ...design, payment_qr }, choices, qrImage } as never,
        global: { mocks: { $t: (key: string) => key } },
    });

it('asks for a picture only when the own payment code is chosen (S-1745)', () => {
    expect(mountWith(null).find('[data-test="qr-own"]').exists()).toBe(false);
    expect(mountWith('generated').find('[data-test="qr-own"]').exists()).toBe(
        false,
    );

    const empty = mountWith('own');
    expect(empty.find('[data-test="qr-own"]').exists()).toBe(true);
    expect(empty.find('[data-test="qr-current"]').exists()).toBe(false);

    const filled = mountWith('own', 'data:image/png;base64,AAAA');
    expect(filled.get('[data-test="qr-current"]').attributes('src')).toBe(
        'data:image/png;base64,AAAA',
    );
    expect(filled.find('[data-test="qr-remove"]').exists()).toBe(true);
});

it('shows the sample of the choices on the screen, without the own fields (S-1704)', async () => {
    const page = mountWith('generated');
    expect(page.findComponent(PdfPreview).exists()).toBe(false);

    await page
        .findAllComponents(Button)
        .filter((b) => b.attributes('data-test') === 'dialog-step')[1]
        .trigger('click');

    const preview = page.findComponent(PdfPreview);
    expect(preview.props('url')).toContain('/invoices/design-sample');
    expect(preview.props('body')).toMatchObject({
        layout: 'classic',
        payment_qr: 'generated',
    });
    expect(preview.props('body')).not.toHaveProperty('fields');
});

it('lists the earlier versions and restores one or the default (S-1704)', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const page = shallowMount(Design, {
        props: {
            design: {
                ...design,
                versions: [
                    {
                        id: '01jg0000000000000000000000',
                        replaced_at: '2026-11-02T09:00:00+00:00',
                        by: 'Test Person',
                        options: { layout: 'modern' },
                    },
                ],
            },
            choices,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
    expect(page.text()).toContain('Test Person');
    expect(page.text()).toContain('invoices:settings.design_modern');

    for (const button of page.findAllComponents(Button)) {
        if (button.attributes('data-test')?.startsWith('restore-')) {
            await button.trigger('click');
        }
    }

    expect(post.mock.calls.map((call) => call[0])).toEqual([
        '/invoices/design/default',
        '/invoices/design/versions/01jg0000000000000000000000/restore',
    ]);
});

it('shows the header and footer text in the sample (S-1704)', async () => {
    const page = shallowMount(Design, {
        props: {
            design: {
                ...design,
                header_line: 'Family firm',
                footer_line: 'Member of the chamber',
            },
            choices,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
    // Texts of several lines.
    for (const id of ['header_line', 'footer_line']) {
        expect(page.get(`textarea#${id}`).attributes('maxlength')).toBe('200');
    }

    await page
        .findAllComponents(Button)
        .filter((b) => b.attributes('data-test') === 'dialog-step')[1]
        .trigger('click');

    expect(page.findComponent(PdfPreview).props('body')).toMatchObject({
        header_line: 'Family firm',
        footer_line: 'Member of the chamber',
    });
});

it('sets the look per document type and restores on the chosen one (S-1704)', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    post.mockClear();
    const none = {
        same: true,
        color: null,
        font: null,
        size: null,
        logo_position: null,
        logo_size: null,
    };
    const page = shallowMount(Design, {
        props: {
            design: {
                ...design,
                documents: { quotes: none, reports: none },
                versions: [
                    {
                        id: '01jg0000000000000000000000',
                        document: 'quotes',
                        replaced_at: '2026-11-02T09:00:00+00:00',
                        by: 'Test Person',
                        options: { same: true },
                    },
                ],
            },
            choices,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
    expect(page.text()).toContain(
        'invoices:design.for_quotes: invoices:design.look_same',
    );

    await page
        .findAllComponents(Button)
        .filter((b) => b.attributes('data-test') === 'for-quotes')[0]
        .trigger('click');
    // No sample of an invoice beside the look of a quote.
    expect(page.find('[data-test="design-sample"]').exists()).toBe(false);

    for (const button of page.findAllComponents(Button)) {
        const id = button.attributes('data-test') ?? '';
        if (id.startsWith('restore-')) {
            await button.trigger('click');
        }
    }
    expect(post.mock.calls.map((call) => call.slice(0, 2))).toEqual([
        ['/invoices/design/default', { document: 'quotes' }],
        [
            '/invoices/design/versions/01jg0000000000000000000000/restore',
            { document: 'quotes' },
        ],
    ]);
});

it('keeps the rows with a checkbox and the colour input high enough to touch', () => {
    const page = shallowMount(Design, {
        props: {
            design: {
                ...design,
                fields: [
                    {
                        key: 'a',
                        label: 'A',
                        type: 'text',
                        options: [],
                        print: true,
                    },
                ],
            },
            choices,
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
    const boxes = page.findAll('input[type="checkbox"]');
    expect(boxes).toHaveLength(2);
    for (const box of boxes) {
        expect(box.element.closest('label')?.className).toContain('min-h-10');
    }
    expect(page.get('#color').classes()).toContain('h-10');
});

it('keeps the look of quotes and reports when the invoice look is saved', async () => {
    const none = {
        same: true,
        color: null,
        font: null,
        size: null,
        logo_position: null,
        logo_size: null,
    };
    const documents = { quotes: none, reports: none };
    const page = shallowMount(Design, {
        props: { design: { ...design, documents }, choices } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
    const forms = () => page.findAllComponents(DocumentLook).map((c) => c.vm);
    const [quotes, reports] = forms();

    // What the server sends back after the invoice look was saved.
    await page.setProps({
        design: {
            ...design,
            color: '#112233',
            versions: [
                { id: 'v1', replaced_at: '2026-11-02', by: null, options: {} },
            ],
            documents: { quotes: { ...none }, reports: { ...none } },
        },
    } as never);
    expect(forms()[0]).toBe(quotes);
    expect(forms()[1]).toBe(reports);

    // A restored or saved quote look is made anew; reports stay.
    await page.setProps({
        design: {
            ...design,
            documents: { quotes: { ...none, same: false }, reports: none },
        },
    } as never);
    expect(forms()[0]).not.toBe(quotes);
    expect(forms()[1]).toBe(reports);
});

it('keeps keyboard focus on the row when a column is moved', async () => {
    const page = mount(Design, {
        attachTo: document.body,
        props: {
            design: { ...design, layout: 'classic' },
            choices,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Heading: true,
                SelectField: true,
                TextField: true,
                FileDrop: true,
                PdfPreview: true,
            },
        },
    });
    const arrows = (column: string) => {
        const up = page.get<HTMLButtonElement>(
            `[data-test="column-up-${column}"]`,
        ).element;

        return [up, up.nextElementSibling as HTMLButtonElement];
    };
    const press = async (button: HTMLButtonElement) => {
        button.focus();
        button.click();
        await flushPromises();
    };

    // To the top: the up arrow is off, so the down arrow takes over.
    await press(arrows('quantity')[0]);
    expect(document.activeElement).toBe(arrows('quantity')[1]);

    // To the bottom: the other way round.
    await press(arrows('tax_rate')[1]);
    expect(document.activeElement).toBe(arrows('tax_rate')[0]);

    // In between the pressed arrow stays.
    await press(arrows('quantity')[1]);
    expect(document.activeElement).toBe(arrows('quantity')[1]);
    page.unmount();
});
