<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { t } from '@/i18n/strings';

defineOptions({
    layout: () => ({
        breadcrumbs: [{ title: t('core:about.title'), href: '/about' }],
    }),
});

defineProps<{
    product: string;
    version: string | null;
    news: {
        title: string;
        limits_title: string;
        limits: string[];
    };
    /** Release notes per version, newest first, rendered on the server (QA-65). */
    releases: { version: string; html: string }[];
    poweredBy: { product: string; licensor: string } | null;
    licensor: Record<string, string>;
}>();

const fields = [
    { key: 'name', label: 'core:about.licensor_name' },
    { key: 'street', label: 'core:about.licensor_street' },
    { key: 'postal_code', label: 'core:about.licensor_postal_code' },
    { key: 'city', label: 'core:about.licensor_city' },
    { key: 'country_code', label: 'core:about.licensor_country' },
    { key: 'jib', label: 'core:about.licensor_jib' },
    { key: 'mbs', label: 'core:about.licensor_mbs' },
    { key: 'email', label: 'core:about.licensor_email' },
    { key: 'website', label: 'core:about.licensor_website' },
] as const;
</script>

<template>
    <Head :title="$t('core:about.title')" />

    <div class="max-w-2xl space-y-8 px-4 py-6">
        <Heading
            :title="product"
            :description="
                version ? $t('core:about.version', { version }) : undefined
            "
        />

        <p v-if="poweredBy" class="text-sm text-muted-foreground">
            {{ $t('core:about.powered_by', poweredBy) }}
        </p>

        <section class="space-y-3" data-test="news">
            <Heading
                v-if="releases.length > 0"
                variant="small"
                :title="news.title"
            />
            <details
                v-for="(r, i) in releases"
                :key="r.version"
                :open="i === 0"
                class="rounded-md border p-3"
                data-test="release"
            >
                <summary class="cursor-pointer font-medium">
                    <bdi>{{ r.version }}</bdi>
                </summary>
                <!-- Our own release notes, rendered with raw HTML escaped. -->
                <!-- eslint-disable-next-line vue/no-v-html -->
                <div class="release-notes mt-3 text-sm" v-html="r.html" />
            </details>
            <Heading variant="small" :title="news.limits_title" />
            <ul class="list-disc space-y-1 ps-5 text-sm">
                <li v-for="n in news.limits" :key="n">
                    {{ n }}
                </li>
            </ul>
        </section>

        <section class="space-y-3">
            <Heading
                variant="small"
                :title="$t('core:about.licensor_title')"
                :description="$t('core:about.licensor_description')"
            />
            <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                <template v-for="field in fields" :key="field.key">
                    <template v-if="licensor[field.key]">
                        <dt class="text-muted-foreground">
                            {{ $t(field.label) }}
                        </dt>
                        <dd data-test="licensor-field">
                            <bdi>{{ licensor[field.key] }}</bdi>
                        </dd>
                    </template>
                </template>
            </dl>
        </section>
    </div>
</template>

<style scoped>
.release-notes :deep(h1) {
    font-size: 1rem;
    font-weight: 600;
    margin-block-end: 0.5rem;
}

.release-notes :deep(h2) {
    font-weight: 600;
    margin-block: 1rem 0.5rem;
}

.release-notes :deep(p),
.release-notes :deep(ul) {
    margin-block-end: 0.5rem;
}

.release-notes :deep(ul) {
    list-style: disc;
    padding-inline-start: 1.25rem;
}

.release-notes :deep(table) {
    inline-size: 100%;
    border-collapse: collapse;
    margin-block-end: 0.75rem;
}

.release-notes :deep(th),
.release-notes :deep(td) {
    border: 1px solid var(--border);
    padding: 0.25rem 0.5rem;
    text-align: start;
    vertical-align: top;
}
</style>
