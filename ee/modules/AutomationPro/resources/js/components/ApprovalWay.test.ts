/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import ApprovalWay from './ApprovalWay.vue';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

it('shows who said what, who is asked now and who comes after (S-1909)', () => {
    const w = mount(ApprovalWay, {
        props: {
            steps: [
                {
                    name: 'Network',
                    customer: false,
                    state: 'done',
                    everybody: false,
                    people: [
                        {
                            name: 'Emir',
                            by: 'Selma',
                            approved: true,
                            comment: 'Fine',
                            at: '2027-03-05T14:00:00+00:00',
                            unsent: false,
                        },
                    ],
                },
                {
                    name: '',
                    customer: false,
                    state: 'now',
                    everybody: true,
                    people: [
                        {
                            name: 'Amra',
                            by: null,
                            approved: null,
                            comment: null,
                            at: null,
                            unsent: false,
                        },
                        {
                            name: 'Lena',
                            by: null,
                            approved: null,
                            comment: null,
                            at: null,
                            unsent: false,
                        },
                    ],
                },
            ],
        },
        global: { mocks: { $t: (key: string) => key } },
    });
    const steps = w.findAll('[data-test="approval-step"]');
    expect(steps[0]?.text()).toContain('automation_pro:approvals.by_for');
    expect(steps[0]?.text()).toContain('Fine');
    expect(steps[0]?.attributes('aria-current')).toBeUndefined();
    expect(steps[1]?.attributes('aria-current')).toBe('step');
    expect(steps[1]?.text()).toContain('automation_pro:mode.all');
    expect(steps[1]?.text()).toContain('automation_pro:approvals.waits');
});

it('shows the contact beside the name that was typed, and a mail that did not leave (S-2000)', () => {
    const w = mount(ApprovalWay, {
        props: {
            steps: [
                {
                    name: '',
                    customer: true,
                    state: 'now',
                    everybody: true,
                    people: [
                        {
                            name: 'Lena',
                            by: 'L. Demo',
                            approved: true,
                            comment: null,
                            at: '2027-03-05T14:00:00+00:00',
                            unsent: false,
                        },
                        {
                            name: 'Mia',
                            by: null,
                            approved: null,
                            comment: null,
                            at: null,
                            unsent: true,
                        },
                    ],
                },
            ],
        },
        global: {
            mocks: {
                $t: (key: string, with_?: { name?: string }) =>
                    `${key} ${with_?.name ?? ''}`,
            },
        },
    });
    const people = w.findAll('li li');
    expect(w.text()).toContain('automation_pro:asks.customer');
    expect(people[0]?.find('bdi').text()).toBe('Lena');
    expect(people[0]?.text()).toContain(
        'automation_pro:approvals.typed L. Demo',
    );
    expect(people[0]?.text()).not.toContain('by_for');
    expect(people[1]?.text()).toContain('automation_pro:approvals.unsent');
});
