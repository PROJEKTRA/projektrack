/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { startsOpen } from './startsOpen';

/*
 * A tablet held upright is too narrow for a wide menu beside the content, so the first visit starts with
 * the menu folded. A choice the user made (cookie) always wins.
 */
describe('sidebar on the first visit', () => {
    it('starts folded on a narrow screen without a saved choice', () => {
        expect(startsOpen(true, '', 820)).toBe(false);
        expect(startsOpen(true, 'other=1', 1023)).toBe(false);
    });

    it('starts open on a wide screen without a saved choice', () => {
        expect(startsOpen(true, '', 1024)).toBe(true);
        expect(startsOpen(true, '', 1366)).toBe(true);
    });

    it('keeps what the user chose, however wide the screen is', () => {
        expect(startsOpen(true, 'sidebar_state=true', 820)).toBe(true);
        expect(startsOpen(false, 'a=1; sidebar_state=false', 1600)).toBe(false);
    });
});
