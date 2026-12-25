// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { requestJson } from '@/lib/requestJson';
import TaxCase from './TaxCase.vue';

vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));
vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    useStrings: () => ({ locale: ref('en') }),
}));

const address = {
    line1: '',
    line2: null,
    postal_code: null,
    city: '',
    region: null,
    country_code: 'BA',
};
const show = (tax: object) =>
    mount(TaxCase, {
        props: { tax, address } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
const answer = (text: string, status: string | null = null) => ({
    ok: true as const,
    data: {
        tax: { case: 'X', reason: null, text },
        suggestion: { status, ask: null },
    },
});

beforeEach(() => vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    vi.mocked(requestJson).mockReset();
});

// S-1791
it('says the tax case, and hands over a suggestion only on a click', async () => {
    vi.mocked(requestJson).mockResolvedValue(answer('17 % tax', 'domestic'));
    const w = show({
        tax_status: 'eu_business',
        country_code: 'DE',
        vat_id: null,
    });
    await vi.runAllTimersAsync();
    await flushPromises();

    expect(w.get('[data-test="tax-case"]').text()).toContain('17 % tax');
    expect(w.emitted('status')).toBeUndefined();
    await w.get('[data-test="take-tax-status"]').trigger('click');
    expect(w.emitted('status')).toEqual([['domestic']]);
    await w.get('[data-test="take-tax-country"]').trigger('click');
    expect(w.emitted('country')).toEqual([['BA']]);
});

it('ignores the answer to an earlier question', async () => {
    let first: (value: never) => void = () => {};
    vi.mocked(requestJson)
        .mockReturnValueOnce(new Promise((done) => (first = done)))
        .mockResolvedValueOnce(answer('second'));
    const tax = { tax_status: 'domestic', country_code: 'BA', vat_id: null };
    const w = show(tax);
    await vi.runAllTimersAsync();
    await w.setProps({ tax: { ...tax, country_code: 'DE' } } as never);
    await vi.runAllTimersAsync();
    first(answer('first') as never);
    await flushPromises();

    expect(w.text()).toContain('second');
    expect(w.text()).not.toContain('first');
});

it('shows nothing where no documents with tax are written', async () => {
    vi.mocked(requestJson).mockResolvedValue({
        ok: true,
        data: { tax: null, suggestion: null },
    });
    const w = show({ tax_status: 'domestic', country_code: 'BA', vat_id: '' });
    await vi.runAllTimersAsync();
    await flushPromises();

    expect(w.find('[data-test="tax-case"]').exists()).toBe(false);
});
