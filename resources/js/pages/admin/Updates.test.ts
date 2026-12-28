// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import { helpOpen } from '@/lib/help';
import Updates from './Updates.vue';

const poll = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    router: { post: vi.fn(), reload: vi.fn() },
    usePoll: () => poll,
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
            release: { found: null, waiting: false, check: null },
            versions: [],
            notices: [],
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Button: false },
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
