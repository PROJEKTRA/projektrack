<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { computed, ref, useId } from 'vue';
import { toast } from 'vue-sonner';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { useShortcuts } from '@/lib/shortcuts';
import ProjectTabs from '../components/ProjectTabs.vue';
import ShortcutHelp from '../components/ShortcutHelp.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TextArea from '../components/TextArea.vue';
import { walkTasks } from '../shortcuts';
import type { Options, Project, Row, Sprint } from '../types';

/** What the server sends of a task here (IssueReader::lines). */
type Line = Pick<
    Row,
    | 'id'
    | 'key'
    | 'title'
    | 'type'
    | 'status_name'
    | 'category'
    | 'assignee'
    | 'sprint_id'
    | 'points'
    | 'estimate_minutes'
>;

const props = defineProps<{
    project: Project;
    backlog: {
        sprints: Sprint[];
        issues: Line[];
        may: { plan: boolean; sprints: boolean; create: boolean };
    };
    options: Options;
    mayDelete: boolean;
    /** The product whose order the project can take over. */
    product?: { name: string; href: string } | null;
}>();

defineOptions({
    layout: (page: { project: Project }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            {
                title: page.project.name,
                href: BoardController.backlog(page.project.id),
            },
        ],
    }),
});

const uid = useId();

useShortcuts({
    c: {
        text: 'work:keys.c',
        on: () => props.backlog.may.create,
        run: () => (creating.value = true),
    },
    j: { text: 'work:keys.j', run: () => walkTasks(1) },
    k: { text: 'work:keys.k', run: () => walkTasks(-1) },
});
const lists = computed(() =>
    [...props.backlog.sprints, null].map((sprint) => {
        const issues = props.backlog.issues.filter(
            (i) => i.sprint_id === (sprint?.id ?? null),
        );
        const points = issues.reduce(
            (sum, i) => sum + Number(i.points ?? 0),
            0,
        );

        return {
            sprint,
            issues,
            points: formatPlain(points),
            estimate: issues.reduce(
                (sum, i) => sum + (i.estimate_minutes ?? 0),
                0,
            ),
        };
    }),
);
const busy = computed(() =>
    props.backlog.sprints.some((s) => s.state === 'active'),
);

const stay = {
    preserveScroll: true,
    preserveState: true,
    onError: (errors: Record<string, string>) => {
        toast.error(Object.values(errors)[0] ?? '');
    },
};
const dragged = ref<Line | null>(null);

function place(
    issue: Line,
    to: { before?: string; after?: string; sprint_id?: string | null },
): void {
    router.post(IssueController.rank.url(issue.id), to, stay);
}

function drop(sprint: string | null, before: Line | null): void {
    const issue = dragged.value;
    dragged.value = null;

    if (
        !issue ||
        issue.id === before?.id ||
        (!before && issue.sprint_id === sprint)
    ) {
        return;
    }

    place(issue, {
        ...(before ? { before: before.id } : {}),
        ...(issue.sprint_id === sprint ? {} : { sprint_id: sprint }),
    });
}

const creating = ref(false);
const editing = ref(false);
const sprint = ref<Sprint | null>(null);
const form = useForm({ name: '', goal: '', start_date: '', end_date: '' });

function plan(s: Sprint | null): void {
    sprint.value = s;
    form.clearErrors();
    form.name =
        s?.name ??
        t('work:sprint.number', { n: props.backlog.sprints.length + 1 });
    form.goal = s?.goal ?? '';
    form.start_date = s?.start_date ?? '';
    form.end_date = s?.end_date ?? '';
    editing.value = true;
}

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    };

    if (sprint.value) {
        form.put(BoardController.updateSprint.url(sprint.value.id), done);
    } else {
        form.post(BoardController.storeSprint.url(props.project.id), done);
    }
}

const closing = ref<Sprint | null>(null);
const close = useForm({ next: '' });

function finish(): void {
    if (closing.value) {
        close.post(BoardController.closeSprint.url(closing.value.id), {
            preserveScroll: true,
            onSuccess: () => (closing.value = null),
        });
    }
}

function removeSprint(s: Sprint): void {
    if (window.confirm(t('work:sprint.confirm_delete'))) {
        router.delete(BoardController.destroySprint.url(s.id), stay);
    }
}
</script>

<template>
    <Head :title="`${$t('work:tab.backlog')}: ${project.name}`" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="project.name"
                :description="$t('work:backlog.description')"
            />
            <div class="flex flex-wrap gap-2">
                <ShortcutHelp />
                <Button v-if="product" variant="outline" as-child>
                    <Link :href="product.href" data-test="product-order">{{
                        $t('work:backlog.product_order', { name: product.name })
                    }}</Link>
                </Button>
                <Button
                    v-if="backlog.may.sprints"
                    variant="outline"
                    data-test="new-sprint"
                    @click="plan(null)"
                    >{{ $t('work:sprint.new') }}</Button
                >
                <Button v-if="backlog.may.create" @click="creating = true">{{
                    $t('work:new')
                }}</Button>
            </div>
        </div>
        <ProjectTabs :project="project" current="backlog" />

        <section
            v-for="list in lists"
            :key="list.sprint?.id ?? ''"
            class="rounded-lg border"
            data-test="backlog-list"
            @dragover.prevent
            @drop.prevent="drop(list.sprint?.id ?? null, null)"
        >
            <header
                class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b bg-muted/40 p-3"
            >
                <h2 class="font-medium">
                    <bdi>{{ list.sprint?.name ?? $t('work:tab.backlog') }}</bdi>
                </h2>
                <Badge v-if="list.sprint?.state === 'active'">{{
                    $t('work:sprint.active')
                }}</Badge>
                <span
                    v-if="list.sprint?.start_date && list.sprint.end_date"
                    class="text-sm text-muted-foreground"
                    ><bdi
                        >{{ formatDay(list.sprint.start_date) }} -
                        {{ formatDay(list.sprint.end_date) }}</bdi
                    ></span
                >
                <span class="text-sm text-muted-foreground">{{
                    $t('work:backlog.sum', {
                        n: list.issues.length,
                        points: list.points,
                    })
                }}</span>
                <span
                    v-if="list.sprint?.hours"
                    class="text-sm"
                    :class="
                        list.estimate > list.sprint.hours.free
                            ? 'font-medium text-destructive'
                            : 'text-muted-foreground'
                    "
                    data-test="sprint-hours"
                    >{{
                        $t('work:backlog.hours', {
                            free: formatHours(list.sprint.hours.free),
                            full: formatHours(list.sprint.hours.full),
                            estimate: formatHours(list.estimate),
                        })
                    }}</span
                >
                <div
                    v-if="list.sprint && backlog.may.sprints"
                    class="ms-auto flex flex-wrap gap-2"
                >
                    <Button
                        v-if="list.sprint.state === 'planned'"
                        size="sm"
                        :disabled="busy"
                        data-test="start-sprint"
                        @click="
                            router.post(
                                BoardController.startSprint.url(list.sprint.id),
                                {},
                                stay,
                            )
                        "
                        >{{ $t('work:sprint.start') }}</Button
                    >
                    <Button
                        v-if="list.sprint.state === 'active'"
                        size="sm"
                        data-test="close-sprint"
                        @click="closing = list.sprint"
                        >{{ $t('work:sprint.close') }}</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        @click="plan(list.sprint)"
                        >{{ $t('work:edit_short') }}</Button
                    >
                    <Button
                        v-if="list.sprint.state === 'planned'"
                        size="sm"
                        variant="ghost"
                        @click="removeSprint(list.sprint)"
                        >{{ $t('work:delete') }}</Button
                    >
                </div>
                <p v-if="list.sprint?.goal" class="w-full text-sm" dir="auto">
                    {{ list.sprint.goal }}
                </p>
            </header>
            <p
                v-if="list.issues.length === 0"
                class="p-4 text-sm text-muted-foreground"
            >
                {{ $t('work:backlog.empty') }}
            </p>
            <ol class="divide-y">
                <li
                    v-for="(i, n) in list.issues"
                    :key="i.id"
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 p-3 text-sm"
                    :draggable="backlog.may.plan"
                    data-test="backlog-row"
                    @dragstart="dragged = i"
                    @dragend="dragged = null"
                    @drop.stop.prevent="drop(list.sprint?.id ?? null, i)"
                >
                    <bdi class="text-muted-foreground">{{ i.key }}</bdi>
                    <Link
                        class="min-w-0 font-medium break-words underline-offset-4 hover:underline"
                        :class="
                            i.category === 'done'
                                ? 'text-muted-foreground line-through'
                                : ''
                        "
                        :href="IssueController.show.url(i.id)"
                        draggable="false"
                        data-task-link
                        ><bdi>{{ i.title }}</bdi></Link
                    >
                    <Badge variant="outline"
                        ><bdi>{{ i.type }}</bdi></Badge
                    >
                    <span class="text-muted-foreground"
                        ><bdi>{{ i.status_name }}</bdi></span
                    >
                    <bdi v-if="i.assignee">{{ i.assignee.name }}</bdi>
                    <Badge v-if="i.points" variant="secondary"
                        >{{ formatPlain(Number(i.points))
                        }}<span class="sr-only"
                            >&nbsp;{{ $t('work:field.points') }}</span
                        ></Badge
                    >
                    <span
                        v-if="backlog.may.plan"
                        class="ms-auto flex items-center gap-1"
                    >
                        <Button
                            size="icon"
                            variant="ghost"
                            :disabled="n === 0"
                            :aria-label="$t('work:backlog.up', { key: i.key })"
                            @click="
                                place(i, { before: list.issues[n - 1]?.id })
                            "
                            ><ArrowUp aria-hidden="true"
                        /></Button>
                        <Button
                            size="icon"
                            variant="ghost"
                            :disabled="n === list.issues.length - 1"
                            :aria-label="
                                $t('work:backlog.down', { key: i.key })
                            "
                            @click="place(i, { after: list.issues[n + 1]?.id })"
                            ><ArrowDown aria-hidden="true"
                        /></Button>
                        <template v-if="backlog.sprints.length > 0">
                            <label class="sr-only" :for="`${uid}-${i.id}`">{{
                                $t('work:backlog.sprint_of', { key: i.key })
                            }}</label>
                            <select
                                :id="`${uid}-${i.id}`"
                                class="h-8 rounded-input border border-input bg-transparent px-2 text-xs"
                                :value="i.sprint_id ?? ''"
                                data-test="to-sprint"
                                @change="
                                    place(i, {
                                        sprint_id:
                                            ($event.target as HTMLSelectElement)
                                                .value || null,
                                    })
                                "
                            >
                                <option value="">
                                    {{ $t('work:tab.backlog') }}
                                </option>
                                <option
                                    v-for="s in backlog.sprints"
                                    :key="s.id"
                                    :value="s.id"
                                >
                                    {{ s.name }}
                                </option>
                            </select>
                        </template>
                    </span>
                </li>
            </ol>
        </section>
        <p v-if="mayDelete">
            <Link
                class="text-sm text-muted-foreground underline underline-offset-4 hover:text-foreground"
                :href="IssueController.deleted.url(project.id)"
                data-test="deleted-tasks"
                >{{ $t('work:deleted.title') }}</Link
            >
        </p>
    </div>

    <TaskDialog
        v-model:open="creating"
        :project-id="project.id"
        :options="options"
    />
    <FormDialog
        v-model:open="editing"
        :title="sprint ? sprint.name : $t('work:sprint.new')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            class="sm:col-span-2"
            name="name"
            :label="$t('work:sprint.name')"
            :errors="form.errors"
            :maxlength="120"
            required
        />
        <TextField
            v-model="form.start_date"
            name="start_date"
            type="date"
            :label="$t('work:sprint.from')"
            :errors="form.errors"
        />
        <TextField
            v-model="form.end_date"
            name="end_date"
            type="date"
            :label="$t('work:sprint.to')"
            :errors="form.errors"
        />
        <TextArea
            v-model="form.goal"
            class="sm:col-span-2"
            name="goal"
            :label="$t('work:sprint.goal')"
            :error="form.errors.goal"
            :maxlength="2000"
        />
    </FormDialog>
    <FormDialog
        :open="closing !== null"
        :title="$t('work:sprint.close')"
        :description="$t('work:sprint.close_hint')"
        :save="$t('work:sprint.close')"
        :processing="close.processing"
        @update:open="closing = null"
        @submit="finish"
    >
        <SelectField
            v-model="close.next"
            class="sm:col-span-2"
            name="next"
            :label="$t('work:sprint.open_to')"
            :errors="close.errors"
            :options="[
                { value: '', text: $t('work:tab.backlog') },
                ...backlog.sprints
                    .filter((s) => s.state === 'planned')
                    .map((s) => ({ value: s.id, text: s.name })),
            ]"
        />
    </FormDialog>
</template>
