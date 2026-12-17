/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import QuickAdd from '../../../modules/Work/resources/js/components/QuickAdd.vue';

const sent = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (start: { title: string }) => {
            let make = (data: { title: string }) => data as object;
            const form = reactive({
                ...start,
                processing: false,
                reset: () => (form.title = ''),
                transform: (to: typeof make) => ((make = to), form),
                post: (url: string, options: object) =>
                    sent(url, make({ title: form.title }), options),
            });

            return form;
        },
    };
});
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

describe('a task added by its title alone', () => {
    const add = () =>
        mount(QuickAdd, {
            props: {
                projectId: 'p1',
                sprintId: 's1',
                types: [
                    { id: 'e', name: 'Epic', level: 1, standard: 'epic' },
                    { id: 's', name: 'Story', level: 0, standard: 'story' },
                    { id: 't1', name: 'Task', level: 0, standard: 'task' },
                ],
            },
            global: { mocks: { $t: (id: string) => id } },
        });

    it('sends the title with the type, and nothing when there is none', async () => {
        const wrapper = add();
        await wrapper.find('form').trigger('submit');
        expect(sent).not.toHaveBeenCalled();

        await wrapper.find('input').setValue('Call back');
        await wrapper.find('form').trigger('submit');
        expect(sent.mock.calls[0][0]).toContain('p1');
        expect(sent.mock.calls[0][1]).toEqual({
            title: 'Call back',
            issue_type_id: 't1',
            sprint_id: 's1',
        });
        sent.mock.calls[0][2].onSuccess();
        await wrapper.vm.$nextTick();
        expect(wrapper.find('input').element.value).toBe('');
    });

    it('hands the title to the dialog when the server asks for more', async () => {
        sent.mockClear();
        const wrapper = add();
        await wrapper.find('input').setValue('Needs a field');
        await wrapper.find('form').trigger('submit');
        sent.mock.calls[0][2].onError({ 'fields.x': 'Required' });

        expect(wrapper.emitted('more')).toEqual([['Needs a field']]);
    });
});
