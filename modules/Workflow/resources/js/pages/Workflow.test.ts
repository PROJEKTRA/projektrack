/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { nextTick, reactive, watch } from 'vue';
import type { Status, Transition } from '../workflow';
import Workflow from './Workflow.vue';

const put = vi.hoisted(() => vi.fn());

// Stand-ins for the Inertia pieces, not components of the app.
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a><slot /></a>' },
    useForm: (data: Record<string, unknown>) => {
        let first = JSON.stringify(data);
        const names = Object.keys(data);
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            defaults(to: Record<string, unknown>) {
                first = JSON.stringify({ ...data, ...to });
            },
            put(url: string) {
                put(
                    url,
                    JSON.parse(
                        JSON.stringify(
                            Object.fromEntries(
                                names.map((n) => [
                                    n,
                                    (form as Record<string, unknown>)[n],
                                ]),
                            ),
                        ),
                    ),
                );
            },
        });
        // As the real one: it looks only when something in the form is set anew.
        watch(
            form,
            () => {
                form.isDirty =
                    first !==
                    JSON.stringify(
                        Object.fromEntries(
                            names.map((n) => [n, (form as never)[n]]),
                        ),
                    );
            },
            { deep: true },
        );

        return form;
    },
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));
vi.mock('@/i18n/formats', () => ({ formatDateTime: (at: string) => at }));

const status = (key: string, category: string): Status => ({
    key,
    name: key,
    category,
});
const step = (key: string, to: string): Transition => ({
    key,
    name: key,
    from: [],
    to,
    who: 'anyone',
    roles: [],
    other: false,
    require: [],
    assign: 'keep',
    tell: [],
});

function open(older: unknown) {
    return mount(Workflow, {
        props: {
            workflow: {
                id: 'w1',
                name: 'Ours',
                version: 2,
                statuses: [status('todo', 'todo'), status('extra', 'done')],
                transitions: [step('go', 'extra')],
                items: { extra: 2 },
                in_use: true,
                own: true,
                versions: [
                    { version: 2, published_at: 'b', published_by: 'Ana' },
                    { version: 1, published_at: 'a', published_by: null },
                ],
            },
            older,
            options: {
                categories: ['todo', 'in_progress', 'done'],
                who: ['anyone', 'lead'],
                require: ['comment'],
                assign: ['keep'],
                tell: ['lead'],
                needs: [],
                roles: [],
            },
            canDesign: true,
        } as never,
        global: { mocks: { $t: (id: string) => id } },
    });
}

beforeEach(() => put.mockClear());

it('shows an older version without letting it be changed, then takes it as a proposal (S-1763)', async () => {
    const page = open({
        version: 1,
        statuses: [status('todo', 'todo'), status('done', 'done')],
        transitions: [step('finish', 'done')],
    });
    expect(
        page
            .findAll('fieldset[data-test]')
            .map((f) => f.attributes('disabled')),
    ).toEqual(['', '']);
    expect(page.find('[data-test="publish-workflow"]').exists()).toBe(false);

    await page.find('[data-test="restore-version"]').trigger('click');
    await nextTick();
    expect(
        page
            .findAll('fieldset[data-test]')
            .map((f) => f.attributes('disabled')),
    ).toEqual([undefined, undefined]);
    // Tasks stand on a status that is gone in it.
    expect(page.text()).toContain('workflow:replace');
    expect(put).not.toHaveBeenCalled();
    await page.find('[data-test="publish-workflow"]').trigger('click');
    expect(put.mock.calls[0]?.[1]).toMatchObject({
        version: 2,
        statuses: [{ key: 'todo' }, { key: 'done' }],
        transitions: [{ key: 'finish' }],
    });
});

it('can publish only what changed', () => {
    const page = open(null);
    expect(
        page.find('[data-test="publish-workflow"]').attributes('disabled'),
    ).toBeDefined();
    expect(page.find('[data-test="restore-version"]').exists()).toBe(false);
});
