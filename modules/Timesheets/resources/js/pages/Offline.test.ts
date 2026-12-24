/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { capture } from '@/lib/offline';
import Offline from './Offline.vue';

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    usePage: () => ({ props: { auth: { user: { id: 'u1' } } } }),
    router: { reload: vi.fn() },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/lib/offline', async (original) => ({
    ...(await original<object>()),
    offlinePerson: () => 'u1',
    offlinePossible: () => false,
    openOffline: vi.fn(async () => {}),
    capture: vi.fn(),
}));

async function add(value: string, packages: { value: string; text: string }[]) {
    const w = mount(Offline, {
        props: { packages },
        global: {
            mocks: { $t: (id: string) => id },
            stubs: { Heading: true },
        },
    });
    await flushPromises();
    await w.get('select[name=pack]').setValue(value);
    await w.get('input[name=hours]').setValue('1:30');
    await w.get('form').trigger('submit');

    return w;
}

describe('time without a network (S-1750)', () => {
    beforeEach(() => vi.mocked(capture).mockClear());

    it('keeps the job role chosen with the work package', async () => {
        await add('p1:r2', [
            { value: 'p1:r1', text: 'GG: 1 Build · Lead' },
            { value: 'p1:r2', text: 'GG: 1 Build · Developer' },
        ]);

        expect(capture).toHaveBeenCalledWith(
            expect.objectContaining({
                work_package_id: 'p1',
                job_role_id: 'r2',
                name: 'GG: 1 Build · Developer',
                minutes: 90,
            }),
        );
    });

    it('names no job role where the person has none', async () => {
        await add('p1', [{ value: 'p1', text: 'GG: 1 Build' }]);

        const entry = vi.mocked(capture).mock.calls[0]?.[0];
        expect(entry?.work_package_id).toBe('p1');
        expect(entry).not.toHaveProperty('job_role_id');
    });
});
