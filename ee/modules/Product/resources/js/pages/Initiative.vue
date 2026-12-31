<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import GoalController from '@/actions/Modules/Product/Http/GoalController';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import ChangeList from '../components/ChangeList.vue';
import InitiativeDialog from '../components/InitiativeDialog.vue';
import ProductHead from '../components/ProductHead.vue';
import ProgressBar from '../components/ProgressBar.vue';
import StateBadge from '../components/StateBadge.vue';
import TaskPicker from '../components/TaskPicker.vue';
import TaskRows from '../components/TaskRows.vue';
import type {
    Change,
    Errors,
    Heading,
    Initiative,
    Named,
    Task,
} from '../types';

const props = defineProps<{
    product: Heading;
    initiative: Initiative;
    items: Task[];
    history: Change[];
    may: { manage: boolean; share: boolean };
    people?: Named[];
    goals?: Named[];
}>();

defineOptions({
    layout: (page: { product: Heading; initiative: Initiative }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:initiative.title'),
                href: InitiativeController.index(page.product.id),
            },
            {
                title: page.initiative.title,
                href: InitiativeController.initiative([
                    page.product.id,
                    page.initiative.id,
                ]),
            },
        ],
    }),
});

const at = computed((): [string, string] => [
    props.product.id,
    props.initiative.id,
]);
const editable = computed(
    () => props.may.manage && props.product.state === 'active',
);
const editing = ref(false);
const adding = ref(false);
const chosen = ref<string[]>([]);
const moving = useForm({
    add: [] as string[],
    remove: [] as string[],
    move: false,
});
const errors = computed(() => moving.errors as Errors);

function openPicker(): void {
    moving.clearErrors();
    moving.add = [];
    adding.value = true;
}

function put(add: string[], remove: string[], move = false): void {
    moving.add = add;
    moving.remove = remove;
    moving.move = move;
    moving.put(InitiativeController.items.url(at.value), {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
            chosen.value = [];
            moving.add = [];
        },
    });
}

function destroy(): void {
    if (window.confirm(t('product:initiative.delete_ask'))) {
        router.delete(InitiativeController.destroy.url(at.value));
    }
}
</script>

<template>
    <Head :title="initiative.title" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="initiatives" />

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-xl">
                        <bdi>{{ initiative.title }}</bdi>
                    </h2>
                    <StateBadge kind="initiative" :state="initiative.state" />
                </div>
                <p
                    v-if="initiative.responsible"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('product:field.responsible') }}:
                    <bdi>{{ initiative.responsible.name }}</bdi>
                </p>
            </div>
            <div v-if="editable" class="flex flex-wrap gap-2">
                <Button data-test="add-items" @click="openPicker">{{
                    $t('product:initiative.add')
                }}</Button>
                <Button
                    variant="secondary"
                    data-test="edit-initiative"
                    @click="editing = true"
                    >{{ $t('product:initiative.edit') }}</Button
                >
                <Button
                    variant="ghost"
                    data-test="delete-initiative"
                    @click="destroy"
                    >{{ $t('product:delete') }}</Button
                >
            </div>
        </div>

        <p
            v-if="initiative.description"
            class="max-w-3xl whitespace-pre-line"
            dir="auto"
        >
            {{ initiative.description }}
        </p>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-4">
                <ProgressBar class="max-w-xl" :progress="initiative.progress" />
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
                        data-test="remove-items"
                        @click="put([], chosen)"
                        >{{ $t('product:initiative.remove') }}</Button
                    >
                </div>
                <TaskRows
                    v-if="items.length"
                    v-model="chosen"
                    :tasks="items"
                    :tick="editable ? () => true : undefined"
                />
                <p
                    v-else
                    class="rounded-card border border-dashed p-6 text-sm text-muted-foreground"
                >
                    {{ $t('product:initiative.no_items') }}
                </p>
            </div>
            <aside
                class="space-y-4 self-start rounded-card border bg-card p-5 text-sm"
            >
                <dl class="space-y-3">
                    <div v-if="initiative.goal">
                        <dt class="text-muted-foreground">
                            {{ $t('product:field.goal_id') }}
                        </dt>
                        <dd>
                            <Link
                                :href="GoalController.index.url(product.id)"
                                class="underline underline-offset-4"
                                ><bdi>{{ initiative.goal.name }}</bdi></Link
                            >
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            {{ $t('product:initiative.planned_days') }}
                        </dt>
                        <dd>
                            <bdi>{{
                                initiative.starts_on
                                    ? formatDay(initiative.starts_on)
                                    : $t('product:initiative.no_day')
                            }}</bdi>
                            /
                            <bdi>{{
                                initiative.ends_on
                                    ? formatDay(initiative.ends_on)
                                    : $t('product:initiative.no_day')
                            }}</bdi>
                        </dd>
                    </div>
                    <div
                        v-if="
                            initiative.progress.first ||
                            initiative.progress.last
                        "
                    >
                        <dt class="text-muted-foreground">
                            {{ $t('product:initiative.task_days') }}
                        </dt>
                        <dd>
                            <bdi v-if="initiative.progress.first">{{
                                formatDay(initiative.progress.first)
                            }}</bdi>
                            /
                            <bdi
                                v-if="initiative.progress.last"
                                :class="
                                    initiative.over &&
                                    'font-medium text-destructive'
                                "
                                >{{ formatDay(initiative.progress.last) }}</bdi
                            >
                        </dd>
                        <dd
                            v-if="initiative.over"
                            class="mt-1 text-destructive"
                        >
                            {{ $t('product:initiative.over') }}
                        </dd>
                    </div>
                    <div v-if="initiative.projects.length">
                        <dt class="text-muted-foreground">
                            {{ $t('product:field.projects') }}
                        </dt>
                        <dd v-for="p in initiative.projects" :key="p.id">
                            <bdi>{{ p.name }}</bdi>
                        </dd>
                    </div>
                </dl>
            </aside>
        </div>

        <ChangeList :changes="history" kind="initiative" />
    </div>

    <template v-if="editable">
        <FormDialog
            v-model:open="adding"
            :title="$t('product:initiative.add')"
            :description="$t('product:initiative.add_hint')"
            :save="$t('product:initiative.add')"
            :processing="moving.processing"
            @submit="put(moving.add, [])"
        >
            <TaskPicker
                v-if="adding"
                v-model="moving.add"
                class="sm:col-span-2"
                :product-id="product.id"
                :without="items.map((x) => x.id)"
                :error="errors.items"
            />
            <div
                v-if="errors.move"
                class="space-y-2 rounded-lg border p-4 sm:col-span-2"
            >
                <InputError :message="errors.move" />
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="moving.processing"
                    data-test="move-items"
                    @click="put(moving.add, [], true)"
                    >{{ $t('product:initiative.move') }}</Button
                >
            </div>
        </FormDialog>
        <InitiativeDialog
            v-model:open="editing"
            :product-id="product.id"
            :initiative="initiative"
            :people="people ?? []"
            :goals="goals ?? []"
            :share="may.share"
        />
    </template>
</template>
