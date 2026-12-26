<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/**
 * A quote as the customer sees it behind the link (PRD-QUO-05). A guest has no
 * texts of modules: every word comes with the quote, in its language.
 */
type Line = {
    position: number;
    choice: string;
    chosen: boolean;
    /** Position of the item an alternative takes the place of. */
    replaces: number | null;
    instead: string;
    description: string;
    quantity: string;
    price: string;
    amount: string;
};

const props = defineProps<{
    locale: string;
    dir: 'ltr' | 'rtl';
    heading: string;
    title: string;
    seller: string;
    buyer: string;
    facts: { label: string; value: string }[];
    intro: string;
    closing: string;
    lines: Line[];
    /** Of what would be ordered now, with the ticked items. */
    totals: { label: string; value: string }[];
    selected: number[];
    notes: string[];
    open: boolean;
    state: string;
    words: Record<string, string>;
    here: string;
    /** What came with the quote (S-1835). */
    files: { title: string; rows: { n: number; name: string; size: string }[] };
}>();

defineOptions({
    layout: (page: { seller: string; heading: string }) => ({
        title: page.heading,
        description: page.seller,
        wide: true,
    }),
});

const groups = computed(() =>
    ['included', 'optional', 'alternative']
        .map((choice) => ({
            choice,
            lines: props.lines.filter((l) => l.choice === choice),
        }))
        .filter((g) => g.lines.length > 0),
);
const form = useForm({ name: '', note: '', positions: [...props.selected] });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const positionError = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('positions'),
        )?.[1],
);

/** One alternative per item; the server adds up the new total. */
function take(line: Line, on: boolean): void {
    const at = (p: number) =>
        props.lines.find((l) => l.position === p)?.replaces;
    form.positions = form.positions.filter(
        (p) =>
            p !== line.position &&
            !(on && line.replaces && at(p) === line.replaces),
    );

    if (on) {
        form.positions.push(line.position);
    }

    router.get(
        props.here,
        { positions: form.positions },
        {
            only: ['totals'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        },
    );
}
</script>

<template>
    <Head :title="heading" />

    <article :lang="locale" :dir="dir" class="space-y-6 text-sm">
        <header class="space-y-1">
            <h2 class="text-lg font-medium">
                <bdi>{{ title }}</bdi>
            </h2>
            <p>
                <bdi>{{ buyer }}</bdi>
            </p>
            <p v-for="f in facts" :key="f.label" class="text-muted-foreground">
                {{ f.label }}: <bdi>{{ f.value }}</bdi>
            </p>
        </header>
        <p
            v-if="state"
            class="rounded-lg border p-4 font-medium"
            data-test="quote-state"
            role="status"
        >
            {{ state }}
        </p>
        <p v-if="intro" class="whitespace-pre-line">
            <bdi>{{ intro }}</bdi>
        </p>

        <section v-for="g in groups" :key="g.choice" class="space-y-2">
            <template v-if="g.choice !== 'included'">
                <h3 class="font-medium">{{ words[g.choice] }}</h3>
                <p class="text-muted-foreground">{{ words.not_in_total }}</p>
            </template>
            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'position',
                                    'description',
                                    'quantity',
                                    'unit_price',
                                    'amount',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ words[c] }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="l in g.lines"
                            :key="l.position"
                            class="border-t"
                        >
                            <td class="px-3 py-2">{{ l.position }}</td>
                            <td class="px-3 py-2">
                                <bdi>{{ l.description }}</bdi>
                                <span
                                    v-if="l.instead"
                                    class="block text-muted-foreground"
                                    >{{ l.instead }}</span
                                >
                                <label
                                    v-if="open && g.choice !== 'included'"
                                    class="mt-1 flex items-center gap-2"
                                    ><input
                                        type="checkbox"
                                        :data-test="`take-${l.position}`"
                                        :checked="
                                            form.positions.includes(l.position)
                                        "
                                        @change="
                                            take(
                                                l,
                                                (
                                                    $event.target as HTMLInputElement
                                                ).checked,
                                            )
                                        "
                                    />{{
                                        l.replaces
                                            ? words.take_instead
                                            : words.take
                                    }}</label
                                >
                                <span
                                    v-else-if="l.chosen"
                                    class="block font-medium"
                                    >{{ words.taken }}</span
                                >
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ l.quantity }}</bdi>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <bdi>{{ l.price }}</bdi>
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ l.amount }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <dl
            class="grid grid-cols-[auto_auto] justify-end gap-x-6 gap-y-1"
            aria-live="polite"
            data-test="quote-totals"
        >
            <template v-for="(row, i) in totals" :key="i">
                <dt :class="i === totals.length - 1 ? 'font-medium' : ''">
                    {{ row.label }}
                </dt>
                <dd
                    class="text-end tabular-nums"
                    :class="i === totals.length - 1 ? 'font-medium' : ''"
                >
                    <bdi>{{ row.value }}</bdi>
                </dd>
            </template>
        </dl>
        <p v-for="note in notes" :key="note">{{ note }}</p>
        <p v-if="closing" class="whitespace-pre-line">
            <bdi>{{ closing }}</bdi>
        </p>

        <section
            v-if="files.rows.length > 0"
            class="space-y-1"
            data-test="quote-files"
        >
            <h3 class="font-medium">{{ files.title }}</h3>
            <ul class="space-y-1">
                <li v-for="f in files.rows" :key="f.n">
                    <a
                        :href="`${here}/file?n=${f.n}`"
                        class="text-link underline underline-offset-4"
                        ><bdi>{{ f.name }}</bdi></a
                    >
                    <bdi class="ms-2 text-muted-foreground">{{ f.size }}</bdi>
                </li>
            </ul>
        </section>

        <Button as-child variant="secondary"
            ><a :href="`${here}/pdf`">{{ words.download }}</a></Button
        >

        <form
            v-if="open"
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
            @submit.prevent="form.post(`${here}/accept`)"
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
                v-model="form.note"
                name="note"
                :maxlength="500"
                :label="words.your_note"
                :errors="errors"
            />
            <p class="text-muted-foreground sm:col-span-2">
                {{ words.binding }}
            </p>
            <InputError class="sm:col-span-2" :message="errors.quote" />
            <InputError class="sm:col-span-2" :message="positionError" />
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="accept-quote"
                    >{{ words.accept }}</Button
                >
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="form.processing"
                    data-test="decline-quote"
                    @click="form.post(`${here}/decline`)"
                    >{{ words.decline }}</Button
                >
            </div>
        </form>
    </article>
</template>
