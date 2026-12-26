/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { dropPlace, placeOf } from './packageOrder';

// 1 (1.1, 1.2 (1.2.1), 1.3), 2, 3
const rows = [
    { id: '1', parent_id: null },
    { id: '1.1', parent_id: '1' },
    { id: '1.2', parent_id: '1' },
    { id: '1.2.1', parent_id: '1.2' },
    { id: '1.3', parent_id: '1' },
    { id: '2', parent_id: null },
    { id: '3', parent_id: null },
];

describe('where a dragged package goes', () => {
    it('goes before, below and after another one', () => {
        expect(dropPlace(rows, '1.3', '1.1', 'before')).toEqual({
            parentId: '1',
            place: 0,
        });
        expect(dropPlace(rows, '1.3', '2', 'into')).toEqual({
            parentId: '2',
            place: 0,
        });
        expect(dropPlace(rows, '1.1', '3', 'after')).toEqual({
            parentId: null,
            place: 3,
        });
        // Down among its own: the place is counted without itself.
        expect(dropPlace(rows, '1.1', '1.3', 'after')).toEqual({
            parentId: '1',
            place: 2,
        });
    });

    it('stands first inside a package whose next row is the first one inside', () => {
        expect(dropPlace(rows, '3', '1', 'after')).toEqual({
            parentId: '1',
            place: 0,
        });
        expect(dropPlace(rows, '3', '1', 'into')).toEqual({
            parentId: '1',
            place: 3,
        });
    });

    it('goes nowhere below itself or where it stands', () => {
        expect(dropPlace(rows, '1', '1', 'into')).toBeNull();
        expect(dropPlace(rows, '1', '1.2.1', 'into')).toBeNull();
        expect(dropPlace(rows, '1.2', '1.2.1', 'before')).toBeNull();
        expect(dropPlace(rows, '1.2', '1.1', 'after')).toBeNull();
        expect(dropPlace(rows, '1.2', '1.3', 'before')).toBeNull();
        expect(dropPlace(rows, '1.3', '1', 'into')).toBeNull();
    });

    it('knows the place to go back to', () => {
        expect(placeOf(rows, '1.2')).toEqual({ parentId: '1', place: 1 });
        expect(placeOf(rows, '3')).toEqual({ parentId: null, place: 2 });
    });
});
