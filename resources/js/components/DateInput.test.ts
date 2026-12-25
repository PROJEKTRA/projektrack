/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import TextField from '@/components/TextField.vue';
import { Input } from '@/components/ui/input';
import { setFormats } from '@/i18n/formats';

vi.mock('@/i18n/strings', () => ({ t: (key: string) => key }));

const format = (locale: string) =>
    setFormats({
        locale,
        timeZone: 'Europe/Sarajevo',
        datePattern: locale.startsWith('bs') ? 'dd.MM.yyyy' : null,
    });

/** The shared field as every page uses it; what the page holds is in `value`. */
function field(day = '', attrs: Record<string, unknown> = {}) {
    const page = { value: day };
    const wrapper = mount(Input, {
        attachTo: document.body,
        props: {
            modelValue: day,
            'onUpdate:modelValue': (value: string | number) => {
                page.value = String(value);
                void wrapper.setProps({ modelValue: value });
            },
        },
        attrs: { type: 'date', name: 'day', ...attrs },
        global: { mocks: { $t: (key: string) => key } },
    });
    const input = wrapper.get('input');
    const write = async (text: string) => {
        // Also says "change", as the browser does when somebody leaves the field.
        await input.setValue(text);
        await input.trigger('blur');
    };

    return { page, wrapper, input, write, node: input.element };
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('the field of a day (S-1807)', () => {
    it('shows and takes a day in the format of the person', async () => {
        format('de-DE');
        const { page, input, write, node } = field('2027-02-05');
        expect(node.value).toBe('05.02.2027');
        expect(input.attributes('type')).toBe('text');
        expect(input.attributes('name')).toBe('day');

        await write('28.02.2027');
        expect(page.value).toBe('2027-02-28');
        await write('1.3.27');
        expect(page.value).toBe('2027-03-01');
        expect(node.value).toBe('01.03.2027');
        await write('');
        expect(page.value).toBe('');
        expect(node.validity.valid).toBe(true);
    });

    it('shows, takes and saves the same day in another calendar', async () => {
        format('fa-IR-u-ca-persian');
        const { page, write, node } = field('2027-02-05');
        expect(node.value).toBe('۱۴۰۵/۱۱/۱۶');
        await write('1405/12/29');
        expect(page.value).toBe('2027-03-20');
        expect(node.value).toBe('۱۴۰۵/۱۲/۲۹');
    });

    it('says what is wrong, keeps a form from being sent and tells nobody', async () => {
        format('bs-BA');
        const heard = vi.fn();
        const { page, wrapper, write, node } = field('2027-02-05', {
            onChange: heard,
        });
        await write('31.02.2027');
        expect(page.value).toBe('');
        expect(node.value).toBe('31.02.2027');
        expect(node.validity.valid).toBe(false);
        expect(wrapper.get('[role=alert]').text()).toBe('core:date.invalid');
        expect(heard).not.toHaveBeenCalled();

        await write('28.02.2027');
        expect(page.value).toBe('2027-02-28');
        expect(node.validity.valid).toBe(true);
        expect(wrapper.find('[role=alert]').exists()).toBe(false);
        expect(heard).toHaveBeenCalledOnce();
        expect(node.dataset.day).toBe('2027-02-28');
    });

    it('keeps to the first and the last day allowed', async () => {
        format('de-DE');
        const { page, wrapper, write } = field('', {
            min: '2027-01-01',
            max: '2027-01-31',
        });
        await write('31.12.2026');
        expect([page.value, wrapper.get('[role=alert]').text()]).toEqual([
            '',
            'core:date.too_early',
        ]);
        await write('01.02.2027');
        expect(wrapper.get('[role=alert]').text()).toBe('core:date.too_late');
        await write('31.01.2027');
        expect(page.value).toBe('2027-01-31');
    });

    it('follows a day the page sets itself', async () => {
        format('de-DE');
        const { wrapper, node, input } = field('2027-02-05');
        await wrapper.setProps({ modelValue: '2027-05-01' });
        await nextTick();
        expect(node.value).toBe('01.05.2027');
        // What is being typed is left alone.
        node.value = '5.6.2027';
        await input.trigger('input');
        await nextTick();
        expect(node.value).toBe('5.6.2027');
    });

    it('opens a calendar in which a day can be chosen by keyboard', async () => {
        format('de-DE');
        const heard = vi.fn();
        const { page, wrapper, node } = field('2027-02-05', {
            onChange: heard,
        });
        await wrapper.get('[data-test=open-calendar]').trigger('click');
        await vi.waitFor(
            () =>
                expect(
                    document.querySelector('[data-reka-calendar-cell-trigger]'),
                ).not.toBeNull(),
            // The calendar is loaded when it is asked for.
            { timeout: 5000 },
        );
        const chosen = document.querySelector<HTMLElement>(
            '[data-reka-calendar-cell-trigger][data-selected]',
        );
        expect(chosen?.dataset.value).toBe('2027-02-05');
        const next = document.querySelector<HTMLElement>(
            '[data-reka-calendar-cell-trigger][data-value="2027-02-06"]',
        );
        next?.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Enter',
                code: 'Enter',
                bubbles: true,
            }),
        );
        await vi.waitFor(() => expect(page.value).toBe('2027-02-06'));
        await vi.waitFor(() => expect(heard).toHaveBeenCalledOnce());
        expect(node.value).toBe('06.02.2027');
        expect(document.activeElement).toBe(node);
    });

    it('leaves what somebody is writing alone when the page puts a usual day instead (F1)', async () => {
        format('de-DE');
        const wrapper = mount(Input, {
            attachTo: document.body,
            props: {
                modelValue: '2027-02-01',
                'onUpdate:modelValue': (value: string | number) =>
                    void wrapper.setProps({
                        modelValue: value || '2027-01-26',
                    }),
            },
            attrs: { type: 'date', name: 'day' },
            global: { mocks: { $t: (key: string) => key } },
        });
        const { element: node } = wrapper.get('input');
        node.focus();
        node.value = '0';
        await wrapper.get('input').trigger('input');
        await nextTick();
        expect(node.value).toBe('0');
        expect(node.validity.valid).toBe(false);
        await wrapper.get('input').trigger('blur');
        expect(node.value).toBe('0');
        expect(wrapper.get('[role=alert]').text()).toBe('core:date.invalid');

        // Emptied on purpose: the usual day counts and is shown when the person leaves.
        node.value = '';
        await wrapper.get('input').trigger('input');
        await nextTick();
        expect(node.value).toBe('');
        await wrapper.get('input').trigger('blur');
        expect(node.value).toBe('26.01.2027');
        expect(node.validity.valid).toBe(true);
    });

    it('is marked as wrong for a screen reader, also inside a labelled field (F7)', async () => {
        format('de-DE');
        const wrapper = mount(TextField, {
            attachTo: document.body,
            props: { modelValue: '', name: 'day', label: 'Day', errors: {} },
            attrs: { type: 'date' },
            global: { mocks: { $t: (key: string) => key } },
        });
        await wrapper.get('input').setValue('31.02.2027');
        await wrapper.get('input').trigger('blur');
        expect(wrapper.get('input').attributes('aria-invalid')).toBe('true');
    });

    it('is the only field of a day: no page uses that of the browser', () => {
        const pages = import.meta.glob<string>(
            [
                '/resources/js/**/*.vue',
                '/modules/*/resources/js/**/*.vue',
                '/ee/modules/*/resources/js/**/*.vue',
                '!/resources/js/components/ui/input/Input.vue',
            ],
            { query: '?raw', import: 'default', eager: true },
        );
        expect(Object.keys(pages).length).toBeGreaterThan(100);
        const own = Object.entries(pages).filter(([, code]) =>
            [...code.matchAll(/<input\b(?:[^>"]|"[^"]*")*>/g)].some(([tag]) =>
                /type="[^"]*\bdate\b(?!time)/.test(tag),
            ),
        );
        expect(own.map(([name]) => name)).toEqual([]);
    });
});
