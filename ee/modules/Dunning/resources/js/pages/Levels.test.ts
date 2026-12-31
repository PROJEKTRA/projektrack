/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Levels from './Levels.vue';

vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));

it('opens with the levels as the page hands them over, and changes only its own copy', async () => {
    // The page object is reactive all the way down, unlike plain test data.
    const page = reactive({
        levels: [
            {
                days_after_due: 14,
                pay_within_days: 7,
                fee: '5',
                interest: '0',
                interest_private: '0',
                texts: { en: { title: 'Reminder', text: 'Please pay' } },
            },
        ],
    });
    const wrapper = shallowMount(Levels, {
        props: {
            levels: page.levels,
            saved: true,
            languages: ['en'],
            currency: 'EUR',
        },
        global: {
            renderStubDefaultSlot: true,
            mocks: { $t: (id: string) => id },
        },
    });

    expect(wrapper.findAll('fieldset')).toHaveLength(1);
    await wrapper.find('[variant="secondary"]').trigger('click');
    expect(wrapper.findAll('fieldset')).toHaveLength(2);
    expect(page.levels).toHaveLength(1);
});
