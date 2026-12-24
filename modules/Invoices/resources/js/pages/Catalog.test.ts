// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { useForm } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import Catalog from './Catalog.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', async (load) => {
    const { reactive } = await import('vue');

    return {
        ...(await load<object>()),
        usePage: () => ({ props: {} }),
        useForm: vi.fn((data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: vi.fn(),
                reset: vi.fn(),
                post: vi.fn(),
            }),
        ),
    };
});

beforeEach(() => vi.mocked(useForm).mockClear());

const mountPage = () =>
    shallowMount(Catalog, {
        props: {
            items: [],
            country: 'DE',
            rateClasses: ['standard'],
            currency: 'EUR',
            locale: 'en',
        },
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
        },
    });
type Upload = {
    file: File | null;
    preview: boolean;
    post: ReturnType<typeof vi.fn>;
};
/** The second form of the page is the one of the file. */
const upload = () =>
    vi
        .mocked(useForm)
        .mock.results.map((r) => r.value as unknown as Upload)
        .find((form) => 'preview' in form)!;
const dialog = (page: ReturnType<typeof mountPage>) =>
    page
        .findAllComponents(FormDialog)
        .find((d) => d.props('title') === 'invoices:catalog.import.title')!;

async function answer(failed: number) {
    const options = upload().post.mock.calls.at(-1)![1];
    options.onSuccess({
        flash: {
            catalogImport: {
                rows: 2,
                added: 0,
                failed,
                errors: failed
                    ? [{ row: 3, field: 'unit', message: 'No such unit' }]
                    : [],
            },
        },
    });
}

it('checks the file first and imports only one without errors (S-1739)', async () => {
    const page = mountPage();

    dialog(page).vm.$emit('submit');
    expect(upload().post).not.toHaveBeenCalled();

    page.findComponent(FileDrop).vm.$emit(
        'update:modelValue',
        new File(['x'], 'c.csv'),
    );
    await page.vm.$nextTick();
    expect(dialog(page).props('save')).toBe('invoices:catalog.import.check');

    dialog(page).vm.$emit('submit');
    expect(upload().preview).toBe(true);
    await answer(1);
    await page.vm.$nextTick();

    expect(page.get('[data-test="import-errors"]').text()).toContain(
        'No such unit',
    );
    expect(dialog(page).props('save')).toBe('invoices:catalog.import.check');

    page.findComponent(FileDrop).vm.$emit(
        'update:modelValue',
        new File(['y'], 'd.csv'),
    );
    await page.vm.$nextTick();
    expect(page.find('[data-test="import-errors"]').exists()).toBe(false);

    dialog(page).vm.$emit('submit');
    await answer(0);
    await page.vm.$nextTick();
    expect(dialog(page).props('save')).toBe('invoices:catalog.import.run');

    dialog(page).vm.$emit('submit');
    expect(upload().preview).toBe(false);
});

it('ignores the answer about a file that was replaced meanwhile', async () => {
    const page = mountPage();
    const choose = async (name: string) => {
        page.findComponent(FileDrop).vm.$emit(
            'update:modelValue',
            new File(['x'], name),
        );
        await page.vm.$nextTick();
    };
    page.get('[data-test="import-catalog"]').trigger('click');
    await choose('a.csv');
    dialog(page).vm.$emit('submit');
    await choose('b.csv');
    await answer(0);
    await page.vm.$nextTick();
    expect(dialog(page).props('save')).toBe('invoices:catalog.import.check');

    // Nor does an import that ends late close the dialog over the next file.
    dialog(page).vm.$emit('submit');
    expect(upload().preview).toBe(true);
    await answer(0);
    await page.vm.$nextTick();
    dialog(page).vm.$emit('submit');
    expect(upload().preview).toBe(false);
    await choose('c.csv');
    await answer(0);
    await page.vm.$nextTick();
    expect(dialog(page).props('open')).toBe(true);
    expect(dialog(page).props('save')).toBe('invoices:catalog.import.check');
});
