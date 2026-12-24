// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import DashboardActions from './DashboardActions.vue';

const draw = (actions: { label: string; href: string; icon: string }[]) =>
    mount(DashboardActions, {
        props: { actions },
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

it('draws one link for each action the server sent, and nothing without any', () => {
    expect(draw([]).find('[data-test="quick-actions"]').exists()).toBe(false);

    const page = draw([
        {
            label: 'invoices:dashboard.write',
            href: '/invoices?new=1',
            icon: 'invoice',
        },
        { label: 'bank:dashboard.assign', href: '/bank', icon: 'bank' },
    ]);
    const links = page.findAll('a');

    expect(links.map((l) => l.attributes('href'))).toEqual([
        '/invoices?new=1',
        '/bank',
    ]);
    expect(links[0].text()).toBe('invoices:dashboard.write');
    expect(page.get('nav').attributes('aria-label')).toBe(
        'core:dashboard.quick_actions',
    );
    expect(
        page
            .findAll('svg')
            .every((s) => s.element.closest('[aria-hidden="true"]') !== null),
    ).toBe(true);
});
