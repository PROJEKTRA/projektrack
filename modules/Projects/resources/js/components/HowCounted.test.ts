/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { t, useBundle } from '@/i18n/strings';
import texts from '../../../lang/en/projects.json';
import type { Explanation, MissingThing } from '../explained';
import HowCounted from './HowCounted.vue';
import WhatIsMissing from './WhatIsMissing.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));
enableAutoUnmount(afterEach);

useBundle({
    locale: 'en',
    dir: 'ltr',
    version: 'test',
    messages: Object.fromEntries(
        Object.entries(texts).map(([key, text]) => [`projects:${key}`, text]),
    ),
    sources: {},
    reserved: {},
});
const global = { mocks: { $t: t } };
const figure = (key: string, value: number | null, more = {}) => ({
    key,
    name: `name of ${key}`,
    formula: `formula of ${key}`,
    unit: 'amount' as const,
    state: value === null ? ('not_known' as const) : ('known' as const),
    value,
    parts: [],
    lacks: [],
    packages: [],
    entries: null,
    ...more,
});
const lost: MissingThing[] = [
    {
        what: 'without_cost',
        count: 2,
        packages: [{ id: 'p1', name: 'Launch', count: 2 }],
        people: [],
        who: ['Lejla'],
        may: false,
        url: null,
    },
    {
        what: 'without_planned_hours',
        count: 1,
        packages: [{ id: 'p2', name: 'Texts', count: 1 }],
        people: [],
        who: ['Selma'],
        may: true,
        url: '/projects/1#packages',
    },
];
const explained: Explanation = {
    day: '2027-03-31',
    currency: 'BAM',
    figures: [
        figure('margin', null, {
            parts: [
                { key: 'income', name: 'Income', sign: 1, value: 1_000_000 },
                {
                    key: 'cost_of_time',
                    name: 'Cost of the time',
                    sign: -1,
                    value: null,
                },
            ],
            lacks: [{ what: 'without_cost', count: 2 }],
        }),
        figure('cost_of_time', null, {
            packages: [{ id: 'p1', name: 'Design', value: 176_000 }],
        }),
    ],
    missing: lost,
};
const box = () => document.querySelector('[data-test="how-box"]');

it('opens on the figure with its parts, closes with Escape and gives the focus back', async () => {
    const wrapper = mount(HowCounted, {
        props: { explained, figure: 'margin' },
        global,
        attachTo: document.body,
    });
    const button = wrapper.get('[data-test="how-margin"]');
    (button.element as HTMLElement).focus();
    await button.trigger('click');
    await vi.waitFor(() => expect(box()).not.toBeNull());
    expect(box()?.textContent).toContain('10,000.00');
    expect(box()?.textContent).toContain('less Cost of the time');
    expect(box()?.textContent).toContain('Entries without a cost: 2');
    // The part leads to its sum by work package.
    expect(
        box()?.querySelector('details[data-test="how-part-cost_of_time"]')
            ?.textContent,
    ).toContain('Design');

    document.activeElement?.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    );
    await vi.waitFor(() => expect(box()).toBeNull());
    await vi.waitFor(() => expect(document.activeElement).toBe(button.element));
});

it('lists what is missing, a way to it only for who may, and says in one line when there is nothing', async () => {
    const wrapper = mount(WhatIsMissing, {
        props: { missing: lost, start: false },
        global,
    });
    expect(wrapper.get('[data-test="missing-without_cost"]').text()).toContain(
        'Can be repaired by: Lejla',
    );
    expect(
        wrapper
            .find('[data-test="missing-without_cost"] :is(a, button)')
            .exists(),
    ).toBe(false);
    await wrapper
        .get('[data-test="missing-without_planned_hours"] button')
        .trigger('click');
    expect(wrapper.emitted('edit')).toEqual([['p2']]);

    await wrapper.setProps({ missing: [] });
    await nextTick();
    expect(wrapper.text()).toBe(
        'Nothing is missing: the figures of this project are complete.',
    );
});
