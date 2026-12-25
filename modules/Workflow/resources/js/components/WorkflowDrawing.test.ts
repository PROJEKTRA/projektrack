/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import type { Status, Transition } from '../workflow';
import WorkflowDrawing from './WorkflowDrawing.vue';

vi.mock('@/i18n/strings', () => ({ t: (id: string) => id }));

const statuses: Status[] = ['todo', 'doing', 'done'].map((key) => ({
    key,
    name: key,
    category: 'todo',
}));
const transitions: Transition[] = [
    {
        key: 'start',
        name: 'Start',
        from: ['todo'],
        to: 'doing',
        who: 'anyone',
        roles: [],
        other: false,
        require: [],
        assign: 'keep',
        tell: [],
    },
];

const draw = (editable = true) =>
    mount(WorkflowDrawing, {
        props: { statuses, transitions, editable },
        global: { mocks: { $t: (id: string) => id } },
    });
const at = (clientX: number, clientY: number) => ({
    clientX,
    clientY,
    button: 0,
    pointerId: 1,
});
HTMLElement.prototype.setPointerCapture = () => {};
SVGElement.prototype.setPointerCapture = () => {};

it('moves a status with the pointer; the others keep their place (S-1764)', async () => {
    const page = draw();
    const box = page.find('[data-test="box-doing"]');
    await box.trigger('pointerdown', at(300, 60));
    await page.find('svg').trigger('pointermove', at(323, 161));
    await page.find('svg').trigger('pointerup', at(323, 161));
    const places = page.emitted('place')?.at(-1)?.[0] as Record<
        string,
        { x: number; y: number }
    >;
    expect(Object.keys(places)).toEqual(['todo', 'doing', 'done']);
    expect(places.todo?.x).toBe(0);
    expect(places.doing?.x).toBe(230);
    expect((places.doing?.y ?? 0) - (places.todo?.y ?? 0)).toBe(100);
});

it('leaves everything as it is after a click without moving', async () => {
    const page = draw();
    await page
        .find('[data-test="box-doing"]')
        .trigger('pointerdown', at(300, 60));
    await page.find('svg').trigger('pointermove', at(301, 61));
    await page.find('svg').trigger('pointerup', at(301, 61));
    expect(page.emitted('place')).toBeUndefined();
});

it('draws a step from the edge of a status to another one', async () => {
    const page = draw();
    const edge = page.find('[data-test="edge-doing"]');
    await edge.trigger('pointerdown', at(360, 70));
    // The drawing begins at -4 and above the boxes.
    const top = Number(
        (page.find('svg').attributes('viewBox') ?? '').split(' ')[1],
    );
    await page.find('svg').trigger('pointerup', at(444, 20 - top));
    expect(page.emitted('connect')).toEqual([['doing', 'done']]);
    // Let go beside the boxes, or on the same one: no step.
    await edge.trigger('pointerdown', at(360, 70));
    await page.find('svg').trigger('pointerup', at(380, 20 - top));
    expect(page.emitted('connect')).toHaveLength(1);
});

it('moves with the arrow keys, and not at all when nothing may be changed', async () => {
    const page = draw();
    const box = page.find('[data-test="box-todo"]');
    expect(box.attributes('tabindex')).toBe('0');
    await box.trigger('keydown', { key: 'ArrowRight' });
    await box.trigger('keydown', { key: 'ArrowLeft' });
    const steps = (page.emitted('place') ?? []).map(
        (e) => (e[0] as Record<string, { x: number }>).todo?.x,
    );
    // Not beyond the edge of the drawing.
    expect(steps).toEqual([10, 0]);

    const shut = draw(false);
    const still = shut.find('[data-test="box-todo"]');
    expect(still.attributes('tabindex')).toBeUndefined();
    await still.trigger('keydown', { key: 'ArrowRight' });
    await still.trigger('pointerdown', at(10, 10));
    await shut.find('svg').trigger('pointermove', at(90, 90));
    expect(shut.emitted('place')).toBeUndefined();
    expect(shut.find('[data-test="edge-todo"]').exists()).toBe(false);
});

it('gives each of the most statuses a place of its own at the first move (S-1764, review)', async () => {
    const page = mount(WorkflowDrawing, {
        props: {
            statuses: Array.from({ length: 30 }, (_, i) => ({
                key: `s${i}`,
                name: `s${i}`,
                category: 'todo',
            })),
            transitions: [],
            editable: true,
        },
        global: { mocks: { $t: (id: string) => id } },
    });
    await page
        .find('[data-test="box-s0"]')
        .trigger('keydown', { key: 'ArrowDown' });
    const places = page.emitted('place')?.at(-1)?.[0] as Record<
        string,
        { x: number }
    >;
    expect(new Set(Object.values(places).map((p) => p.x)).size).toBe(30);
});

it('runs from left to right also on a page that does not, so that a status follows the pointer (S-1764, review)', () => {
    expect(
        draw().find('svg').element.closest('[dir]')?.getAttribute('dir'),
    ).toBe('ltr');
});
