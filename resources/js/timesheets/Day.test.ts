/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { router } from '@inertiajs/vue3';
import { requestJson } from '@/lib/requestJson';
import Day from '../../../modules/Timesheets/resources/js/pages/Day.vue';

/*
 * S-0946: the day view books the time of one work package per row, sums the
 * day, moves between days and links to the week.
 */

// Stand-ins for the Inertia components, not components of the app.
/* eslint-disable vue/one-component-per-file */
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ render: () => null }),
        Link: defineComponent({
            props: { href: { type: [String, Object], default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h(
                        'a',
                        {
                            ...attrs,
                            href:
                                typeof props.href === 'string'
                                    ? props.href
                                    : (props.href as { url: string }).url,
                        },
                        slots.default?.(),
                    ),
        }),
        router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
        usePage: () => ({ props: { auth: { user: { id: 'user-1' } } } }),
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({ formatDay: (date: string) => date }));
vi.mock('@/lib/requestJson', () => ({ requestJson: vi.fn() }));

type Entry = {
    id: string;
    work_package_id: string;
    date: string;
    duration_minutes: number;
    billable_minutes: number;
    description: string | null;
    status: string;
    reject_reason: string | null;
    correction: boolean;
};

const DATE = '2026-11-05';

function packagesOf(count: number) {
    return Array.from({ length: count }, (_, i) => ({
        id: `pkg-${i + 1}`,
        code: String(i + 1),
        name: `Package ${i + 1}`,
        project: 'GG Operations',
    }));
}

function entry(
    packageId: string,
    minutes: number,
    status = 'draft',
    description: string | null = null,
): Entry {
    return {
        id: `${packageId}-${status}`,
        work_package_id: packageId,
        date: DATE,
        duration_minutes: minutes,
        billable_minutes: minutes,
        description,
        status,
        reject_reason: null,
        correction: false,
    };
}

let wrapper: VueWrapper | null = null;

function mountDay(
    options: {
        packages?: number;
        entries?: Entry[];
        locked?: boolean;
        date?: string;
        dayWarning?: number;
    } = {},
): VueWrapper {
    const packages = packagesOf(options.packages ?? 2);

    wrapper = mount(Day, {
        attachTo: document.body,
        props: {
            date: options.date ?? DATE,
            today: DATE,
            locked: options.locked ?? false,
            packages,
            bookable: packages.map((p) => p.id),
            entries: options.entries ?? [],
            dayWarning: options.dayWarning ?? 600,
            canBook: true,
            timer: null,
        },
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { TimerBar: true },
        },
    });

    return wrapper;
}

async function type(selector: string, text: string): Promise<void> {
    const field = wrapper!.find(selector);
    (field.element as HTMLInputElement).value = text;
    await field.trigger('input');
    await nextTick();
    await field.trigger('change');
}

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    vi.mocked(requestJson).mockReset();
    vi.mocked(router.get).mockReset();
});

describe('the entries of the day', () => {
    it('shows the time, description and status of each work package and the day total', () => {
        mountDay({
            entries: [
                entry('pkg-1', 90, 'draft', 'Analysis'),
                entry('pkg-2', 60, 'approved'),
            ],
        });

        const hours = wrapper!.find('[data-test="hours-1"]')
            .element as HTMLInputElement;
        const note = wrapper!.find('[data-test="note-1"]')
            .element as HTMLInputElement;
        expect(hours.value).toBe('1:30');
        expect(note.value).toBe('Analysis');
        expect(wrapper!.find('[data-test="status-1"]').text()).toBe(
            'timesheets:status.draft',
        );
        // Approved time is not edited here, it is shown beside the field.
        expect(
            (wrapper!.find('[data-test="hours-2"]').element as HTMLInputElement)
                .value,
        ).toBe('');
        expect(wrapper!.find('[data-test="status-2"]').text()).toBe(
            'timesheets:status.approved',
        );
        expect(wrapper!.find('[data-test="day-total"]').text()).toBe('2:30');
        expect(wrapper!.find('[data-test="day"]').text()).toBe(DATE);
    });

    it('books "1:30" as 90 minutes on the day with the description and sums the day', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: { entry: entry('pkg-2', 90) },
        });
        mountDay({ entries: [entry('pkg-1', 60)] });

        await type('[data-test="note-2"]', 'Workshop');
        expect(requestJson).not.toHaveBeenCalled();
        await type('[data-test="hours-2"]', '1:30');
        await flushPromises();

        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-2',
                date: DATE,
                minutes: 90,
                description: 'Workshop',
            },
        );
        expect(wrapper!.find('[data-test="day-total"]').text()).toBe('2:30');
        expect(wrapper!.find('[data-test="status-2"]').text()).toBe(
            'timesheets:status.draft',
        );
    });

    it('empties a row with an empty field', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: { entry: null },
        });
        mountDay({ entries: [entry('pkg-1', 60)] });

        await type('[data-test="hours-1"]', '');
        await flushPromises();

        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-1',
                date: DATE,
                minutes: 0,
                description: null,
            },
        );
        expect(wrapper!.find('[data-test="day-total"]').text()).toBe('0:00');
        expect(wrapper!.find('[data-test="status-1"]').text()).toBe('');
    });

    it('shows a refusal of the server at the row and keeps the total', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: false,
            message: 'The month 2026-11 is locked.',
        });
        mountDay();

        await type('[data-test="hours-1"]', '2');
        await flushPromises();

        expect(
            wrapper!.find('[data-test="hours-1"]').attributes('aria-invalid'),
        ).toBe('true');
        expect(wrapper!.find('[role="alert"]').text()).toBe(
            'The month 2026-11 is locked.',
        );
        expect(wrapper!.find('[data-test="day-total"]').text()).toBe('0:00');
    });

    it('refuses what is no time without asking the server', async () => {
        mountDay();

        await type('[data-test="hours-1"]', '1:60');
        await flushPromises();

        expect(requestJson).not.toHaveBeenCalled();
        expect(wrapper!.find('[role="alert"]').text()).toBe(
            'timesheets:invalid',
        );
    });

    it('warns above the hours of a day but keeps the time', () => {
        mountDay({ entries: [entry('pkg-1', 540)], dayWarning: 480 });

        const total = wrapper!.find('[data-test="day-total"]');
        expect(total.text()).toBe('9:00');
        expect(total.attributes('title')).toBe('timesheets:long_day');
        expect(total.classes()).toContain('text-destructive');
    });

    it('takes no changes on a day of a locked month', () => {
        mountDay({ entries: [entry('pkg-1', 60)], locked: true });

        expect(
            wrapper!.find('[data-test="hours-1"]').attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper!.find('[data-test="note-1"]').attributes('disabled'),
        ).toBeDefined();
        expect(wrapper!.text()).toContain('timesheets:day.locked');
    });

    it('adds a row for a work package with one choice', async () => {
        mountDay({ packages: 9, entries: [entry('pkg-1', 60)] });
        expect(wrapper!.find('[data-test="hours-6"]').exists()).toBe(false);

        await wrapper!.find('select[name="add"]').setValue('pkg-6');

        expect(wrapper!.find('[data-test="hours-6"]').exists()).toBe(true);
    });
});

describe('a work package with a row for each job', () => {
    it('keeps the time of each job apart and books in the job of the row', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: { entry: entry('pkg-1', 30) },
        });
        const row = { ...packagesOf(1)[0] };
        wrapper = mount(Day, {
            attachTo: document.body,
            props: {
                date: DATE,
                today: DATE,
                locked: false,
                packages: [
                    { ...row, role_id: 'lead', role: 'Project lead' },
                    { ...row, role_id: 'dev', role: 'Developer' },
                ],
                bookable: ['pkg-1'],
                entries: [{ ...entry('pkg-1', 60), job_role_id: 'lead' }],
                dayWarning: 600,
                canBook: true,
                timer: null,
            },
            global: {
                mocks: { $t: (id: string) => id },
                stubs: { TimerBar: true },
            },
        });
        const fields = wrapper.findAll('[data-test="hours-1"]');
        expect(
            fields.map((c) => (c.element as HTMLInputElement).value),
        ).toEqual(['1:00', '']);

        await fields[1].setValue('0:30');
        await fields[1].trigger('change');
        await flushPromises();

        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-1',
                job_role_id: 'dev',
                date: DATE,
                minutes: 30,
                description: null,
            },
        );
        expect((fields[0].element as HTMLInputElement).value).toBe('1:00');
        expect(wrapper.find('[data-test="day-total"]').text()).toBe('1:30');
    });
});

describe('the row of a job taken away', () => {
    it('keeps its time open to change and takes none where it has none', () => {
        const row = { ...packagesOf(1)[0] };
        wrapper = mount(Day, {
            attachTo: document.body,
            props: {
                date: DATE,
                today: DATE,
                locked: false,
                packages: [
                    { ...row, role_id: 'lead', role: 'Lead', gone: true },
                    { ...row, role_id: 'dev', role: 'Developer', gone: true },
                ],
                bookable: ['pkg-1'],
                entries: [{ ...entry('pkg-1', 60), job_role_id: 'lead' }],
                dayWarning: 600,
                canBook: true,
                timer: null,
            },
            global: {
                mocks: { $t: (id: string) => id },
                stubs: { TimerBar: true },
            },
        });

        expect(
            wrapper
                .findAll('[data-test="hours-1"]')
                .map((c) => (c.element as HTMLInputElement).disabled),
        ).toEqual([false, true]);
    });
});

describe('moving between days', () => {
    it('links the day before and after by the calendar, also over the year end and a leap day', () => {
        mountDay({ date: '2028-02-29' });
        expect(
            wrapper!.find('[data-test="previous-day"]').attributes('href'),
        ).toBe('/timesheets/day?date=2028-02-28');
        expect(wrapper!.find('[data-test="next-day"]').attributes('href')).toBe(
            '/timesheets/day?date=2028-03-01',
        );
        wrapper!.unmount();

        mountDay({ date: '2026-12-31' });
        expect(wrapper!.find('[data-test="next-day"]').attributes('href')).toBe(
            '/timesheets/day?date=2027-01-01',
        );
    });

    it('links the week of the day', () => {
        mountDay();

        expect(
            wrapper!.find('[data-test="week-view"]').attributes('href'),
        ).toBe(`/timesheets?date=${DATE}`);
    });

    it('opens the day picked in the calendar', async () => {
        mountDay();
        const picker = wrapper!.find('[data-test="pick-day"]');

        (picker.element as HTMLInputElement).value = '2026-10-01';
        await picker.trigger('change');
        expect(router.get).toHaveBeenCalledWith(
            '/timesheets/day?date=2026-10-01',
        );

        (picker.element as HTMLInputElement).value = '';
        await picker.trigger('change');
        expect(router.get).toHaveBeenCalledOnce();
    });
});
