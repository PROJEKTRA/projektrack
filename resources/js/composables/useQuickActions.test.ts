/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it, vi } from 'vitest';
import { useQuickActions } from './useMainNav';

const page = vi.hoisted(() => ({
    props: { auth: { permissions: [] as string[] } },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const titles = () => useQuickActions().map((item) => item.title);

describe('the quick actions of the command palette', () => {
    it('offers booking time only to a person who may view and book time', () => {
        page.props.auth.permissions = ['timesheets.view', 'timesheets.book'];

        const book = useQuickActions().find(
            (item) => item.title === 'core:search.action.book_time',
        );

        expect(book).toBeDefined();
        expect(JSON.stringify(book?.href)).toContain('/timesheets');
    });

    it.each([
        [[]],
        [['timesheets.view']],
        [['timesheets.book']],
        [['projects.view']],
    ])('hides booking time for the permissions %j', (permissions) => {
        page.props.auth.permissions = permissions;

        expect(titles()).not.toContain('core:search.action.book_time');
    });

    it('keeps the own pages for everyone', () => {
        page.props.auth.permissions = [];

        expect(titles()).toEqual([
            'core:search.action.notifications',
            'core:search.action.profile',
            'core:search.action.security',
            'core:search.action.appearance',
        ]);
    });
});
