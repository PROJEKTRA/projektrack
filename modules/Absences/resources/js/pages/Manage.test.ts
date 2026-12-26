// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import Manage from './Manage.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDay: (v: string) => v,
    formatsLocale: () => 'en',
}));

const row = (
    id: string,
    carried: number,
    carries: number,
    waiting: number,
    done: boolean,
    more: Record<string, unknown> = {},
) => ({
    id,
    name: id,
    carried,
    carries,
    waiting,
    done,
    known: true,
    by_hand: false,
    came: null,
    overdrawn: 0,
    ...more,
});

function page(
    carryOver: ReturnType<typeof row>[],
    more: Record<string, unknown> = {},
) {
    return mount(Manage, {
        shallow: true,
        props: {
            year: 2027,
            people: [],
            regions: [],
            companyRegion: 'none',
            accrues: false,
            carryCap: null,
            carryOver,
            carryOpen: true,
            carryEarly: false,
            companyDays: [],
            canSetUp: false,
            tabs: { request: true, approve: true, manage: true },
            ...more,
        } as never,
        global: {
            mocks: {
                $t: (key: string, args?: Record<string, unknown>) =>
                    args ? `${key} ${Object.values(args).join(' ')}` : key,
            },
            stubs: {
                FormDialog: { template: '<div><slot /></div>' },
                Button: { template: '<button><slot /></button>' },
                Head: true,
            },
            renderStubDefaultSlot: true,
        },
    });
}

it('names who has days in an open request before the carry-over, and offers nothing yet', () => {
    const view = page([
        row('Emir', 0, 6, 4, false),
        row('Lena', 0, 9, 0, false),
    ]);
    const list = view.get('[data-test="carry-waiting"]').text();
    expect(list).toContain('Emir');
    expect(list).not.toContain('Lena');
    expect(view.find('[data-test="carry-rest"]').exists()).toBe(false);
});

it('offers the days of a refused request for that person only', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const view = page([
        row('Emir', 6, 10, 0, true),
        row('Lena', 9, 9, 2, true),
    ]);
    const rest = view.get('[data-test="carry-rest"]');
    expect(rest.findAll('[data-test="carry-more"]')).toHaveLength(1);
    expect(rest.get('[data-test="carry-left-out"]').text()).toContain('Lena');
    expect(post).not.toHaveBeenCalled();
    await rest.get('[data-test="carry-more"]').trigger('click');
    expect(post.mock.calls[0][1]).toEqual({ year: 2027, people: ['Emir'] });
});

it('says when less is left than went over, and corrects it for that person', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    post.mockClear();
    const view = page([row('Emir', 10, 2, 0, true)]);
    const rest = view.get('[data-test="carry-less-list"]');
    expect(rest.text()).toContain('absences:carry.less_hint');
    expect(view.find('[data-test="carry-more"]').exists()).toBe(false);
    await rest.get('[data-test="carry-less"]').trigger('click');
    expect(post.mock.calls[0][1]).toEqual({ year: 2027, people: ['Emir'] });
});

it('shows before the carry-over how much goes over and what to look at', () => {
    const view = page(
        [
            row('Emir', 0, 6, 0, false),
            row('Lena', 4, 9, 0, false, { by_hand: true }),
            row('Sara', 0, 20, 0, false, { came: '2026-12-16' }),
            row('Mirza', 0, 0, 0, false, { overdrawn: 4 }),
            row('Dino', 0, 0, 0, false, { known: false }),
        ],
        { carryEarly: true },
    );
    expect(view.get('[data-test="carry-sum"]').text()).toMatch(/17\D.*3/);
    expect(view.find('[data-test="carry-early"]').exists()).toBe(true);
    for (const [key, name] of [
        ['by_hand', 'Lena'],
        ['came', 'Sara'],
        ['overdrawn', 'Mirza'],
        ['later', 'Dino'],
    ]) {
        expect(view.get(`[data-test="carry-${key}"]`).text()).toContain(name);
    }
    expect(view.find('[data-test="carry-waiting"]').exists()).toBe(false);
});

it('offers no carry-over into a year that is too far ahead', () => {
    expect(
        page([], { carryOpen: false })
            .find('[data-test="carry-over"]')
            .exists(),
    ).toBe(false);
});
