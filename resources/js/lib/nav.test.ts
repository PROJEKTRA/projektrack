/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { activePath, groupNav, openGroups, toggleGroup } from './nav';

const item = (path: string, group?: 'work' | 'time' | 'admin') => ({
    path,
    group,
});

describe('groupNav', () => {
    it('keeps the order of groups and of entries inside them', () => {
        const groups = groupNav([
            item('/dashboard'),
            item('/projects', 'work'),
            item('/timesheets', 'time'),
            item('/crm', 'work'),
            item('/absences', 'time'),
        ]);

        expect(groups.map((g) => [g.key, g.items.map((i) => i.path)])).toEqual([
            [null, ['/dashboard']],
            ['work', ['/projects', '/crm']],
            ['time', ['/timesheets', '/absences']],
        ]);
    });

    it('shows a group of one entry as a plain link', () => {
        const groups = groupNav([
            item('/dashboard'),
            item('/timesheets', 'time'),
            item('/admin/users', 'admin'),
            item('/admin/modules', 'admin'),
        ]);

        expect(groups.map((g) => [g.key, g.items.map((i) => i.path)])).toEqual([
            [null, ['/dashboard', '/timesheets']],
            ['admin', ['/admin/users', '/admin/modules']],
        ]);
    });
});

describe('activePath', () => {
    const paths = ['/dashboard', '/timesheets', '/timesheets/approvals'];

    it('takes the longest entry the page lies under', () => {
        expect(activePath(paths, '/timesheets/approvals')).toBe(
            '/timesheets/approvals',
        );
        expect(activePath(paths, '/timesheets/approvals/4')).toBe(
            '/timesheets/approvals',
        );
        expect(activePath(paths, '/timesheets')).toBe('/timesheets');
    });

    it('does not match a path that only starts with the same letters', () => {
        expect(activePath(['/quote'], '/quotes')).toBeNull();
    });
});

describe('open groups', () => {
    it('opens the group of the current page when nothing is remembered', () => {
        expect(openGroups(null, 'time')).toEqual(['time']);
    });

    it('keeps what the person chose and adds the current group', () => {
        expect(openGroups('["admin"]', 'work')).toEqual(['admin', 'work']);
        expect(openGroups('["admin","work"]', 'work')).toEqual([
            'admin',
            'work',
        ]);
    });

    it('ignores a broken remembered value', () => {
        expect(openGroups('{oops', null)).toEqual([]);
        expect(openGroups('{"a":1}', 'work')).toEqual(['work']);
    });

    it('closes and opens a group', () => {
        expect(toggleGroup(['time', 'work'], 'time')).toEqual(['work']);
        expect(toggleGroup(['work'], 'time')).toEqual(['work', 'time']);
    });
});
