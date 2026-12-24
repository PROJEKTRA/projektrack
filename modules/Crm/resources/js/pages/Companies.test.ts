// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { ref } from 'vue';
import Companies from './Companies.vue';

vi.mock('@/i18n/strings', () => ({
    t: (key: string) => key,
    useStrings: () => ({ locale: ref('bs') }),
}));
vi.mock('@inertiajs/vue3', async (load) => ({
    ...(await load<object>()),
    router: { get: vi.fn() },
}));

// BL-139: the list printed the code of the country instead of its name.
it('names the country of a company in the language of the user', () => {
    const w = mount(Companies, {
        shallow: true,
        props: {
            companies: {
                data: [
                    {
                        id: '1',
                        number: 'K-1',
                        name: 'Example',
                        kind: 'customer',
                        city: 'Travnik',
                        country: 'BA',
                    },
                ],
                prev_page_url: null,
                next_page_url: null,
            },
            search: '',
            status: 'active',
            form: { can: { create: false } },
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { ScrollCue: { template: '<div><slot /></div>' } },
        },
    });

    expect(w.text()).toContain('Travnik, Bosna i Hercegovina');
});
