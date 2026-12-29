/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Week from './Week.vue';

type Sent = {
    minutes: number;
    without_task?: boolean;
    issue_id?: string;
    description?: string | null;
};
const sent = vi.hoisted(() => [] as Sent[]);
// What the server has: time on tasks and time without one.
const has = vi.hoisted(() => ({
    tasks: {} as Record<string, number>,
    rest: 0,
}));
const reload = vi.hoisted(() => vi.fn());
const post = vi.hoisted(() => vi.fn());
const refuse = vi.hoisted(() => ({
    next: null as string | null,
    wait: null as Promise<void> | null,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { template: '<a><slot /></a>' },
    router: { reload },
    useForm: () => {
        const form = {
            errors: {},
            processing: false,
            post,
            transform: () => form,
        };

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatDay: (day: string) => day }));
vi.mock('@/lib/shortcuts', () => ({ noteKeys: () => undefined }));
vi.mock('@/lib/requestJson', () => ({
    requestJson: async (_method: string, _url: string, body: Sent) => {
        sent.push(body);
        await refuse.wait;
        const message = refuse.next;
        refuse.next = null;

        return message
            ? { ok: false, message }
            : { ok: true, data: { entry: kept(body) } };
    },
}));

function kept(body: Sent) {
    const onTasks = () => Object.values(has.tasks).reduce((a, b) => a + b, 0);

    if (body.issue_id) {
        has.tasks[body.issue_id] = body.minutes;
    } else if (body.without_task) {
        has.rest = body.minutes;
    } else {
        has.rest = body.minutes - onTasks();
        has.tasks = body.minutes === 0 ? {} : has.tasks;
        has.rest = body.minutes === 0 ? 0 : has.rest;
    }

    const minutes = onTasks() + has.rest;

    return minutes === 0
        ? null
        : {
              description: 'text',
              duration_minutes: minutes,
              reject_reason: null,
          };
}

const day = '2026-12-01';
const task = (id: string, minutes: number, note: string | null = null) => ({
    issue_id: id,
    entry_id: 'e1',
    key: `AB-${id}`,
    title: `Task ${id}`,
    minutes,
    note,
});

function show(
    tasks: ReturnType<typeof task>[] | null,
    more: object[] = [],
): VueWrapper {
    has.tasks = {};
    (tasks ?? [])
        .filter((i) => i.entry_id === 'e1')
        .forEach(
            (i) =>
                (has.tasks[i.issue_id] =
                    (has.tasks[i.issue_id] ?? 0) + i.minutes),
        );
    has.rest = 180 - Object.values(has.tasks).reduce((a, b) => a + b, 0);

    return mount(Week, {
        props: {
            from: day,
            days: [{ date: day, locked: false }],
            packages: [{ id: 'p1', code: '1', name: 'Build', project: 'A' }],
            bookable: ['p1'],
            entries: [
                {
                    id: 'e1',
                    work_package_id: 'p1',
                    date: day,
                    duration_minutes: 180,
                    billable_minutes: 180,
                    description: 'AB-1: Task 1; AB-2: Login; Mail',
                    status: 'draft',
                    reject_reason: null,
                    correction: false,
                },
                ...(more as never[]),
            ],
            dayWarning: 600,
            canBook: true,
            timer: null,
            tasks,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                TimesheetTabs: true,
                RecurringLink: true,
                TimerBar: true,
                AddTask: {
                    name: 'AddTask',
                    emits: ['add'],
                    template: '<i />',
                },
                Heading: true,
            },
        },
    });
}

const at = (w: VueWrapper, name: string) =>
    w.find(`[data-test="cell-${name}-${day}"]`);
const value = (w: VueWrapper, name: string) =>
    (at(w, name).element as HTMLInputElement).value;

async function type(w: VueWrapper, name: string, text: string) {
    await at(w, name).setValue(text);
    await at(w, name).trigger('change');
    await flushPromises();
}

describe('tasks in the week (S-1842)', () => {
    beforeEach(() => {
        sent.length = 0;
    });

    it('works as before without tasks', async () => {
        const w = show(null);
        expect(w.find('[data-test="tasks-of-1"]').exists()).toBe(false);
        expect(w.findComponent({ name: 'AddTask' }).exists()).toBe(false);
        await type(w, '1', '2');
        expect(sent).toEqual([
            {
                work_package_id: 'p1',
                date: day,
                minutes: 120,
                description: 'AB-1: Task 1; AB-2: Login; Mail',
            },
        ]);
    });

    it('opens a work package and stores time on a task, undone with one press', async () => {
        const w = show([task('1', 90), task('2', 60, 'Login')]);
        expect(value(w, '1')).toBe('3:00');
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        expect(at(w, '1').text()).toBe('3:00');
        expect([
            value(w, 'AB-1'),
            value(w, 'AB-2'),
            value(w, '1-rest'),
        ]).toEqual(['1:30', '1:00', '0:30']);

        await type(w, 'AB-1', '1');
        expect(sent[0]).toMatchObject({ minutes: 60, issue_id: '1' });
        expect(at(w, '1').text()).toBe('2:30');
        expect(value(w, '1-rest')).toBe('0:30');

        await w.find('[data-test="undo"]').trigger('click');
        await flushPromises();
        expect(sent[1]).toMatchObject({ minutes: 90, issue_id: '1' });
        expect(at(w, '1').text()).toBe('3:00');

        // Without a task: the server adds what the tasks have.
        await type(w, '1-rest', '1');
        expect(sent[2]).toMatchObject({ minutes: 60, without_task: true });
        expect(sent[2]).not.toHaveProperty('issue_id');
        expect(at(w, '1').text()).toBe('3:30');
    });

    it('keeps what is typed while the time before is stored', async () => {
        const w = show([task('1', 90)]);
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        let go = () => {};
        refuse.wait = new Promise((resolve) => (go = resolve));
        await type(w, 'AB-1', '2');
        await type(w, '1-rest', '1');
        expect(sent).toHaveLength(1);
        go();
        refuse.wait = null;
        await flushPromises();
        expect(sent.map((s) => s.minutes)).toEqual([120, 60]);
        expect(at(w, '1').text()).toBe('3:00');
    });

    it('empties the tasks with their work package and brings all of it back', async () => {
        const w = show([task('1', 90), task('2', 60, 'Login')]);
        await type(w, '1', '');
        await w.find('[data-test="undo"]').trigger('click');
        await flushPromises();
        expect(sent.map((s) => [s.minutes, s.issue_id, s.description])).toEqual(
            [
                [0, undefined, 'AB-1: Task 1; AB-2: Login; Mail'],
                [60, '2', 'Login'],
                [90, '1', null],
                [180, undefined, 'AB-1: Task 1; AB-2: Login; Mail'],
            ],
        );
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        expect([value(w, 'AB-1'), value(w, '1-rest')]).toEqual([
            '1:30',
            '0:30',
        ]);
    });

    it('sends no note where the task has several, and says why time is refused', async () => {
        const w = show([task('1', 30, 'a'), task('1', 60, 'b')]);
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        expect(value(w, 'AB-1')).toBe('1:30');
        refuse.next = 'No day left';
        await type(w, 'AB-1', '20');
        expect(sent[0]).not.toHaveProperty('description');
        expect(w.text()).toContain('No day left');
        expect(at(w, '1').text()).toBe('3:00');
        // Which note had how much could not be brought back: no undo is offered.
        await type(w, 'AB-1', '20');
        expect(sent).toHaveLength(2);
        expect(w.find('[data-test="undo"]').exists()).toBe(false);
    });

    it('adds a task below its work package', async () => {
        const w = show([]);
        w.findComponent({ name: 'AddTask' }).vm.$emit('add', {
            id: '9',
            key: 'AB-9',
            title: 'New',
            work_package_id: 'p1',
        });
        await flushPromises();
        await type(w, 'AB-9', '0:30');
        expect(sent[0]).toMatchObject({
            minutes: 30,
            issue_id: '9',
            description: null,
        });
        expect(at(w, '1').text()).toBe('3:30');
    });

    it('shows the time of a second entry of the day beside the one it changes', async () => {
        const w = show(
            [task('1', 60), { ...task('2', 30), entry_id: 'e2' }],
            [
                {
                    id: 'e2',
                    work_package_id: 'p1',
                    date: day,
                    duration_minutes: 30,
                    billable_minutes: 30,
                    description: null,
                    status: 'draft',
                    reject_reason: null,
                    correction: false,
                },
            ],
        );
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        expect(at(w, '1').text()).toBe('3:30');
        expect([value(w, 'AB-1'), value(w, 'AB-2')]).toEqual(['1:00', '']);
        expect(value(w, '1-rest')).toBe('2:00');
        await type(w, 'AB-2', '0:45');
        expect(sent[0]).toMatchObject({ minutes: 45, issue_id: '2' });
        expect(at(w, '1').text()).toBe('4:15');
    });

    it('takes the time of the work package from the server and reads the week again where it differs', async () => {
        reload.mockClear();
        const w = show([task('1', 60)]);
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        await type(w, '1-rest', '1');
        expect(reload).not.toHaveBeenCalled();
        // Another window took the time off the task.
        has.tasks = {};
        await type(w, '1-rest', '0:30');
        expect(at(w, '1').text()).toBe('0:30');
        expect(reload).toHaveBeenCalledOnce();
    });

    it('hands the week in after what was typed is stored, and not when some of it was refused', async () => {
        post.mockClear();
        const w = show([task('1', 60)]);
        let go = () => {};
        refuse.wait = new Promise((resolve) => (go = resolve));
        await type(w, '1', '4');
        await w.find('[data-test="submit-week"]').trigger('click');
        await flushPromises();
        expect(post).not.toHaveBeenCalled();
        go();
        refuse.wait = null;
        await flushPromises();
        expect(post).toHaveBeenCalledOnce();
        refuse.next = 'No day left';
        await type(w, '1', '20');
        await w.find('[data-test="submit-week"]').trigger('click');
        await flushPromises();
        expect(post).toHaveBeenCalledOnce();
    });

    it('hands the week in once a wrong entry is taken out again, and shows it until then', async () => {
        post.mockClear();
        const w = show([task('1', 60)]);
        const was = value(w, '1');
        await type(w, '1', 'abc');
        await w.find('[data-test="submit-week"]').trigger('click');
        await flushPromises();
        expect(post).not.toHaveBeenCalled();
        expect(w.text()).toContain('timesheets:invalid');
        await type(w, '1', was);
        await w.find('[data-test="submit-week"]').trigger('click');
        await flushPromises();
        expect(post).toHaveBeenCalledOnce();
    });

    it('lets time on a task that is gone be taken off, without a way back', async () => {
        const w = show([{ ...task('1', 60), key: null, title: null } as never]);
        await w.find('[data-test="tasks-of-1"]').trigger('click');
        const cell = at(w, 'null');
        expect((cell.element as HTMLInputElement).disabled).toBe(false);
        await type(w, 'null', '0:30');
        expect(sent[0]).toMatchObject({ minutes: 30, issue_id: '1' });
        expect(w.find('[data-test="undo"]').exists()).toBe(false);
    });

    it('says that the week waits for somebody else once it is handed in, and names the days', () => {
        expect(show(null).find('[data-test="week-waits"]').exists()).toBe(
            false,
        );
        const w = show(null, [
            {
                id: 'e2',
                work_package_id: 'p1',
                date: day,
                duration_minutes: 60,
                billable_minutes: 60,
                description: null,
                status: 'submitted',
                reject_reason: null,
                correction: false,
            },
        ]);
        expect(w.get('[data-test="week-waits"]').text()).toBe(
            'timesheets:week.waits',
        );
        // 01.12.2026 is a Tuesday.
        expect(w.get(`[data-test="weekday-${day}"]`).text()).toBe(
            'timesheets:calendar.weekday.2',
        );
    });

    it('says what is wrong with a cell also when the person has gone on', async () => {
        const w = show(null);
        const cell = w.get(`[data-test="cell-1-${day}"]`);
        await cell.setValue('abc');
        await cell.trigger('change');
        await flushPromises();
        expect(w.get('[data-test="not-stored"]').text()).toContain(
            'timesheets:invalid',
        );
        await cell.setValue('1:30');
        await cell.trigger('change');
        await flushPromises();
        expect(w.find('[data-test="not-stored"]').exists()).toBe(false);
    });
});
