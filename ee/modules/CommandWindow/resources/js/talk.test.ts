// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.
import { describe, expect, it } from 'vitest';
import { optionsOf, readyValues, stepOf } from './talk';
import type { Field, Proposed } from './talk';

const field = (over: Partial<Field>): Field => ({
    name: 'x',
    kind: 'text',
    label: 'X',
    value: null,
    required: false,
    options: [],
    by: null,
    options_by: {},
    source: null,
    ...over,
});
const step = (over: Partial<Proposed>) =>
    stepOf({
        action: 'a',
        title: 'A',
        name: 'N',
        makes: null,
        fields: [],
        message: null,
        note: null,
        page: null,
        ...over,
    });

describe('the steps of a proposal (S-1863)', () => {
    it('starts every kind of field with a value a form can hold', () => {
        const s = step({
            fields: [
                field({ name: 'text' }),
                field({ name: 'yes', kind: 'yes' }),
                field({ name: 'lines', kind: 'lines' }),
                field({ name: 'day', kind: 'day', value: '2027-02-01' }),
            ],
        });
        expect(s.values).toEqual({
            text: '',
            yes: false,
            lines: [],
            day: '2027-02-01',
        });
    });

    it('takes what a step makes out of the choice when that step is left out', () => {
        const project = field({
            name: 'project',
            kind: 'choice',
            options: [
                { value: '@0', text: 'New' },
                { value: 'p1', text: 'Old' },
            ],
        });
        const steps = [step({ makes: 'project' }), step({ fields: [project] })];
        expect(optionsOf(project, steps[1], steps)).toHaveLength(2);
        steps[0].skipped = true;
        expect(optionsOf(project, steps[1], steps)).toEqual([
            { value: 'p1', text: 'Old' },
        ]);
    });

    it('offers what belongs to the other choice', () => {
        const person = field({
            name: 'person',
            kind: 'choice',
            by: 'project',
            options_by: { p1: [{ value: 'u1', text: 'Amar' }] },
        });
        const s = step({
            fields: [field({ name: 'project', value: 'p1' }), person],
        });
        expect(optionsOf(person, s, [s])).toHaveLength(1);
        s.values.project = 'p2';
        expect(optionsOf(person, s, [s])).toEqual([]);
    });

    it('waits for the step it needs, then sends its id; an empty field says nothing', () => {
        const steps = [
            step({ name: 'Novi' }),
            step({
                fields: [
                    field({ name: 'company_id', value: '@0' }),
                    field({ name: 'note' }),
                ],
            }),
        ];
        expect(readyValues(steps[1], steps)).toEqual({ waits: steps[0] });
        steps[0].done = { id: 'c1', text: 'Novi', url: null };
        expect(readyValues(steps[1], steps)).toEqual({
            values: { company_id: 'c1' },
        });
    });
});
