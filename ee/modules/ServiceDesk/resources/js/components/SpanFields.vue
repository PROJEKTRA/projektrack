<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Span } from '../types';

/** The hours of one day: none, one or several spans (S-1899). */
defineProps<{
    /** The day, for whoever hears the fields read out. */
    day: string;
    error?: string;
    none: string;
}>();
const spans = defineModel<Span[]>({ required: true });

function add(): void {
    const last = spans.value.at(-1);
    spans.value = [
        ...spans.value,
        last ? { from: last.to, to: '' } : { from: '08:00', to: '16:00' },
    ];
}

function change(at: number, part: keyof Span, value: string): void {
    spans.value = spans.value.map((s, i) =>
        i === at ? { ...s, [part]: value } : s,
    );
}
</script>

<template>
    <div class="space-y-1">
        <div class="flex flex-wrap items-center gap-2">
            <span v-if="spans.length === 0" class="text-sm">{{ none }}</span>
            <span
                v-for="(s, i) in spans"
                :key="i"
                class="flex items-center gap-1"
                dir="ltr"
            >
                <Input
                    v-for="part in ['from', 'to'] as const"
                    :key="part"
                    :model-value="s[part]"
                    type="time"
                    required
                    class="w-36"
                    :aria-label="`${day} ${$t(`servicedesk:hours.${part}`)}`"
                    :aria-invalid="error ? true : undefined"
                    @update:model-value="change(i, part, String($event))"
                />
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    :aria-label="
                        $t('servicedesk:hours.span_remove', {
                            day,
                            from: s.from,
                        })
                    "
                    @click="spans = spans.filter((_, n) => n !== i)"
                    ><X class="size-4" aria-hidden="true"
                /></Button>
            </span>
            <Button
                v-if="spans.length < 6"
                type="button"
                size="sm"
                variant="outline"
                :aria-label="$t('servicedesk:hours.span_add', { day })"
                @click="add"
                ><Plus class="size-4" aria-hidden="true"
            /></Button>
        </div>
        <InputError :message="error" />
    </div>
</template>
