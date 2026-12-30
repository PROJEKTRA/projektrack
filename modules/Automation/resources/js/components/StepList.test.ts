/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import StepList from './StepList.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

describe('a step the person may not use', () => {
    const kept = [
        {
            do: 'pro.invoice',
            settings: { customer: 'c1', line: 'Maintenance', price: '1500.00' },
        },
    ];
    const list = () =>
        mount(StepList, {
            props: {
                path: 'steps',
                errors: {},
                trigger: {
                    key: 'x',
                    label: 'x',
                    items: null,
                    settings: [],
                    fields: [],
                    values: [],
                    words: [],
                },
                actions: [
                    { key: 'say', label: 'Say', items: null, settings: [] },
                    {
                        key: 'pro.invoice',
                        label: 'Draft an invoice',
                        items: null,
                        locked: true as const,
                        settings: [
                            {
                                key: 'customer',
                                label: 'Customer',
                                kind: 'choice' as const,
                                required: true,
                                options: [],
                            },
                            {
                                key: 'line',
                                label: 'Line',
                                kind: 'text' as const,
                                required: true,
                            },
                            {
                                key: 'price',
                                label: 'Price',
                                kind: 'amount' as const,
                                required: true,
                            },
                        ],
                    },
                ],
                modelValue: kept,
            },
            global: { mocks: { $t: (key: string) => key } },
        });

    it('shows its settings to read, not as empty fields', () => {
        const w = list();
        const step = w.get('[data-test="locked-step"]');
        expect(step.text()).toContain('Maintenance');
        expect(step.text()).toContain('1,500.00');
        expect(step.text()).toContain('automation:locked_choice');
        expect(step.text()).not.toContain('c1');
        expect(step.findAll('input, textarea, select')).toHaveLength(0);
    });

    it('is named, and not offered for another step', async () => {
        const w = list();
        expect(w.get('select').text()).toContain('Draft an invoice');
        await w.get('[data-test="add-step"]').trigger('click');
        const sent = w.emitted('update:modelValue')?.[0]?.[0] as unknown[];
        expect(sent[0]).toEqual(kept[0]);
        await w.setProps({ modelValue: sent as typeof kept });
        expect(w.findAll('select')[1]!.text()).not.toContain(
            'Draft an invoice',
        );
    });
});
