// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import { helpOpen } from '@/lib/help';
import Updates from './Updates.vue';

const poll = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
const flashed = vi.hoisted(
    () => ({}) as { backupKey?: { secret: string; verify: string } },
);
vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    router: { post: vi.fn(), reload: vi.fn() },
    usePoll: () => poll,
    usePage: () => ({ flash: flashed }),
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({
    formatDateTime: (v: string) => v,
    formatDay: (v: string) => v,
}));

const look = {
    on: false,
    possible: true,
    problem: null,
    knownAt: null,
    silentSince: null,
    well: false,
};

const open = (props: Record<string, unknown> = {}) =>
    shallowMount(Updates, {
        props: {
            version: '0.31.0',
            docker: false,
            look,
            postgresql: null,
            backupKey: true,
            run: null,
            last: null,
            history: [],
            release: { found: null, waiting: false, check: null },
            versions: [],
            notices: [],
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Button: false,
                Alert: false,
                AlertTitle: false,
                AlertDescription: false,
            },
        },
    });

const shows = (page: ReturnType<typeof open>, name: string) =>
    page.find(`[data-test="${name}"]`).exists();

it('S-1876 switches looking on and off, and says what is sent before', async () => {
    const off = open();
    expect(off.text()).toContain('core:updates.look.off');
    off.findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'look')!
        .vm.$emit('click');
    expect(router.post).toHaveBeenCalledWith(
        '/admin/updates/look',
        { on: true },
        expect.anything(),
    );

    const none = open({ look: { ...look, possible: false } });
    expect(shows(none, 'look')).toBe(false);
    expect(shows(none, 'no-address')).toBe(true);
});

it('S-1876 never says that all is well when it does not know', () => {
    expect(shows(open(), 'well')).toBe(false);
    expect(shows(open(), 'none-newer')).toBe(false);

    const silent = open({
        look: { ...look, knownAt: '2027-02-01', silentSince: '2027-02-01' },
    });
    expect(shows(silent, 'silent')).toBe(true);
    expect(shows(silent, 'known')).toBe(false);
    expect(shows(silent, 'well')).toBe(false);

    expect(
        shows(
            open({ look: { ...look, knownAt: '2027-02-01', well: true } }),
            'well',
        ),
    ).toBe(true);
});

const checked = {
    at: '2027-02-01',
    ok: true,
    from: '0.31.0',
    to: '0.31.1',
    problems: [] as { key: string; text: string }[],
    migrations: 1,
    minutes: 3,
    closed: 2,
    changed: { known: true, count: 0, names: [] as string[] },
    html: '',
};
const release = (check: typeof checked | null, waiting = false) => ({
    release: { found: 'projektrack-0.31.1.zip', waiting, check },
});

it('S-1877 asks for the check, waits for it, and shows the result by itself', async () => {
    const page = open(release(null));
    expect(poll.start).not.toHaveBeenCalled();
    await page.get('[data-test="check"]').trigger('click');
    expect(router.post).toHaveBeenCalledWith(
        '/admin/updates/check',
        {},
        expect.anything(),
    );
    await page.setProps(release(null, true));
    expect(poll.start).toHaveBeenCalled();
    expect(shows(page, 'waiting')).toBe(true);
    await page.setProps(release(checked));
    expect(poll.stop).toHaveBeenCalled();
    expect(page.text()).toContain('core:updates.release.fits');
});

it('S-1877 names every problem and every file changed by hand', () => {
    const page = open(
        release({
            ...checked,
            ok: false,
            problems: [{ key: 'space', text: 'Too little space' }],
            changed: { known: true, count: 3, names: ['app/A.php'] },
        }),
    );
    expect(page.get('[data-test="problem-space"]').text()).toBe(
        'Too little space',
    );
    expect(page.get('[data-test="changed-names"]').text()).toContain(
        'app/A.php',
    );
    expect(page.get('[data-test="changed-names"]').text()).toContain(
        'core:updates.release.more',
    );
    expect(page.text()).not.toContain('core:updates.release.fits');
});

it('S-1877 opens the way by hand, also where the page cannot update', async () => {
    const page = open({ postgresql: 'Update by hand.' });
    expect(shows(page, 'postgresql')).toBe(true);
    expect(shows(page, 'check')).toBe(false);
    helpOpen.value = false;
    await page.get('[data-test="by-hand"]').trigger('click');
    expect(helpOpen.value).toBe(true);
});

const run = { phase: 'requested', step: null, from: '0.31.0', to: '0.31.1' };

it('S-1879 offers the update only after a check without a problem', async () => {
    expect(shows(open(release(null)), 'start')).toBe(false);
    expect(shows(open(release({ ...checked, ok: false })), 'start')).toBe(
        false,
    );
    expect(shows(open({ ...release(checked), run }), 'start')).toBe(false);

    const page = open(release(checked));
    await page.get('[data-test="start"]').trigger('click');
    expect(router.post).toHaveBeenLastCalledWith(
        '/admin/updates/start',
        { to: '0.31.1' },
        expect.anything(),
    );
});

it('S-1879 goes on by itself while the pages are closed', async () => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn(() => Promise.resolve(new Response('', { status: 503 }))),
    );
    const page = open({ run });
    expect(page.get('[data-test="run"]').text()).toContain(
        'core:updates.run.requested',
    );
    await vi.advanceTimersByTimeAsync(5100);
    expect(page.get('[data-test="run"]').text()).toContain(
        'core:updates.run.closed',
    );
    await vi.advanceTimersByTimeAsync(5100);
    expect(fetch).toHaveBeenCalledTimes(2);
    page.unmount();
    await vi.advanceTimersByTimeAsync(10_000);
    expect(fetch).toHaveBeenCalledTimes(2);
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

it('S-1879 makes the key where none is set, and shows the secret one once', async () => {
    const page = open({ backupKey: false });
    await page.get('[data-test="make-key"]').trigger('click');
    expect(router.post).toHaveBeenLastCalledWith(
        '/admin/updates/key',
        {},
        expect.anything(),
    );
    expect(shows(page, 'made-key')).toBe(false);

    flashed.backupKey = { secret: 'synthetic-secret', verify: 'v' };
    const made = open();
    expect(shows(made, 'no-key')).toBe(false);
    expect(made.get('[data-test="made-key"]').text()).toContain(
        'synthetic-secret',
    );
    const save = vi.fn(() => 'blob:x');
    vi.stubGlobal('URL', { createObjectURL: save, revokeObjectURL: vi.fn() });
    await made.get('[data-test="save-key"]').trigger('click');
    expect(save).toHaveBeenCalled();
    vi.unstubAllGlobals();
    delete flashed.backupKey;
});

it('S-1878 says until when it can be taken back, and lists what was', async () => {
    const page = open({
        last: {
            from: '0.31.0',
            to: '0.31.1',
            since: 'a',
            until: 'b',
            command: 'php artisan back',
        },
        history: [
            {
                at: '2027-02-01',
                result: 'failed',
                from: '0.31.0',
                to: '0.31.1',
                who: 'Amra',
                minutes: 4,
                closed: 2,
            },
        ],
    });
    expect(page.get('[data-test="last"]').text()).toContain('php artisan back');
    expect(page.get('[data-test="history"]').text()).toContain('Amra');
    expect(page.get('[data-test="history"]').text()).toContain(
        'core:updates.history.failed',
    );
    await page.get('[data-test="confirm"]').trigger('click');
    expect(router.post).toHaveBeenLastCalledWith(
        '/admin/updates/confirm',
        {},
        expect.anything(),
    );
});
