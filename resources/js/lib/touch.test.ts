/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useTouchDrag } from './touch';

const finger = (target: Element, x = 100, y = 300) => {
    const event = {
        target,
        touches: [{ clientX: x, clientY: y }],
        changedTouches: [{ clientX: x, clientY: y }],
        preventDefault: vi.fn(),
    };

    return event as unknown as TouchEvent & {
        preventDefault: ReturnType<typeof vi.fn>;
    };
};

/* jsdom lays nothing out: say where a row stands on the screen. */
const stands = (row: Element, left = 0, right = window.innerWidth) =>
    (row.getBoundingClientRect = () => ({ left, right }) as DOMRect);

describe('dragging a card with a finger', () => {
    const drag = { start: vi.fn(), over: vi.fn(), drop: vi.fn() };
    let card: HTMLElement;
    let other: HTMLElement;

    beforeEach(() => {
        vi.useFakeTimers();
        vi.clearAllMocks();
        document.body.innerHTML = `
            <section data-cell="all-0"><ul><li data-card="a"><a>A</a><select></select></li></ul></section>
            <section data-cell="all-1"><ul><li data-card="b">B</li></ul></section>`;
        card = document.querySelector('[data-card="a"]')!;
        other = document.querySelector('[data-card="b"]')!;
        document.elementFromPoint = () => other;
        window.scrollBy = vi.fn();
    });

    afterEach(() => vi.useRealTimers());

    it('takes the card after a long press and drops it where the finger is', () => {
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        vi.advanceTimersByTime(400);
        expect(drag.start).toHaveBeenCalledWith('a');

        const move = finger(card, 200, 300);
        touch.move(move);
        // The page stays where it is while a card is carried.
        expect(move.preventDefault).toHaveBeenCalled();
        expect(drag.over).toHaveBeenLastCalledWith('all-1');

        const end = finger(card, 200, 300);
        touch.end(end);
        expect(end.preventDefault).toHaveBeenCalled();
        expect(drag.drop).toHaveBeenCalledWith('all-1', 'b');
    });

    // At the edge of a phone the finger is beside the columns, in the margin.
    it('moves the board on when the finger is at the edge of the screen', () => {
        const board = card.closest('section')!.parentElement!;
        board.scrollBy = vi.fn();
        stands(board);
        document.elementFromPoint = () => document.body;
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        vi.advanceTimersByTime(400);

        touch.move(finger(card, window.innerWidth - 5, 300));
        expect(board.scrollBy).toHaveBeenLastCalledWith({ left: 16 });
        touch.move(finger(card, 5, 300));
        expect(board.scrollBy).toHaveBeenLastCalledWith({ left: -16 });
    });

    // A board with rows: every row scrolls on its own.
    it('moves on the row under the finger, also from the margin beside it', () => {
        document.body.innerHTML = `
            <div id="from"><section data-cell="high-0"><ul><li data-card="a">A</li></ul></section></div>
            <div id="to"><section data-cell="low-0"></section></div>`;
        const from = document.getElementById('from')!;
        const to = document.getElementById('to')!;
        from.scrollBy = vi.fn();
        to.scrollBy = vi.fn();
        stands(to);
        const touch = useTouchDrag(drag);
        const taken = document.querySelector('[data-card="a"]')!;
        touch.begin(finger(taken), 'a');
        vi.advanceTimersByTime(400);

        document.elementFromPoint = () => to.firstElementChild!;
        touch.move(finger(taken, 200, 500));
        document.elementFromPoint = () => document.body;
        touch.move(finger(taken, window.innerWidth - 5, 500));

        expect(to.scrollBy).toHaveBeenLastCalledWith({ left: 16 });
        expect(from.scrollBy).not.toHaveBeenCalledWith({ left: 16 });
    });

    // On a tablet the menu stands beside the board.
    it('moves the board on at its own edge, not only at that of the screen', () => {
        const board = card.closest('section')!.parentElement!;
        board.scrollBy = vi.fn();
        stands(board, 272, window.innerWidth - 24);
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        vi.advanceTimersByTime(400);

        touch.move(finger(card, 290, 300));
        expect(board.scrollBy).toHaveBeenLastCalledWith({ left: -16 });
        touch.move(finger(card, window.innerWidth - 60, 300));
        expect(board.scrollBy).toHaveBeenLastCalledWith({ left: 16 });
        touch.move(finger(card, 500, 300));
        expect(board.scrollBy).toHaveBeenLastCalledWith({ left: 0 });
    });

    it('lets go of the card when a second finger comes down', () => {
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        vi.advanceTimersByTime(400);
        const two = finger(other) as unknown as { touches: unknown[] };
        two.touches.push(two.touches[0]);
        touch.begin(two as unknown as TouchEvent, 'b');

        expect(touch.holding()).toBe(false);
        expect(drag.drop).toHaveBeenCalledWith(null, null);
    });

    it('leaves a swipe to scroll the page', () => {
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        const move = finger(card, 100, 260);
        touch.move(move);
        vi.advanceTimersByTime(400);
        touch.end(finger(card, 100, 200));

        expect(move.preventDefault).not.toHaveBeenCalled();
        expect(drag.start).not.toHaveBeenCalled();
        expect(drag.drop).not.toHaveBeenCalled();
    });

    it('takes nothing on a short tap or on a control of the card', () => {
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        const tap = finger(card);
        touch.end(tap);
        touch.begin(finger(card.querySelector('select')!), 'a');
        vi.advanceTimersByTime(400);

        // A tap still opens the task.
        expect(tap.preventDefault).not.toHaveBeenCalled();
        expect(drag.start).not.toHaveBeenCalled();
    });

    it('forgets the card when the system takes the touch away', () => {
        const touch = useTouchDrag(drag);
        touch.begin(finger(card), 'a');
        vi.advanceTimersByTime(400);
        expect(touch.holding()).toBe(true);
        touch.cancel();
        touch.end(finger(card));

        expect(touch.holding()).toBe(false);
        // Told only that nothing is carried any more; nothing is moved.
        expect(drag.drop).toHaveBeenCalledExactlyOnceWith(null, null);
    });
});
