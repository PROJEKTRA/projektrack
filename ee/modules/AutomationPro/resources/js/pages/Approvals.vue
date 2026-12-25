<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import ApprovalController from '@/actions/Modules/AutomationPro/Http/ApprovalController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Approval = {
    id: string;
    subject: string;
    /** What AI wrote, and what is sent after a yes. */
    detail: string | null;
    link: string | null;
    status: string;
    asked_by: string;
    due_at: string;
    votes: { name: string; approved: boolean | null; comment: string | null }[];
};

defineProps<{ open: Approval[]; done: Approval[] }>();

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

const at = ref('');
const form = useForm({ approved: true, comment: '' });

function write(id: string, text: string): void {
    if (at.value !== id) {
        form.clearErrors();
    }

    at.value = id;
    form.comment = text;
}

function decide(id: string, approved: boolean): void {
    if (at.value !== id) {
        write(id, '');
    }

    form.approved = approved;
    form.post(ApprovalController.decide.url(id), {
        preserveScroll: true,
        onSuccess: () => write('', ''),
    });
}
</script>

<template>
    <Head :title="$t('automation_pro:approvals.title')" />

    <div class="max-w-3xl space-y-8 px-4 py-6">
        <Heading
            :title="$t('automation_pro:approvals.title')"
            :description="$t('automation_pro:approvals.description')"
        />
        <EmptyState
            v-if="open.length === 0"
            :title="$t('automation_pro:approvals.empty')"
            :description="$t('automation_pro:approvals.empty_hint')"
        />
        <ul v-else class="space-y-4">
            <li
                v-for="a in open"
                :key="a.id"
                class="space-y-3 rounded-lg border p-4"
                data-test="approval"
            >
                <div>
                    <h2 class="font-medium">
                        <Link
                            v-if="a.link"
                            :href="a.link"
                            class="underline-offset-4 hover:underline"
                            ><bdi>{{ a.subject }}</bdi></Link
                        >
                        <bdi v-else>{{ a.subject }}</bdi>
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t('automation_pro:approvals.until', {
                                name: a.asked_by,
                                time: formatDateTime(a.due_at),
                            })
                        }}
                    </p>
                </div>
                <div v-if="a.detail" class="rounded-md border p-3 text-sm">
                    <p class="mb-1 text-muted-foreground">
                        {{ $t('automation_pro:approvals.detail') }}
                    </p>
                    <p dir="auto" class="break-words whitespace-pre-wrap">
                        {{ a.detail }}
                    </p>
                </div>
                <div class="grid gap-1.5">
                    <Label :for="`comment-${a.id}`">{{
                        $t('automation_pro:approvals.comment')
                    }}</Label>
                    <textarea
                        :id="`comment-${a.id}`"
                        :value="at === a.id ? form.comment : ''"
                        rows="2"
                        maxlength="2000"
                        dir="auto"
                        class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                        @input="
                            write(
                                a.id,
                                ($event.target as HTMLTextAreaElement).value,
                            )
                        "
                    />
                    <InputError
                        v-if="at === a.id"
                        :message="Object.values(form.errors)[0]"
                    />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        :disabled="form.processing"
                        data-test="approve"
                        @click="decide(a.id, true)"
                        >{{ $t('automation_pro:approvals.yes') }}</Button
                    >
                    <Button
                        variant="outline"
                        :disabled="form.processing"
                        data-test="refuse"
                        @click="decide(a.id, false)"
                        >{{ $t('automation_pro:approvals.no') }}</Button
                    >
                </div>
            </li>
        </ul>

        <section v-if="done.length > 0" class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('automation_pro:approvals.done') }}
            </h2>
            <ul class="divide-y rounded-lg border">
                <li v-for="a in done" :key="a.id" class="space-y-1 p-4 text-sm">
                    <p class="flex flex-wrap items-center gap-2">
                        <Badge variant="secondary">{{
                            $t(`automation_pro:status.${a.status}`)
                        }}</Badge>
                        <bdi>{{ a.subject }}</bdi>
                    </p>
                    <p
                        v-for="v in a.votes.filter((x) => x.comment)"
                        :key="v.name"
                        class="text-muted-foreground"
                    >
                        <bdi>{{ v.name }}</bdi>: <bdi>{{ v.comment }}</bdi>
                    </p>
                </li>
            </ul>
        </section>
    </div>
</template>
