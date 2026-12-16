/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { setFormats } from '@/i18n/formats';
import { fieldText } from './customFields';
import type { CustomField } from './types';

/* BL-052: how the value of an own field of a project is shown. */

const field = (type: string): CustomField => ({
    id: 'f1',
    name: 'Field',
    type,
    options: [],
    required: false,
    restricted: false,
    in_list: false,
});

describe('fieldText', () => {
    it('shows nothing for a field without a value', () => {
        expect(fieldText(field('text'), undefined)).toBe('');
        expect(fieldText(field('text'), {})).toBe('');
        expect(fieldText(field('number'), { f1: '' })).toBe('');
    });

    it('shows text, numbers and choices as they are stored', () => {
        expect(fieldText(field('text'), { f1: 'Cost centre 4711' })).toBe(
            'Cost centre 4711',
        );
        expect(fieldText(field('number'), { f1: '3.5' })).toBe('3.5');
        expect(fieldText(field('select'), { f1: 'North' })).toBe('North');
    });

    it('shows a date in the regional format', () => {
        setFormats({
            locale: 'bs',
            timeZone: 'UTC',
            datePattern: 'dd.MM.yyyy',
        });

        expect(fieldText(field('date'), { f1: '2026-12-16' })).toBe(
            '16.12.2026',
        );
    });
});
