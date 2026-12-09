/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    memberChoices,
    namesOf,
} from '../../../modules/Projects/resources/js/people';

const member = (
    user_id: string,
    name: string,
    left_on: string | null = null,
) => ({
    id: `m-${user_id}-${name}`,
    user_id,
    name,
    role: 'Member',
    left_on,
});

describe('owner and assignees of a work package', () => {
    const members = [
        member('u1', 'Ana Test'),
        member('u1', 'Ana Test'),
        member('u2', 'Ben Test', '2026-11-30'),
        member('u3', 'Cem Test', '2026-12-09'),
    ];

    it('offers each current member once', () => {
        expect(memberChoices(members, '2026-12-09')).toEqual([
            { value: 'u1', text: 'Ana Test' },
            { value: 'u3', text: 'Cem Test' },
        ]);
        expect(memberChoices(members, '2026-12-10')).toEqual([
            { value: 'u1', text: 'Ana Test' },
        ]);
    });

    it('names the people of a package and leaves out unknown ids', () => {
        expect(namesOf(['u3', 'u9', 'u1'], members)).toEqual([
            'Cem Test',
            'Ana Test',
        ]);
        expect(namesOf([], members)).toEqual([]);
    });
});
