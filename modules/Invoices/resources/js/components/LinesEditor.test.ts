// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

import { shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import TextField from '@/components/TextField.vue';
import LinesEditor from './LinesEditor.vue';

vi.mock('@/lib/rateClasses', () => ({ rateClasses: () => [] }));

const line = {
    description: '',
    quantity: '1',
    unit: 'piece',
    unit_price: '',
    rate_class: 'standard',
};

it('offers a line discount only where the server takes one', () => {
    const names = (noDiscount: boolean) =>
        shallowMount(LinesEditor, {
            props: { modelValue: [line], errors: {}, noDiscount },
            global: { mocks: { $t: (key: string) => key } },
        })
            .findAllComponents(TextField)
            .map((field) => field.attributes('name') ?? field.props('name'));

    expect(names(false)).toContain('lines.0.discount');
    expect(names(true)).not.toContain('lines.0.discount');
});
