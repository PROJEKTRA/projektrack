// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { useForm } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import PdfPreview from '@/components/PdfPreview.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import QuoteForm from './QuoteForm.vue';

const wide = ref(true);
vi.mock('@vueuse/core', async (load) => ({
    ...(await load<object>()),
    useMediaQuery: () => wide,
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@inertiajs/vue3', async (load) => {
    const { reactive } = await import('vue');

    return {
        ...(await load<object>()),
        usePage: () => ({ props: {} }),
        useForm: vi.fn((data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                isDirty: false,
                data: () =>
                    Object.fromEntries(
                        Object.keys(data).map((key) => [
                            key,
                            (form as Record<string, unknown>)[key],
                        ]),
                    ),
                put: vi.fn(),
            });

            return form;
        }),
    };
});

beforeEach(() => {
    wide.value = true;
});

const line = {
    id: '01l',
    position: 1,
    kind: 'fixed',
    job_role_id: null,
    description: 'Line',
    quantity: '1',
    unit: 'flat',
    unit_price: '100',
    rate_class: 'standard',
    choice: 'included',
    discount: '0',
};

const editor = (status = 'draft', catalog?: unknown[]) =>
    shallowMount(QuoteForm, {
        props: {
            quoteId: '01quote',
            title: 'Rollout',
            version: {
                seen: 'abc',
                status,
                valid_until: '2026-12-05',
                discount: '0',
                intro: null,
                closing: null,
                lines: [line],
            },
            roles: [],
            costs: false,
            past: null,
            catalog,
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            renderStubDefaultSlot: true,
            // The shared editor renders its slots and steps for real.
            stubs: { EditorLayout: false, EditorPanes: false },
        },
    });
const steps = (page: ReturnType<typeof editor>) =>
    page
        .findAllComponents(Button)
        .filter((b) => b.attributes('data-test') === 'dialog-step');
/** Whether the fields are out of sight below 1024 px. */
const hidden = (page: ReturnType<typeof editor>) =>
    page
        .get('[data-test="quote-fields"]')
        .element.closest('.max-lg\\:hidden') !== null;
const field = (page: ReturnType<typeof editor>, name: string) =>
    page.findAllComponents(TextField).find((f) => f.props('name') === name)!;

it('previews what is typed beside the fields, without saving it (S-1703)', async () => {
    const page = editor();
    const preview = () => page.findComponent(PdfPreview);

    expect(preview().props('url')).toContain('01quote/draft-preview');
    expect(steps(page)).toHaveLength(0);

    field(page, 'lines.0.description').vm.$emit(
        'update:modelValue',
        'Changed line',
    );
    await page.vm.$nextTick();

    expect(preview().props('body')).toMatchObject({
        seen: 'abc',
        title: 'Rollout',
        lines: [{ description: 'Changed line' }],
    });
    expect(
        vi.mocked(useForm).mock.results.at(-1)!.value.put,
    ).not.toHaveBeenCalled();
});

// Below 1024 px the fields and the preview are used one after the other.
it('makes the preview a second step on a narrower screen and keeps the typed fields (S-1703)', async () => {
    wide.value = false;
    const page = editor();

    expect(page.findComponent(PdfPreview).exists()).toBe(false);
    expect(steps(page)).toHaveLength(2);

    steps(page)[1].vm.$emit('click');
    await page.vm.$nextTick();

    expect(page.findComponent(PdfPreview).exists()).toBe(true);
    expect(hidden(page)).toBe(true);

    steps(page)[0].vm.$emit('click');
    await page.vm.$nextTick();

    expect(page.findComponent(PdfPreview).exists()).toBe(false);
    expect(hidden(page)).toBe(false);
});

it('shows no preview while the next version of a sent quote is written (S-1703)', () => {
    wide.value = false;
    const page = editor('sent');

    expect(page.findComponent(PdfPreview).exists()).toBe(false);
    expect(steps(page)).toHaveLength(0);
});

it('puts a removed position back in one step, with what was typed', async () => {
    const page = editor();
    const button = (test: string) =>
        page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === test);

    field(page, 'lines.0.description').vm.$emit('update:modelValue', 'Typed');
    button('remove-line')!.vm.$emit('click');
    await page.vm.$nextTick();
    expect(field(page, 'lines.0.description')).toBeUndefined();

    button('undo-line')!.vm.$emit('click');
    await page.vm.$nextTick();
    expect(field(page, 'lines.0.description').props('modelValue')).toBe(
        'Typed',
    );
});

it('keeps Save in the bar at the top, also in the preview step', async () => {
    wide.value = false;
    const page = editor();
    const save = () =>
        page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'save-quote')!;

    steps(page)[1].vm.$emit('click');
    await page.vm.$nextTick();

    expect(save().element.closest('.sticky')).not.toBeNull();
    expect(save().element.closest('.max-lg\\:hidden')).toBeNull();
    expect(hidden(page)).toBe(true);
});

it('asks before the way back drops what was typed, as on an invoice draft (S-1703)', async () => {
    const ask = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const page = editor();
    const form = vi.mocked(useForm).mock.results.at(-1)!.value;
    const back = () =>
        page
            .findAllComponents(Button)
            .find((b) => b.attributes('data-test') === 'editor-back')!;

    form.isDirty = true;
    back().vm.$emit('click');
    expect(ask).toHaveBeenCalled();
    expect(page.emitted('close')).toBeUndefined();

    ask.mockReturnValue(true);
    back().vm.$emit('click');
    expect(page.emitted('close')).toHaveLength(1);
});

it('adds a line with the values of the chosen catalogue item and keeps its id (S-1739)', async () => {
    const item = {
        id: '01item',
        name: 'Licence',
        description: 'Licence, one seat',
        unit: 'piece',
        unit_price: '49.50',
        rate_class: 'reduced',
    };
    const page = editor('draft', [
        item,
        { ...item, id: '01hour', unit: 'hour', rate_class: 'standard' },
        { ...item, id: '01minus', unit_price: '-5' },
    ]);
    const picker = () =>
        page
            .findAllComponents(SelectField)
            .find((f) => f.props('name') === 'catalog_item')!;

    // A quote takes no negative price, so such an item is not offered.
    expect(picker().props('options')).toHaveLength(3);

    picker().vm.$emit('update:modelValue', '01item');
    await page.vm.$nextTick();
    picker().vm.$emit('update:modelValue', '01hour');
    await page.vm.$nextTick();

    const lines = (
        page.findComponent(PdfPreview).props('body') as {
            lines: Record<string, unknown>[];
        }
    ).lines;
    expect(lines).toHaveLength(3);
    expect(lines[0].catalog_item_id).toBeNull();
    expect(lines[1]).toMatchObject({
        id: null,
        kind: 'material',
        catalog_item_id: '01item',
        description: 'Licence, one seat',
        quantity: '1',
        unit: 'piece',
        unit_price: '49.50',
        rate_class: 'reduced',
    });
    expect(lines[2]).toMatchObject({ kind: 'hours', unit: 'hour' });
});

it('offers no catalogue without items', () => {
    const names = editor()
        .findAllComponents(SelectField)
        .map((f) => f.props('name'));

    expect(names).not.toContain('catalog_item');
});

// Save stands in the bar at the top: a refusal shown at the foot must be brought into view.
it('marks a refusal of the whole quote so that the editor brings it into view', async () => {
    const page = editor();
    const form = vi.mocked(useForm).mock.results.at(-1)!.value;
    expect(page.find('[data-test="quote-refused"]').exists()).toBe(false);

    form.errors.quote = 'Changed by someone else';
    await page.vm.$nextTick();

    expect(
        page.get('[data-test="quote-refused"]').attributes('aria-invalid'),
    ).toBe('true');
});

// The saved texts ask for two columns: in a grid they pushed the name of the field beside it.
it('keeps the name of a text above its field', () => {
    const area = editor().get('textarea[name="intro"]').element;

    expect(area.parentElement!.classList).toContain('flex-col');
    expect(area.parentElement!.classList).not.toContain('grid');
});
