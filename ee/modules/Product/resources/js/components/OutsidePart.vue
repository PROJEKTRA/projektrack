<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import IdeaOutsideController from '@/actions/Modules/Product/Http/IdeaOutsideController';
import FormDialog from '@/components/FormDialog.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import type { Errors, Idea } from '../types';
import StateBadge from './StateBadge.vue';

/** Shows an idea to all customers by a title written for them, after a look at what they read (S-2071). */
const props = defineProps<{ productId: string; idea: Idea; active: boolean }>();
const open = ref(false);
const form = useForm({ outside: true, title: '' });
const at = (): [string, string] => [props.productId, props.idea.id];

function edit(): void {
    form.clearErrors();
    // Not proposed from the title: that can name a customer.
    form.title = props.idea.outside_title ?? '';
    open.value = true;
}

function save(): void {
    form.put(IdeaOutsideController.mark.url(at()), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <div class="space-y-2 pb-2" data-test="outside-part">
        <p v-if="idea.outside">
            <span class="font-medium">{{
                $t('product:customers.outside')
            }}</span>: <bdi>{{ idea.outside_title }}</bdi>
        </p>
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="active"
                size="sm"
                variant="secondary"
                data-test="mark-outside"
                @click="edit"
                >{{
                    idea.outside
                        ? $t('product:customers.change')
                        : $t('product:customers.mark')
                }}</Button
            >
            <Button
                v-if="idea.outside"
                size="sm"
                variant="ghost"
                data-test="unmark-outside"
                @click="
                    router.put(
                        IdeaOutsideController.mark.url(at()),
                        { outside: false },
                        { preserveScroll: true },
                    )
                "
                >{{ $t('product:customers.unmark') }}</Button
            >
        </div>
        <FormDialog
            v-model:open="open"
            :title="$t('product:customers.mark')"
            :description="$t('product:customers.mark_hint')"
            :save="$t('core:common.save')"
            :processing="form.processing"
            @submit="save"
        >
            <TextField
                v-model="form.title"
                class="sm:col-span-2"
                name="title"
                required
                :maxlength="200"
                :label="$t('product:field.outside_title')"
                :errors="form.errors as Errors"
            />
            <section
                class="space-y-2 rounded-lg border p-3 text-sm sm:col-span-2"
                aria-live="polite"
            >
                <p class="text-muted-foreground">
                    {{ $t('product:customers.check') }}
                </p>
                <p class="flex flex-wrap items-center gap-2">
                    <bdi class="font-medium">{{ form.title }}</bdi>
                    <StateBadge kind="portal" :state="idea.state" />
                </p>
                <p v-if="idea.answer" class="whitespace-pre-line" dir="auto">
                    {{ idea.answer }}
                </p>
            </section>
        </FormDialog>
    </div>
</template>
