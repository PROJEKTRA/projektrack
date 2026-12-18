/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { dropCard } from './drop';
import type { Column, Row } from './types';

const post = vi.hoisted(() => vi.fn());
const error = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({ router: { post } }));
vi.mock('vue-sonner', () => ({ toast: { error } }));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const card = { id: 'c1', column: 'w1.todo', version: 4 } as Row;
const other = { id: 'c2', column: 'w1.doing', version: 1 } as Row;
const doing: Column = {
    name: 'Doing',
    statuses: ['w1.doing'],
    limit: null,
    category: 'in_progress',
};
const todo: Column = { ...doing, name: 'Todo', statuses: ['w1.todo'] };
const may = { move: true, rank: true };

describe('drop of a card', () => {
    beforeEach(() => {
        post.mockReset();
        error.mockReset();
    });

    it('sends column, row and place in one request', () => {
        dropCard(card, doing, other, { assignee_id: 'b' }, may);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('c1'),
            { status: 'doing', assignee_id: 'b', version: 4, before: 'c2' },
            expect.anything(),
        );
    });

    it('sends only what the person may and what changes', () => {
        dropCard(card, todo, null, null, may);
        expect(post).not.toHaveBeenCalled();

        dropCard(card, todo, other, null, { move: true, rank: false });
        expect(post).not.toHaveBeenCalled();

        dropCard(card, todo, other, null, may);
        expect(post.mock.calls[0]?.[1]).toEqual({ before: 'c2' });

        dropCard(
            card,
            doing,
            null,
            { priority: 'low' },
            { move: false, rank: true },
        );
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('does not ask for a column the workflow of the card does not have', () => {
        const foreign = { ...doing, statuses: ['w9.doing'] };

        dropCard(card, foreign, other, { priority: 'low' }, may);

        expect(post).not.toHaveBeenCalled();
        expect(error).toHaveBeenCalledWith('work:errors.no_way');
    });

    it('shows the reason of a refusal, and the card stays where it is', () => {
        dropCard(card, doing, other, { assignee_id: 'b' }, may);
        const options = post.mock.calls[0]?.[2];

        options.onError({ transition: 'The workflow has no such step.' });
        expect(error).toHaveBeenCalledWith('The workflow has no such step.');
        // A refusal is no second request: nothing is sent to undo or to retry.
        expect(post).toHaveBeenCalledTimes(1);
        expect(card.column).toBe('w1.todo');

        expect(options.onHttpException({ status: 403 })).toBe(false);
        expect(error).toHaveBeenCalledWith('work:errors.no_drop');
        expect(options.onHttpException({ status: 500 })).toBeUndefined();
    });
});
