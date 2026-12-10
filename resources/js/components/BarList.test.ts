/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import BarList from './BarList.vue';

describe('bar list', () => {
    it('writes out every name and value and scales bars to the longest', () => {
        const w = mount(BarList, {
            props: {
                title: 'Per person',
                rows: [
                    { label: 'Ana', value: 120 },
                    { label: 'Bo', value: 30 },
                    { label: 'Ce', value: 0 },
                ],
                format: (v: number) => `${v} min`,
            },
        });
        const rows = w.findAll('[data-test="bar-row"]');

        expect(rows).toHaveLength(3);
        expect(rows[0]!.text()).toContain('Ana');
        expect(rows[0]!.text()).toContain('120 min');
        const widths = rows.map(
            (r) =>
                (r.findAll('span span')[0]!.element as HTMLElement).style
                    .inlineSize,
        );
        expect(widths).toEqual(['100%', '25%', '0%']);
        w.unmount();
    });
});
