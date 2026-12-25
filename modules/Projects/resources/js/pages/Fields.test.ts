/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Fields from './Fields.vue';

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            transform() {
                return this;
            },
            put: vi.fn(),
        }),
}));

function mountFields(fields: unknown[]) {
    return mount(Fields, {
        props: {
            fields,
            types: ['text'],
            max: 10,
            object: 'project',
            objects: ['project', 'work_package', 'contract'],
        } as never,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Heading: true, ModuleTabs: true },
        },
    });
}

describe('own project fields', () => {
    it('shows an empty state with one action and no save button before there is a field', () => {
        const w = mountFields([]);

        expect(w.find('[data-slot="empty-state"]').exists()).toBe(true);
        expect(w.findAll('[data-test="add-field"]')).toHaveLength(1);
        expect(w.find('[data-test="save-fields"]').exists()).toBe(false);
    });

    it('offers save once there is a field', async () => {
        const w = mountFields([]);

        await w.get('[data-test="add-field"]').trigger('click');

        expect(w.find('[data-slot="empty-state"]').exists()).toBe(false);
        expect(w.find('[data-test="save-fields"]').exists()).toBe(true);
    });
});
