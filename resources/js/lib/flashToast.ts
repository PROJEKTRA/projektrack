/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        const action = data.action;
        // What can be taken back stays long enough to be read and reached.
        toast[data.type](
            data.message,
            action && {
                duration: 10_000,
                action: {
                    label: action.label,
                    onClick: () =>
                        router.post(action.url, {}, { preserveScroll: true }),
                },
            },
        );
    });
}
