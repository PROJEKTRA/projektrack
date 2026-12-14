/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keep, stored } from './storage';

describe('storage of the browser', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('holds a value and gives it back', () => {
        keep('k', 'v');

        expect(stored('k')).toBe('v');
    });

    it('does no harm where it is blocked', () => {
        const blocked = () => {
            throw new DOMException('blocked', 'SecurityError');
        };
        vi.stubGlobal('localStorage', { getItem: blocked, setItem: blocked });

        expect(stored('k')).toBeNull();
        expect(() => keep('k', 'v')).not.toThrow();
    });
});
