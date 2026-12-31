/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

import { mount, shallowMount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { t, useBundle } from '@/i18n/strings';
import texts from '../../../lang/en/projects.json';
import HealthReasons from '../components/HealthReasons.vue';
import HealthRules from './HealthRules.vue';

const sent = vi.hoisted(() => [] as unknown[]);
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { render: () => null },
        useForm: (values: Record<string, unknown>) => {
            let shape = (data: unknown) => data;
            const form: Record<string, unknown> = reactive({
                ...values,
                errors: {},
                transform: (fn: typeof shape) => {
                    shape = fn;

                    return form;
                },
                put: (url: string) => sent.push(url, shape(form)),
            });

            return form;
        },
    };
});

const strings = Object.fromEntries(
    Object.entries(texts).map(([key, text]) => [`projects:${key}`, text]),
);

// S-1921: a rule on figures one may not see is shown without its limits and is never sent.
it('sends the rules one may see, with limits only where a rule is on', async () => {
    const rule = (key: string, values = {}) => ({
        rule: key,
        may: true,
        mode: 'inherit' as const,
        amber: null,
        red: null,
        inherited: null,
        ...values,
    });
    const page = shallowMount(HealthRules, {
        props: {
            project: { id: 'p1', name: 'Website' },
            rules: [
                rule('hours', { inherited: { amber: 80, red: 100 } }),
                rule('margin', { may: false, mode: null }),
                rule('milestones', { mode: 'on', amber: 3, red: 10 }),
            ],
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(page.get('[data-test="health-rule-margin"]').text()).toContain(
        'projects:health_rules.not_seen',
    );
    await page.get('form').trigger('submit');
    expect(sent).toEqual([
        '/projects/p1/health-rules',
        {
            rules: [
                { rule: 'hours', mode: 'inherit', amber: null, red: null },
                { rule: 'milestones', mode: 'on', amber: 3, red: 10 },
            ],
        },
    ]);
});

it('says why a project is not green, and hides what one may not see', () => {
    useBundle({
        locale: 'en',
        dir: 'ltr',
        version: 'test',
        messages: strings,
        sources: {},
        reserved: {},
    });
    const list = mount(HealthReasons, {
        props: {
            reasons: [
                { rule: null },
                { rule: 'milestones', name: 'Go-live', days: 4 },
            ],
            unknown: ['margin'],
        },
        global: { mocks: { $t: t } },
    });
    expect(list.findAll('li').map((li) => li.text())).toEqual([
        'A rule you may not see',
        expect.stringMatching(/^Milestone .?Go-live.? is 4 days late$/),
        'Not counted, because something is missing: Margin',
    ]);
    // The limit says on which side of it a rounded percent is.
    const more = mount(HealthReasons, {
        props: {
            reasons: [
                { rule: 'hours', percent: 100, limit: 100, side: 'above' },
                {
                    rule: 'budget',
                    percent: 105,
                    at_least: true,
                    limit: 100,
                    side: 'above',
                },
            ],
            unknown: ['no_income'],
        },
        global: { mocks: { $t: t } },
    });
    expect(more.findAll('li').map((li) => li.text())).toEqual([
        '100% of the hour budget is used (limit: more than 100%)',
        'At least 105% of the budget of money is used (limit: more than 100%)',
        'Margin not counted, because there is no income yet',
    ]);
});
