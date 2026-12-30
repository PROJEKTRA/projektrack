<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { requestJson } from '@/lib/requestJson';
import type { Errors, Idea, Named } from '../types';
import AskedBy from './AskedBy.vue';
import StateBadge from './StateBadge.vue';
import VoteButton from './VoteButton.vue';

/** Writes an idea. While somebody types the title, ideas that sound alike are shown: a vote may be enough. */
const props = defineProps<{
    productId: string;
    idea?: Idea;
    customers: Named[];
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    title: '',
    description: '',
    company_id: '',
    contact_id: '',
});
const errors = computed(() => form.errors as Errors);
const alike = ref<Idea[]>([]);
let wait: ReturnType<typeof setTimeout> | undefined;

watch(open, (now) => {
    if (now) {
        form.clearErrors();
        form.title = props.idea?.title ?? '';
        form.description = props.idea?.description ?? '';
        form.company_id = '';
        form.contact_id = '';
        alike.value = [];
    }
});

watch(
    () => form.title,
    (title) => {
        clearTimeout(wait);

        if (!props.idea && open.value) {
            wait = setTimeout(() => void look(title), 300);
        }
    },
);

async function look(title: string): Promise<void> {
    if (title.trim().length < 3) {
        alike.value = [];

        return;
    }

    const answer = await requestJson<{ ideas: Idea[] }>(
        'GET',
        IdeaController.similar.url(props.productId, { query: { title } }),
    );

    if (answer.ok && form.title === title) {
        alike.value = answer.data.ideas;
    }
}

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.idea) {
        form.put(
            IdeaController.update.url([props.productId, props.idea.id]),
            done,
        );
    } else {
        form.post(IdeaController.store.url(props.productId), done);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="idea ? $t('product:idea.edit') : $t('product:idea.create')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.product" />
        <TextField
            v-model="form.title"
            class="sm:col-span-2"
            name="title"
            :label="$t('product:field.title')"
            :errors="errors"
            :maxlength="200"
            required
        />
        <div
            class="sm:col-span-2"
            aria-live="polite"
            :class="!alike.length && 'hidden'"
        >
            <p class="mb-2 text-sm font-medium">
                {{ $t('product:idea.alike') }}
            </p>
            <ul class="space-y-2" data-test="alike">
                <li
                    v-for="i in alike"
                    :key="i.id"
                    class="flex items-center gap-3 rounded-lg border p-2 text-sm"
                >
                    <VoteButton
                        :product-id="productId"
                        :idea="i"
                        @voted="look(form.title)"
                    />
                    <Link
                        :href="IdeaController.idea.url([productId, i.id])"
                        class="min-w-0 flex-1 underline-offset-4 hover:underline"
                        ><bdi>{{ i.title }}</bdi></Link
                    >
                    <StateBadge kind="idea" :state="i.state" />
                </li>
            </ul>
        </div>
        <TextareaField
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('product:field.description')"
            :errors="errors"
            :rows="4"
            :maxlength="20000"
        />
        <AskedBy
            v-if="!idea && customers.length"
            v-model:company="form.company_id"
            v-model:contact="form.contact_id"
            :product-id="productId"
            :customers="customers"
            :errors="errors"
        />
    </FormDialog>
</template>
