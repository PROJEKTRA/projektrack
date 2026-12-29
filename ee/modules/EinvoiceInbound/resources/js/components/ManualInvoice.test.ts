// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import ManualInvoice from './ManualInvoice.vue';

type Sent = Record<string, unknown>;
const sent = vi.hoisted(() => [] as Record<string, unknown>[]);
const forms = vi.hoisted(() => [] as { errors: Record<string, string> }[]);
vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    useStrings: () => ({ locale: { value: 'en' } }),
}));
vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Sent) => {
        let change = (d: Sent) => d;
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            clearErrors: (...names: string[]) => {
                (names.length ? names : Object.keys(form.errors)).forEach(
                    (n) => delete form.errors[n],
                );
            },
            setError: (name: string, text: string) => {
                form.errors[name] = text;
            },
            transform: (with_: typeof change) => {
                change = with_;

                return form;
            },
            post: () =>
                sent.push(
                    change(
                        Object.fromEntries(
                            Object.keys(data).map((k) => [
                                k,
                                (form as unknown as Sent)[k],
                            ]),
                        ),
                    ),
                ),
        });
        forms.push(form);

        return form;
    },
}));

const slots = { template: '<div><slot /></div>' };
async function filled(amounts: string[]) {
    const page = mount(ManualInvoice, {
        props: { currency: 'BAM' },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['save'],
                    emits: ['submit'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /><button>{{ save }}</button></form>',
                },
                FileDrop: slots,
            },
        },
    });
    const values = {
        supplier: 'Papir d.o.o.',
        number: 'R-1',
        issue_date: '2026-11-03',
        net_minor: amounts[0],
        tax_minor: amounts[1],
        gross_minor: amounts[2],
    };
    for (const [name, value] of Object.entries(values)) {
        await page.get(`input[name="${name}"]`).setValue(value);
    }

    return page;
}

beforeEach(() => {
    sent.length = 0;
    forms.length = 0;
});

it('sends whole minor units and never an amount it cannot read (S-1748)', async () => {
    const page = await filled(['100,00', '17,0051', '117.00']);
    await page.get('form').trigger('submit');
    expect(sent).toEqual([]);
    expect(page.text()).toContain('einvoice_inbound:manual.unreadable');

    await page.get('input[name="tax_minor"]').setValue('17');
    await page.get('form').trigger('submit');
    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({
        net_minor: 10000,
        tax_minor: 1700,
        gross_minor: 11700,
        currency: 'BAM',
        confirmed: false,
    });
});

it('asks before it saves the same supplier and number again, and asks anew for another number (S-1748)', async () => {
    const page = await filled(['100', '17', '117']);
    forms[0].errors.twin = 'There is one already';
    await nextTick();
    expect(page.get('[data-test="manual-twin"]').text()).toContain('already');
    expect(page.get('form > button').text()).toBe(
        'einvoice_inbound:manual.save_anyway',
    );
    await page.get('form').trigger('submit');
    expect(sent[0].confirmed).toBe(true);

    forms[0].errors.twin = 'There is one already';
    await page.get('input[name="number"]').setValue('R-2');
    expect(page.find('[data-test="manual-twin"]').exists()).toBe(false);
    await page.get('form').trigger('submit');
    expect(sent[1].confirmed).toBe(false);
});
