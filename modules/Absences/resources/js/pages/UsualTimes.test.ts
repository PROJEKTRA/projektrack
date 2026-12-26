/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        router: {},
        useForm: (data: object) => reactive({ ...data, errors: {} }),
    };
});
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

import UsualTimes from './UsualTimes.vue';

it('says that the days of a state outside the list are not included, only for the United States (S-1860)', () => {
    const note = (region: string) =>
        mount(UsualTimes, {
            props: {
                region,
                regionChanges: [],
                weeks: [],
                known: true,
                regions: [{ value: region, next: [] }],
                needsDay: false,
                suggested: { region: '2027-01-01', week: '2027-01-01' },
            },
            global: { mocks: { $t: (key: string) => key } },
        }).find('[data-test="us-states"]');

    expect(note('us').text()).toBe('absences:usual.us_states');
    expect(note('us_tx').exists()).toBe(true);
    expect(note('de_bw').exists()).toBe(false);
});
