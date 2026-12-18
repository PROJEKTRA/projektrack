/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import ScrollCue from './ScrollCue.vue';

function sizes(el: Element, scrollWidth: number, clientWidth: number): void {
    Object.defineProperty(el, 'scrollWidth', {
        value: scrollWidth,
        configurable: true,
    });
    Object.defineProperty(el, 'clientWidth', {
        value: clientWidth,
        configurable: true,
    });
}

describe('scroll cue', () => {
    it('shows no fade while the content fits', () => {
        const w = mount(ScrollCue, { slots: { default: '<table></table>' } });

        expect(w.find('[data-test="scroll-fade-end"]').exists()).toBe(false);
        expect(w.find('[data-test="scroll-fade-start"]').exists()).toBe(false);
    });

    it('fades the end while more waits there and the start once scrolled', async () => {
        const w = mount(ScrollCue, { slots: { default: '<table></table>' } });
        const box = w.findAll('div')[1]!.element as HTMLElement;
        sizes(box, 600, 300);

        await w.findAll('div')[1]!.trigger('scroll');
        expect(w.find('[data-test="scroll-fade-end"]').exists()).toBe(true);
        expect(w.find('[data-test="scroll-fade-start"]').exists()).toBe(false);

        box.scrollLeft = 300;
        await w.findAll('div')[1]!.trigger('scroll');
        await nextTick();
        expect(w.find('[data-test="scroll-fade-end"]').exists()).toBe(false);
        expect(w.find('[data-test="scroll-fade-start"]').exists()).toBe(true);
    });
});
