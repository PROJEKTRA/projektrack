// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import FormDialog from '@/components/FormDialog.vue';
import { Button } from '@/components/ui/button';
import ExternalSharing from './ExternalSharing.vue';

vi.mock('@inertiajs/vue3', async () => ({
    ...(await vi.importActual<Record<string, unknown>>('@inertiajs/vue3')),
    router: { post: vi.fn() },
}));
vi.mock('@/i18n/strings', () => ({
    t: (key: string, values?: Record<string, string>) =>
        values?.label ? `${values.label}: ${values.value}` : key,
}));

const link = {
    id: '01m9tesfy87850wf1hwsjbwp0w',
    type: 'quote',
    recipient: 'ana@example.test',
    created_by: 'Ana',
    created_at: '2026-12-01T10:00:00Z',
    expires_at: '2026-12-31T10:00:00Z',
    last_accessed_at: null,
};

const mountPage = () =>
    shallowMount(ExternalSharing, {
        props: { domains: ['example.test'], total: 1, links: [link] },
        global: { mocks: { $t: (key: string) => key } },
    });

it('asks in a dialog, not with the browser, before a link is revoked', async () => {
    const confirm = vi.spyOn(window, 'confirm');
    const sharing = mountPage();
    const dialog = () => sharing.findComponent(FormDialog);

    expect(dialog().props('open')).toBe(false);
    sharing
        .findAllComponents(Button)
        .find((b) => b.attributes('data-test') === `revoke-${link.id}`)!
        .vm.$emit('click');
    await sharing.vm.$nextTick();

    expect(dialog().props('open')).toBe(true);
    expect(dialog().props('description')).toBe(
        'core:external_sharing.confirm_one',
    );
    expect(router.post).not.toHaveBeenCalled();

    dialog().vm.$emit('submit');
    await sharing.vm.$nextTick();

    expect(router.post).toHaveBeenCalledTimes(1);
    expect(dialog().props('open')).toBe(false);
    expect(confirm).not.toHaveBeenCalled();
});

it('joins the details of a link with the separators of the language', () => {
    const text = mountPage().text();

    expect(text).toContain('core:external_sharing.col.created_by: ');
    expect(text).toContain('Ana');
    expect(text).toContain('core:external_sharing.never');
    expect(text).not.toContain(' , ');
});
