// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { router } from '@inertiajs/vue3';
import { expect, it, vi } from 'vitest';
import { toast } from 'vue-sonner';
import { initializeFlashToast } from './flashToast';

vi.mock('@inertiajs/vue3', () => ({
    router: { on: vi.fn(), post: vi.fn() },
}));
vi.mock('vue-sonner', () => ({ toast: { success: vi.fn() } }));

it('takes a deletion back with the button in its message (S-1794)', () => {
    initializeFlashToast();
    const flash = vi.mocked(router.on).mock.calls[0][1] as (e: unknown) => void;
    flash({
        detail: {
            flash: {
                toast: {
                    type: 'success',
                    message: 'Deleted.',
                    action: { label: 'Undo', url: '/tasks/1/restore' },
                },
            },
        },
    });

    const [message, more] = vi.mocked(toast.success).mock.calls[0] as [
        string,
        { duration: number; action: { label: string; onClick: () => void } },
    ];
    expect([message, more.duration, more.action.label]).toEqual([
        'Deleted.',
        10_000,
        'Undo',
    ]);
    more.action.onClick();
    expect(router.post).toHaveBeenCalledWith(
        '/tasks/1/restore',
        {},
        { preserveScroll: true },
    );
});
