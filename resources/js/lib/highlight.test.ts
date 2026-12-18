/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { highlight } from './highlight';

describe('highlight', () => {
    it('cuts a text at every match, whatever the case', () => {
        expect(highlight('Alfa Portal alfa', 'ALFA')).toEqual([
            { text: 'Alfa', match: true },
            { text: ' Portal ', match: false },
            { text: 'alfa', match: true },
        ]);
    });

    it('leaves a text whole when there is nothing to find', () => {
        expect(highlight('Alfa', '')).toEqual([{ text: 'Alfa', match: false }]);
        expect(highlight('Alfa', 'xyz')).toEqual([
            { text: 'Alfa', match: false },
        ]);
    });

    it('takes markup and pattern characters as plain text', () => {
        expect(highlight('<b>a.*</b>', '.*')).toEqual([
            { text: '<b>a', match: false },
            { text: '.*', match: true },
            { text: '</b>', match: false },
        ]);
    });
});
