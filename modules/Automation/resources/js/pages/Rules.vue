<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Zap } from '@lucide/vue';
import { toast } from 'vue-sonner';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

defineProps<{
    rules: {
        id: string;
        name: string;
        project: string | null;
        owner: string;
        enabled: boolean;
        paused: string | null;
        trigger: string | null;
        last_run: string | null;
        last_status: string | null;
        next_run: string | null;
        manage: boolean;
        wrong: Record<string, string>;
    }[];
    canManage: boolean;
    canLog: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('automation:title'), href: RuleController.index() },
        ],
    }),
});

function turn(id: string, enabled: boolean): void {
    router.put(
        RuleController.switch.url(id),
        { enabled },
        {
            preserveScroll: true,
            onError: (e) => void toast.error(Object.values(e)[0] ?? ''),
        },
    );
}
</script>

<template>
    <Head :title="$t('automation:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('automation:title')"
                :description="$t('automation:description')"
            />
            <div class="flex flex-wrap gap-2">
                <Button v-if="canLog" as-child variant="outline">
                    <Link
                        :href="RuleController.runs.url()"
                        data-test="what-rules-did"
                        >{{ $t('automation:log.title') }}</Link
                    >
                </Button>
                <Button v-if="canManage" as-child>
                    <Link
                        :href="RuleController.create.url()"
                        data-test="new-rule"
                        >{{ $t('automation:new') }}</Link
                    >
                </Button>
            </div>
        </div>
        <EmptyState
            v-if="rules.length === 0"
            :title="$t('automation:empty')"
            :description="$t('automation:empty_hint')"
            :icon="Zap"
        />
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="r in rules"
                :key="r.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 p-4"
            >
                <Link
                    class="font-medium text-link underline-offset-4 hover:underline"
                    :href="RuleController.show.url(r.id)"
                    ><bdi>{{ r.name }}</bdi></Link
                >
                <Badge v-if="r.paused" variant="destructive">{{
                    $t('automation:state.paused')
                }}</Badge>
                <Badge v-else :variant="r.enabled ? 'secondary' : 'outline'">{{
                    r.enabled
                        ? $t('automation:state.on')
                        : $t('automation:state.off')
                }}</Badge>
                <Badge
                    v-if="r.last_status === 'failed'"
                    variant="destructive"
                    >{{ $t('automation:status.failed') }}</Badge
                >
                <Button
                    v-if="r.manage"
                    class="ms-auto"
                    size="sm"
                    variant="outline"
                    data-test="turn-rule"
                    @click="turn(r.id, !r.enabled || r.paused !== null)"
                    >{{
                        r.enabled && !r.paused
                            ? $t('automation:turn_off')
                            : $t('automation:turn_on')
                    }}</Button
                >
                <p
                    v-for="(message, at) in r.wrong"
                    :key="at"
                    class="w-full text-sm text-destructive"
                    data-test="wrong-step"
                >
                    {{ message }}
                    <Link
                        class="text-link underline underline-offset-4"
                        :href="`${RuleController.show.url(r.id)}#${at.replace(/\.settings\.[^.]+$/, '')}`"
                        >{{ $t('automation:to_step') }}</Link
                    >
                </p>
                <p
                    class="flex w-full flex-wrap gap-x-4 text-sm text-muted-foreground"
                >
                    <span>{{
                        r.trigger ? $t(r.trigger) : $t('automation:gone')
                    }}</span>
                    <bdi>{{ r.project ?? $t('automation:everywhere') }}</bdi>
                    <bdi>{{ $t('automation:as', { name: r.owner }) }}</bdi>
                    <span v-if="r.last_run">{{
                        $t('automation:last', {
                            time: formatDateTime(r.last_run),
                        })
                    }}</span>
                    <span v-if="r.next_run">{{
                        $t('automation:next', {
                            time: formatDateTime(r.next_run),
                        })
                    }}</span>
                </p>
            </li>
        </ul>
    </div>
</template>
