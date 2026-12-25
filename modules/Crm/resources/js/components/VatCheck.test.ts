// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom

import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import VatCheck from './VatCheck.vue';
import type { VatCheckData } from './VatCheck.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (d: string) => d }));

const page = (check: Partial<VatCheckData>, manage = true) =>
    mount(VatCheck, {
        props: {
            company: 'c1',
            manage,
            check: {
                enabled: true,
                state: 'unchecked',
                old: false,
                register: 'vies',
                qualified: false,
                checks: [],
                ...check,
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

it('says what goes out before the click, and asks only on a click (S-1799)', async () => {
    expect(page({}).text()).toContain('crm:vat_check.sends');
    const german = page({ register: 'bzst', qualified: true });
    expect(german.text()).toContain('crm:vat_check.sends_all');
    expect(router.post).not.toHaveBeenCalled();

    await german.get('[data-test="vat-check-now"]').trigger('click');
    expect(router.post).toHaveBeenCalledTimes(1);
});

it('has no button while the check is off or for who may not keep tax data (S-1799)', () => {
    for (const shown of [page({ enabled: false }), page({}, false)]) {
        expect(shown.find('[data-test="vat-check-now"]').exists()).toBe(false);
        expect(shown.text()).not.toContain('crm:vat_check.sends');
    }
});
