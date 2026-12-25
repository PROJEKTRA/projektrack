/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { requestJson } from '@/lib/requestJson';
import Week from '../../../modules/Timesheets/resources/js/pages/Week.vue';

/*
 * S-0944 and S-0945: the weekly timesheet moves with the keyboard, saves every
 * cell at once with undo, shows errors at the cell and warns about long days.
 */

// Stand-ins for the Inertia components, not components of the app.
/* eslint-disable vue/one-component-per-file */
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h, reactive } = await import('vue');

    return {
        Head: defineComponent({ render: () => null }),
        Link: defineComponent({
            props: { href: { type: [String, Object], default: '' } },
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
        usePage: () => ({ props: { auth: { permissions: [] } } }),
        router: { post: vi.fn(), delete: vi.fn() },
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
                reset: vi.fn(),
            }),
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({
    formatsMeta: () => ({
        locale: 'en-GB',
        timeZone: 'UTC',
        datePattern: null,
    }),
    formatDay: (date: string) => date,
}));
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

const DAYS = [
    '2026-11-02',
    '2026-11-03',
    '2026-11-04',
    '2026-11-05',
    '2026-11-06',
    '2026-11-07',
    '2026-11-08',
];

function packagesOf(count: number) {
    return Array.from({ length: count }, (_, i) => ({
        id: `pkg-${i + 1}`,
        code: String(i + 1),
        name: `Package ${i + 1}`,
        project: 'GG Operations',
    }));
}

function draft(packageId: string, date: string, minutes: number): Entry {
    return {
        id: `${packageId}-${date}`,
        work_package_id: packageId,
        date,
        duration_minutes: minutes,
        billable_minutes: minutes,
        description: null,
        status: 'draft',
        reject_reason: null,
        correction: false,
    };
}

let wrapper: VueWrapper | null = null;

function mountWeek(
    options: {
        packages?: number;
        entries?: Entry[];
        dayWarning?: number;
    } = {},
): VueWrapper {
    const packages = packagesOf(options.packages ?? 2);

    wrapper = mount(Week, {
        attachTo: document.body,
        props: {
            from: '2026-11-02',
            days: DAYS.map((date) => ({ date, locked: false })),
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

function cellAt(row: number, column: number): HTMLInputElement {
    return wrapper!.find(`[data-cell="${row}-${column}"]`)
        .element as HTMLInputElement;
}

/** Types like a person: the value arrives before the field is left. */
async function type(selector: string, text: string): Promise<void> {
    const cell = wrapper!.find(selector);
    (cell.element as HTMLInputElement).value = text;
    await cell.trigger('input');
    await nextTick();
    await cell.trigger('change');
}

async function press(row: number, column: number, key: string): Promise<void> {
    await wrapper!.find(`[data-cell="${row}-${column}"]`).trigger('keydown', {
        key,
    });
}

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.documentElement.dir = '';
    vi.mocked(requestJson).mockReset();
});

describe('keyboard', () => {
    it('moves between cells with the arrow keys and Enter', async () => {
        mountWeek();
        cellAt(0, 0).focus();

        await press(0, 0, 'ArrowRight');
        expect(document.activeElement).toBe(cellAt(0, 1));

        await press(0, 1, 'Enter');
        expect(document.activeElement).toBe(cellAt(1, 1));

        await press(1, 1, 'ArrowUp');
        expect(document.activeElement).toBe(cellAt(0, 1));

        await press(0, 1, 'ArrowLeft');
        expect(document.activeElement).toBe(cellAt(0, 0));

        await press(0, 0, 'ArrowDown');
        expect(document.activeElement).toBe(cellAt(1, 0));
    });

    it('keeps the caret moving inside a typed value', async () => {
        mountWeek();
        const input = cellAt(0, 1);
        input.focus();
        await nextTick();
        input.value = '1,5';
        await wrapper!.find('[data-cell="0-1"]').trigger('input');
        await nextTick();
        input.setSelectionRange(1, 1);

        await press(0, 1, 'ArrowRight');
        await press(0, 1, 'ArrowLeft');
        expect(document.activeElement).toBe(input);
    });

    it('runs the days from right to left in a right to left language', async () => {
        document.documentElement.dir = 'rtl';
        mountWeek();
        cellAt(0, 1).focus();

        await press(0, 1, 'ArrowRight');
        expect(document.activeElement).toBe(cellAt(0, 0));

        await press(0, 0, 'ArrowLeft');
        expect(document.activeElement).toBe(cellAt(0, 1));

        await press(0, 1, 'ArrowLeft');
        expect(document.activeElement).toBe(cellAt(0, 2));
    });

    it('isolates days, package keys and names for right to left text', () => {
        mountWeek();

        expect(wrapper!.findAll('thead bdi').map((b) => b.text())).toEqual(
            DAYS,
        );
        expect(wrapper!.findAll('tbody th bdi').map((b) => b.text())).toContain(
            '1',
        );
    });

    it('adds a row for a work package with one choice', async () => {
        mountWeek({
            packages: 9,
            entries: [draft('pkg-1', '2026-11-02', 60)],
        });
        expect(wrapper!.find('[data-test="cell-6-2026-11-02"]').exists()).toBe(
            false,
        );

        await wrapper!.find('select[name="add"]').setValue('pkg-6');

        expect(wrapper!.find('[data-test="cell-6-2026-11-02"]').exists()).toBe(
            true,
        );
    });
});

describe('saving', () => {
    it('books 90 minutes for "1,5" and "1:30" at once and undoes the last change', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: { entry: null },
        });
        mountWeek();

        const first = wrapper!.find('[data-test="cell-1-2026-11-02"]');
        await type('[data-test="cell-1-2026-11-02"]', '1,5');
        await flushPromises();
        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-1',
                date: '2026-11-02',
                minutes: 90,
                description: null,
            },
        );
        expect((first.element as HTMLInputElement).value).toBe('1:30');

        const second = wrapper!.find('[data-test="cell-2-2026-11-03"]');
        await type('[data-test="cell-2-2026-11-03"]', '1:30');
        await flushPromises();
        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-2',
                date: '2026-11-03',
                minutes: 90,
                description: null,
            },
        );
        expect(wrapper!.find('[data-test="week-total"]').text()).toBe('3:00');

        await wrapper!.find('[data-test="undo"]').trigger('click');
        await flushPromises();
        expect(requestJson).toHaveBeenLastCalledWith(
            'PUT',
            '/timesheets/cells',
            {
                work_package_id: 'pkg-2',
                date: '2026-11-03',
                minutes: 0,
                description: null,
            },
        );
        expect((second.element as HTMLInputElement).value).toBe('');
        expect(wrapper!.find('[data-test="week-total"]').text()).toBe('1:30');
        expect(wrapper!.find('[data-test="undo"]').exists()).toBe(false);
    });

    it('shows a refusal of the server at the cell', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: false,
            message: 'The month 2026-11 is locked.',
        });
        mountWeek();

        const cell = wrapper!.find('[data-test="cell-1-2026-11-02"]');
        await type('[data-test="cell-1-2026-11-02"]', '2');
        await flushPromises();

        expect(cell.attributes('aria-invalid')).toBe('true');
        expect(wrapper!.find('[role="status"]').text()).toContain(
            'The month 2026-11 is locked.',
        );
        expect(wrapper!.find('[data-test="week-total"]').text()).toBe('0:00');
        expect(wrapper!.find('[data-test="undo"]').exists()).toBe(false);
    });

    it('leaves 25 hours to the server, which knows the length of the day', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: false,
            message: 'A day has 24 hours.',
        });
        mountWeek();

        await type('[data-test="cell-1-2026-11-02"]', '25');
        await flushPromises();

        expect(requestJson).toHaveBeenCalledOnce();
        expect(wrapper!.find('[role="status"]').text()).toContain(
            'A day has 24 hours.',
        );
    });

    it.each(['abc', '27', '1:60'])(
        'refuses "%s" at the cell without saving',
        async (text) => {
            mountWeek();

            const cell = wrapper!.find('[data-test="cell-1-2026-11-02"]');
            await cell.trigger('focus');
            await type('[data-test="cell-1-2026-11-02"]', text);
            await flushPromises();

            expect(requestJson).not.toHaveBeenCalled();
            expect(cell.attributes('aria-invalid')).toBe('true');
            expect(wrapper!.find('[role="status"]').text()).toContain(
                'timesheets:invalid',
            );
        },
    );
});

describe('long days', () => {
    it('warns above the hours of a day but keeps the time', () => {
        mountWeek({
            entries: [
                draft('pkg-1', '2026-11-02', 660),
                draft('pkg-1', '2026-11-03', 600),
            ],
        });

        const long = wrapper!.find('[data-test="total-2026-11-02"]');
        expect(long.attributes('title')).toBe('timesheets:long_day');
        expect(long.classes()).toContain('text-destructive');
        expect(long.text()).toBe('11:00');

        const full = wrapper!.find('[data-test="total-2026-11-03"]');
        expect(full.attributes('title')).toBeUndefined();
        expect(full.classes()).not.toContain('text-destructive');
        expect(
            (
                wrapper!.find('[data-test="cell-1-2026-11-02"]')
                    .element as HTMLInputElement
            ).value,
        ).toBe('11:00');
    });

    it('warns from the hours the company configured', () => {
        mountWeek({
            entries: [draft('pkg-1', '2026-11-03', 540)],
            dayWarning: 480,
        });

        expect(
            wrapper!.find('[data-test="total-2026-11-03"]').attributes('title'),
        ).toBe('timesheets:long_day');
    });
});

describe('submitting and the saved cue', () => {
    it('offers the week for submission only when there is a draft', () => {
        mountWeek();

        expect(wrapper!.find('[data-test="submit-week"]').exists()).toBe(false);
        expect(wrapper!.find('[data-test="submit-hint"]').text()).toBe(
            'timesheets:submit_hint',
        );

        wrapper!.unmount();
        mountWeek({ entries: [draft('pkg-1', '2026-11-03', 60)] });

        expect(wrapper!.find('[data-test="submit-week"]').exists()).toBe(true);
        expect(wrapper!.find('[data-test="submit-hint"]').exists()).toBe(false);
    });

    it('says "saved" in a live region after a cell is stored', async () => {
        vi.mocked(requestJson).mockResolvedValue({
            ok: true,
            data: { entry: null },
        });
        mountWeek();
        const status = wrapper!.find('[data-test="saved"]');

        expect(status.attributes('aria-live')).toBe('polite');
        expect(status.text()).toBe('');

        await type('[data-test="cell-1-2026-11-02"]', '1,5');
        await flushPromises();

        expect(status.text()).toBe('timesheets:saved');
    });
});
