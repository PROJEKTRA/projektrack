// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import MarkPaid from './MarkPaid.vue';

type Options = { onSuccess: () => void };
const sent = vi.hoisted(
    () => [] as { data: Record<string, unknown>; options: Options }[],
);
const forms = vi.hoisted(() => [] as { errors: Record<string, string> }[]);
vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            clearErrors: () => {
                form.errors = {};
            },
            post: (_url: string, options: Options) => {
                const { ids, paid_on, note } = form as unknown as Record<
                    string,
                    unknown
                >;
                sent.push({ data: { ids, paid_on, note }, options });
            },
        });
        forms.push(form);

        return form;
    },
}));

it('sends the chosen invoices with day and note, and shows why they were refused (S-1754)', async () => {
    const page = mount(MarkPaid, {
        props: { ids: [] as string[], today: '2026-11-05' },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    emits: ['submit'],
                    template:
                        '<form v-if="open" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
    const button = () => page.get('[data-test="mark-paid"]');
    // Nothing chosen: nothing to mark.
    expect(button().attributes('disabled')).toBeDefined();

    await page.setProps({ ids: ['a', 'b'] });
    await button().trigger('click');
    await page.get('input[name="paid_on"]').setValue('2026-11-04');
    await page.get('input[name="note"]').setValue('cash');
    await page.get('form').trigger('submit');
    expect(sent[0].data).toEqual({
        ids: ['a', 'b'],
        paid_on: '2026-11-04',
        note: 'cash',
    });

    forms[0].errors = { ids: 'Invoice R-1 is paid already' };
    await nextTick();
    expect(page.get('form').text()).toContain('Invoice R-1 is paid already');
    expect(page.emitted('paid')).toBeUndefined();

    sent[0].options.onSuccess();
    await nextTick();
    expect(page.emitted('paid')).toHaveLength(1);
    expect(page.find('form').exists()).toBe(false);
});
