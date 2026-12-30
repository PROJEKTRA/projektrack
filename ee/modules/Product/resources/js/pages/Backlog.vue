<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { GripVertical, ListOrdered } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import BacklogController from '@/actions/Modules/Product/Http/BacklogController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import MoveMenu from '@/components/MoveMenu.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import ProductHead from '../components/ProductHead.vue';
import type { Errors, Heading, Named, Task } from '../types';

type Line = Task & { place: number; refinement: string };

const props = defineProps<{
    product: Heading;
    rows: Line[];
    page: number;
    pages: number;
    /** With the filters, and without them. */
    total: number;
    all: number;
    /** Tasks in projects the person cannot open, where the company tells how many. */
    hidden: number;
    filters: Record<string, string>;
    projects: Named[];
    /** Projects whose order the person may change. */
    orders: Named[];
    /** What "ready" asks for. */
    needs: string[];
    may: { manage: boolean; create: boolean };
}>();

defineOptions({
    layout: (page: { product: Heading }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:backlog.title'),
                href: BacklogController.index(page.product.id),
            },
        ],
    }),
});

const STATES = ['new', 'discussion', 'ready'];
const editable = computed(
    () => props.may.manage && props.product.state === 'active',
);
const filtered = computed(() => Object.keys(props.filters).length > 0);

function show(change: Record<string, string | number>): void {
    router.get(
        BacklogController.index.url(props.product.id),
        Object.fromEntries(
            Object.entries({ ...props.filters, ...change }).filter(
                ([, v]) => v !== '' && v !== 1,
            ),
        ),
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const stay = {
    preserveScroll: true,
    preserveState: true,
    onError: (errors: Record<string, string>) => {
        toast.error(Object.values(errors)[0] ?? '');
    },
};

function move(line: Line, place: number): void {
    if (place !== line.place) {
        router.put(
            BacklogController.move.url([props.product.id, line.id]),
            { place },
            stay,
        );
    }
}

function refine(line: Line, refinement: string): void {
    router.put(
        BacklogController.refine.url([props.product.id, line.id]),
        { refinement },
        stay,
    );
}

/** The other ways to a new place, without dragging. */
function moves(line: Line) {
    const at = props.rows.indexOf(line);

    return [
        ...(line.place > 1
            ? [{ value: 'first', text: t('product:backlog.first') }]
            : []),
        ...(at > 0
            ? [{ value: 'up', text: t('product:roadmap.earlier') }]
            : []),
        ...(at < props.rows.length - 1
            ? [{ value: 'down', text: t('product:roadmap.later') }]
            : []),
        { value: 'to', text: t('product:backlog.to_place') },
        ...(line.place < props.all
            ? [{ value: 'last', text: t('product:backlog.last') }]
            : []),
    ];
}

const asking = ref(false);
const chosen = ref<Line | null>(null);
const form = useForm({ place: '' });

function choose(line: Line, to: string): void {
    const at = props.rows.indexOf(line);

    if (to === 'to') {
        chosen.value = line;
        form.clearErrors();
        form.place = String(line.place);
        asking.value = true;
    } else {
        // Among filtered tasks "one up" is before the one that is seen above.
        move(
            line,
            {
                first: 1,
                last: props.all,
                up: props.rows[at - 1]?.place,
                down: props.rows[at + 1]?.place,
            }[to] ?? line.place,
        );
    }
}

function send(): void {
    if (chosen.value) {
        form.put(
            BacklogController.move.url([props.product.id, chosen.value.id]),
            { preserveScroll: true, onSuccess: () => (asking.value = false) },
        );
    }
}

const dragged = ref<Line | null>(null);
const over = ref<string | null>(null);

function drop(on: Line): void {
    const line = dragged.value;
    dragged.value = null;
    over.value = null;

    if (line) {
        move(line, on.place);
    }
}

function estimate(line: Line): string {
    switch (props.product.measure) {
        case 'sizes':
            return line.size ?? '';
        case 'minutes':
            return line.minutes === null ? '' : formatHours(line.minutes);
        case 'points':
            return line.points === null
                ? ''
                : t('product:backlog.points', { n: line.points });
        default:
            return '';
    }
}
</script>

<template>
    <Head :title="`${$t('product:backlog.title')}: ${product.name}`" />

    <div class="space-y-5 px-4 py-6">
        <ProductHead :product="product" current="backlog" />

        <EmptyState
            v-if="all === 0 && !hidden"
            :title="$t('product:backlog.empty')"
            :description="$t('product:backlog.empty_hint')"
            :icon="ListOrdered"
        >
            <Button v-if="may.create" as-child>
                <Link :href="IssueController.index()">{{
                    $t('product:backlog.create')
                }}</Link>
            </Button>
        </EmptyState>
        <template v-else>
            <div class="flex flex-wrap items-end gap-3">
                <SelectField
                    class="w-44"
                    name="project"
                    :model-value="filters.project ?? ''"
                    :label="$t('product:backlog.project')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('product:roadmap.all') },
                        ...projects.map((p) => ({ value: p.id, text: p.name })),
                    ]"
                    @update:model-value="show({ project: String($event) })"
                />
                <SelectField
                    class="w-44"
                    name="refinement"
                    :model-value="filters.refinement ?? ''"
                    :label="$t('product:field.refinement')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('product:roadmap.all') },
                        ...STATES.map((s) => ({
                            value: s,
                            text: $t(`product:refinement.${s}`),
                        })),
                    ]"
                    @update:model-value="show({ refinement: String($event) })"
                />
                <p class="pb-2 text-sm text-muted-foreground" role="status">
                    {{ $t('product:backlog.count', { n: total }) }}
                    <span v-if="hidden" data-test="hidden">{{
                        $t('product:backlog.hidden', { n: hidden })
                    }}</span>
                </p>
            </div>
            <p v-if="needs.length" class="text-sm text-muted-foreground">
                {{
                    $t('product:backlog.needs', {
                        list: needs
                            .map((n) => $t(`product:ready.${n}`))
                            .join(', '),
                    })
                }}
            </p>

            <p v-if="rows.length === 0" class="rounded-lg border p-6 text-sm">
                {{ $t('product:roadmap.no_match') }}
            </p>
            <ol
                v-else
                class="divide-y rounded-card border bg-card text-sm"
                data-test="backlog"
            >
                <li
                    v-for="line in rows"
                    :key="line.id"
                    class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-1 px-3 py-2 md:grid-cols-[auto_minmax(0,1fr)_8rem_4.5rem_9rem_8rem]"
                    :class="[
                        over === line.id && 'ring-2 ring-ring ring-inset',
                        dragged?.id === line.id && 'opacity-60',
                    ]"
                    :draggable="editable"
                    :data-test="`line-${line.key}`"
                    @dragstart="dragged = line"
                    @dragend="dragged = null"
                    @dragover.prevent="over = dragged ? line.id : null"
                    @dragleave="over = null"
                    @drop.prevent="drop(line)"
                >
                    <span
                        class="flex w-14 items-center gap-1 text-muted-foreground tabular-nums"
                    >
                        <GripVertical
                            v-if="editable"
                            class="size-4 shrink-0 cursor-grab"
                            aria-hidden="true"
                        />{{ formatPlain(line.place) }}
                    </span>
                    <Link
                        :href="IssueController.show.url(line.id)"
                        class="min-w-0 underline-offset-4 hover:underline"
                        draggable="false"
                        ><span
                            class="me-2 whitespace-nowrap text-muted-foreground"
                            ><bdi>{{ line.key }}</bdi></span
                        ><bdi>{{ line.title }}</bdi></Link
                    >
                    <bdi
                        class="col-start-2 truncate text-muted-foreground md:col-start-auto"
                        >{{ line.project }}</bdi
                    >
                    <bdi
                        class="col-start-2 text-muted-foreground tabular-nums md:col-start-auto"
                        >{{ estimate(line) }}</bdi
                    >
                    <div class="col-start-2 md:col-start-auto">
                        <MoveMenu
                            v-if="editable"
                            :text="$t(`product:refinement.${line.refinement}`)"
                            :label="
                                $t('product:backlog.refine_of', {
                                    key: line.key,
                                })
                            "
                            :options="
                                STATES.filter((s) => s !== line.refinement).map(
                                    (s) => ({
                                        value: s,
                                        text: $t(`product:refinement.${s}`),
                                    }),
                                )
                            "
                            @choose="refine(line, $event)"
                        />
                        <span v-else>{{
                            $t(`product:refinement.${line.refinement}`)
                        }}</span>
                    </div>
                    <div v-if="editable" class="col-start-2 md:col-start-auto">
                        <MoveMenu
                            :text="$t('product:roadmap.move')"
                            :label="line.key"
                            :options="moves(line)"
                            @choose="choose(line, $event)"
                        />
                    </div>
                </li>
            </ol>

            <nav
                v-if="pages > 1"
                class="flex items-center gap-3 text-sm"
                :aria-label="$t('product:backlog.pages', { page, pages })"
            >
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="page <= 1"
                    @click="show({ page: page - 1 })"
                    >{{ $t('product:backlog.before') }}</Button
                >
                <span>{{ $t('product:backlog.pages', { page, pages }) }}</span>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="page >= pages"
                    @click="show({ page: page + 1 })"
                    >{{ $t('product:backlog.after') }}</Button
                >
            </nav>

            <section
                v-if="orders.length && !filtered"
                class="space-y-2 rounded-card border bg-card p-5 text-sm"
            >
                <h2 class="font-medium">{{ $t('product:order.title') }}</h2>
                <p class="text-muted-foreground">
                    {{ $t('product:order.hint') }}
                </p>
                <ul class="flex flex-wrap gap-2">
                    <li v-for="p in orders" :key="p.id">
                        <Button size="sm" variant="secondary" as-child>
                            <Link
                                :href="
                                    BacklogController.order.url(product.id, {
                                        query: { project: p.id },
                                    })
                                "
                                ><bdi>{{ p.name }}</bdi></Link
                            >
                        </Button>
                    </li>
                </ul>
            </section>
        </template>
    </div>

    <FormDialog
        v-model:open="asking"
        :title="
            $t('product:backlog.to_place_of', {
                key: chosen?.key ?? '',
            })
        "
        :save="$t('product:roadmap.move')"
        :processing="form.processing"
        @submit="send"
    >
        <TextField
            v-model="form.place"
            name="place"
            type="number"
            min="1"
            :max="all"
            :label="$t('product:field.place')"
            :errors="form.errors as Errors"
            required
        />
    </FormDialog>
</template>
