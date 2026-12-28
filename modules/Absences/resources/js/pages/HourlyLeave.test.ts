/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
import { amountText, formatAmount } from '../halves';
import ConflictList from '../components/ConflictList.vue';
import Absences from './Absences.vue';
import WorkingTime from './WorkingTime.vue';

const sent = vi.hoisted(() => [] as unknown[]);
const asked = vi.hoisted(() => [] as unknown[]);
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        Link: { template: '<a><slot /></a>' },
        router: { reload: vi.fn(), visit: vi.fn(), get: vi.fn() },
        useForm: (data: Record<string, unknown>) => {
            let change = (d: Record<string, unknown>) => d;
            const form: Record<string, unknown> = reactive({
                ...data,
                errors: {},
                processing: false,
                clearErrors: () => undefined,
                reset: () => Object.assign(form, data),
                transform: (fn: typeof change) => {
                    change = fn;

                    return form;
                },
                post: () => sent.push(change({ ...form })),
                put: () => sent.push(change({ ...form })),
            });

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({
    t: (id: string, args?: Record<string, unknown>) =>
        args ? `${id}(${Object.values(args).join('|')})` : id,
}));
vi.mock('@/i18n/formats', async (original) => ({
    ...(await original<object>()),
    formatDay: (d: string) => d,
    formatsLocale: () => 'en',
}));
vi.mock('@/lib/requestJson', () => ({
    requestJson: (_: string, __: string, body: unknown) => {
        asked.push(body);

        return Promise.resolve({
            ok: true,
            data: {
                year: 2026,
                before: { days: 37, minutes: 0, day_minutes: 480 },
                after: { days: 35, minutes: 60, day_minutes: 240 },
            },
        });
    },
}));

const dialog = {
    props: ['open'],
    emits: ['submit'],
    template:
        '<form v-if="open" @submit.prevent="$emit(\'submit\')"><slot /></form>',
};
// The fields of the platform: the house ones need the formats of a page.
const field = {
    props: ['modelValue', 'name', 'options'],
    emits: ['update:modelValue'],
    template:
        '<input :name="name" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};
const global = {
    stubs: {
        TextField: field,
        SelectField: field,
        FormDialog: dialog,
        AbsenceTabs: true,
        YearSwitch: true,
    },
    mocks: {
        $t: (id: string, args?: Record<string, unknown>) =>
            args ? `${id}(${Object.values(args).join('|')})` : id,
    },
};
const tabs = { request: true, approve: false, manage: true, time: true };

beforeEach(() => {
    sent.length = 0;
    asked.length = 0;
});
afterEach(() => vi.useRealTimers());

describe('days and hours', () => {
    it('are a number for days alone, and words as soon as there are hours', () => {
        expect(formatAmount(5)).toBe('2.5');
        expect(formatAmount(0, 120)).toBe('absences:hours(2:00)');
        expect(formatAmount(-1, -90)).toBe(
            'absences:days_and_hours(absences:days(-0.5|-0.5)|absences:hours(-1:30))',
        );
        expect(amountText(5)).toBe('absences:days(2.5|2.5)');
    });
});

describe('asking for leave by the hour', () => {
    const page = (hourly: string[]) =>
        mount(Absences, {
            props: {
                year: 2026,
                balance: {
                    entitled: 40,
                    carried: 0,
                    approved: 0,
                    requested: 0,
                    left: 39,
                    minutes: { left: 120 },
                },
                absences: [],
                types: ['vacation', 'sick'],
                hourly,
                deputies: [{ value: 'd', text: 'Amra' }],
                today: '2026-11-17',
                tabs,
            },
            global,
        });

    it('sends one day with both times, and no half day or deputy chosen before', async () => {
        const wrapper = page(['vacation']);
        await wrapper.get('[data-test="new-absence"]').trigger('click');
        await wrapper.get('[name="half_start"]').setValue(true);
        await wrapper.get('[name="end_date"]').setValue('2026-11-20');
        await wrapper.get('[name="deputy_id"]').setValue('d');
        await wrapper.get('[name="by_hour"]').setValue(true);
        expect(wrapper.find('[name="end_date"]').exists()).toBe(false);
        expect(wrapper.find('[name="deputy_id"]').exists()).toBe(false);
        await wrapper.get('[name="from_time"]').setValue('09:00');
        await wrapper.get('[name="to_time"]').setValue('11:00');
        await wrapper.get('form').trigger('submit');
        expect(sent[0]).toMatchObject({
            start_date: '2026-11-17',
            end_date: '2026-11-17',
            half_start: false,
            half_end: false,
            from_time: '09:00',
            to_time: '11:00',
            deputy_id: null,
        });

        // Ill is never by the hour: the times stay out.
        await wrapper.get('[name="type"]').setValue('sick');
        expect(wrapper.find('[name="by_hour"]').exists()).toBe(false);
        await wrapper.get('form').trigger('submit');
        expect(sent[1]).toMatchObject({ from_time: null, to_time: null });
    });

    it('asks for the conflicts of the one day it is about (review of 0.29, L10)', async () => {
        const wrapper = page(['vacation']);
        const last = () => vi.mocked(router.reload).mock.lastCall?.[0]?.data;
        await wrapper.get('[data-test="new-absence"]').trigger('click');
        await wrapper.get('[name="end_date"]').setValue('2026-11-20');
        expect(last()).toEqual({ from: '2026-11-17', to: '2026-11-20' });
        await wrapper.get('[name="by_hour"]').setValue(true);
        expect(last()).toEqual({ from: '2026-11-17', to: '2026-11-17' });
        await wrapper.get('[name="by_hour"]').setValue(false);
        expect(last()).toEqual({ from: '2026-11-17', to: '2026-11-20' });
    });

    it('is not offered when the company does not allow it, and shows the hours left', async () => {
        const wrapper = page([]);
        await wrapper.get('[data-test="new-absence"]').trigger('click');
        expect(wrapper.find('[name="by_hour"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="balance-left"]').text()).toContain(
            'absences:hours(2:00)',
        );
    });
});

it('says when a colleague is away for hours only (review of 0.29, L8)', () => {
    const away = {
        kind: 'person' as const,
        name: 'Emir',
        project: null,
        from: '2026-11-17',
        to: '2026-11-17',
        waiting: false,
    };
    const wrapper = mount(ConflictList, {
        props: {
            conflicts: [
                { ...away, from_time: '09:00', to_time: '11:00' },
                away,
            ],
        },
        global,
    });
    const [hours, day] = wrapper.findAll('li').map((li) => li.text());
    expect(hours).toContain('2026-11-17, 09:00-11:00');
    expect(day).toMatch(/2026-11-17$/);
});

it('shows what a new working time does to the vacation, once the typing is over', async () => {
    vi.useFakeTimers();
    const wrapper = mount(WorkingTime, {
        props: {
            year: 2026,
            person: { id: 'p', name: 'Emir' },
            people: [],
            before: 0,
            balance: 0,
            until: null,
            months: [],
            times: [
                {
                    valid_from: '2025-01-01',
                    minutes: [480, 480, 480, 480, 480, 0, 0],
                },
            ],
            usual: [],
            adjustments: [],
            today: '2026-12-01',
            canManage: true,
            tabs,
        },
        global,
    });
    await wrapper.get('[data-test="set-working-time"]').trigger('click');
    await wrapper.get('[name="day_1"]').setValue('4');
    await wrapper.get('[name="day_1"]').setValue('4:00');
    expect(asked).toHaveLength(0);
    await vi.advanceTimersByTimeAsync(400);
    await flushPromises();
    expect(asked).toEqual([
        {
            valid_from: '2026-12-01',
            minutes: [240, 480, 480, 480, 480, 0, 0],
        },
    ]);
    expect(wrapper.get('[data-test="vacation-after"]').text()).toContain(
        'absences:days(18.5|18.5)|absences:hours(8:00)|absences:days_and_hours(absences:days(17.5|17.5)|absences:hours(1:00))|absences:hours(4:00)',
    );

    await wrapper.get('[name="day_2"]').setValue('x');
    expect(wrapper.find('[data-test="vacation-after"]').exists()).toBe(false);
    await vi.advanceTimersByTimeAsync(400);
    expect(asked).toHaveLength(1);
});
