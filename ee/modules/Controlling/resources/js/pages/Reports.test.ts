/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import Reports from './Reports.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    router: {},
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));

it('shows amounts and what is not known, and takes the files of what is shown', async () => {
    const wrapper = mount(Reports, {
        props: {
            reports: [
                {
                    key: 'margin_by_customer',
                    name: 'Margin',
                    about: '',
                    of: [],
                },
                { key: 'hours_by_project', name: 'Hours', about: '', of: [] },
            ],
            report: {
                name: 'Margin',
                about: '',
                from: '2027-01-01',
                to: '2027-03-31',
                columns: [
                    { name: 'Customer', kind: 'text' },
                    { name: 'Margin', kind: 'amount' },
                ],
                rows: [
                    { cells: ['Demo d.o.o.', 554_000], currency: 'BAM' },
                    { cells: ['Muster GmbH', null], currency: 'BAM' },
                ],
                totals: [{ cells: ['Total', null], currency: 'BAM' }],
                notes: [],
            },
            more: 0,
            asked: {
                report: 'margin_by_customer',
                period: 'this_quarter',
                from: '2027-01-01',
                to: '2027-03-31',
                of: null,
            },
            problem: null,
            periods: ['this_quarter'],
            targets: { project: [], customer: [], department: [] },
        },
        global: { mocks: { $t: (id: string) => id } },
    });
    const rows = wrapper.findAll('[data-test="row"]');
    expect(rows[0].text()).toMatch(/5,540\.00/);
    expect(rows[1].text()).toContain('controlling:cards.not_known');
    // Another report chosen and not shown yet does not change the files.
    await wrapper.get('select[name="report"]').setValue('hours_by_project');
    expect(wrapper.get('[data-test="file-xlsx"]').attributes('href')).toBe(
        '/controlling/reports/margin_by_customer/file?period=this_quarter&format=xlsx',
    );
});
