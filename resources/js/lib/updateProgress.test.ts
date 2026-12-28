// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { afterEach, expect, it, vi } from 'vitest';
import { askProgress } from './updateProgress';

const run = { phase: 'running', step: 'backup', from: '0.31.0', to: '0.31.1' };
const before = { closed: false, over: false, run };
const answer = (status: number, body: unknown = {}) =>
    vi.stubGlobal(
        'fetch',
        vi.fn(() =>
            Promise.resolve(new Response(JSON.stringify(body), { status })),
        ),
    );

afterEach(() => vi.unstubAllGlobals());

it('S-1879 goes on asking while the pages are closed or nothing answers', async () => {
    answer(503);
    expect(await askProgress('/x', before)).toEqual({
        ...before,
        closed: true,
    });
    vi.stubGlobal(
        'fetch',
        vi.fn(() => Promise.reject(new Error('gone'))),
    );
    expect(await askProgress('/x', { ...before, closed: true })).toEqual({
        ...before,
        closed: true,
    });
    answer(429);
    expect(await askProgress('/x', before)).toEqual(before);
});

it('S-1879 says the step, and when it is over', async () => {
    answer(200, { run: { ...run, step: 'prepare' } });
    expect(await askProgress('/x', { ...before, closed: true })).toEqual({
        closed: false,
        over: false,
        run: { ...run, step: 'prepare' },
    });
    answer(200, { run: null });
    expect((await askProgress('/x', before)).over).toBe(true);
    // The new version may ask for a sign-in first.
    answer(401);
    expect((await askProgress('/x', before)).over).toBe(true);
});
