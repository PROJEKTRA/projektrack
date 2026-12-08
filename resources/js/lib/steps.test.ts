/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { isSettled, settledCount } from './steps';
import type { Step } from './steps';

const step = (done: boolean, skipped: boolean): Step => ({
    label: 'core:dashboard.step.team',
    href: '/admin/users',
    done,
    skipped,
});

describe('getting started progress', () => {
    it.each([
        [false, false, false],
        [true, false, true],
        [false, true, true],
        [true, true, true],
    ])(
        'done %s, skipped %s counts as settled: %s',
        (done, skipped, settled) => {
            expect(isSettled(step(done, skipped))).toBe(settled);
        },
    );

    it('counts done and skipped steps, each once', () => {
        expect(
            settledCount([
                step(true, false),
                step(false, true),
                step(true, true),
                step(false, false),
            ]),
        ).toBe(3);
        expect(settledCount([])).toBe(0);
    });
});
