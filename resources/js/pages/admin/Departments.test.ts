/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const sent: unknown[] = [];
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    router: { delete: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        let change = (all: Record<string, unknown>) => all;
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            clearErrors: () => {},
            transform: (f: typeof change) => {
                change = f;

                return form;
            },
            put: () =>
                sent.push(
                    change({
                        name: form.name,
                        lead_id: form.lead_id,
                        people: form.people,
                    }),
                ),
            post: () => {},
        });

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

import Departments from './Departments.vue';

it('says who was in the department when the window opened, so nobody added meanwhile is lost (review of 0.29, L5)', async () => {
    const person = (id: string, department_id: string | null) => ({
        id,
        name: id,
        active: true,
        department_id,
    });
    const design = { id: 'd', name: 'Design', lead_id: null, people: ['amra'] };
    const w = mount(Departments, {
        props: {
            departments: [design],
            people: [person('amra', 'd'), person('emir', null)],
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    emits: ['submit'],
                    template:
                        '<form v-if="open" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });
    await w.get('[data-test="edit-department"]').trigger('click');
    await w.get('input[value="emir"]').setValue(true);
    // The list behind the window is newer by now.
    await w.setProps({
        departments: [{ ...design, people: ['amra', 'lena'] }],
    });
    await w.get('form').trigger('submit');
    expect(sent).toEqual([
        {
            name: 'Design',
            lead_id: null,
            people: ['amra', 'emir'],
            people_before: ['amra'],
        },
    ]);
});
