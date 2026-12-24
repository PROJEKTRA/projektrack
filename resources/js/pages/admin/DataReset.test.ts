// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import DataReset from './DataReset.vue';

it('never lets an administrator or the one who asks be left to delete (S-1743)', () => {
    const page = mount(DataReset, {
        shallow: true,
        props: {
            areas: [{ key: 'projects', needs: ['customers'] }],
            people: [
                {
                    id: 'a',
                    name: 'Owner',
                    email: 'o@example.test',
                    admin: true,
                    self: true,
                },
                {
                    id: 'b',
                    name: 'Mia',
                    email: 'm@example.test',
                    admin: false,
                    self: false,
                },
            ],
            choice: { keep_areas: [], keep_users: [] },
            preview: null,
        } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
    const boxes = page.get('[data-test="keep-people"]').findAll('input');

    expect((boxes[0].element as HTMLInputElement).disabled).toBe(true);
    expect((boxes[0].element as HTMLInputElement).checked).toBe(true);
    expect((boxes[1].element as HTMLInputElement).disabled).toBe(false);
    expect(page.find('[data-test="preview"]').exists()).toBe(false);
});
