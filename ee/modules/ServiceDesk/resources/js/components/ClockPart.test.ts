// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// Proprietary. Not part of the Community Edition.

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import type { RequestClocks } from '../types';
import ClockPart from './ClockPart.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (at: string) => at }));

const show = (
    clock: Partial<RequestClocks['clocks'][number]>,
    replied = true,
): string =>
    mount(ClockPart, {
        props: {
            clocks: {
                from: 'all',
                contract: null,
                replied,
                clocks: [
                    {
                        kind: 'reply',
                        state: 'ended',
                        target_minutes: 60,
                        used_minutes: 60,
                        left_minutes: 0,
                        due_at: null,
                        missed_at: null,
                        ended_at: '2027-01-11T15:00:00+00:00',
                        ...clock,
                    },
                ],
            },
        },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, string>) =>
                    `${key.replace('servicedesk:clock.', '')} ${Object.values(values ?? {}).join('/')}`,
            },
        },
    })
        .get('[data-test=clock-reply]')
        .text();

it('says met, or that the request was solved without a reply', () => {
    expect(show({})).toContain('met');
    expect(show({}, false)).toContain('no_reply');
});

it('never shows a missed target as just used up, but how much it was exceeded by', () => {
    const missed_at = '2027-01-11T15:00:00+00:00';
    expect(show({ missed_at })).toBe(`missed ${missed_at}`);
    expect(show({ missed_at, used_minutes: 75 })).toContain('over 0:15/1:00');
    // A shorter target after another priority: missed from then on.
    expect(show({ missed_at, used_minutes: 50 })).toContain('used 0:50/1:00');
});
