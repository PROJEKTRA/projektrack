// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import RatesInForce from './RatesInForce.vue';

const draw = (rows: object[]) =>
    mount(RatesInForce, {
        props: { rates: { rows: rows as never, add_url: '/rates?company=a' } },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Link: {
                    props: ['href'],
                    template: '<a :href="href"><slot /></a>',
                },
            },
        },
    });

it('lists each role with its rate and level and offers to add one (S-1721)', () => {
    const page = draw([
        { role: 'Developer', rate: '80', currency: 'EUR', level: 'project' },
    ]);

    expect(page.get('li').text()).toContain('Developer');
    expect(page.get('li').text()).toContain('80.00 EUR');
    expect(page.get('li').text()).toContain('rates:scope.project');
    expect(page.get('[data-test="add-rate"]').attributes('href')).toBe(
        '/rates?company=a',
    );
    expect(draw([]).text()).toContain('rates:inforce.none');
});
