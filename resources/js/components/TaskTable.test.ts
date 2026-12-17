/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import TaskTable from '../../../modules/Work/resources/js/components/TaskTable.vue';
import type { Row } from '../../../modules/Work/resources/js/types';
import { useBundle } from '../i18n/strings';

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: {},
}));
vi.mock('vue-sonner', () => ({ toast: {} }));

const row = (id: string, priority: string, name: string | null) =>
    ({
        id,
        key: id,
        title: id,
        type: 'Task',
        labels: [],
        status: 'To do',
        category: 'todo',
        priority,
        assignee: name ? { id: name, name } : null,
        due_date: null,
        project: 'P',
    }) as unknown as Row;

describe('group headings of the task list', () => {
    beforeAll(() =>
        useBundle({
            locale: 'en',
            dir: 'ltr',
            version: 'table',
            messages: {
                'work:priority.high': 'High',
                'work:priority.low': 'Low',
                'work:filter.nobody': 'Nobody',
            },
            sources: {},
            reserved: {},
        }),
    );

    const headings = (sort: string, sortable = true) =>
        mount(TaskTable, {
            props: {
                rows: [
                    row('A-1', 'high', 'Ada'),
                    row('A-2', 'high', null),
                    row('A-3', 'low', null),
                ],
                sort,
                sortable,
            },
            global: { mocks: { $t: (id: string) => id } },
        })
            .findAll('[data-test="group"]')
            .map((r) => r.text());

    it('says once where each group of the sorted column begins', () => {
        expect(headings('priority')).toEqual(['High', 'Low']);
        expect(headings('assignee')).toEqual(['Ada', 'Nobody']);
    });

    it('keeps two people of one name apart', () => {
        const rows = ['u1', 'u2'].map((id) => ({
            ...row(id, 'low', 'Ada'),
            assignee: { id, name: 'Ada' },
        }));
        const wrapper = mount(TaskTable, {
            props: { rows, sort: 'assignee', sortable: true },
            global: { mocks: { $t: (id: string) => id } },
        });

        expect(wrapper.findAll('[data-test="group"]')).toHaveLength(2);
    });

    it('has none for another order, or while a query gives the order', () => {
        expect(headings('title')).toEqual([]);
        expect(headings('priority', false)).toEqual([]);
    });
});

describe('columns a person put away', () => {
    it('leaves them out of the head and of every row', () => {
        const wrapper = mount(TaskTable, {
            props: {
                rows: [row('A-1', 'high', 'Ada')],
                hidden: ['priority', 'assignee'],
            },
            global: { mocks: { $t: (id: string) => id } },
        });

        expect(wrapper.findAll('thead th').map((h) => h.text())).toEqual([
            'work:field.key',
            'work:field.title',
            'work:field.status',
            'work:field.due_date',
        ]);
        expect(wrapper.findAll('tbody td')).toHaveLength(4);
    });
});

describe('a title without a space', () => {
    // It would widen the table past its frame and hide the last columns.
    it('breaks inside its cell', () => {
        const wrapper = mount(TaskTable, {
            props: { rows: [row('A-1', 'high', 'Ada')] },
            global: { mocks: { $t: (id: string) => id } },
        });

        expect(
            wrapper.find('[data-task-link]').element.closest('td')?.className,
        ).toContain('wrap-anywhere');
    });
});
