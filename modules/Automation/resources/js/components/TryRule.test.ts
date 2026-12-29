/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Condition, Trigger } from '../types';
import TryRule from './TryRule.vue';

const ask = vi.hoisted(() => vi.fn());
vi.mock('@/lib/requestJson', () => ({ requestJson: ask }));

const trigger: Trigger = {
    key: 'invoices.sent',
    label: 'invoices:auto.on.sent',
    items: null,
    settings: [],
    fields: [
        {
            key: 'amount',
            label: 'automation:field.amount',
            kind: 'money',
            options: [
                { value: 'BAM', text: 'BAM' },
                { value: 'EUR', text: 'EUR' },
            ],
        },
        { key: 'days', label: 'automation:field.days', kind: 'number' },
    ],
    values: ['invoice.number', 'invoice.customer'],
    words: [
        { value: 'invoice.number', text: 'Number' },
        { value: 'invoice.customer', text: 'Customer' },
    ],
};

function box(conditions: Condition[] = []) {
    return mount(TryRule, {
        props: {
            trigger,
            form: {
                name: 'Big',
                project_id: '',
                on: {},
                conditions,
                steps: [
                    {
                        do: 'automation.notify',
                        settings: { text: 'Sent: {{invoice.number}}' },
                    },
                ],
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

const amount: Condition = {
    field: 'amount',
    op: 'min',
    value: '5000',
    currency: 'BAM',
};

describe('TryRule', () => {
    beforeEach(() => {
        ask.mockReset();
    });

    it('asks only for what the rule asks for or writes, and sends it as typed (S-2015)', async () => {
        ask.mockResolvedValue({
            ok: true,
            data: {
                item: null,
                holds: false,
                today: false,
                conditions: [
                    {
                        field: 'Amount',
                        asked: 'at least 5000 BAM',
                        value: '4999.99 BAM',
                        holds: false,
                    },
                ],
                log: [],
            },
        });
        const page = box([amount]);
        expect(page.find('[name="data.days"]').exists()).toBe(false);
        expect(page.find('[name="values.invoice.customer"]').exists()).toBe(
            false,
        );
        await page.get('[name="data.amount"]').setValue('4999.99');
        await page.get('[name="values.invoice.number"]').setValue('INV-7');
        await page.get('form').trigger('submit');
        await flushPromises();

        expect(ask.mock.calls[0]?.[2]).toMatchObject({
            given: {
                values: { 'invoice.number': 'INV-7' },
                data: [{ field: 'amount', value: '4999.99', currency: 'BAM' }],
            },
        });
        expect(page.get('[data-test="tried-condition"]').text()).toContain(
            'automation:try_fails',
        );
    });

    it('tries what happened, and says when nothing did', async () => {
        ask.mockResolvedValueOnce({
            ok: true,
            data: {
                data: [
                    {
                        id: 'e1',
                        at: '2027-02-01T09:00:00Z',
                        item: 'INV-7',
                        person: 'Amra',
                        told: [],
                    },
                ],
            },
        }).mockResolvedValueOnce({ ok: false, message: 'Gone' });
        const page = box();
        await page.get('[data-test="try-events"]').trigger('click');
        await flushPromises();
        await page.get('[data-test="try-event"]').trigger('click');
        await flushPromises();
        expect(ask.mock.calls[1]?.[2]).toMatchObject({ event: 'e1' });
        expect(page.text()).toContain('Gone');

        ask.mockResolvedValueOnce({ ok: true, data: { data: [] } });
        await page.get('[data-test="try-events"]').trigger('click');
        await flushPromises();
        expect(page.text()).toContain('automation:try_none');
    });
});
