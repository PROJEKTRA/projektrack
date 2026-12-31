/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import RoleHoursDialog from './RoleHoursDialog.vue';

const sent = vi.hoisted(() => [] as Record<string, unknown>[]);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: Record<string, unknown>) => data;
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                processing: false,
                clearErrors: () => (form.errors = {}),
                setError: (errors: object) => (form.errors = errors),
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                put: () => sent.push(shape({ quotas: form.quotas })),
            });

            return form;
        },
    };
});
vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const stub = () => ({
    props: ['name', 'modelValue', 'options', 'errors'],
    emits: ['update:modelValue'],
    template: '<i />',
});
const [Choice, Text] = [stub(), stub()];

describe('hours of job roles in a contract (S-1841)', () => {
    it('sends all rows in minutes, without an empty one, and keeps a role that is no longer offered', async () => {
        const w = mount(RoleHoursDialog, {
            props: {
                projectId: 'p1',
                jobRoles: [{ id: 'r1', name: 'Senior' }],
                open: false,
                contract: {
                    id: 'k1',
                    quotas: [
                        {
                            job_role_id: 'old',
                            role: 'Retired',
                            period: 'term',
                            minutes: 600,
                        },
                    ],
                } as never,
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: {
                    FormDialog: {
                        emits: ['submit'],
                        template:
                            '<form @submit.prevent="$emit(\'submit\')"><slot /></form>',
                    },
                    SelectField: Choice,
                    TextField: Text,
                },
            },
        });
        await w.setProps({ open: true });
        const field = (name: string) =>
            [...w.findAllComponents(Choice), ...w.findAllComponents(Text)].find(
                (f) => f.props('name') === `quotas.${name}`,
            );
        expect(
            field('0.job_role_id')
                ?.props('options')
                .map((o: { value: string }) => o.value),
        ).toEqual(['', 'r1', 'old']);

        await w.find('[data-test="add-quota"]').trigger('click');
        await w.find('[data-test="add-quota"]').trigger('click');
        field('1.job_role_id')?.vm.$emit('update:modelValue', 'r1');
        field('1.minutes')?.vm.$emit('update:modelValue', '37:30');
        await nextTick();
        await w.find('form').trigger('submit');
        expect(sent[0]).toEqual({
            quotas: [
                { job_role_id: 'old', period: 'term', minutes: 600 },
                { job_role_id: 'r1', period: 'month', minutes: 2250 },
            ],
        });

        // Six digits are no hours, and never 100000 minutes (S-1944).
        field('1.minutes')?.vm.$emit('update:modelValue', '100000');
        await nextTick();
        await w.find('form').trigger('submit');
        expect(sent).toHaveLength(1);
        expect(field('1.minutes')?.props('errors')).toEqual({
            'quotas.1.minutes': 'projects:errors.budget_hours',
        });
    });
});
