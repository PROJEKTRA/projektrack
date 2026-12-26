/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import { setFormats } from '@/i18n/formats';
import PhoneNumber from './PhoneNumber.vue';

it('offers to call the number, which keeps its order in a page from right to left (S-1859)', () => {
    setFormats({ locale: 'ar', timeZone: 'UTC', datePattern: null });
    const w = mount(PhoneNumber, {
        props: { typed: '2125550123', country: 'US' },
    });

    expect(w.get('a').attributes('href')).toBe('tel:+12125550123');
    expect(w.get('bdi').attributes('dir')).toBe('ltr');
    expect(w.text()).toBe('+1 (212) 555-0123');
});

it('writes a remark alone as text', () => {
    const w = mount(PhoneNumber, { props: { typed: 'preko centrale' } });

    expect(w.find('a').exists()).toBe(false);
    expect(w.text()).toBe('preko centrale');
});
