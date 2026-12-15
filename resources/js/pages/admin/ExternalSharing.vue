<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import ExternalSharingController from '@/actions/App/Http/Controllers/Admin/ExternalSharingController';
import SettingsController from '@/actions/App/Http/Controllers/Admin/SettingsController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type OutsideLink = {
    id: string;
    type: string;
    recipient: string;
    created_by: string | null;
    created_at: string | null;
    expires_at: string;
    last_accessed_at: string | null;
};

const props = defineProps<{
    domains: string[];
    total: number;
    links: OutsideLink[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:external_sharing.title'),
                href: ExternalSharingController.index(),
            },
        ],
    }),
});

const KINDS = ['quote', 'report_signoff'];

function kind(type: string): string {
    return KINDS.includes(type)
        ? t(`core:external_sharing.type.${type}`)
        : type;
}

function revoke(link: OutsideLink): void {
    if (window.confirm(t('core:external_sharing.confirm_one'))) {
        router.post(
            ExternalSharingController.revoke.url(link.id),
            {},
            { preserveScroll: true },
        );
    }
}

function revokeAll(): void {
    if (
        window.confirm(
            t('core:external_sharing.confirm_all', { count: props.total }),
        )
    ) {
        router.post(
            ExternalSharingController.revokeAll.url(),
            {},
            { preserveScroll: true },
        );
    }
}
</script>

<template>
    <Head :title="$t('core:external_sharing.title')" />

    <div class="max-w-4xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('core:external_sharing.title')"
            :description="$t('core:external_sharing.description')"
        />

        <section class="space-y-2" data-test="domains">
            <Heading
                variant="small"
                :title="$t('core:external_sharing.domains_title')"
            />
            <p v-if="domains.length === 0" class="text-sm">
                {{ $t('core:external_sharing.domains_none') }}
            </p>
            <ul v-else class="flex flex-wrap gap-2 text-sm">
                <li
                    v-for="domain in domains"
                    :key="domain"
                    class="rounded-md border px-2 py-1"
                >
                    <bdi dir="ltr">{{ domain }}</bdi>
                </li>
            </ul>
            <Link
                :href="SettingsController.index()"
                class="text-sm font-medium underline"
                >{{ $t('core:external_sharing.domains_change') }}</Link
            >
        </section>

        <section v-if="domains.length > 0" class="space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <Heading
                    variant="small"
                    :title="$t('core:external_sharing.outside_title')"
                    :description="
                        $t('core:external_sharing.outside_description')
                    "
                />
                <Button
                    v-if="total > 0"
                    variant="destructive"
                    data-test="revoke-all"
                    @click="revokeAll"
                    >{{ $t('core:external_sharing.revoke_all') }}</Button
                >
            </div>

            <p
                v-if="links.length === 0"
                class="text-sm text-muted-foreground"
                data-test="outside-empty"
            >
                {{ $t('core:external_sharing.outside_empty') }}
            </p>
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="link in links"
                    :key="link.id"
                    class="flex flex-wrap items-center justify-between gap-3 p-4"
                    :data-test="`outside-${link.id}`"
                >
                    <div class="min-w-0 space-y-1 text-sm">
                        <p class="font-medium break-all">
                            <bdi dir="ltr">{{ link.recipient }}</bdi>
                            <span class="font-normal text-muted-foreground">
                                , {{ kind(link.type) }}</span
                            >
                        </p>
                        <p class="text-muted-foreground tabular-nums">
                            {{ $t('core:external_sharing.col.created_by') }}:
                            <bdi>{{ link.created_by ?? '-' }}</bdi>
                            ,
                            {{ $t('core:external_sharing.col.created_at') }}:
                            {{
                                link.created_at
                                    ? formatDateTime(link.created_at)
                                    : '-'
                            }}
                            ,
                            {{ $t('core:external_sharing.col.expires_at') }}:
                            {{ formatDateTime(link.expires_at) }}
                            ,
                            {{ $t('core:external_sharing.col.last_used') }}:
                            {{
                                link.last_accessed_at
                                    ? formatDateTime(link.last_accessed_at)
                                    : $t('core:external_sharing.never')
                            }}
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        :data-test="`revoke-${link.id}`"
                        @click="revoke(link)"
                        >{{ $t('core:external_sharing.revoke') }}</Button
                    >
                </li>
            </ul>
            <p
                v-if="total > links.length"
                class="text-sm text-muted-foreground"
                data-test="outside-more"
            >
                {{
                    $t('core:external_sharing.more', {
                        count: total - links.length,
                    })
                }}
            </p>
        </section>
    </div>
</template>
