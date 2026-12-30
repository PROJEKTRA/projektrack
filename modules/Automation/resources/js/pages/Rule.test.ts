/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Rule } from '../types';
import RulePage from './Rule.vue';

const put = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    router: { put, post: vi.fn(), delete: vi.fn() },
}));

const rule: Rule = {
    id: '01JRULE0000000000000000000',
    name: 'Support',
    project_id: null,
    owner: 'Amra',
    runs_as: null,
    enabled: true,
    paused: null,
    version: 3,
    next_run: null,
    hidden: false,
    wrong: {},
    figures: [],
    trigger: 'work.created',
    on: {},
    query: '',
    conditions: [],
    steps: [],
};
const desk = { id: 'desk', name: 'Service desk' };

function page(more: Partial<Rule>, props: Record<string, unknown> = {}) {
    return mount(RulePage, {
        props: {
            rule: { ...rule, ...more },
            runs: [],
            projects: [],
            everywhere: true,
            choices: { triggers: [], common: [], actions: [] },
            canManage: true,
            canWrite: true,
            canTakeBack: false,
            accounts: [desk],
            ...props,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('who a rule runs as (S-2006)', () => {
    beforeEach(() => put.mockReset());

    it('sends the account with the version the person looked at', async () => {
        const seen = page({});
        await seen.get('[name="runs_as"]').setValue('desk');
        await seen
            .get('[data-test="runs-as"]')
            .element.closest('form')
            ?.dispatchEvent(new Event('submit'));
        expect(put.mock.calls[0]?.[0]).toContain('/runs-as');
        expect(put.mock.calls[0]?.[1]).toEqual({ runs_as: 'desk', version: 3 });
    });

    it('offers nothing where there is no account to choose', () => {
        expect(
            page({}, { accounts: [] }).find('[data-test="runs-as"]').exists(),
        ).toBe(false);
    });

    it('lets who may not use the account only stop the rule', () => {
        const seen = page({ runs_as: desk }, { canWrite: false, accounts: [] });
        expect(seen.find('[data-test="runs-as"]').exists()).toBe(false);
        expect(seen.find('[data-test="save-rule"]').exists()).toBe(false);
        expect(seen.get('[data-test="switch"]').text()).toBe(
            'automation:turn_off',
        );
        expect(seen.text()).toContain('automation:account_closed');
    });

    it('lets a person take the rule over when its account is gone', () => {
        const seen = page(
            { runs_as: desk, paused: 'account' },
            { canWrite: false, canTakeBack: true, accounts: [] },
        );
        expect(seen.find('[data-test="runs-as"]').exists()).toBe(true);
        expect(seen.find('[data-test="switch"]').exists()).toBe(false);
    });
});
