<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import QuestionController from '@/actions/Modules/ServiceDesk/Http/QuestionController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import type { PortalQuestion } from '../types';

/** A question the company put to this contact (S-2000). */
const props = defineProps<{ question: PortalQuestion }>();
const form = useForm({ approved: true, comment: '' });

function answer(approved: boolean): void {
    form.approved = approved;
    form.transform((data) => ({ ...data, seen: props.question.seen })).post(
        QuestionController.store.url(props.question.id),
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="space-y-3 text-sm" data-test="portal-question">
        <div
            :lang="question.locale"
            :dir="question.dir as 'ltr'"
            class="space-y-2"
        >
            <p class="font-medium">
                <bdi>{{ question.seller }}</bdi>
            </p>
            <p dir="auto" class="text-base break-words whitespace-pre-wrap">
                {{ question.text }}
            </p>
            <p class="text-muted-foreground">{{ question.until }}</p>
            <p class="text-muted-foreground">{{ question.note }}</p>
        </div>
        <div class="grid gap-1.5">
            <Label :for="`question-${question.id}`">{{
                $t('servicedesk:portal.questions.comment')
            }}</Label>
            <textarea
                :id="`question-${question.id}`"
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
                data-test="say-yes"
                @click="answer(true)"
                >{{ $t('servicedesk:portal.questions.yes') }}</Button
            >
            <Button
                variant="outline"
                :disabled="form.processing"
                data-test="say-no"
                @click="answer(false)"
                >{{ $t('servicedesk:portal.questions.no') }}</Button
            >
        </div>
    </div>
</template>
