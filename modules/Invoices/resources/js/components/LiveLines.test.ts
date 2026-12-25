// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom

import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import LiveLines from './LiveLines.vue';

vi.mock('@/i18n/formats', () => ({
    formatMoney: (minor: number) => `${minor}`,
    formatNumber: (n: number) => `${n}`,
}));
vi.mock('./LinesEditor.vue', () => ({
    default: {
        props: ['nets'],
        template: '<div><i data-test="nets">{{ nets }}</i><slot /></div>',
    },
}));

const answer = (gross: number | null, undecided: string[] = []) => ({
    line_nets: [100],
    discount_minor: 0,
    net_minor: 100,
    groups: [],
    tax_minor: gross === null ? null : 19,
    gross_minor: gross,
    undecided,
});
const reply = (status: number, data: unknown = {}, headers = {}) => ({
    ok: status === 200,
    status,
    headers: new Headers(headers),
    json: async () => data,
});
const fetched = vi.fn();
const open = (body: object) =>
    mount(LiveLines, {
        props: {
            url: '/x',
            body,
            currency: 'EUR',
            errors: {},
            modelValue: [],
        },
        global: { mocks: { $t: (key: string) => key } },
    });

beforeEach(() => {
    vi.useFakeTimers();
    fetched.mockReset();
    vi.stubGlobal('fetch', fetched);
});
afterEach(() => vi.useRealTimers());

it('asks the server after a pause and greys the last total until the answer (S-1800)', async () => {
    fetched.mockResolvedValueOnce(reply(200, answer(119)));
    const page = open({ price: '1' });
    await flushPromises();
    expect(page.get('[data-test="live-gross"]').text()).toBe('119');
    expect(page.get('[data-test="nets"]').text()).toContain('100');

    // Without a price the server refuses: the last total stays, greyed, and nothing is said.
    fetched.mockResolvedValueOnce(reply(422));
    await page.setProps({ body: { price: '' } });
    await page.setProps({ body: { price: '' } });
    expect(fetched).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(500);
    expect(fetched).toHaveBeenCalledTimes(2);
    const box = page.get('[data-test="live-totals"]');
    expect(box.classes()).toContain('opacity-60');
    expect(box.attributes('aria-busy')).toBe('true');
    expect(page.get('[data-test="live-gross"]').text()).toBe('119');
    expect(page.get('[data-test="nets"]').text()).not.toContain('100');
});

it('drops a late answer and asks again when the server is busy (S-1800)', async () => {
    let late: (value: unknown) => void = () => undefined;
    fetched.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    const page = open({ price: '1' });
    await page.setProps({ body: { price: '2' } });
    fetched.mockResolvedValueOnce(reply(429, {}, { 'retry-after': '3' }));
    late(reply(200, answer(1)));
    await flushPromises();
    expect(page.find('[data-test="live-totals"]').exists()).toBe(false);

    await vi.advanceTimersByTimeAsync(500);
    fetched.mockResolvedValueOnce(reply(200, answer(238)));
    await vi.advanceTimersByTimeAsync(3000);
    expect(page.get('[data-test="live-gross"]').text()).toBe('238');
});

it('shows the reason instead of a total while the tax is not decided (S-1800)', async () => {
    fetched.mockResolvedValueOnce(reply(200, answer(null, ['No number.'])));
    const page = open({});
    await flushPromises();
    expect(page.find('[data-test="live-gross"]').exists()).toBe(false);
    expect(page.get('[data-test="live-net"]').text()).toBe('100');
    expect(page.get('[data-test="live-undecided"]').text()).toBe('No number.');
});
