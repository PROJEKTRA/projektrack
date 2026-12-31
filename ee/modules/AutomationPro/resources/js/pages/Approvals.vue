<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ApprovalController from '@/actions/Modules/AutomationPro/Http/ApprovalController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { t } from '@/i18n/strings';
import { edit as security } from '@/routes/security';
import ApprovalQuestion from '../components/ApprovalQuestion.vue';
import type { Approval } from '../types';

const props = defineProps<{
    open: Approval[];
    done: Approval[];
    asked: Approval[];
    /** Who is away and could be answered for with a second factor. */
    secondFactor: string[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('automation_pro:approvals.title'),
                href: ApprovalController.index(),
            },
        ],
    }),
});

const lists = computed(() =>
    [
        { key: 'asked', items: props.asked },
        { key: 'done', items: props.done },
    ].filter((l) => l.items.length > 0),
);
</script>

<template>
    <Head :title="$t('automation_pro:approvals.title')" />

    <div class="max-w-3xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('automation_pro:approvals.title')"
            :description="$t('automation_pro:approvals.description')"
            about="approval"
        />
        <p
            v-if="secondFactor.length > 0"
            class="rounded-lg border p-4 text-sm"
            data-test="second-factor"
        >
            {{
                $t('automation_pro:approvals.second_factor', {
                    names: secondFactor.join(', '),
                })
            }}
            <Link :href="security.url()" class="underline underline-offset-4">{{
                $t('automation_pro:approvals.set_up')
            }}</Link>
        </p>
        <EmptyState
            v-if="open.length === 0"
            :title="$t('automation_pro:approvals.empty')"
            :description="$t('automation_pro:approvals.empty_hint')"
        />
        <ul v-else class="space-y-4">
            <li
                v-for="a in open"
                :key="a.seen ?? a.id"
                class="rounded-lg border p-4"
                data-test="approval"
            >
                <ApprovalQuestion :approval="a">
                    <p v-if="a.steps.length > 1" class="text-sm">
                        <Link
                            :href="ApprovalController.show(a.id)"
                            class="underline underline-offset-4"
                            >{{ $t('automation_pro:approvals.open_one') }}</Link
                        >
                    </p>
                </ApprovalQuestion>
            </li>
        </ul>

        <section v-for="l in lists" :key="l.key" class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t(`automation_pro:approvals.${l.key}`) }}
            </h2>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="a in l.items"
                    :key="a.id"
                    class="space-y-1 p-4 text-sm"
                >
                    <p class="flex flex-wrap items-center gap-2">
                        <Badge variant="secondary">{{
                            $t(`automation_pro:status.${a.status}`)
                        }}</Badge>
                        <Link
                            :href="ApprovalController.show(a.id)"
                            class="underline-offset-4 hover:underline"
                            ><bdi>{{ a.subject }}</bdi></Link
                        >
                    </p>
                    <p
                        v-for="(v, i) in a.votes.filter((x) => x.comment)"
                        :key="i"
                        class="text-muted-foreground"
                    >
                        <bdi>{{ v.by ?? v.name }}</bdi>:
                        <bdi>{{ v.comment }}</bdi>
                    </p>
                </li>
            </ul>
        </section>
    </div>
</template>
