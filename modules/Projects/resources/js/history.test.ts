/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { useBundle } from '@/i18n/strings';
import { actionLabel, fieldLabel } from './history';

/* BL-056: every field the history may name has a label in every language. */

const php = readFileSync('modules/Projects/Domain/History.php', 'utf8');
const fields = [
    ...(
        /public const array FIELDS = \[([^\]]+)\]/.exec(php)?.[1] ?? ''
    ).matchAll(/'([a-z_]+)'/g),
].map((m) => m[1]);

const actions = [
    ...(
        /private const array ACTIONS = \[([\s\S]+?)\n    \];/.exec(php)?.[1] ??
        ''
    ).matchAll(/=> \['[a-z_]+', '([a-z_]+)'\]/g),
].map((m) => m[1]);

function use(locale: string): Record<string, string> {
    const file = JSON.parse(
        readFileSync(`modules/Projects/lang/${locale}/projects.json`, 'utf8'),
    ) as Record<string, string>;
    const messages = Object.fromEntries(
        Object.entries(file).map(([key, text]) => [`projects:${key}`, text]),
    );
    useBundle({
        locale,
        dir: 'ltr',
        version: locale,
        messages,
        sources: {},
        reserved: {},
    });

    return messages;
}

describe('fieldLabel', () => {
    it('reads the allowed fields from the server code', () => {
        expect(fields.length).toBeGreaterThan(20);
        expect(fields).toContain('budget_minor');
    });

    it.each(['en', 'bs', 'de'])('names every allowed field in %s', (locale) => {
        const messages = use(locale);
        const restricted = messages['projects:history.restricted'];

        for (const field of fields) {
            const label = fieldLabel(field);

            expect(label, field).not.toBe(restricted);
            expect(label, field).not.toContain('string_missing');
            expect(label.length, field).toBeGreaterThan(0);
        }
    });

    it('shows a field that is not known as a restricted one', () => {
        const messages = use('en');

        expect(fieldLabel('secret_field')).toBe(
            messages['projects:history.restricted'],
        );
    });
});

/* BL-102: the paste of work packages and its undo are shown in words. */
describe('actionLabel', () => {
    it('reads the actions from the server code', () => {
        expect(actions).toEqual(
            expect.arrayContaining([
                'created',
                'updated',
                'pasted',
                'paste_undone',
            ]),
        );
    });

    it.each(['en', 'bs', 'de'])('names every action in %s', (locale) => {
        const messages = use(locale);

        for (const action of new Set(actions)) {
            const label = actionLabel(action);

            expect(label, action).not.toContain('string_missing');
            expect(label.length, action).toBeGreaterThan(0);
            expect(label, action).toBe(messages[`projects:history.${action}`]);
        }
        expect(actionLabel('pasted')).not.toBe(actionLabel('paste_undone'));
    });
});
