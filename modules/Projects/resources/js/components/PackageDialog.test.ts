/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import PackageDialog from './PackageDialog.vue';

const sent = vi.hoisted(() => [] as Record<string, unknown>[]);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: Record<string, unknown>) => data;
            const send = () => {
                const data = Object.fromEntries(
                    Object.keys(values).map((key) => [key, form[key]]),
                );
                sent.push(shape(data));
            };
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                processing: false,
                defaults: () => undefined,
                reset: () => undefined,
                clearErrors: () => undefined,
                setError: () => undefined,
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                post: send,
                put: send,
            });

            return form;
        },
    };
});

const project = {
    id: 'p1',
    currency: 'EUR',
    members: [],
    contracts: [],
};

const roles = [
    { id: 'r1', name: 'Designer' },
    { id: 'r2', name: 'Developer' },
];

function show(jobRoles: { id: string; name: string }[]) {
    return mount(PackageDialog, {
        props: {
            project: project as never,
            workPackage: { id: 'w1', name: 'Build', role_ids: ['r2'] } as never,
            categories: [],
            jobRoles,
            cost: false,
            open: true,
        },
        global: {
            mocks: {
                $t: (key: string) => key,
                $page: { props: { modules: ['work'] } },
            },
            stubs: {
                FormDialog: {
                    props: ['open'],
                    emits: ['submit', 'update:open'],
                    template:
                        '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
                SelectField: true,
                TextField: true,
            },
        },
    });
}

describe('package dialog and the work roles (S-1710)', () => {
    beforeEach(() => {
        sent.length = 0;
    });

    it('offers the roles and sends the ones ticked', async () => {
        const w = show(roles);

        const boxes = w.findAll('input[name="role_ids[]"]');
        expect(boxes).toHaveLength(2);
        await boxes[0].setValue(true);
        await w.find('form').trigger('submit');

        expect(sent[0].role_ids).toEqual(['r2', 'r1']);
    });

    it('hides the field and leaves the roles of the package alone without roles to choose from', async () => {
        const w = show([]);

        expect(w.find('[data-test="package-roles"]').exists()).toBe(false);
        await w.find('form').trigger('submit');

        expect('role_ids' in sent[0]).toBe(false);
    });
});
