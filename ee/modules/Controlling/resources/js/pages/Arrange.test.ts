/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import Arrange from './Arrange.vue';
import FigureCard from '../components/FigureCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
    router: {},
    useForm: (values: Record<string, unknown>) =>
        reactive({ ...values, errors: {}, processing: false }),
}));
vi.mock('@/i18n/strings', () => ({
    t: (id: string, values?: Record<string, unknown>) =>
        values ? `${id} ${Object.values(values).join(' ')}` : id,
}));

const choice = (figure: string, values = {}) => ({
    figure,
    unit: 'amount',
    name: figure,
    formula: '',
    forms: ['number', 'chart', 'table'],
    by: ['project', 'customer', 'month'],
    of: ['project', 'customer'],
    needs_project: false,
    period: true,
    ...values,
});
const card = (id: string, figure: string) => ({
    id,
    figure,
    form: 'number',
    size: 'small',
    by: null,
    of: null,
    period: 'this_month',
});
const page = (cards = [card('a', 'margin'), card('b', 'income')]) =>
    mount(Arrange, {
        attachTo: document.body,
        props: {
            dashboard: { id: 'd', name: 'Monday', first: true, cards },
            choices: [
                choice('margin'),
                choice('income'),
                choice('margin_percent', {
                    of: ['project'],
                    needs_project: true,
                }),
            ],
            targets: {
                project: [{ id: 'p1', name: 'Website' }],
                customer: [],
                department: [],
            },
            periods: ['this_month'],
            limit: 3,
            mayChange: true,
            hasOwn: true,
        },
        global: {
            mocks: {
                $t: (id: string, v?: object) =>
                    v ? `${id} ${Object.values(v).join(' ')}` : id,
            },
            stubs: { Dialog: true },
        },
    });

describe('arranging a dashboard', () => {
    it('moves a card with the arrow keys and says its place', async () => {
        const wrapper = page();
        await wrapper
            .get('[data-test="arranged-margin"]')
            .trigger('keydown', { key: 'ArrowDown' });
        await nextTick();
        expect(
            wrapper
                .findAll('[data-card]')
                .map((c) => c.attributes('data-test')),
        ).toEqual(['arranged-income', 'arranged-margin']);
        expect(wrapper.get('[aria-live]').text()).toBe(
            'controlling:cards.place margin 2 2',
        );
        expect(document.activeElement?.getAttribute('data-test')).toBe(
            'arranged-margin',
        );
    });

    it('starts a share with a project, and stops at the limit', async () => {
        const wrapper = page();
        await wrapper.get('select[name="cards"]').setValue('margin_percent');
        await wrapper.get('[data-test="add"]').trigger('click');
        const added = wrapper.get('[data-test="arranged-margin_percent"]');
        expect(
            added.get<HTMLSelectElement>('select[name="cards.2.of"]').element
                .value,
        ).toBe('project:p1');
        expect(wrapper.find('[data-test="full"]').exists()).toBe(true);
        expect(
            wrapper.get('[data-test="add"]').attributes('disabled'),
        ).toBeDefined();
    });
});

describe('a card', () => {
    it('writes out what is not known and never shows it as zero', () => {
        const shown = mount(FigureCard, {
            props: {
                card: {
                    ...card('a', 'margin'),
                    name: 'Margin',
                    formula: '',
                    unit: 'amount' as const,
                    form: 'chart' as const,
                    size: 'small' as const,
                    from: null,
                    to: null,
                    more: 0,
                    too_large: false,
                    rows: [
                        {
                            month: '2027-02',
                            currency: 'BAM',
                            state: 'known' as const,
                            value: -500,
                            missing: 0,
                            left_out: 0,
                        },
                        {
                            month: '2027-03',
                            currency: 'BAM',
                            state: 'not_known' as const,
                            value: null,
                            missing: 2,
                            left_out: 0,
                        },
                    ],
                },
            },
            global: { mocks: { $t: (id: string) => id } },
        });
        const bars = shown.findAll('[data-test="bar"]');
        expect(bars[0].text()).toContain('5.00');
        expect(bars[1].text()).toContain('controlling:cards.not_known');
        expect(shown.find('[data-test="missing"]').exists()).toBe(true);
    });
});
