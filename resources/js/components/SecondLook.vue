<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Looks } from '@/lib/secondLook';

/** The yes of a second person for a quote or an invoice: asking, answering, and what was said (S-1890, S-1891). */
const props = defineProps<{
    looks: Looks;
    /** The act this page asks about by itself; others are asked about where they are done. */
    action: 'send' | 'finalize';
    /** Where to ask, for who may. */
    ask?: string | null;
    /** What was seen of the document. */
    seen?: string | null;
    /** Where the answer to one question goes. */
    answer: (id: string) => string;
}>();

const current = computed(() =>
    props.looks.answers.find((a) => a.action === props.action && a.current),
);
const canAsk = computed(
    () =>
        props.looks.needed &&
        props.ask &&
        !['open', 'approved'].includes(current.value?.status ?? ''),
);

const asking = useForm({ action: props.action, seen: '' });
const deciding = useForm({ approved: true, reason: '' });
const errors = computed(
    () =>
        ({ ...asking.errors, ...deciding.errors }) as Record<
            string,
            string | undefined
        >,
);

function send(): void {
    asking.seen = props.seen ?? '';
    asking.post(props.ask ?? '', { preserveScroll: true });
}

function decide(id: string, approved: boolean): void {
    deciding.approved = approved;
    deciding.post(props.answer(id), {
        preserveScroll: true,
        onSuccess: () => deciding.reset(),
    });
}
</script>

<template>
    <section
        v-if="looks.needed || looks.answers.length > 0"
        class="space-y-3 rounded-lg border p-4"
        data-test="second-look"
        aria-labelledby="second-look-title"
    >
        <h2 id="second-look-title" class="font-medium">
            {{ $t('core:second_look.title') }}
        </h2>
        <p v-if="looks.needed" class="text-sm text-muted-foreground">
            {{ $t('core:second_look.hint') }}
        </p>
        <Button
            v-if="canAsk"
            :disabled="asking.processing"
            data-test="ask-second-look"
            @click="send"
            >{{ $t('core:second_look.ask') }}</Button
        >
        <InputError :message="errors.second_look ?? errors.seen" />
        <ul class="space-y-3 text-sm">
            <li
                v-for="a in looks.answers"
                :key="a.id"
                class="space-y-2"
                data-test="second-look-answer"
            >
                <p>
                    <span class="font-medium">{{
                        $t(`core:second_look.action.${a.action}`)
                    }}</span>.
                    <bdi>{{
                        a.asked_by === null
                            ? $t('core:second_look.asked_alone', {
                                  date: formatDateTime(a.asked_at),
                              })
                            : $t('core:second_look.asked_by', {
                                  name: a.asked_by,
                                  date: formatDateTime(a.asked_at),
                              })
                    }}</bdi>.
                    <bdi>{{
                        a.decided_by !== null && a.decided_at !== null
                            ? $t('core:second_look.answered_by', {
                                  status: t(
                                      `core:second_look.status.${a.status}`,
                                  ),
                                  name: a.decided_by,
                                  date: formatDateTime(a.decided_at),
                              })
                            : $t(`core:second_look.status.${a.status}`)
                    }}</bdi>.
                    <template v-if="a.used">{{
                        $t('core:second_look.used')
                    }}</template>
                    <template
                        v-else-if="
                            !a.current &&
                            ['open', 'approved'].includes(a.status)
                        "
                        >{{ $t('core:second_look.stale') }}</template
                    >
                </p>
                <p v-if="a.reason" class="whitespace-pre-line" dir="auto">
                    {{ a.reason }}
                </p>
                <slot name="details" :answer="a" />
                <div v-if="a.can_decide" class="space-y-2">
                    <div class="grid gap-1.5">
                        <Label :for="`second-look-reason-${a.id}`">{{
                            $t('core:second_look.reason_label')
                        }}</Label>
                        <textarea
                            :id="`second-look-reason-${a.id}`"
                            v-model="deciding.reason"
                            rows="2"
                            maxlength="500"
                            dir="auto"
                            class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                            :aria-invalid="errors.reason ? true : undefined"
                        />
                        <InputError :message="errors.reason" />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="a.current"
                            :disabled="deciding.processing"
                            data-test="approve-second-look"
                            @click="decide(a.id, true)"
                            >{{ $t('core:second_look.approve') }}</Button
                        >
                        <Button
                            variant="secondary"
                            :disabled="deciding.processing"
                            data-test="refuse-second-look"
                            @click="decide(a.id, false)"
                            >{{ $t('core:second_look.refuse') }}</Button
                        >
                    </div>
                </div>
            </li>
        </ul>
    </section>
</template>
