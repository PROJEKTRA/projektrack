<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import NotesController from '@/actions/Modules/Product/Http/NotesController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import BurnChart from '../components/BurnChart.vue';
import ChangeList from '../components/ChangeList.vue';
import ProductHead from '../components/ProductHead.vue';
import ProgressBar from '../components/ProgressBar.vue';
import ReleaseDialog from '../components/ReleaseDialog.vue';
import ReleaseTime from '../components/ReleaseTime.vue';
import StateBadge from '../components/StateBadge.vue';
import TaskPicker from '../components/TaskPicker.vue';
import TaskRows from '../components/TaskRows.vue';
import type { Change, Errors, Heading, Named, Release, Task } from '../types';

const props = defineProps<{
    product: Heading;
    release: Release;
    tasks: Task[];
    history: Change[];
    others: Named[];
    today: string;
    /** Closed today: it can still be taken back. */
    undo: boolean;
    /** Its notes are published. */
    noted: boolean;
    may: { manage: boolean; tasks: boolean };
    /** How many tasks and epics there are; at most 500 are listed. */
    total: number;
}>();

defineOptions({
    layout: (page: { product: Heading; release: Release }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:release.title'),
                href: ReleaseController.index(page.product.id),
            },
            {
                title: page.release.label,
                href: ReleaseController.release([
                    page.product.id,
                    page.release.id,
                ]),
            },
        ],
    }),
});

const at = computed((): [string, string] => [
    props.product.id,
    props.release.id,
]);
const running = computed(
    () =>
        props.product.state === 'active' &&
        ['planned', 'in_progress'].includes(props.release.state),
);

const editing = ref(false);
const adding = ref(false);
const dropping = ref(false);
const chosen = ref<string[]>([]);
const moving = useForm({ add: [] as string[], remove: [] as string[] });
const drop = useForm({ to: '' });
const closing = ref(false);
const out = useForm({ released_on: props.today, to: '' });
const back = ref(false);
const undoing = useForm({ tasks: '1' });
const open = computed(() =>
    props.tasks.filter((x) => x.level !== 1 && x.category !== 'done'),
);
/** From the figures: they count also what is not listed. */
const stillOpen = computed(
    () => props.release.progress.count - props.release.progress.done_count,
);
const targets = computed(() => [
    { value: '', text: t('product:release.backlog') },
    ...props.others.map((o) => ({ value: o.id, text: o.name })),
]);

function askOut(): void {
    out.clearErrors();
    out.released_on = props.today;
    out.to = props.others[0]?.id ?? '';
    closing.value = true;
}

function put(add: string[], remove: string[]): void {
    moving.add = add;
    moving.remove = remove;
    moving.put(ReleaseController.tasks.url(at.value), {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
            chosen.value = [];
            moving.add = [];
        },
    });
}

function openPicker(): void {
    moving.clearErrors();
    moving.add = [];
    adding.value = true;
}

function takeUp(): void {
    router.delete(ReleaseController.takeUp.url(at.value), {
        preserveScroll: true,
    });
}

/** Whether a task has an estimate in the measure of the product. */
const estimated = (task: Task) =>
    ({ points: task.points, sizes: task.size, minutes: task.minutes })[
        props.product.measure
    ] !== null;
const onlyMissing = ref(false);
const shown = computed(() =>
    onlyMissing.value
        ? props.tasks.filter((x) => x.level !== 1 && !estimated(x))
        : props.tasks,
);

const own = (task: Task) => task.release_id === props.release.id;
const through = (task: Task) =>
    task.release_id === null ? t('product:release.through_epic') : null;
const now = (task: Task) =>
    props.others.find((o) => o.id === task.release_id)?.name ?? null;
</script>

<template>
    <Head :title="release.label" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="releases" />

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-xl">
                        <bdi>{{ release.label }}</bdi>
                    </h2>
                    <StateBadge kind="release" :state="release.state" />
                </div>
                <p class="text-sm text-muted-foreground">
                    <bdi v-if="release.released_on">{{
                        formatDay(release.released_on)
                    }}</bdi>
                    <template v-else-if="release.planned_on">{{
                        $t('product:release.planned_for', {
                            day: formatDay(release.planned_on),
                        })
                    }}</template>
                    <strong
                        v-if="release.days_late"
                        class="ms-2 font-normal"
                        data-test="days-late"
                        >{{
                            release.days_late > 0
                                ? $t('product:release.days_late', {
                                      n: release.days_late,
                                  })
                                : $t('product:release.days_early', {
                                      n: -release.days_late,
                                  })
                        }}</strong
                    >
                    <strong v-if="release.late" class="ms-2 text-destructive">{{
                        $t('product:release.late')
                    }}</strong>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="noted || (may.manage && release.state !== 'dropped')"
                    variant="secondary"
                    as-child
                >
                    <Link :href="NotesController.index(at)" data-test="notes">{{
                        $t('product:notes.title')
                    }}</Link>
                </Button>
                <Button
                    v-if="running && may.tasks"
                    data-test="add-tasks"
                    @click="openPicker"
                    >{{ $t('product:release.add_tasks') }}</Button
                >
                <template v-if="may.manage">
                    <template v-if="running">
                        <Button
                            variant="secondary"
                            data-test="release-out"
                            @click="askOut"
                            >{{ $t('product:release.out') }}</Button
                        >
                        <Button
                            variant="secondary"
                            data-test="edit-release"
                            @click="editing = true"
                            >{{ $t('product:release.edit') }}</Button
                        >
                        <Button
                            variant="ghost"
                            data-test="drop-release"
                            @click="dropping = true"
                            >{{ $t('product:release.drop') }}</Button
                        >
                    </template>
                    <Button
                        v-else-if="undo && product.state === 'active'"
                        variant="secondary"
                        data-test="release-back"
                        @click="back = true"
                        >{{ $t('product:release.take_back') }}</Button
                    >
                    <Button
                        v-else-if="
                            release.state === 'dropped' &&
                            product.state === 'active'
                        "
                        variant="secondary"
                        data-test="take-up-release"
                        @click="takeUp"
                        >{{ $t('product:release.take_up') }}</Button
                    >
                </template>
            </div>
        </div>

        <p
            v-if="release.description"
            class="max-w-3xl whitespace-pre-line"
            dir="auto"
        >
            {{ release.description }}
        </p>
        <div class="flex max-w-xl flex-wrap items-end gap-3">
            <ProgressBar class="min-w-60 flex-1" :progress="release.progress" />
            <Button
                v-if="release.progress.missing"
                size="sm"
                variant="secondary"
                :aria-pressed="onlyMissing"
                data-test="show-missing"
                @click="onlyMissing = !onlyMissing"
                >{{
                    onlyMissing
                        ? $t('product:release.show_all')
                        : $t('product:release.show_missing')
                }}</Button
            >
        </div>

        <ReleaseTime
            v-if="running"
            :key="`${release.planned_on} ${release.starts_on} ${release.progress.all} ${release.progress.done} ${release.progress.count}`"
            :product-id="product.id"
            :release-id="release.id"
            :editable="may.manage"
        />

        <section class="space-y-3" :aria-label="$t('product:tasks.title')">
            <div
                v-if="chosen.length"
                class="sticky top-2 z-10 flex items-center gap-3 rounded-lg border bg-card px-4 py-2 text-sm shadow-xs"
            >
                <span aria-live="polite">{{
                    $t('product:tasks.chosen', { n: chosen.length })
                }}</span>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="moving.processing"
                    data-test="remove-tasks"
                    @click="put([], chosen)"
                    >{{ $t('product:release.remove_tasks') }}</Button
                >
            </div>
            <InputError
                v-if="!adding"
                :message="(moving.errors as Errors).tasks"
            />
            <TaskRows
                v-if="tasks.length"
                v-model="chosen"
                :tasks="shown"
                :tick="running && may.tasks ? own : undefined"
                :note="through"
            />
            <p
                v-else
                class="rounded-card border border-dashed p-6 text-sm text-muted-foreground"
            >
                {{ $t('product:release.no_tasks') }}
            </p>
            <p
                v-if="total > tasks.length"
                class="text-sm text-muted-foreground"
            >
                {{
                    $t('product:release.first', {
                        n: tasks.length,
                        total,
                    })
                }}
            </p>
        </section>

        <BurnChart
            v-if="release.state !== 'dropped'"
            :key="`${release.state} ${tasks.length}`"
            :product-id="product.id"
            :release-id="release.id"
        />

        <ChangeList :changes="history" kind="release" />
    </div>

    <FormDialog
        v-model:open="adding"
        :title="$t('product:release.add_tasks')"
        :description="$t('product:release.add_hint')"
        :save="$t('product:release.add_tasks')"
        :processing="moving.processing"
        @submit="put(moving.add, [])"
    >
        <TaskPicker
            v-if="adding"
            v-model="moving.add"
            class="sm:col-span-2"
            :product-id="product.id"
            :without="tasks.filter(own).map((x) => x.id)"
            :note="now"
            :error="(moving.errors as Errors).tasks"
        />
    </FormDialog>
    <template v-if="may.manage">
        <ReleaseDialog
            v-model:open="editing"
            :product-id="product.id"
            :release="release"
        />
        <FormDialog
            v-model:open="closing"
            :title="$t('product:release.out_of', { name: release.label })"
            :description="$t('product:release.out_hint')"
            :save="$t('product:release.out')"
            :processing="out.processing"
            @submit="
                out.put(ReleaseController.out.url(at), {
                    preserveScroll: true,
                    onSuccess: () => (closing = false),
                })
            "
        >
            <InputError
                class="sm:col-span-2"
                :message="(out.errors as Errors).release"
            />
            <TextField
                v-model="out.released_on"
                name="released_on"
                type="date"
                :max="today"
                :label="$t('product:field.released_on')"
                :errors="out.errors as Errors"
                required
            />
            <SelectField
                v-model="out.to"
                name="to"
                :label="$t('product:release.open_go')"
                :errors="out.errors as Errors"
                :options="targets"
            />
            <div v-if="stillOpen" class="text-sm sm:col-span-2">
                <p class="font-medium">
                    {{ $t('product:release.still_open', { n: stillOpen }) }}
                </p>
                <ul class="mt-1 max-h-48 space-y-1 overflow-y-auto">
                    <li v-for="x in open" :key="x.id">
                        <span class="me-2 text-muted-foreground"
                            ><bdi>{{ x.key }}</bdi></span
                        ><bdi>{{ x.title }}</bdi>
                    </li>
                </ul>
            </div>
        </FormDialog>
        <FormDialog
            v-model:open="back"
            :title="$t('product:release.take_back')"
            :description="$t('product:release.take_back_hint')"
            :save="$t('product:release.take_back')"
            :processing="undoing.processing"
            @submit="
                undoing.delete(ReleaseController.takeBack.url(at), {
                    preserveScroll: true,
                    onSuccess: () => (back = false),
                })
            "
        >
            <InputError
                class="sm:col-span-2"
                :message="(undoing.errors as Errors).release"
            />
            <SelectField
                v-model="undoing.tasks"
                class="sm:col-span-2"
                name="tasks"
                :label="$t('product:release.moved_tasks')"
                :errors="undoing.errors as Errors"
                :options="[
                    { value: '1', text: $t('product:release.moved_back') },
                    { value: '0', text: $t('product:release.moved_stay') },
                ]"
            />
        </FormDialog>
        <FormDialog
            v-model:open="dropping"
            :title="$t('product:release.drop')"
            :description="$t('product:release.drop_hint')"
            :save="$t('product:release.drop')"
            :processing="drop.processing"
            @submit="
                drop.put(ReleaseController.drop.url(at), {
                    preserveScroll: true,
                    onSuccess: () => (dropping = false),
                })
            "
        >
            <SelectField
                v-model="drop.to"
                class="sm:col-span-2"
                name="to"
                :label="$t('product:release.open_go')"
                :errors="drop.errors as Errors"
                :options="targets"
            />
        </FormDialog>
    </template>
</template>
