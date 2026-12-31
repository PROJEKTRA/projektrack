<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import FieldHint from '@/components/FieldHint.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { t } from '@/i18n/strings';
import DashboardController from '@/actions/Modules/Controlling/Http/DashboardController';
import { dashboard as start } from '@/routes';
import { moved, newCard } from '../lib/cards';
import type { Card, Choice, Targets } from '../lib/cards';

const props = defineProps<{
    dashboard: {
        id: string;
        name: string;
        cards: Card[];
        first: boolean;
    } | null;
    choices: Choice[];
    targets: Targets;
    periods: string[];
    limit: number;
    mayChange: boolean;
    hasOwn: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:nav.dashboard'),
                href: start({ query: { start: 1 } }),
            },
            {
                title: t('controlling:cards.arrange'),
                href: DashboardController.create(),
            },
        ],
    }),
});

// A key of its own for each card: a new one has no id yet, and moving must not mix up the fields.
let last = 0;
type Placed = Card & { key: number };
const form = useForm<{ name: string; first: boolean; cards: Placed[] }>({
    name: props.dashboard?.name ?? '',
    first: props.dashboard?.first ?? true,
    cards: (props.dashboard?.cards ?? []).map((card) => ({
        ...card,
        key: ++last,
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const choice = (card: Card): Choice =>
    props.choices.find((c) => c.figure === card.figure) as Choice;
const options = (list: string[], text: string) =>
    list.map((value) => ({
        value,
        text: t(`controlling:cards.${text}.${value}`),
    }));

/** Everything the card can be narrowed to; "all" only where the figure can be added up. */
function targetOptions(card: Card): { value: string; text: string }[] {
    const c = choice(card);
    const all =
        !c.needs_project || (card.form === 'table' && card.by === 'project');

    return [
        ...(all ? [{ value: '', text: t('controlling:cards.of_all') }] : []),
        ...c.of.flatMap((kind) =>
            props.targets[kind as keyof Targets].map((one) => ({
                value: `${kind}:${one.id}`,
                text:
                    c.of.length > 1
                        ? t(`controlling:cards.of_${kind}`, { name: one.name })
                        : one.name,
            })),
        ),
    ];
}

/** Keeps the card one that fits its figure. */
function change(card: Card, values: Partial<Card>): void {
    Object.assign(card, values);
    card.by =
        card.form === 'table' ? (card.by ?? choice(card).by[0] ?? null) : null;

    if (!targetOptions(card).some((o) => o.value === (card.of ?? ''))) {
        card.of = targetOptions(card)[0]?.value || null;
    }
}

const adding = ref('');
const full = computed(() => form.cards.length >= props.limit);

function add(): void {
    const found = props.choices.find((c) => c.figure === adding.value);

    if (found && !full.value) {
        form.cards.push({ ...newCard(found, props.targets), key: ++last });
        adding.value = '';
        said.value = place(form.cards.length - 1);
    }
}

/** What a screen reader hears: "Margin, place 1 of 5". */
const said = ref('');
const place = (i: number): string =>
    t('controlling:cards.place', {
        name: choice(form.cards[i]).name,
        place: i + 1,
        all: form.cards.length,
    });
const list = ref<HTMLElement | null>(null);

async function move(i: number, by: -1 | 1): Promise<void> {
    const to = moved(form.cards, i, by);
    said.value = place(to);
    await nextTick();
    list.value
        ?.querySelectorAll<HTMLElement>('[data-card]')
        [to]?.focus({ preventScroll: false });
}

function remove(i: number): void {
    form.cards.splice(i, 1);
}

function save(): void {
    form.transform((data) => ({
        ...data,
        cards: data.cards.map((card) => ({ ...card, key: undefined })),
    })).submit(
        props.dashboard
            ? DashboardController.update(props.dashboard.id)
            : DashboardController.store(),
        { preserveScroll: true },
    );
}

const asking = ref<'reset' | 'remove' | null>(null);

function answer(): void {
    if (asking.value === 'reset') {
        router.post(DashboardController.reset.url());
    } else if (props.dashboard) {
        router.delete(DashboardController.destroy.url(props.dashboard.id));
    }

    asking.value = null;
}
</script>

<template>
    <Head :title="$t('controlling:cards.arrange')" />

    <div class="max-w-5xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:cards.arrange')"
            :description="$t('controlling:cards.arrange_help')"
        />
        <p v-if="!mayChange" role="status" data-test="no-license">
            {{ $t('controlling:cards.no_license') }}
        </p>
        <form v-else class="space-y-6" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <TextField
                    v-model="form.name"
                    name="name"
                    :label="$t('controlling:cards.name')"
                    :maxlength="80"
                    :errors="errors"
                    required
                />
                <label
                    class="flex items-center gap-2 text-sm sm:mt-6 pointer-coarse:min-h-10"
                    ><input
                        v-model="form.first"
                        type="checkbox"
                        class="size-4"
                        data-test="first"
                    />{{ $t('controlling:cards.first') }}</label
                >
            </div>

            <ol ref="list" class="space-y-3">
                <li
                    v-for="(card, i) in form.cards"
                    :key="card.key"
                    data-card
                    tabindex="0"
                    :aria-label="place(i)"
                    class="space-y-3 rounded-card border bg-card p-4 outline-hidden focus-visible:ring-[3px] focus-visible:ring-ring"
                    :data-test="`arranged-${card.figure}`"
                    @keydown.up.self.prevent="move(i, -1)"
                    @keydown.down.self.prevent="move(i, 1)"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="me-auto flex items-center gap-1 font-medium">
                            {{ i + 1 }}. {{ choice(card).name }}
                            <FieldHint
                                :id="`arranged-${card.key}`"
                                :label="choice(card).name"
                                :text="choice(card).formula"
                            />
                        </h2>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :disabled="i === 0"
                            :aria-label="
                                $t('controlling:cards.up', {
                                    name: choice(card).name,
                                })
                            "
                            data-test="up"
                            @click="move(i, -1)"
                            ><ArrowUp aria-hidden="true"
                        /></Button>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :disabled="i === form.cards.length - 1"
                            :aria-label="
                                $t('controlling:cards.down', {
                                    name: choice(card).name,
                                })
                            "
                            data-test="down"
                            @click="move(i, 1)"
                            ><ArrowDown aria-hidden="true"
                        /></Button>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            :aria-label="
                                $t('controlling:cards.take_out', {
                                    name: choice(card).name,
                                })
                            "
                            data-test="take-out"
                            @click="remove(i)"
                            ><Trash2 aria-hidden="true"
                        /></Button>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3 xl:grid-cols-5">
                        <SelectField
                            :model-value="card.form"
                            :name="`cards.${i}.form`"
                            :label="$t('controlling:cards.form_label')"
                            :options="options(choice(card).forms, 'form')"
                            :errors="errors"
                            @update:model-value="
                                change(card, { form: String($event) })
                            "
                        />
                        <SelectField
                            v-if="card.form === 'table'"
                            :model-value="card.by ?? ''"
                            :name="`cards.${i}.by`"
                            :label="$t('controlling:cards.by_label')"
                            :options="options(choice(card).by, 'by')"
                            :errors="errors"
                            @update:model-value="
                                change(card, { by: String($event) })
                            "
                        />
                        <SelectField
                            v-if="targetOptions(card).length > 1 || card.of"
                            :model-value="card.of ?? ''"
                            :name="`cards.${i}.of`"
                            :label="$t('controlling:cards.of_label')"
                            :options="targetOptions(card)"
                            :errors="errors"
                            @update:model-value="
                                change(card, { of: String($event) || null })
                            "
                        />
                        <SelectField
                            v-if="choice(card).period"
                            v-model="card.period"
                            :name="`cards.${i}.period`"
                            :label="$t('controlling:cards.period_label')"
                            :options="options(periods, 'period')"
                            :errors="errors"
                        />
                        <SelectField
                            v-model="card.size"
                            :name="`cards.${i}.size`"
                            :label="$t('controlling:cards.size_label')"
                            :options="
                                options(['small', 'medium', 'large'], 'size')
                            "
                            :errors="errors"
                        />
                    </div>
                    <InputError :message="errors[`cards.${i}`]" />
                </li>
            </ol>
            <p class="sr-only" role="status" aria-live="polite">{{ said }}</p>

            <div class="flex flex-wrap items-end gap-2">
                <SelectField
                    v-model="adding"
                    class="min-w-60"
                    name="cards"
                    :label="$t('controlling:cards.add')"
                    :hint="$t('controlling:cards.add_help')"
                    :options="[
                        { value: '', text: $t('controlling:cards.choose') },
                        ...choices.map((c) => ({
                            value: c.figure,
                            text: c.name,
                        })),
                    ]"
                    :errors="errors"
                />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="!adding || full"
                    data-test="add"
                    @click="add"
                    ><Plus aria-hidden="true" />{{
                        $t('controlling:cards.add')
                    }}</Button
                >
                <p v-if="full" class="text-sm" role="status" data-test="full">
                    {{ $t('controlling:cards.too_many_cards', { limit }) }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="mayChange"
                    type="submit"
                    :disabled="form.processing"
                    data-test="save"
                    >{{ $t('core:common.save') }}</Button
                >
                <Button as-child variant="ghost"
                    ><Link
                        :href="
                            dashboard
                                ? DashboardController.show(dashboard.id)
                                : start()
                        "
                        >{{ $t('core:common.cancel') }}</Link
                    ></Button
                >
                <Button
                    v-if="dashboard"
                    type="button"
                    variant="ghost"
                    class="ms-auto"
                    data-test="remove"
                    @click="asking = 'remove'"
                    >{{ $t('controlling:cards.remove') }}</Button
                >
                <Button
                    v-if="hasOwn"
                    type="button"
                    variant="ghost"
                    data-test="reset"
                    @click="asking = 'reset'"
                    >{{ $t('controlling:cards.reset') }}</Button
                >
            </div>
        </form>

        <Dialog
            :open="asking !== null"
            @update:open="(is) => !is && (asking = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        $t(`controlling:cards.${asking ?? 'reset'}`)
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t(`controlling:cards.${asking ?? 'reset'}_ask`)
                    }}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" @click="asking = null">{{
                        $t('core:common.cancel')
                    }}</Button>
                    <Button
                        variant="destructive"
                        data-test="yes"
                        @click="answer"
                        >{{
                            $t(`controlling:cards.${asking ?? 'reset'}`)
                        }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
