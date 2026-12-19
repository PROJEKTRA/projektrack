<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { AppWindow } from '@lucide/vue';
import SsoController from '@/actions/App/Http/Controllers/Auth/SsoController';
import AppController from '@/actions/App/Http/Controllers/Settings/AppController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { index as apiTokens } from '@/routes/api-tokens';

defineProps<{
    providers: { id: string; name: string; identity: string | null }[];
    apps: { id: string; name: string; since: string | null }[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:connected.title'), href: AppController.index() },
        ],
    }),
});

const page = usePage();
// The one next step this screen has: the programs a person may start themselves.
const mayCreateTokens = (page.props.auth.permissions ?? []).includes(
    'core.api_tokens.manage',
);

function withdraw(app: { id: string; name: string }): void {
    if (window.confirm(t('core:connected.confirm', { name: app.name }))) {
        router.delete(AppController.withdraw.url(app.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="$t('core:connected.title')" />

    <div class="space-y-8">
        <h1 class="sr-only">{{ $t('core:connected.title') }}</h1>

        <section v-if="providers.length" class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:connected.accounts')"
                :description="$t('core:connected.accounts_hint')"
            />
            <InputError :message="page.props.errors.sso" />
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="p in providers"
                    :key="p.id"
                    class="flex items-center justify-between gap-3 p-4"
                >
                    <bdi class="font-medium">{{ p.name }}</bdi>
                    <Button
                        v-if="p.identity"
                        variant="ghost"
                        @click="
                            router.delete(
                                SsoController.disconnect.url(p.identity),
                            )
                        "
                        >{{ $t('core:connected.disconnect') }}</Button
                    >
                    <Button v-else variant="outline" as-child>
                        <a :href="SsoController.connect.url(p.id)">{{
                            $t('core:connected.connect')
                        }}</a>
                    </Button>
                </li>
            </ul>
        </section>

        <section class="space-y-4">
            <Heading
                variant="small"
                :title="$t('core:connected.apps')"
                :description="$t('core:connected.apps_hint')"
            />
            <EmptyState
                v-if="!apps.length"
                :icon="AppWindow"
                :title="$t('core:connected.none')"
                :description="$t('core:connected.none_hint')"
            >
                <Link
                    v-if="mayCreateTokens"
                    :href="apiTokens()"
                    class="text-sm text-link underline-offset-4 hover:underline pointer-coarse:py-1"
                    >{{ $t('core:nav.settings_api_tokens') }}</Link
                >
            </EmptyState>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="app in apps"
                    :key="app.id"
                    class="flex items-center justify-between gap-3 p-4"
                >
                    <div>
                        <bdi class="font-medium">{{ app.name }}</bdi>
                        <p
                            v-if="app.since"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                $t('core:connected.since', {
                                    date: formatDate(app.since),
                                })
                            }}
                        </p>
                    </div>
                    <Button variant="ghost" @click="withdraw(app)">{{
                        $t('core:connected.withdraw')
                    }}</Button>
                </li>
            </ul>
        </section>
    </div>
</template>
