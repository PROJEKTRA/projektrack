// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import WorkRoles from './WorkRoles.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<i />' },
        router: { put: vi.fn(), delete: vi.fn() },
        useForm: (data: object) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                reset: vi.fn(),
                clearErrors: vi.fn(),
                post: vi.fn(),
                put: vi.fn(),
                delete: vi.fn(),
            }),
    };
});
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));
vi.mock('@/i18n/formats', () => ({ formatDay: (v: string) => v }));

const lead = {
    id: 'a',
    name: 'Lead',
    retired: false,
    deletable: true,
    people: [
        { id: 'p1', user: 'Mia', valid_from: '2026-01-01', valid_to: null },
    ],
    projects: [{ id: 'w1', project: 'Portal', user: 'Mia' }],
    work_packages: 1,
    use: {},
};
const trainee = {
    id: 'b',
    name: 'Trainee',
    retired: true,
    deletable: false,
    people: [],
    projects: [],
    work_packages: 0,
    use: { rates: 2 },
};

function draw() {
    return mount(WorkRoles, {
        props: {
            roles: [lead, trainee],
            choices: { user: [], project: [] },
            today: '2026-12-23',
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                RateTabs: true,
                Heading: true,
                Badge: { template: '<span><slot /></span>' },
                Button: { template: '<button><slot /></button>' },
                TextField: {
                    props: ['modelValue', 'name'],
                    emits: ['update:modelValue'],
                    template:
                        '<input :name="name" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                },
                SelectField: true,
                FormDialog: {
                    props: ['open', 'title', 'save'],
                    emits: ['submit', 'update:open'],
                    template:
                        '<div v-if="open" :data-dialog="title"><slot /><button data-test="dialog-save" @click="$emit(\'submit\')">{{ save }}</button></div>',
                },
            },
        },
    });
}

it('shows each role with its people and projects, and marks a retired one (S-1746)', () => {
    const page = draw();

    const first = page.get('[data-test="role-a"]');
    expect(first.text()).toContain('Mia');
    expect(first.text()).toContain('Portal');
    expect(first.text()).toContain('rates:roles.since');
    expect(first.find('[data-test="assign-a"]').exists()).toBe(true);
    const second = page.get('[data-test="role-b"]');
    expect(second.text()).toContain('rates:role.retired');
    expect(second.text()).toContain('rates:roles.used.rates');
    // A retired role is given to nobody new, and can come back.
    expect(second.find('[data-test="assign-b"]').exists()).toBe(false);
    expect(second.get('[data-test="retire-role-b"]').text()).toBe(
        'rates:role.restore',
    );
});

it('searches by role, person and project (S-1746)', async () => {
    const page = draw();

    await page.get('input[name="search"]').setValue('portal');
    expect(page.find('[data-test="role-a"]').exists()).toBe(true);
    expect(page.find('[data-test="role-b"]').exists()).toBe(false);
    await page.get('input[name="search"]').setValue('nothing');
    expect(page.find('[data-test="no-match"]').exists()).toBe(true);
});

it('lists what a deletion removes, and offers no deletion for a role with history (S-1746)', async () => {
    const page = draw();

    await page.get('[data-test="delete-role-a"]').trigger('click');
    let dialog = page.get('[data-test="delete-dialog"]');
    expect(dialog.text()).toContain('Mia');
    expect(dialog.text()).toContain('Portal');
    expect(dialog.text()).toContain('rates:roles.packages_open');
    expect(page.get('[data-test="dialog-save"]').text()).toBe(
        'rates:roles.delete',
    );

    await page.get('[data-test="delete-role-b"]').trigger('click');
    dialog = page.get('[data-test="delete-dialog"]');
    expect(dialog.text()).toContain('rates:roles.kept_retired');
    expect(page.get('[data-test="dialog-save"]').text()).toBe('');
});

it('opens the next assignment empty, not with what was saved before', async () => {
    const page = draw();
    const vm = page.vm as unknown as {
        assign: { user_id: string };
        inProject: { user_id: string; project_id: string };
        askAssign: (role: unknown) => void;
        askProject: (role: unknown) => void;
    };
    vm.assign.user_id = 'u1';
    vm.inProject.user_id = 'u1';
    vm.inProject.project_id = 'p1';
    vm.askAssign(lead);
    vm.askProject(lead);

    expect([
        vm.assign.user_id,
        vm.inProject.user_id,
        vm.inProject.project_id,
    ]).toEqual(['', '', '']);
});
