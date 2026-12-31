/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { describe, expect, it } from 'vitest';
import { needsLightGround } from './logoGround';

const picture = (...parts: [number, number[]][]): number[] =>
    parts.flatMap(([count, pixel]) =>
        Array.from({ length: count }, () => pixel).flat(),
    );
const NOTHING = [0, 0, 0, 0];
const BLACK = [0, 0, 0, 255];
const WHITE = [255, 255, 255, 255];
const BLUE = [44, 123, 255, 255];

describe('the light ground behind a dark logo (S-2125)', () => {
    it.each([
        [
            'black letters beside a blue mark',
            [
                [60, NOTHING],
                [30, BLACK],
                [10, BLUE],
            ],
            true,
        ],
        [
            'a dark blue logo',
            [
                [50, NOTHING],
                [50, [14, 40, 92, 255]],
            ],
            true,
        ],
        [
            'white letters',
            [
                [60, NOTHING],
                [40, WHITE],
            ],
            false,
        ],
        [
            'a bright mark with a little black',
            [
                [50, NOTHING],
                [40, BLUE],
                [10, BLACK],
            ],
            false,
        ],
        [
            'black letters on their own white ground',
            [
                [70, WHITE],
                [30, BLACK],
            ],
            false,
        ],
        ['an empty picture', [[100, NOTHING]], false],
    ] as [string, [number, number[]][], boolean][])('%s', (_, parts, light) => {
        expect(needsLightGround(picture(...parts))).toBe(light);
    });
});
