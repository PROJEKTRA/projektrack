// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import Heading from './Heading.vue';

const tag = (props: Record<string, string>) =>
    mount(Heading, { props: { title: 'Fakture', ...props } })
        .find('header > :first-child')
        .element.tagName;

it('names the page with the first heading and a part of it with the second', () => {
    expect(tag({})).toBe('H1');
    expect(tag({ variant: 'small' })).toBe('H2');
    expect(tag({ as: 'h2' })).toBe('H2');
});
