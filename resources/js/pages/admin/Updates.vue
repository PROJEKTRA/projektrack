<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import UpdateController from '@/actions/App/Http/Controllers/Admin/UpdateController';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:updates.title'), href: UpdateController.index() },
        ],
    }),
});

defineProps<{
    version: string;
    /** The Docker stack updates itself with a command. */
    docker: boolean;
    look: {
        on: boolean;
        possible: boolean;
        problem: 'unsigned' | 'old' | 'broken' | 'silent' | null;
        knownAt: string | null;
        silentSince: string | null;
        /** Said only when it is known, never by default. */
        well: boolean;
    };
    versions: { version: string; day: string; html: string }[];
    notices: {
        number: string;
        critical: boolean;
        fixedIn: string;
        text: string;
    }[];
}>();

const command = './projektrack update projektrack-X.Y.Z';

function ask(on: boolean): void {
    router.post(UpdateController.look.url(), { on }, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('core:updates.title')" />

    <div class="max-w-3xl space-y-8 px-4 py-6">
        <div>
            <Heading
                :title="$t('core:updates.title')"
                :description="$t('core:updates.description')"
            />
            <p class="text-sm font-medium" data-test="running">
                {{ $t('core:updates.running', { version }) }}
            </p>
        </div>

        <section
            v-if="notices.length > 0"
            class="space-y-3"
            data-test="notices"
        >
            <Heading variant="small" :title="$t('core:updates.notices')" />
            <Alert
                v-for="notice in notices"
                :key="notice.number"
                :variant="notice.critical ? 'destructive' : 'default'"
            >
                <AlertTitle class="flex flex-wrap items-center gap-2">
                    <Badge
                        :variant="notice.critical ? 'destructive' : 'outline'"
                        >{{
                            notice.critical
                                ? $t('core:updates.severity.critical')
                                : $t('core:updates.severity.warning')
                        }}</Badge
                    >
                    <bdi>{{ notice.number }}</bdi>
                </AlertTitle>
                <AlertDescription>
                    <p dir="auto">{{ notice.text }}</p>
                    <p>
                        {{
                            $t('core:updates.fixed_in', {
                                version: notice.fixedIn,
                            })
                        }}
                    </p>
                </AlertDescription>
            </Alert>
        </section>

        <section class="space-y-3">
            <Heading variant="small" :title="$t('core:updates.newer')" />
            <p
                v-if="look.problem"
                role="alert"
                class="text-sm"
                data-test="problem"
            >
                {{ $t(`core:updates.look.problem.${look.problem}`) }}
            </p>
            <p
                v-if="look.silentSince"
                role="alert"
                class="text-sm"
                data-test="silent"
            >
                {{
                    $t('core:updates.look.silent', {
                        date: formatDateTime(look.silentSince),
                    })
                }}
            </p>
            <p v-else class="text-sm text-muted-foreground" data-test="known">
                {{
                    look.knownAt
                        ? $t('core:updates.look.known_at', {
                              date: formatDateTime(look.knownAt),
                          })
                        : $t('core:updates.look.unknown')
                }}
            </p>
            <p v-if="look.well" class="text-sm" data-test="well">
                {{ $t('core:updates.look.well') }}
            </p>
            <p
                v-if="look.knownAt && versions.length === 0"
                class="text-sm"
                data-test="none-newer"
            >
                {{ $t('core:updates.none_newer') }}
            </p>
            <details
                v-for="(v, i) in versions"
                :key="v.version"
                :open="i === 0"
                class="rounded-md border p-3"
                data-test="version"
            >
                <summary class="cursor-pointer font-medium">
                    {{
                        $t('core:updates.version_of', {
                            version: v.version,
                            date: formatDay(v.day),
                        })
                    }}
                </summary>
                <!-- Signed notes, rendered on the server with raw HTML escaped. -->
                <!-- eslint-disable vue/no-v-html -->
                <div
                    class="release-notes mt-3 text-sm"
                    dir="auto"
                    v-html="v.html"
                />
                <!-- eslint-enable vue/no-v-html -->
            </details>
            <div v-if="docker" class="space-y-2 text-sm" data-test="docker">
                <p>{{ $t('core:updates.docker') }}</p>
                <code
                    dir="ltr"
                    class="block rounded-md bg-muted p-2"
                    v-text="command"
                ></code>
            </div>
        </section>

        <section class="space-y-3">
            <Heading variant="small" :title="$t('core:updates.look.title')" />
            <p v-if="!look.possible" class="text-sm" data-test="no-address">
                {{ $t('core:updates.look.no_address') }}
            </p>
            <template v-else>
                <p class="text-sm">
                    {{
                        look.on
                            ? $t('core:updates.look.on')
                            : $t('core:updates.look.off')
                    }}
                </p>
                <Button
                    variant="outline"
                    data-test="look"
                    @click="ask(!look.on)"
                    >{{
                        look.on
                            ? $t('core:updates.look.switch_off')
                            : $t('core:updates.look.switch_on')
                    }}</Button
                >
            </template>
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
