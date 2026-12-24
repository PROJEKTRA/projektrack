// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { useForm } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import ImportDialog from './ImportDialog.vue';

vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    useStrings: () => ({ locale: ref('bs') }),
}));
vi.mock('@inertiajs/vue3', async (load) => {
    const { reactive } = await import('vue');

    return {
        ...(await load<object>()),
        useForm: vi.fn((data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                post: vi.fn(),
                sent: null as unknown,
                transform: (change: (d: unknown) => unknown) => {
                    form.sent = change(form);

                    return form;
                },
            });

            return form;
        }),
    };
});

type Upload = {
    sent: {
        file: File;
        preview: boolean;
        mapping?: Record<string, string>;
    } | null;
    post: ReturnType<typeof vi.fn>;
};
const upload = () =>
    vi.mocked(useForm).mock.results.at(-1)!.value as unknown as Upload;

const mountDialog = (contacts = true) =>
    shallowMount(ImportDialog, {
        props: { open: true, meta: { can: { contacts } } } as never,
        global: {
            mocks: {
                $t: (key: string, values?: object) =>
                    key + (values ? JSON.stringify(values) : ''),
            },
            renderStubDefaultSlot: true,
        },
    });
type Page = ReturnType<typeof mountDialog>;
const save = (page: Page) => page.findComponent(FormDialog).props('save');
const send = (page: Page) => page.findComponent(FormDialog).vm.$emit('submit');
const field = (page: Page, name: string) =>
    page
        .findAllComponents(SelectField)
        .find((s) => s.props('name') === `mapping.${name}`);

async function choose(page: Page, name = 'c.csv') {
    page.findComponent(FileDrop).vm.$emit(
        'update:modelValue',
        new File(['x'], name),
    );
    await page.vm.$nextTick();
}

async function answer(page: Page, more: object = {}) {
    await upload()
        .post.mock.calls.at(-1)![1]
        .onSuccess({
            flash: {
                companyImport: {
                    rows: 3,
                    tax_statuses: { domestic: 1 },
                    tax_assumed: 1,
                    new: 1,
                    double: 1,
                    failed: 1,
                    columns: ['Naziv', 'Ulica', 'Mjesto'],
                    mapping: { name: 0, line1: 1, city: 2 },
                    items: [
                        {
                            row: 4,
                            status: 'error',
                            name: 'Bad',
                            city: '',
                            country_code: 'BA',
                            tax_status: 'domestic',
                            messages: ['No street'],
                        },
                        {
                            row: 3,
                            status: 'double',
                            name: 'Known',
                            city: 'Zenica',
                            country_code: 'BA',
                            tax_status: 'domestic',
                            messages: ['Belongs to C-1'],
                        },
                        {
                            row: 2,
                            status: 'new',
                            name: 'Fresh',
                            city: 'Travnik',
                            country_code: 'BA',
                            tax_status: 'domestic',
                            messages: [],
                        },
                    ],
                    ...more,
                },
            },
        });
    await page.vm.$nextTick();
}

beforeEach(() => vi.mocked(useForm).mockClear());

it('checks the file, shows the rows with their reasons and then imports the new ones (S-1753)', async () => {
    const page = mountDialog();
    send(page);
    expect(upload().post).not.toHaveBeenCalled();

    await choose(page);
    expect(save(page)).toBe('crm:import.check');
    send(page);
    // The first check leaves it to the server to know the columns.
    expect(upload().sent).toMatchObject({ preview: true });
    expect(upload().sent).not.toHaveProperty('mapping');

    await answer(page);
    const text = page.get('[data-test="import-result"]').text();
    for (const part of [
        'No street',
        'Belongs to C-1',
        'Fresh',
        'Bosna i Hercegovina',
        'crm:tax.domestic',
        'crm:import.skipped',
        '{"rows":3,"new":1,"double":1,"failed":1}',
        'crm:import.tax_assumed{"count":1}',
        'crm:tax.domestic: 1',
    ]) {
        expect(text).toContain(part);
    }
    expect(save(page)).toBe('crm:import.run{"count":1}');

    send(page);
    expect(upload().sent).toMatchObject({
        preview: false,
        mapping: { name: '0', line1: '1', city: '2', vat_id: '' },
    });
    await upload().post.mock.calls.at(-1)![1].onSuccess({ flash: {} });
    expect(page.emitted('update:open')).toEqual([[false]]);
});

it('checks again after another column or another file was chosen', async () => {
    const page = mountDialog();
    await choose(page);
    send(page);
    await answer(page);

    field(page, 'legal_name')!.vm.$emit('update:modelValue', '2');
    await page.vm.$nextTick();
    expect(page.find('[data-test="import-result"]').exists()).toBe(false);
    expect(save(page)).toBe('crm:import.check');
    send(page);
    expect(upload().sent).toMatchObject({
        preview: true,
        mapping: { legal_name: '2' },
    });

    await answer(page);
    await choose(page, 'other.csv');
    expect(page.find('[data-test="import-columns"]').exists()).toBe(false);
    send(page);
    expect(upload().sent).toMatchObject({ preview: true });
    expect(upload().sent).not.toHaveProperty('mapping');
});

it('asks for the columns every client needs before it shows rows', async () => {
    const page = mountDialog();
    await choose(page);
    send(page);
    await answer(page, { mapping: { name: 0 }, new: 0, failed: 3 });

    expect(page.get('[data-test="import-missing"]').text()).toContain(
        'crm:field.line1, crm:field.city',
    );
    expect(page.find('[data-test="import-result"]').exists()).toBe(false);
    expect(
        page.get('[data-test="import-columns"]').attributes('open'),
    ).toBeDefined();
    expect(save(page)).toBe('crm:import.check');
});

it('imports nothing when no row is new, and offers contacts only to who may enter them', async () => {
    const page = mountDialog(false);
    await choose(page);
    send(page);
    await answer(page, { new: 0 });

    expect(save(page)).toBe('crm:import.check');
    expect(field(page, 'name')).toBeDefined();
    expect(field(page, 'email')).toBeUndefined();
});

it('ignores the answer about a file that was replaced meanwhile', async () => {
    const page = mountDialog();
    await choose(page, 'a.csv');
    send(page);
    await choose(page, 'b.csv');
    await answer(page);

    expect(page.find('[data-test="import-columns"]').exists()).toBe(false);
    expect(save(page)).toBe('crm:import.check');
    send(page);
    expect(upload().sent).toMatchObject({ preview: true });
    expect(upload().sent).not.toHaveProperty('mapping');

    // Nor does an import that ends late close the dialog over the next file.
    await answer(page);
    send(page);
    expect(upload().sent).toMatchObject({ preview: false });
    await choose(page, 'c.csv');
    await upload().post.mock.calls.at(-1)![1].onSuccess({ flash: {} });
    expect(page.emitted('update:open')).toBeUndefined();
});
