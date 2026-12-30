<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import FormDialog from '@/components/FormDialog.vue';
import GanttChart from '@/components/GanttChart.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { PlanItem, Zoom } from '@/lib/gantt';
import type { Errors, Heading, Initiative, RoadmapRelease } from '../types';

/** Initiatives as bars and releases as marks over months or quarters, and beside them what has no days yet (S-1934). */
const props = defineProps<{
    initiatives: Initiative[];
    releases: RoadmapRelease[];
    products: Heading[];
    several: boolean;
    zoom: Zoom;
    today: string;
    editable: (initiative: Initiative) => boolean;
}>();
const emit = defineEmits<{
    days: [initiative: Initiative, start: string | null, end: string | null];
}>();

const dated = (i: Initiative) => i.starts_on !== null || i.ends_on !== null;
const without = computed(() => props.initiatives.filter((i) => !dated(i)));
const bare = computed(() =>
    props.releases.filter((r) => !(r.released_on ?? r.planned_on)),
);
const rest = { summary: false, people: [], editable: false, start: null };

const items = computed<PlanItem[]>(() =>
    props.products.flatMap((p): PlanItem[] => {
        const releases = props.releases.filter(
            (r) => r.product.id === p.id && (r.released_on ?? r.planned_on),
        );
        const plans = props.initiatives
            .filter((i) => i.product.id === p.id && dated(i))
            .sort((a, b) =>
                (a.starts_on ?? a.ends_on ?? '').localeCompare(
                    b.starts_on ?? b.ends_on ?? '',
                ),
            );

        if (releases.length + plans.length === 0) {
            return [];
        }

        const parent = props.several ? `product-${p.id}` : null;

        return [
            ...(parent
                ? [
                      {
                          ...rest,
                          key: parent,
                          type: 'package',
                          id: p.id,
                          parent: null,
                          code: '',
                          name: p.name,
                          end: null,
                          from: null,
                          to: null,
                          done: false,
                          href: null,
                      },
                  ]
                : []),
            ...releases.map((r) => {
                const day = r.released_on ?? r.planned_on;

                return {
                    ...rest,
                    key: `release-${r.id}`,
                    type: 'milestone',
                    id: r.id,
                    parent,
                    code: '',
                    name: r.label,
                    end: day,
                    from: day,
                    to: day,
                    done: r.state === 'released',
                    href: ReleaseController.release.url([p.id, r.id]),
                };
            }),
            ...plans.map((i) => ({
                key: `initiative-${i.id}`,
                type: 'initiative',
                id: i.id,
                parent,
                code: '',
                name: i.title,
                start: i.starts_on,
                end: i.ends_on,
                from: i.starts_on ?? i.ends_on,
                to: i.ends_on ?? i.starts_on,
                summary: false,
                done: i.state === 'done',
                percent: i.progress.percent ?? undefined,
                people: [],
                href: InitiativeController.initiative.url([p.id, i.id]),
                editable: props.editable(i),
            })),
        ];
    }),
);

const editing = ref(false);
const chosen = ref<Initiative | null>(null);
const form = useForm({ starts_on: '', ends_on: '' });

function edit(i: Initiative): void {
    chosen.value = i;
    form.clearErrors();
    form.starts_on = i.starts_on ?? '';
    form.ends_on = i.ends_on ?? '';
    editing.value = true;
}

function save(): void {
    if (chosen.value) {
        form.put(
            InitiativeController.place.url([
                chosen.value.product.id,
                chosen.value.id,
            ]),
            { preserveScroll: true, onSuccess: () => (editing.value = false) },
        );
    }
}

function plan(item: PlanItem, start: string | null, end: string | null): void {
    const i = props.initiatives.find((x) => x.id === item.id);

    if (i) {
        emit('days', i, start, end);
    }
}

const movable = computed(() => props.initiatives.filter(props.editable));
const choice = ref('');

function change(): void {
    const i = movable.value.find((x) => x.id === choice.value);

    if (i) {
        edit(i);
    }
}
</script>

<template>
    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="min-w-0 space-y-2">
            <GanttChart
                v-if="items.length"
                :items="items"
                :zoom="zoom"
                :today="today"
                :label="$t('product:roadmap.title')"
                step="month"
                @plan="plan"
            />
            <p v-else class="rounded-lg border p-6 text-sm">
                {{ $t('product:roadmap.no_days') }}
            </p>
            <div
                v-if="movable.length && items.length"
                class="flex flex-wrap items-center gap-2 text-sm print:hidden"
            >
                <label for="roadmap-days">{{
                    $t('product:roadmap.change_days')
                }}</label>
                <select
                    id="roadmap-days"
                    v-model="choice"
                    class="h-9 max-w-full rounded-md border border-input bg-background px-2"
                >
                    <option value="">
                        {{ $t('product:roadmap.choose') }}
                    </option>
                    <option v-for="i in movable" :key="i.id" :value="i.id">
                        {{ i.title }}
                    </option>
                </select>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="!choice"
                    data-test="change-days"
                    @click="change"
                    >{{ $t('product:change') }}</Button
                >
            </div>
        </div>
        <section
            v-if="without.length + bare.length"
            class="self-start rounded-card border bg-card p-4 text-sm"
            :aria-label="$t('product:roadmap.without_days')"
            data-test="without-days"
        >
            <h2 class="mb-2 font-medium">
                {{ $t('product:roadmap.without_days') }}
            </h2>
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-1">
                <li v-for="i in without" :key="i.id" class="space-y-1">
                    <p>
                        <bdi>{{ i.title }}</bdi>
                    </p>
                    <Button
                        v-if="editable(i)"
                        size="sm"
                        variant="secondary"
                        :aria-label="
                            $t('product:roadmap.set_days_of', { name: i.title })
                        "
                        @click="edit(i)"
                        >{{ $t('product:roadmap.set_days') }}</Button
                    >
                </li>
                <li v-for="r in bare" :key="r.id">
                    <Link
                        :href="
                            ReleaseController.release.url([r.product.id, r.id])
                        "
                        class="underline-offset-4 hover:underline"
                        ><bdi>{{ r.label }}</bdi></Link
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        v-model:open="editing"
        :title="
            chosen
                ? $t('product:roadmap.days_of', { name: chosen.title })
                : t('product:roadmap.set_days')
        "
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.starts_on"
            name="starts_on"
            type="date"
            :label="$t('product:field.starts_on')"
            :errors="form.errors as Errors"
        />
        <TextField
            v-model="form.ends_on"
            name="ends_on"
            type="date"
            :label="$t('product:field.ends_on')"
            :errors="form.errors as Errors"
        />
    </FormDialog>
</template>
