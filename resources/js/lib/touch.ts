/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/* How long a finger rests before it holds the card, and how far it may waver. */
const PRESS = 350;
const SLACK = 10;
/* Near an edge of the screen the board moves on under the finger. */
const EDGE = 48;
const STEP = 16;

/**
 * Dragging a card with a finger (BL-091), where a browser has no drag and drop
 * of its own for touch. A column is an element with `data-cell`, a card one
 * with `data-card`.
 */
export function useTouchDrag(on: {
    start: (card: string) => void;
    over: (cell: string | null) => void;
    drop: (cell: string | null, card: string | null) => void;
}) {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let from = { x: 0, y: 0 };
    let held = false;
    /* Holds the columns side by side: at first the row the card was taken from,
     * then the row the finger was last over (a board with rows). */
    let board: HTMLElement | null = null;

    const under = (x: number, y: number) =>
        document.elementFromPoint(x, y)?.closest<HTMLElement>('[data-cell]') ??
        null;

    function cancel(): void {
        clearTimeout(timer);

        if (held) {
            held = false;
            on.over(null);
            // Nothing is carried any more.
            on.drop(null, null);
        }
    }

    function begin(event: TouchEvent, card: string): void {
        cancel();
        const target = event.target as Element;

        if (
            event.touches.length !== 1 ||
            target.closest('select, input, button, textarea')
        ) {
            return;
        }

        const { clientX: x, clientY: y } = event.touches[0]!;
        from = { x, y };
        board = target.closest('[data-cell]')?.parentElement ?? null;
        timer = setTimeout(() => {
            held = true;
            on.start(card);
        }, PRESS);
    }

    function move(event: TouchEvent): void {
        const { clientX: x, clientY: y } = event.touches[0]!;

        if (!held) {
            if (Math.hypot(x - from.x, y - from.y) > SLACK) {
                clearTimeout(timer);
            }

            return;
        }

        event.preventDefault();
        const cell = under(x, y);
        board = cell?.parentElement ?? board;
        on.over(cell?.dataset.cell ?? null);

        const step = (at: number, low: number, high: number) =>
            at < low + EDGE ? -STEP : at > high - EDGE ? STEP : 0;
        // The board's own edge: on a tablet a menu stands beside it.
        const box = board?.getBoundingClientRect();
        board?.scrollBy?.({
            left: step(
                x,
                Math.max(0, box?.left ?? 0),
                Math.min(window.innerWidth, box?.right ?? window.innerWidth),
            ),
        });
        window.scrollBy({ top: step(y, 0, window.innerHeight) });
    }

    function end(event: TouchEvent): void {
        clearTimeout(timer);

        if (!held) {
            return;
        }

        held = false;
        // No tap on what lies under the finger.
        event.preventDefault();
        const { clientX: x, clientY: y } = event.changedTouches[0]!;
        const card = document
            .elementFromPoint(x, y)
            ?.closest<HTMLElement>('[data-card]');
        on.over(null);
        on.drop(under(x, y)?.dataset.cell ?? null, card?.dataset.card ?? null);
    }

    return { begin, move, end, cancel, holding: () => held };
}
