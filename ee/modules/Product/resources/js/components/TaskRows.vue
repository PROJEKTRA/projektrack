<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import { Badge } from '@/components/ui/badge';
import { formatDay } from '@/i18n/formats';
import type { Task } from '../types';

/** Tasks and epics by project; an epic stands above its tasks. With a model they can be ticked. */
const props = defineProps<{
    tasks: Task[];
    /** Which can be ticked; none without it. */
    tick?: (task: Task) => boolean;
    /** A word beside a task. */
    note?: (task: Task) => string | null;
}>();
const chosen = defineModel<string[]>();

const groups = computed(() => {
    const by = new Map<string, { name: string; tasks: Task[] }>();

    for (const task of props.tasks) {
        const group = by.get(task.project_id) ?? {
            name: task.project,
            tasks: [],
        };
        group.tasks.push(task);
        by.set(task.project_id, group);
    }

    return [...by.values()].map((group) => {
        const epics = group.tasks.filter((x) => x.level === 1);
        const under = (epic: Task) =>
            group.tasks.filter((x) => x.level !== 1 && x.parent_id === epic.id);

        return {
            name: group.name,
            rows: [
                ...epics.flatMap((e) => [
                    { task: e, below: false },
                    ...under(e).map((task) => ({ task, below: true })),
                ]),
                ...group.tasks
                    .filter(
                        (x) =>
                            x.level !== 1 &&
                            !epics.some((e) => e.id === x.parent_id),
                    )
                    .map((task) => ({ task, below: false })),
            ],
        };
    });
});
</script>

<template>
    <div class="space-y-5">
        <section v-for="g in groups" :key="g.name" class="space-y-2">
            <h3 class="text-sm font-medium text-muted-foreground">
                <bdi>{{ g.name }}</bdi>
            </h3>
            <ul class="divide-y rounded-card border bg-card text-sm">
                <li
                    v-for="{ task, below } in g.rows"
                    :key="task.id"
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2"
                    :class="below && 'ps-10'"
                >
                    <input
                        v-if="tick?.(task)"
                        v-model="chosen"
                        type="checkbox"
                        class="size-4 shrink-0"
                        :value="task.id"
                        :aria-label="`${task.key} ${task.title}`"
                    />
                    <span
                        v-else-if="tick"
                        class="size-4 shrink-0"
                        aria-hidden="true"
                    ></span>
                    <Link
                        :href="IssueController.show.url(task.id)"
                        class="min-w-40 flex-1 hover:underline"
                        :class="
                            task.category === 'done' &&
                            'text-muted-foreground line-through'
                        "
                        ><bdi class="text-muted-foreground">{{ task.key }}</bdi>
                        <span class="ms-2"
                            ><bdi>{{ task.title }}</bdi></span
                        ></Link
                    >
                    <Badge v-if="task.level === 1" variant="secondary">{{
                        task.type
                    }}</Badge>
                    <span v-if="note?.(task)" class="text-muted-foreground"
                        ><bdi>{{ note(task) }}</bdi></span
                    >
                    <bdi v-if="task.assignee" class="text-muted-foreground">{{
                        task.assignee
                    }}</bdi>
                    <bdi v-if="task.due_date" class="text-muted-foreground">{{
                        formatDay(task.due_date)
                    }}</bdi>
                    <Badge variant="outline">{{ task.status_name }}</Badge>
                </li>
            </ul>
        </section>
    </div>
</template>
