/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

const linear = (v: number): number =>
    v <= 10.31 ? v / 3294.6 : ((v / 255 + 0.055) / 1.055) ** 2.4;

/** The least contrast to the sidebar (#0e285c, relative luminance 0.0222) a part of a logo needs to be seen. */
const NEEDED = 3 * (0.0222 + 0.05) - 0.05;

/**
 * Whether a logo needs the light ground on the dark sidebar (S-2125): its own ground is transparent, and more
 * than a third of what is drawn disappears there. `data` holds red, green, blue and alpha of every pixel.
 */
export function needsLightGround(data: ArrayLike<number>): boolean {
    let drawn = 0;
    let lost = 0;
    for (let i = 0; i < data.length; i += 4) {
        if (data[i + 3] < 128) {
            continue;
        }
        drawn++;
        const luminance =
            0.2126 * linear(data[i]) +
            0.7152 * linear(data[i + 1]) +
            0.0722 * linear(data[i + 2]);
        if (luminance < NEEDED) {
            lost++;
        }
    }

    return drawn < (data.length / 4) * 0.98 && lost > drawn / 3;
}

/** The pixels of a picture, small, because only its colours count. Null where the browser cannot read it. */
export async function pixels(file: File): Promise<ArrayLike<number> | null> {
    try {
        const picture = await createImageBitmap(file);
        const canvas = document.createElement('canvas');
        canvas.width = 200;
        canvas.height = Math.max(
            1,
            Math.round((200 * picture.height) / picture.width),
        );
        const draw = canvas.getContext('2d');
        draw?.drawImage(picture, 0, 0, canvas.width, canvas.height);

        return (
            draw?.getImageData(0, 0, canvas.width, canvas.height).data ?? null
        );
    } catch {
        return null;
    }
}
