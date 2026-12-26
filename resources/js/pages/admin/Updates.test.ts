// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { Button } from '@/components/ui/button';
import Updates from './Updates.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    router: { post: vi.fn(), reload: vi.fn() },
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
