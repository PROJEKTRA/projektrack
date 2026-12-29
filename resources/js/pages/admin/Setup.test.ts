// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only
// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import { assistantOpen } from '@/lib/assistant';
import Setup from './Setup.vue';

const step = (label: string, done = false) => ({
    label,
    href: `/${label}`,
    done,
    skipped: false,
});

const open = (papers: boolean) =>
    mount(Setup, {
        shallow: true,
        props: {
            steps: [step('a', true), step('b'), step('c')],
            current: 1,
            samples: { offered: false, names: [] },
            papers,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Button: { template: '<button><slot /></button>' },
                Link: {
                    props: ['href'],
                    template: '<a :href="href"><slot /></a>',
                },
            },
        },
    });

it('opens the assistant for the papers of the company, where it is allowed (S-1865)', async () => {
    expect(open(false).find('[data-test="setup-papers"]').exists()).toBe(false);
    await open(true).get('[data-test="setup-papers-open"]').trigger('click');
    expect(assistantOpen.value).toBe(true);
});

it('starts at the step the server names and moves on and back (S-1713)', async () => {
    const page = open(false);
    expect(page.get('[data-test="setup-open"]').attributes('href')).toBe('/b');
    await page.get('[data-test="setup-next"]').trigger('click');
    expect(page.get('[data-test="setup-open"]').attributes('href')).toBe('/c');
    await page.get('[data-test="setup-step-0"]').trigger('click');
    expect(page.find('[data-test="setup-skip"]').exists()).toBe(false);
});
