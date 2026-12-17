/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import {
    booked,
    keyOf,
    rowKey,
    rowText,
} from '../../../modules/Timesheets/resources/js/rows';

const p = { id: 'wp', code: '1', name: 'Consulting', project: 'GG' };

describe('timesheet rows', () => {
    it('are the package itself without a job', () => {
        expect(keyOf(p)).toBe('wp');
        expect(booked('wp')).toEqual({ work_package_id: 'wp' });
        expect(rowText(p)).toBe('GG: 1 Consulting');
    });

    it('book in their job and say which where there are several', () => {
        const row = { ...p, role_id: 'dev', role: 'Developer' };

        expect(keyOf(row)).toBe(rowKey('wp', 'dev'));
        expect(booked(keyOf(row))).toEqual({
            work_package_id: 'wp',
            job_role_id: 'dev',
        });
        expect(rowText(row)).toBe('GG: 1 Consulting · Developer');
    });
});
