/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { toggleRight } from './rights';
import type { Right } from './rights';

const right = (key: string, needs: string[] = [], allowed = true): Right => ({
    key,
    name: key,
    help: '',
    risk: 'none',
    sensitive: false,
    needs,
    project: false,
    light: false,
    two_factor: false,
    allowed,
});

const rights = [
    right('view'),
    right('edit', ['view']),
    right('delete', ['edit']),
    right('other'),
    right('hidden', [], false),
    right('odd', ['hidden']),
];

describe('toggleRight', () => {
    it('brings the rights a right does nothing without', () => {
        expect(toggleRight(['other'], rights, 'delete', true)).toEqual([
            'view',
            'edit',
            'delete',
            'other',
        ]);
    });

    it('takes along the rights that do nothing without it', () => {
        expect(
            toggleRight(
                ['view', 'edit', 'delete', 'other'],
                rights,
                'view',
                false,
            ),
        ).toEqual(['other']);
    });

    it('does not give what the person may not give', () => {
        expect(toggleRight([], rights, 'odd', true)).toEqual(['odd']);
    });
});
