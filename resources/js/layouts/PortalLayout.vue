<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import ConfirmAgain from '@/components/ConfirmAgain.vue';
import PreviewBar from '@/components/PreviewBar.vue';
import { Toaster } from '@/components/ui/sonner';
import { t } from '@/i18n/strings';
import { logout } from '@/routes';
import { edit as security } from '@/routes/security';

// The pages of a customer (S-1970): no menu of the program, only what the portal has.
const page = usePage();
const links = computed(() =>
    [
        { href: '/portal', text: t('servicedesk:portal.nav.requests') },
        { href: '/portal/new', text: t('servicedesk:portal.nav.new') },
        // What modules add (S-2071).
        ...((page.props.portalEntries ?? []) as {
            href: string;
            text: string;
        }[]),
        {
            href: '/portal/settings',
            text: t('servicedesk:portal.nav.settings'),
        },
        { href: security.url(), text: t('servicedesk:portal.nav.security') },
        { href: '/portal/help', text: t('servicedesk:portal.nav.help') },
    ].map((link) => ({
        ...link,
        here: page.url.split(/[?#]/)[0] === link.href,
    })),
);
</script>

<template>
    <div class="flex min-h-svh flex-col bg-background">
        <PreviewBar />
        <header class="border-b">
            <div
                class="mx-auto flex w-full max-w-4xl flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3"
            >
                <Link
                    href="/portal"
                    class="flex min-w-0 items-center gap-2"
                    data-test="portal-brand"
                >
                    <AppLogo />
                </Link>
                <nav
                    class="flex flex-1 flex-wrap items-center gap-x-4 gap-y-1 text-sm"
                    :aria-label="$t('servicedesk:portal.nav.label')"
                >
                    <Link
                        v-for="link in links"
                        :key="link.href"
                        :href="link.href"
                        :aria-current="link.here ? 'page' : undefined"
                        class="py-2 underline-offset-4 hover:underline"
                        :class="link.here ? 'font-semibold' : ''"
                        >{{ link.text }}</Link
                    >
                </nav>
                <Link
                    :href="logout()"
                    as="button"
                    class="py-2 text-sm text-muted-foreground underline-offset-4 hover:underline"
                    data-test="logout-button"
                    >{{ $t('servicedesk:portal.nav.sign_out') }}</Link
                >
            </div>
        </header>
        <main class="mx-auto w-full max-w-4xl flex-1 space-y-8 px-4 py-6">
            <slot />
        </main>
        <ConfirmAgain />
        <Toaster />
    </div>
</template>
