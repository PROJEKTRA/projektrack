// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
import { describe, expect, it } from 'vitest';
import {
    assistantOpen,
    assistantTalk,
    assistantText,
    forgetAssistant,
    placeOf,
} from './assistant';

const id = '01masq29yvsb1qvmd7xppdyj2v';

describe('the place of the assistant (S-1861)', () => {
    it.each([
        [`/projects/${id}`, { project: id }],
        [`/projects/${id.toUpperCase()}/plan`, { project: id }],
        [`/tasks/projects/${id}/board`, { project: id }],
        [`/tasks?project_id=${id}`, { project: id }],
        [`/tasks/${id}`, { issue: id }],
        [`/crm/companies/${id}`, { company: id }],
        ['/projects/templates', {}],
        ['/dashboard', {}],
    ])('reads %s', (address, place) => {
        expect(placeOf(address)).toEqual(place);
    });

    it('keeps nothing for the next person', () => {
        assistantOpen.value = true;
        assistantText.value = 'new customer';
        assistantTalk.push({});
        forgetAssistant();
        expect([
            assistantOpen.value,
            assistantText.value,
            assistantTalk.length,
        ]).toEqual([false, '', 0]);
    });
});
