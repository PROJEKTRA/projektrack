<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/**
 * A service report as the customer sees it behind the link (PRD-REP-10). A
 * guest has no texts of modules: every word comes with the report.
 */
const props = defineProps<{
    locale: string;
    dir: 'ltr' | 'rtl';
    title: string;
    seller: string;
    buyer: string;
    facts: { label: string; value: string }[];
    columns: { label: string; number: boolean }[];
    rows: string[][];
    totals: { label: string; value: string }[];
    open: boolean;
    state: string;
    comments: { name: string; at: string; comment: string }[];
    words: Record<string, string>;
    here: string;
}>();

defineOptions({
    layout: (page: { seller: string; title: string }) => ({
        title: page.title,
        description: page.seller,
        wide: true,
    }),
});

const form = useForm({ name: '', comment: '' });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function answer(action: 'approve' | 'comment'): void {
    form.post(`${props.here}/${action}`, {
        onSuccess: () => form.reset('comment'),
    });
}
</script>

<template>
    <Head :title="title" />

    <article :lang="locale" :dir="dir" class="space-y-6 text-sm">
        <header class="space-y-1">
            <p class="font-medium">
                <bdi>{{ buyer }}</bdi>
            </p>
            <p v-for="f in facts" :key="f.label" class="text-muted-foreground">
                {{ f.label }}: <bdi>{{ f.value }}</bdi>
            </p>
        </header>
        <p
            v-if="state"
            class="rounded-lg border p-4 font-medium"
            data-test="signoff-state"
            role="status"
        >
            {{ state }}
        </p>

        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in columns"
                            :key="c.label"
                            scope="col"
                            class="px-3 py-2 font-medium"
                            :class="c.number ? 'text-end' : 'text-start'"
                        >
                            {{ c.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in rows" :key="i" class="border-t">
                        <td
                            v-for="(cell, j) in row"
                            :key="j"
                            class="px-3 py-2"
                            :class="
                                columns[j]?.number
                                    ? 'text-end whitespace-nowrap tabular-nums'
                                    : ''
                            "
                        >
                            <bdi>{{ cell }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <dl class="grid grid-cols-[auto_auto] justify-end gap-x-6 gap-y-1">
            <template v-for="row in totals" :key="row.label + row.value">
                <dt class="font-medium">{{ row.label }}</dt>
                <dd class="text-end font-medium tabular-nums">
                    <bdi>{{ row.value }}</bdi>
                </dd>
            </template>
        </dl>

        <Button as-child variant="secondary"
            ><a :href="`${here}/pdf`">{{ words.download }}</a></Button
        >

        <section v-if="comments.length" class="space-y-2">
            <h2 class="font-medium">{{ words.comments }}</h2>
            <div
                v-for="(c, i) in comments"
                :key="i"
                class="rounded-lg border p-3"
            >
                <p class="text-muted-foreground">
                    <bdi>{{ c.name }}</bdi>, <bdi>{{ c.at }}</bdi>
                </p>
                <p class="whitespace-pre-line">
                    <bdi>{{ c.comment }}</bdi>
                </p>
            </div>
        </section>

        <form
            v-if="open"
            class="pt-form grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="answer('approve')"
        >
            <TextField
                v-model="form.name"
                name="name"
                :maxlength="191"
                :label="words.your_name"
                :errors="errors"
                autocomplete="name"
                required
            />
            <TextField
                v-model="form.comment"
                name="comment"
                :maxlength="2000"
                :label="words.comment"
                :errors="errors"
            />
            <p class="text-muted-foreground sm:col-span-2">
                {{ words.binding }} {{ words.logged }}
            </p>
            <InputError class="sm:col-span-2" :message="errors.request" />
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="approve-report"
                    >{{ words.approve }}</Button
                >
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="form.processing"
                    data-test="comment-report"
                    @click="answer('comment')"
                    >{{ words.send_comment }}</Button
                >
            </div>
        </form>
    </article>
</template>
