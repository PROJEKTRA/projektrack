/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/vue3';
import TimerBar from '../../../modules/Timesheets/resources/js/components/TimerBar.vue';

/*
 * S-0946: the timer started, stopped or discarded on the day view returns to
 * that day; on the week it returns to the week as before.
 */

type Form = Record<string, unknown> & {
    sent?: Record<string, unknown>;
    url?: string;
};

const forms: Form[] = [];

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { delete: vi.fn() },
        useForm: (data: Record<string, unknown>) => {
            let change = (d: Record<string, unknown>) => d;
            const form: Form = reactive({
                ...data,
                errors: {},
                processing: false,
                transform(
                    fn: (d: Record<string, unknown>) => Record<string, unknown>,
                ) {
                    change = fn;

                    return form;
                },
                post(url: string) {
                    form.url = url;
                    form.sent = change({ ...data });
                },
                reset: vi.fn(),
            });
            forms.push(form);

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));

const OPTIONS = [{ value: 'pkg-1', text: 'GG Operations: 1 Consulting' }];
const RUNNING = {
    work_package_id: 'pkg-1',
    started_at: '2026-11-05T08:00:00Z',
    name: 'Consulting',
};

function mountBar(timer: typeof RUNNING | null, day?: string) {
    return mount(TimerBar, {
        props: { timer, options: OPTIONS, ...(day ? { day } : {}) },
        global: { mocks: { $t: (id: string) => id } },
    });
}

afterEach(() => {
    forms.length = 0;
    vi.mocked(router.delete).mockReset();
});

describe('the way back after the timer', () => {
    it('starts the timer with the day that was shown', async () => {
        const bar = mountBar(null, '2026-11-04');
        await bar.find('form').trigger('submit');

        expect(forms[0].url).toBe('/timesheets/timer');
        expect(forms[0].sent).toEqual({
            work_package_id: 'pkg-1',
            day: '2026-11-04',
        });
    });

    it('stops and discards with the day that was shown', async () => {
        const bar = mountBar(RUNNING, '2026-11-04');
        await bar.find('form').trigger('submit');

        expect(forms[1].url).toBe('/timesheets/timer/stop');
        expect(forms[1].sent).toEqual({
            description: '',
            ended_at: null,
            day: '2026-11-04',
        });

        await bar
            .findAll('button')
            .find((b) => b.text() === 'timesheets:timer.discard')!
            .trigger('click');
        expect(router.delete).toHaveBeenCalledWith(
            '/timesheets/timer?day=2026-11-04',
            { preserveScroll: true },
        );
    });

    it('sends no day from the week', async () => {
        const bar = mountBar(RUNNING);
        await bar.find('form').trigger('submit');

        expect(forms[1].sent).toEqual({ description: '', ended_at: null });
        await bar
            .findAll('button')
            .find((b) => b.text() === 'timesheets:timer.discard')!
            .trigger('click');
        expect(router.delete).toHaveBeenCalledWith('/timesheets/timer', {
            preserveScroll: true,
        });
    });
});

describe('stopping a forgotten timer', () => {
    it('asks for the time of stopping only behind the link', async () => {
        const bar = mountBar(RUNNING);

        expect(bar.find('[data-test="timer-ended-at"]').exists()).toBe(false);

        await bar.find('[data-test="timer-forgot"]').trigger('click');

        expect(bar.find('[data-test="timer-ended-at"]').exists()).toBe(true);
        expect(bar.find('[data-test="timer-forgot"]').exists()).toBe(false);
    });
});
