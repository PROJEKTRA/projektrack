<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import ApprovalController from '@/actions/Modules/AutomationPro/Http/ApprovalController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import type { Approval } from '../types';

/** What is asked, and the answer of the person whose turn it is. */
const props = defineProps<{ approval: Approval }>();
const form = useForm({ approved: true, comment: '' });

function decide(approved: boolean): void {
    form.approved = approved;
    form.transform((data) => ({ ...data, seen: props.approval.seen })).post(
        ApprovalController.decide.url(props.approval.id),
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="space-y-3">
        <div>
            <h2 class="font-medium">
                <Link
                    v-if="approval.link"
                    :href="approval.link"
                    class="underline-offset-4 hover:underline"
                    ><bdi>{{ approval.subject }}</bdi></Link
                >
                <bdi v-else>{{ approval.subject }}</bdi>
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    $t('automation_pro:approvals.until', {
                        name: approval.asked_by,
                        time: formatDateTime(approval.due_at),
                    })
                }}
            </p>
        </div>
        <p v-if="approval.for" class="text-sm" data-test="on-behalf">
            {{
                $t('automation_pro:approvals.for', {
                    name: approval.for,
                })
            }}
        </p>
        <p v-if="approval.attempt > 1" class="text-sm">
            {{ $t('automation_pro:approvals.anew') }}
        </p>
        <div v-if="approval.detail" class="rounded-md border p-3 text-sm">
            <p class="mb-1 text-muted-foreground">
                {{ $t('automation_pro:approvals.detail') }}
            </p>
            <p dir="auto" class="break-words whitespace-pre-wrap">
                {{ approval.detail }}
            </p>
        </div>
        <slot />
        <template v-if="approval.seen">
            <div class="grid gap-1.5">
                <Label :for="`comment-${approval.id}`">{{
                    $t('automation_pro:approvals.comment')
                }}</Label>
                <textarea
                    :id="`comment-${approval.id}`"
                    v-model="form.comment"
                    rows="2"
                    maxlength="2000"
                    dir="auto"
                    class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                />
                <InputError :message="Object.values(form.errors)[0]" />
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    :disabled="form.processing"
                    data-test="approve"
                    @click="decide(true)"
                    >{{ $t('automation_pro:approvals.yes') }}</Button
                >
                <Button
                    variant="outline"
                    :disabled="form.processing"
                    data-test="refuse"
                    @click="decide(false)"
                    >{{ $t('automation_pro:approvals.no') }}</Button
                >
            </div>
        </template>
    </div>
</template>
