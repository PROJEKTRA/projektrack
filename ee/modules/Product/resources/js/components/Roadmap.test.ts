/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */
import { mount } from '@vue/test-utils';
import { ConfigProvider } from 'reka-ui';
import { h } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import GanttChart from '@/components/GanttChart.vue';
import MoveMenu from '@/components/MoveMenu.vue';
import { useBundle } from '@/i18n/strings';
import type { PlanItem } from '@/lib/gantt';
import type { Initiative } from '../types';
import HorizonBoard from './HorizonBoard.vue';
import RoadmapTime from './RoadmapTime.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: {},
    useForm: (values: object) => ({ ...values, errors: {} }),
    usePage: () => ({ props: {} }),
    Link: { props: ['href'], template: '<a><slot /></a>' },
}));

const bar = {
    key: 'initiative-1',
    type: 'initiative',
    id: '1',
    parent: null,
    code: '',
    name: 'Offline mode',
    start: '2027-01-31',
    end: '2027-06-15',
    from: '2027-01-31',
    to: '2027-06-15',
    summary: false,
    done: false,
    people: [],
    href: null,
    editable: true,
} as PlanItem;
const global = { mocks: { $t: (key: string) => key } };

function chart(dir: 'ltr' | 'rtl', item = bar) {
    const plan = vi.fn();
    const w = mount(ConfigProvider, {
        attachTo: document.body,
        props: { dir },
        slots: {
            default: () =>
                h(GanttChart, {
                    items: [item],
                    zoom: 'month',
                    today: '2027-01-04',
                    label: 'Roadmap',
                    step: 'month',
                    onPlan: plan,
                }),
        },
        global,
    });
    const press = (key: string, shiftKey = false) =>
        w
            .get('[data-test="bar-initiative-1"]')
            .trigger('keydown', { key, shiftKey });

    return { w, plan, press };
}

describe('roadmap over time', () => {
    afterEach(() => (document.body.innerHTML = ''));

    it('moves a bar by a month with the keys and keeps it only after Enter', async () => {
        useBundle({
            locale: 'en',
            dir: 'ltr',
            version: 'roadmap',
            sources: {},
            reserved: {},
            messages: {
                'core:gantt.moved': '{name}: {days}. Enter keeps it.',
                'core:gantt.days': '{from} to {to}',
            },
        });
        const { w, plan, press } = chart('ltr');
        await press('ArrowRight');
        expect(plan).not.toHaveBeenCalled();
        expect(w.get('[data-test="gantt-said"]').text()).toMatch(
            /^Offline mode: .*2027.* to .*2027.*Enter keeps it\.$/,
        );
        await press('Enter');
        // The last day of January becomes the last one of February.
        expect(plan).toHaveBeenCalledWith(bar, '2027-02-28', '2027-07-15');
    });

    it('takes a move back with Escape', async () => {
        const { plan, press } = chart('ltr');
        await press('ArrowRight');
        await press('Escape');
        await press('Enter');
        expect(plan).not.toHaveBeenCalled();
    });

    it('moves only the end with Shift, and to the other side from right to left', async () => {
        const { plan, press } = chart('rtl');
        await press('ArrowLeft', true);
        await press('Enter');
        expect(plan).toHaveBeenCalledWith(bar, '2027-01-31', '2027-07-15');
    });

    it('moves nothing for a reader', async () => {
        const { plan, press } = chart('ltr', { ...bar, editable: false });
        await press('ArrowRight');
        await press('Enter');
        expect(plan).not.toHaveBeenCalled();
    });
});

const card = (id: string, more: Partial<Initiative>): Initiative => ({
    id,
    product: { id: 'p', name: 'Order App', color: 'blue' },
    horizon: 'later',
    hint: null,
    goal: null,
    title: id,
    description: null,
    state: 'planned',
    starts_on: null,
    ends_on: null,
    responsible: null,
    projects: [],
    over: false,
    outside: false,
    progress: {
        unit: 'points',
        all: '0',
        done: '0',
        percent: null,
        count: 0,
        done_count: 0,
        missing: 0,
        first: null,
        last: null,
        beyond: false,
    },
    ...more,
});

describe('now, next and later', () => {
    const app = { id: 'app', name: 'App' };
    const back = { id: 'back', name: 'Backend' };
    const board = (lanes: string, editable = true) =>
        mount(HorizonBoard, {
            props: {
                initiatives: [
                    card('Offline', { projects: [app, back] }),
                    card('Dark', { projects: [app], horizon: 'next' }),
                    card('Idea', { goal: { id: 'g', name: 'Fewer calls' } }),
                ],
                lanes,
                several: false,
                editable: () => editable,
            },
            global,
        });

    it('puts an initiative of two teams into both lanes and counts it once', () => {
        const w = board('team');
        expect(w.findAll('[data-test="card-Offline"]')).toHaveLength(2);
        expect(w.get('[data-test="total-later"]').text()).toBe('2');
    });

    it('puts those without a goal into a lane at the end', () => {
        const lanes = board('goal').findAll('[data-test^="lane-"]');
        expect(lanes.map((l) => l.attributes('data-test'))).toEqual([
            'lane-g',
            'lane-none',
        ]);
    });

    it('moves a card by its menu, also inside the column, and offers a reader none', () => {
        const w = board('');
        const menu = w.get('[data-test="card-Idea"]').getComponent(MoveMenu);
        expect(menu.props('options').map((o) => o.value)).toEqual([
            'now',
            'next',
            'up',
        ]);
        menu.vm.$emit('choose', 'up');
        menu.vm.$emit('choose', 'now');
        expect(w.emitted('place')).toMatchObject([
            [{ id: 'Idea' }, 'later', 'Offline'],
            [{ id: 'Idea' }, 'now', null],
        ]);
        expect(board('', false).findComponent(MoveMenu).exists()).toBe(false);
    });

    it('moves a card down inside its lane to right after the next one of the lane', () => {
        const w = mount(HorizonBoard, {
            props: {
                initiatives: [
                    card('One', { projects: [app] }),
                    card('Other', { projects: [back] }),
                    card('Two', { projects: [app] }),
                    card('Three', { projects: [back] }),
                ],
                lanes: 'team',
                several: false,
                editable: () => true,
            },
            global,
        });
        w.get('[data-test="card-One"]')
            .getComponent(MoveMenu)
            .vm.$emit('choose', 'down');
        // After "Two", so before "Three": not at the end of the column.
        expect(w.emitted('place')).toMatchObject([
            [{ id: 'One' }, 'later', 'Three'],
        ]);
    });
});

describe('what has no day', () => {
    it('lists a release without a day beside the picture', () => {
        const w = mount(RoadmapTime, {
            props: {
                initiatives: [],
                releases: [
                    {
                        id: 'r',
                        label: 'Orders 1.4',
                        state: 'planned',
                        product: { id: 'p', name: 'Order App', color: 'blue' },
                        planned_on: null,
                        released_on: null,
                    },
                ],
                today: '2027-01-04',
                zoom: 'month',
                several: false,
                products: [{ id: 'p', name: 'Order App', color: 'blue' }],
                editable: () => true,
            } as never,
            global,
        });
        expect(w.get('[data-test="without-days"]').text()).toContain(
            'Orders 1.4',
        );
    });
});
