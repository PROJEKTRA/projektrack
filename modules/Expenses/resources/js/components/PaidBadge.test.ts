/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PaidBadge from './PaidBadge.vue';

/* A status is never colour alone: the badge has an icon and a text, open and paid back alike. */
describe('paid back badge', () => {
    const badge = (on: string | null) =>
        mount(PaidBadge, {
            props: { on },
            global: { mocks: { $t: (key: string) => key } },
        });

    it('shows a paid back expense with an icon, the text and the day', () => {
        const wrapper = badge('2026-11-05');

        expect(wrapper.find('svg').exists()).toBe(true);
        expect(wrapper.text()).toContain('expenses:payment.paid');
        expect(wrapper.find('bdi').exists()).toBe(true);
        expect(wrapper.attributes('data-test')).toBe('paid-back');
    });

    it('shows an open expense with an icon and the text', () => {
        const wrapper = badge(null);

        expect(wrapper.find('svg').exists()).toBe(true);
        expect(wrapper.text()).toBe('expenses:payment.open');
        expect(wrapper.attributes('data-test')).toBe('payment-open');
    });
});
