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
) => ({ id, name: id, carried, carries, waiting, done });

function page(carryOver: ReturnType<typeof row>[]) {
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
            companyDays: [],
            canSetUp: false,
            tabs: { request: true, approve: true, manage: true },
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
