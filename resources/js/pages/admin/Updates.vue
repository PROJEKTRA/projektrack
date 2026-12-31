<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import UpdateController from '@/actions/App/Http/Controllers/Admin/UpdateController';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { helpOpen } from '@/lib/help';
import { askProgress } from '@/lib/updateProgress';
import type { Heard, Run } from '@/lib/updateProgress';
import { about } from '@/routes';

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
    /** Without a key for backups no update starts. */
    backupKey: boolean;
    run: Run | null;
    /** The last update, as long as it can be taken back. */
    last: {
        from: string;
        to: string;
        since: string;
        until: string;
        command: string;
    } | null;
    history: {
        at: string;
        result: 'finished' | 'failed' | 'taken_back';
        from: string;
        to: string;
        who: string | null;
        minutes: number;
        closed: number;
    }[];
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

// While an update runs the pages close, so this page asks by itself and goes on when they open.
const heard = ref<Heard>({
    closed: false,
    over: false,
    run: props.run,
});
let timer: number | undefined;

function ask(): void {
    window.clearTimeout(timer);
    timer = window.setTimeout(async () => {
        heard.value = await askProgress(
            UpdateController.progress.url(),
            heard.value,
        );

        if (heard.value.over) {
            window.location.reload();
        } else {
            ask();
        }
    }, 5000);
}

watch(
    () => props.run,
    (run) => {
        heard.value = { closed: false, over: false, run };

        if (run) {
            ask();
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => window.clearTimeout(timer));

const doing = computed(() => {
    if (heard.value.closed) {
        return t('core:updates.run.closed');
    }

    switch (heard.value.run?.phase) {
        case 'requested':
            return t('core:updates.run.requested');
        case 'back':
        case 'failed':
            return t('core:updates.run.back');
        default:
            return heard.value.run?.step === 'prepare'
                ? t('core:updates.run.step.prepare')
                : t('core:updates.run.step.backup');
    }
});

function start(): void {
    router.post(
        UpdateController.start.url(),
        { to: props.release.check?.to ?? '' },
        { preserveScroll: true },
    );
}

function withdraw(): void {
    router.post(UpdateController.withdraw.url(), {}, { preserveScroll: true });
}

function confirm(): void {
    router.post(UpdateController.confirm.url(), {}, { preserveScroll: true });
}

function makeKey(): void {
    router.post(UpdateController.key.url(), {}, { preserveScroll: true });
}

// Given once, and only to be saved as a file.
const page = usePage();
const madeKey = computed(
    () =>
        (page.flash as { backupKey?: { secret: string; verify: string } })
            .backupKey,
);

function saveKey(): void {
    if (!madeKey.value) {
        return;
    }

    const text = `${t('core:updates.key.secret')}:\n${madeKey.value.secret}\n\n${t('core:updates.key.verify')}:\n${madeKey.value.verify}\n`;
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
    link.download = 'backup-key.txt';
    link.click();
    URL.revokeObjectURL(link.href);
}

function byHand(): void {
    helpOpen.value = true;
}

function switchLook(on: boolean): void {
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

        <Alert v-if="heard.run" role="status" data-test="run">
            <AlertTitle>{{
                $t('core:updates.run.title', {
                    from: heard.run.from,
                    to: heard.run.to,
                })
            }}</AlertTitle>
            <AlertDescription class="space-y-2">
                <p>{{ doing }}</p>
                <Button
                    v-if="heard.run.phase === 'requested'"
                    variant="outline"
                    data-test="withdraw"
                    @click="withdraw"
                    >{{ $t('core:updates.run.withdraw') }}</Button
                >
            </AlertDescription>
        </Alert>

        <Alert v-if="madeKey" data-test="made-key">
            <AlertTitle>{{ $t('core:updates.key.once') }}</AlertTitle>
            <AlertDescription class="space-y-2">
                <p class="break-all">
                    {{ $t('core:updates.key.secret') }}:
                    <code dir="ltr">{{ madeKey.secret }}</code>
                </p>
                <p class="break-all">
                    {{ $t('core:updates.key.verify') }}:
                    <code dir="ltr">{{ madeKey.verify }}</code>
                </p>
                <Button data-test="save-key" @click="saveKey">{{
                    $t('core:updates.key.save')
                }}</Button>
            </AlertDescription>
        </Alert>

        <section v-if="last" class="space-y-3 text-sm" data-test="last">
            <p>
                {{
                    $t('core:updates.run.done', {
                        to: last.to,
                        date: formatDateTime(last.since),
                    })
                }}
                <Link :href="about()" class="underline">{{
                    $t('core:updates.release.news')
                }}</Link>
            </p>
            <p>
                {{
                    $t('core:updates.run.way_back', {
                        from: last.from,
                        date: formatDateTime(last.until),
                    })
                }}
            </p>
            <code
                dir="ltr"
                class="block rounded-md bg-muted p-2"
                v-text="last.command"
            ></code>
            <Button variant="outline" data-test="confirm" @click="confirm">{{
                $t('core:updates.run.good')
            }}</Button>
        </section>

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
            <div
                v-if="!postgresql && !backupKey"
                class="space-y-2 rounded-md border p-3 text-sm"
                data-test="no-key"
            >
                <p>{{ $t('core:updates.key.why') }}</p>
                <Button data-test="make-key" @click="makeKey">{{
                    $t('core:updates.key.make')
                }}</Button>
            </div>
            <p
                v-if="release.check?.ok && !heard.run"
                class="text-sm text-muted-foreground"
            >
                {{ $t('core:updates.run.what') }}
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="release.check?.ok && !heard.run"
                    data-test="start"
                    @click="start"
                    >{{ $t('core:updates.run.start') }}</Button
                >
                <Button
                    v-if="!postgresql"
                    variant="outline"
                    :disabled="release.waiting || heard.run !== null"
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
                    @click="switchLook(!look.on)"
                    >{{
                        look.on
                            ? $t('core:updates.look.switch_off')
                            : $t('core:updates.look.switch_on')
                    }}</Button
                >
            </template>
        </section>

        <section
            v-if="history.length > 0"
            class="space-y-3"
            data-test="history"
        >
            <Heading
                variant="small"
                :title="$t('core:updates.history.title')"
            />
            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-sm">
                    <thead class="text-start text-muted-foreground">
                        <tr>
                            <th
                                v-for="column in [
                                    'version',
                                    'at',
                                    'who',
                                    'time',
                                    'result',
                                ]"
                                :key="column"
                                scope="col"
                                class="p-2 text-start font-medium"
                            >
                                {{ $t(`core:updates.history.${column}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="entry in history"
                            :key="entry.at"
                            class="border-t"
                        >
                            <td class="p-2">
                                <bdi>{{ entry.from }}</bdi>
                                <span aria-hidden="true">, </span>
                                <bdi>{{ entry.to }}</bdi>
                            </td>
                            <td class="p-2">
                                {{ formatDateTime(entry.at) }}
                            </td>
                            <td class="p-2">
                                <bdi>{{ entry.who ?? '' }}</bdi>
                            </td>
                            <td class="p-2">
                                {{
                                    $t('core:updates.history.minutes', {
                                        minutes: entry.minutes,
                                        closed: entry.closed,
                                    })
                                }}
                            </td>
                            <td class="p-2">
                                {{ $t(`core:updates.history.${entry.result}`) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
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
