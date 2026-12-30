/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { Condition, Field } from '../types';
import ConditionList from './ConditionList.vue';

const fields: Field[] = [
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
    {
        key: 'project',
        label: 'automation:field.project',
        kind: 'choices',
        options: [
            { value: 'a', text: 'Website' },
            { value: 'b', text: 'Shop' },
        ],
    },
    {
        key: 'time',
        label: 'automation:field.time',
        kind: 'window',
        options: ['1', '2', '3', '4', '5', '6', '7'].map((d) => ({
            value: d,
            text: d,
        })),
    },
];

function list(conditions: Condition[], more = {}) {
    const wrapper = mount(ConditionList, {
        props: {
            fields,
            errors: {},
            modelValue: conditions,
            'onUpdate:modelValue': (value: Condition[]) =>
                void wrapper.setProps({ modelValue: value }),
            ...more,
        },
        global: { mocks: { $t: (key: string) => key } },
    });

    return wrapper;
}

const now = (wrapper: ReturnType<typeof list>) =>
    wrapper.props('modelValue') as Condition[];

describe('ConditionList', () => {
    it('shows a choice that is gone, so that it can be unticked', async () => {
        const wrapper = list([
            { field: 'project', op: 'is', value: ['a', 'archived'] },
        ]);
        const boxes = wrapper.findAll<HTMLInputElement>(
            'input[type="checkbox"]',
        );
        expect(boxes.map((b) => b.element.checked)).toEqual([
            true,
            false,
            true,
        ]);
        await boxes[2]?.setValue(false);
        expect(now(wrapper)[0]?.value).toEqual(['a']);
    });

    it('starts with an amount in the first currency and changes with the field', async () => {
        const wrapper = list([]);
        await wrapper.get('[data-test="add-condition"]').trigger('click');
        expect(now(wrapper)).toEqual([
            { field: 'amount', op: 'min', value: '', currency: 'BAM' },
        ]);

        await wrapper.get('[name="conditions.0.value"]').setValue('5000');
        await wrapper.get('[name="conditions.0.op"]').setValue('below');
        expect(now(wrapper)[0]).toEqual({
            field: 'amount',
            op: 'below',
            value: '5000',
            currency: 'BAM',
        });

        await wrapper.get('[name="conditions.0.field"]').setValue('project');
        expect(now(wrapper)[0]).toEqual({
            field: 'project',
            op: 'is',
            value: [],
        });
        await wrapper.findAll('input[type="checkbox"]')[1]?.setValue(true);
        expect(now(wrapper)[0]?.value).toEqual(['b']);
    });

    it('keeps a condition on a field that is gone visible, and removes it', async () => {
        const wrapper = list([
            { field: 'type', op: 'is', value: ['sick'] },
            { field: 'days', op: 'min', value: '2' },
        ]);
        expect(wrapper.findAll('[data-test="condition"]')).toHaveLength(2);
        expect(
            wrapper.get<HTMLSelectElement>('[name="conditions.0.field"]')
                .element.value,
        ).toBe('type');
        await wrapper
            .findAll('[data-test="condition"] button')[0]
            ?.trigger('click');
        expect(now(wrapper)).toEqual([
            { field: 'days', op: 'min', value: '2' },
        ]);
    });

    it('asks for days and hours, and turns them around', async () => {
        const wrapper = list([]);
        await wrapper.get('[data-test="add-condition"]').trigger('click');
        await wrapper.get('[name="conditions.0.field"]').setValue('time');
        await wrapper.get('[name="conditions.0.from"]').setValue('07:30');
        await wrapper.get('[name="conditions.0.op"]').setValue('not');
        const boxes = wrapper.findAll('input[type="checkbox"]');
        // Seven days and the public holidays.
        expect(boxes).toHaveLength(8);
        await boxes[7]?.setValue(true);
        expect(now(wrapper)[0]).toEqual({
            field: 'time',
            op: 'not',
            value: ['1', '2', '3', '4', '5'],
            from: '07:30',
            to: '16:00',
            holidays: true,
        });
    });
});
