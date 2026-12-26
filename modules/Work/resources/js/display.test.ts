/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import { boardAsked } from './board';
import { useBoardDisplay } from './display';

const team = (view: object | null) => () => JSON.stringify(view);

describe('the own display of a board', () => {
    beforeEach(() => localStorage.clear());

    it('keeps following the team when only a column is folded', async () => {
        const mine = useBoardDisplay('ana.web', team({ compact: true }));
        mine.collapse('Done');
        await nextTick();

        // Later the team changes what it shares: a person who only folded sees it.
        const later = useBoardDisplay('ana.web', team({ wide: true }));
        expect(later.view.value.wide).toBe(true);
        expect(later.folded('Done')).toBe(true);
        later.collapse('Done');
        expect(later.folded('Done')).toBe(false);
    });

    it('keeps what the person chose until the team view is asked for', async () => {
        const mine = useBoardDisplay('ana.web', team({ compact: true }));
        mine.collapse('Done');
        mine.view.value = { ...mine.view.value, compact: false, wide: true };
        await nextTick();
        expect(
            useBoardDisplay('ana.web', team({ compact: true })).view.value.wide,
        ).toBe(true);

        await mine.follow();
        const again = useBoardDisplay('ana.web', team({ compact: true }));
        expect(again.view.value.wide).toBe(false);
        expect(again.view.value.compact).toBe(true);
        expect(again.folded('Done')).toBe(true);
    });

    it('leaves the own display alone while a saved view is open (S-1808)', async () => {
        const mine = useBoardDisplay('ana.web', team(null));
        mine.view.value = { ...mine.view.value, compact: true };
        await nextTick();
        const asked = useBoardDisplay(
            'ana.web',
            team(null),
            boardAsked({ lanes: 'assignee', wide: '1', fields: 'none' }).view,
        );
        expect(asked.view.value).toMatchObject({
            lanes: 'assignee',
            wide: true,
            compact: false,
            fields: [],
        });
        asked.view.value = { ...asked.view.value, colour: 'due' };
        await nextTick();
        expect(useBoardDisplay('ana.web', team(null)).view.value).toMatchObject(
            { compact: true, lanes: 'none', colour: 'none' },
        );
    });

    it('starts with nothing folded when what is stored cannot be read', () => {
        localStorage.setItem('board.folded.ana.web', 'no json');

        expect(useBoardDisplay('ana.web', team(null)).folded('Done')).toBe(
            false,
        );
    });
});
