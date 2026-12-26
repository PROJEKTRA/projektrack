/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { xsrfToken } from '@/lib/requestJson';

export type Totals = {
    /** Net of each free line, in the order of the editor. */
    line_nets: number[];
    discount_minor: number;
    net_minor: number;
    groups: {
        case: string;
        rate_ppm: number;
        net_minor: number;
        tax_minor: number;
    }[];
    tax_minor: number | null;
    gross_minor: number | null;
    /** What the chosen down payments leave of it (S-1823). */
    to_pay_minor?: number | null;
    /** Why there is no tax yet. */
    undecided: string[];
};

/**
 * What the typed lines add up to, as the server says (S-1800): the browser
 * calculates no amount. While something is typed or incomplete the last answer
 * stays and is "stale"; one question at a time, and a late answer is dropped.
 */
export function useLiveTotals(
    url: string,
    body: () => object,
): { totals: Ref<Totals | null>; stale: Ref<boolean> } {
    const totals = ref<Totals | null>(null);
    const stale = ref(true);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let busy = false;
    let again = false;
    let gone = false;

    function later(wait: number): void {
        clearTimeout(timer);

        if (!gone) {
            timer = setTimeout(ask, wait);
        }
    }

    async function ask(): Promise<void> {
        if (busy) {
            again = true;

            return;
        }

        busy = true;
        again = false;
        const asked = JSON.stringify(body());

        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: asked,
            });

            if (response.status === 429) {
                later(
                    (Number(response.headers.get('retry-after')) || 2) * 1000,
                );
            } else if (response.ok) {
                const answer = (await response.json()) as Totals;

                if (asked === JSON.stringify(body())) {
                    totals.value = answer;
                    stale.value = false;
                }
            }
        } catch {
            // No network: the last total stays, greyed.
        }

        busy = false;

        if (again) {
            void ask();
        }
    }

    onMounted(ask);
    onBeforeUnmount(() => {
        gone = true;
        clearTimeout(timer);
    });
    watch(
        () => JSON.stringify(body()),
        () => {
            stale.value = true;
            later(500);
        },
    );

    return { totals, stale };
}
