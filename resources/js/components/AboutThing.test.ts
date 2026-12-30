// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import { helpAt, helpOpen, helpThing } from '@/lib/help';
import AboutThing from './AboutThing.vue';
import Heading from './Heading.vue';

const page = { props: { modules: ['crm', 'projects', 'quotes'] } };

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const options = {
    attachTo: document.body,
    global: {
        mocks: {
            $t: (key: string, args?: Record<string, string>) =>
                args ? `${key} ${Object.values(args).join()}` : key,
        },
    },
};
const box = () => document.querySelector('[data-test="what-box"]');
const press = (key: string) =>
    document.activeElement?.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true }),
    );

afterEach(() => {
    document.body.innerHTML = '';
    helpOpen.value = false;
    helpAt.value = null;
    page.props.modules = ['crm', 'projects', 'quotes'];
});

it('says what the thing is, what comes next and what it is not, only when asked', async () => {
    const shown = mount(AboutThing, { ...options, props: { thing: 'quote' } });
    expect(box()).toBeNull();

    const mark = shown.get('[data-test="what"]');
    expect(mark.attributes('aria-label')).toContain('quotes:document.quote');
    await mark.trigger('click');
    await flushPromises();

    expect(box()?.textContent).toContain('core:what.quote.is');
    expect(box()?.textContent).toContain('core:what.quote.next');
    expect(box()?.textContent).toContain('core:what.vs.quote_confirmation');
    expect(box()?.textContent).toContain('core:what.vs.quote_contract');
    shown.unmount();
});

it('closes with Escape and gives the focus back to the question mark', async () => {
    const shown = mount(AboutThing, { ...options, props: { thing: 'quote' } });
    const mark = shown.get<HTMLElement>('[data-test="what"]');
    expect(mark.element.tagName).toBe('BUTTON');
    mark.element.focus();
    await mark.trigger('click');
    await flushPromises();
    expect(box()?.contains(document.activeElement)).toBe(true);

    press('Escape');
    await flushPromises();
    await vi.waitFor(() => expect(box()).toBeNull());
    expect(document.activeElement).toBe(mark.element);
    shown.unmount();
});

it('opens the help at the chapter of the thing', async () => {
    const shown = mount(AboutThing, {
        ...options,
        props: { thing: 'contract' },
    });
    await shown.get('[data-test="what"]').trigger('click');
    await flushPromises();
    document.querySelector<HTMLElement>('[data-test="what-more"]')?.click();
    await flushPromises();

    expect(helpOpen.value).toBe(true);
    expect(helpAt.value).toBe('contract');
    await vi.waitFor(() => expect(box()).toBeNull());
    shown.unmount();
});

it('does not name a next step the company does not have', async () => {
    page.props.modules = ['crm'];
    const shown = mount(AboutThing, { ...options, props: { thing: 'client' } });
    await shown.get('[data-test="what"]').trigger('click');
    await flushPromises();

    expect(box()?.textContent).toContain('core:what.client.is');
    expect(box()?.textContent).not.toContain('next');
    shown.unmount();
});

it('stands beside the title, which keeps its name, and tells the help what the page is about', async () => {
    const shown = mount(Heading, {
        ...options,
        props: { title: 'Ponude', about: 'quote' },
    });
    expect(shown.get('h1').text()).toBe('Ponude');
    expect(shown.find('h1 [data-test="what"]').exists()).toBe(false);
    expect(shown.get('header > [data-test="what"]').classes()).toContain(
        'align-middle',
    );
    expect(helpThing.value).toBe('quote');

    await shown.setProps({ about: 'client' });
    expect(helpThing.value).toBe('client');
    shown.unmount();
    expect(helpThing.value).toBeNull();

    const plain = mount(Heading, { ...options, props: { title: 'Uloge' } });
    expect(plain.find('[data-test="what"]').exists()).toBe(false);
    plain.unmount();
});
