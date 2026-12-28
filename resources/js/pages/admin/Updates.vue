<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import UpdateController from '@/actions/App/Http/Controllers/Admin/UpdateController';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { helpOpen } from '@/lib/help';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:updates.title'), href: UpdateController.index() },
        ],
    }),
});

const props = defineProps<{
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
    /** The update on this page cannot take a database of this kind back. */
    postgresql: string | null;
    release: {
        found: string | null;
        waiting: boolean;
        check: {
            at: string;
            ok: boolean;
            from: string;
            to: string;
            problems: { key: string; text: string }[];
            migrations: number;
            minutes: number;
            closed: number;
            changed: { known: boolean; count: number; names: string[] };
            html: string;
        } | null;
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

// The scheduler checks; its result appears by itself.
const poll = usePoll(5000, { only: ['release'] }, { autoStart: false });
watch(
    () => props.release.waiting,
    (waiting) => (waiting ? poll.start() : poll.stop()),
    { immediate: true },
);
const more = computed(() => {
    const changed = props.release.check?.changed;

    return changed ? changed.count - changed.names.length : 0;
});

function check(): void {
    router.post(UpdateController.check.url(), {}, { preserveScroll: true });
}

function byHand(): void {
    helpOpen.value = true;
}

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

        <section v-if="!docker" class="space-y-3" data-test="release">
            <Heading
                variant="small"
                :title="$t('core:updates.release.title')"
            />
            <p v-if="postgresql" class="text-sm" data-test="postgresql">
                {{ postgresql }}
            </p>
            <template v-else>
                <p class="text-sm text-muted-foreground">
                    {{ $t('core:updates.release.where') }}
                </p>
                <p class="text-sm" data-test="found">
                    {{
                        release.found
                            ? $t('core:updates.release.found', {
                                  file: release.found,
                              })
                            : $t('core:updates.release.none')
                    }}
                </p>
                <p
                    v-if="release.waiting"
                    role="status"
                    class="text-sm"
                    data-test="waiting"
                >
                    {{ $t('core:updates.release.waiting') }}
                </p>
                <div
                    v-if="release.check"
                    class="space-y-3 rounded-md border p-3 text-sm"
                    role="status"
                    data-test="checked"
                >
                    <template v-if="release.check.ok">
                        <p class="font-medium">
                            {{
                                $t('core:updates.release.fits', {
                                    from: release.check.from,
                                    to: release.check.to,
                                })
                            }}
                        </p>
                        <p>
                            {{
                                $t('core:updates.release.time', {
                                    minutes: release.check.minutes,
                                    closed: release.check.closed,
                                })
                            }}
                            {{
                                $t('core:updates.release.migrations', {
                                    count: release.check.migrations,
                                })
                            }}
                        </p>
                    </template>
                    <template v-else>
                        <p class="font-medium">
                            {{ $t('core:updates.release.problems') }}
                        </p>
                        <ul class="list-disc space-y-1 ps-5">
                            <li
                                v-for="(problem, i) in release.check.problems"
                                :key="i"
                                :data-test="`problem-${problem.key}`"
                            >
                                {{ problem.text }}
                            </li>
                        </ul>
                    </template>
                    <template
                        v-if="
                            release.check.migrations + release.check.minutes > 0
                        "
                    >
                        <p
                            v-if="!release.check.changed.known"
                            data-test="changed-unknown"
                        >
                            {{ $t('core:updates.release.changed_unknown') }}
                        </p>
                        <div
                            v-else-if="release.check.changed.count > 0"
                            data-test="changed"
                        >
                            <p>
                                {{
                                    $t('core:updates.release.changed', {
                                        count: release.check.changed.count,
                                    })
                                }}
                            </p>
                            <ul
                                class="list-disc ps-5 break-all"
                                data-test="changed-names"
                            >
                                <li
                                    v-for="name in release.check.changed.names"
                                    :key="name"
                                >
                                    <bdi>{{ name }}</bdi>
                                </li>
                                <li v-if="more > 0">
                                    {{
                                        $t('core:updates.release.more', {
                                            count: more,
                                        })
                                    }}
                                </li>
                            </ul>
                        </div>
                    </template>
                    <details v-if="release.check.html">
                        <summary class="cursor-pointer font-medium">
                            {{ $t('core:updates.release.news') }}
                        </summary>
                        <!-- Signed notes, rendered on the server with raw HTML escaped. -->
                        <!-- eslint-disable vue/no-v-html -->
                        <div
                            class="release-notes mt-3"
                            dir="auto"
                            v-html="release.check.html"
                        />
                        <!-- eslint-enable vue/no-v-html -->
                    </details>
                    <p class="text-muted-foreground">
                        {{
                            $t('core:updates.release.checked_at', {
                                date: formatDateTime(release.check.at),
                            })
                        }}
                    </p>
                </div>
            </template>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="!postgresql"
                    variant="outline"
                    :disabled="release.waiting"
                    data-test="check"
                    @click="check"
                    >{{ $t('core:updates.release.check') }}</Button
                >
                <Button variant="ghost" data-test="by-hand" @click="byHand">{{
                    $t('core:updates.release.by_hand')
                }}</Button>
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
