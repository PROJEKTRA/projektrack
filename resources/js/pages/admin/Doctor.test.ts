// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import Doctor from './Doctor.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    router: { post: vi.fn() },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (v: string) => v }));

const mountWith = (checkedAt: string | null) =>
    shallowMount(Doctor, {
        props: { checkedAt, findings: [] },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { EmptyState: false },
        },
    });

it('points at the check before the first one has run', () => {
    const page = mountWith(null);
    const action = page
        .findComponent(EmptyState)
        .findAllComponents(Button)
        .find((b) => b.attributes('data-test') === 'doctor-check-now-empty')!;

    action.vm.$emit('click');
    expect(router.post).toHaveBeenCalledTimes(1);
    expect(
        mountWith('2026-12-01T10:00:00Z').findComponent(EmptyState).exists(),
    ).toBe(false);
});
