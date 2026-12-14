/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { columnOf, leaves, statusFor } from './packageBoard';
import type { PackageData } from './types';

const pkg = (over: Partial<PackageData> = {}) =>
    ({
        id: 'a',
        parent_id: null,
        status: 'open',
        percent_complete: 0,
        booked_minutes: 0,
        ...over,
    }) as PackageData;

describe('the board of work packages', () => {
    it('puts a package in the column of what is known about it', () => {
        expect(columnOf(pkg())).toBe('new');
        expect(columnOf(pkg({ booked_minutes: 15 }))).toBe('active');
        expect(columnOf(pkg({ percent_complete: 40 }))).toBe('active');
        expect(columnOf(pkg({ percent_complete: 100 }))).toBe('active');
        expect(columnOf(pkg({ status: 'closed' }))).toBe('closed');
    });

    it('closes and reopens, and leaves the rest to what happens in the work', () => {
        expect(statusFor(pkg(), 'closed')).toBe('closed');
        // Only the column a reopened package would land in is offered.
        const begun = pkg({ status: 'closed', booked_minutes: 30 });
        expect(statusFor(begun, 'active')).toBe('open');
        expect(statusFor(begun, 'new')).toBeNull();
        expect(statusFor(pkg({ status: 'closed' }), 'new')).toBe('open');
        expect(statusFor(pkg({ status: 'closed' }), 'active')).toBeNull();
        expect(statusFor(pkg(), 'active')).toBeNull();
        expect(statusFor(pkg({ status: 'closed' }), 'closed')).toBeNull();
    });

    it('shows the packages nothing lies under', () => {
        const all = [
            pkg({ id: 'a' }),
            pkg({ id: 'b', parent_id: 'a' }),
            pkg({ id: 'c' }),
        ];

        expect(leaves(all).map((p) => p.id)).toEqual(['b', 'c']);
    });
});
