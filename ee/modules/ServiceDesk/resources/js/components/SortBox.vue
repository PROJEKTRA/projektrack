<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import FieldHint from '@/components/FieldHint.vue';
import SelectField from '@/components/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { RequestSorting } from '../types';

/** What AI proposed for kind, queue and priority, or set by itself, and what a person does with it (S-1913). */
const props = defineProps<{
    id: string;
    sorting: RequestSorting | null;
    /** The person may ask AI. */
    may: boolean;
}>();

const PARTS = ['kind', 'queue', 'priority'] as const;
const url = {
    ask: DeskController.sort.url(props.id),
    undo: DeskController.undoSort.url(props.id),
};
const busy = ref(false);
const errors = ref<Record<string, string | undefined>>({});
const changing = ref(false);
const chosen = reactive({ kind: '', queue: '', priority: '' });

/** What is gone has nothing to say any more. */
const shown = computed(() =>
    props.sorting && !['dismissed', 'undone'].includes(props.sorting.state)
        ? props.sorting
        : null,
);
/** Below the fields of the form stands their own; without the form this is the only place. */
const refused = computed(
    () =>
        errors.value.ai ??
        errors.value.sort ??
        (changing.value ? undefined : Object.values(errors.value)[0]),
);
const asks = computed(
    () => props.may && (!shown.value || shown.value.state === 'empty'),
);
const text = (part: (typeof PARTS)[number], value: string): string =>
    part === 'priority' ? t(`work:priority.${value}`) : value;
const values = computed(() =>
    PARTS.flatMap((part) => {
        const found = props.sorting?.proposed[part];
        // After a change it says what was set in its place.
        const name =
            shown.value?.state === 'changed'
                ? props.sorting?.set[part]
                : typeof found === 'string'
                  ? found
                  : found?.name;

        return name ? [{ part, text: text(part, name) }] : [];
    }),
);
const proposal = (): Record<string, string | null> => ({
    kind: props.sorting?.proposed.kind?.id ?? null,
    queue: props.sorting?.proposed.queue?.id ?? null,
    priority: props.sorting?.proposed.priority ?? null,
});

function send(
    method: 'post' | 'put' | 'delete',
    to: string,
    data: Record<string, string | null> = {},
): void {
    busy.value = true;
    router.visit(to, {
        method,
        data,
        preserveScroll: true,
        onError: (e) => (errors.value = e),
        onSuccess: () => {
            errors.value = {};
            changing.value = false;
        },
        onFinish: () => (busy.value = false),
    });
}

function change(): void {
    const open = props.sorting?.state === 'proposed' ? proposal() : {};
    PARTS.forEach((part) => (chosen[part] = open[part] ?? ''));
    changing.value = true;
}
</script>

<template>
    <section
        v-if="shown || asks"
        class="space-y-3 rounded-lg border p-4 text-sm"
        aria-labelledby="sort-title"
        data-test="sorting"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h2 id="sort-title" class="font-medium">
                {{ $t('servicedesk:sort.title') }}
            </h2>
            <FieldHint
                id="sort-about"
                :label="$t('servicedesk:sort.title')"
                :text="$t('servicedesk:sort.about')"
            />
            <Badge v-if="shown?.state === 'proposed'" variant="secondary">{{
                $t('servicedesk:sort.badge')
            }}</Badge>
        </div>
        <template v-if="shown">
            <p role="status" data-test="sort-state">
                {{ $t(`servicedesk:sort.state.${shown.state}`) }}
                <template v-if="shown.by"
                    >(<bdi>{{ shown.by }}</bdi
                    >)</template
                >
                <span v-if="shown.rule" class="block text-muted-foreground">{{
                    $t('servicedesk:sort.rule', { rule: shown.rule })
                }}</span>
            </p>
            <dl
                v-if="shown.state !== 'empty'"
                class="flex flex-wrap gap-x-6 gap-y-2"
            >
                <div v-for="v in values" :key="v.part">
                    <dt class="text-muted-foreground">
                        {{ $t(`servicedesk:field.${v.part}`) }}
                    </dt>
                    <dd :data-test="`sort-${v.part}`">
                        <bdi>{{ v.text }}</bdi>
                    </dd>
                </div>
                <div v-if="shown.unsure.length > 0">
                    <dt class="text-muted-foreground">
                        {{ $t('servicedesk:sort.unsure') }}
                    </dt>
                    <dd data-test="sort-unsure">
                        {{
                            shown.unsure
                                .map((part) => t(`servicedesk:field.${part}`))
                                .join(', ')
                        }}
                    </dd>
                </div>
            </dl>
            <p v-if="shown.reason" data-test="sort-reason">
                <span class="text-muted-foreground"
                    >{{ $t('servicedesk:sort.reason') }}:</span
                >
                {{ ' ' }}<bdi>{{ shown.reason }}</bdi>
            </p>
        </template>
        <form
            v-if="changing && shown?.choices"
            class="space-y-3"
            data-test="sort-form"
            @submit.prevent="send('put', url.ask, { ...chosen })"
        >
            <div class="grid gap-3 sm:grid-cols-3">
                <template v-for="part in PARTS" :key="part">
                    <SelectField
                        v-if="shown.choices[part].length > 0"
                        v-model="chosen[part]"
                        :name="part"
                        :label="$t(`servicedesk:field.${part}`)"
                        :errors="errors"
                        :options="[
                            { value: '', text: t('servicedesk:sort.stays') },
                            ...shown.choices[part],
                        ]"
                    />
                </template>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    size="sm"
                    :disabled="busy || PARTS.every((part) => !chosen[part])"
                    data-test="sort-save"
                    >{{ $t('servicedesk:sort.save') }}</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="changing = false"
                    >{{ $t('servicedesk:sort.cancel') }}</Button
                >
            </div>
        </form>
        <div v-else-if="shown?.choices" class="flex flex-wrap gap-2">
            <Button
                v-if="shown.state === 'proposed'"
                size="sm"
                :disabled="busy"
                data-test="sort-accept"
                @click="send('put', url.ask, proposal())"
                >{{ $t('servicedesk:sort.accept') }}</Button
            >
            <Button
                size="sm"
                variant="outline"
                :disabled="busy"
                data-test="sort-change"
                @click="change"
                >{{ $t('servicedesk:sort.change') }}</Button
            >
            <Button
                v-if="shown.state === 'proposed'"
                size="sm"
                variant="ghost"
                :disabled="busy"
                data-test="sort-dismiss"
                @click="send('delete', url.ask)"
                >{{ $t('servicedesk:sort.dismiss') }}</Button
            >
            <Button
                v-if="shown.undo"
                size="sm"
                variant="ghost"
                :disabled="busy"
                data-test="sort-undo"
                @click="send('post', url.undo)"
                >{{ $t('servicedesk:sort.undo') }}</Button
            >
        </div>
        <template v-if="asks">
            <p class="text-muted-foreground">
                {{ $t('servicedesk:sort.ask_hint') }}
            </p>
            <Button
                size="sm"
                variant="secondary"
                :disabled="busy"
                data-test="sort-ask"
                @click="send('post', url.ask)"
                >{{
                    busy
                        ? $t('servicedesk:sort.busy')
                        : $t('servicedesk:sort.ask')
                }}</Button
            >
        </template>
        <p v-if="refused" class="text-destructive" role="alert">
            {{ refused }}
        </p>
    </section>
</template>
