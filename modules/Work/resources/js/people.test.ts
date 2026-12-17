// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { describe, expect, it, vi } from 'vitest';
import { choiceName } from './people';

vi.mock('@/i18n/strings', () => ({
    t: (key: string, values: Record<string, string>) =>
        `${key} ${values.name} ${values.date}`,
}));
vi.mock('@/i18n/formats', () => ({ formatDay: (day: string) => `[${day}]` }));

describe('choiceName', () => {
    it('adds until when somebody is away, and leaves the others as they are', () => {
        expect(choiceName({ id: '1', name: 'Demo' })).toBe('Demo');
        expect(choiceName({ id: '1', name: 'Demo', away: null })).toBe('Demo');
        expect(choiceName({ id: '1', name: 'Demo', away: '2026-11-09' })).toBe(
            'work:away_until Demo [2026-11-09]',
        );
    });
});
