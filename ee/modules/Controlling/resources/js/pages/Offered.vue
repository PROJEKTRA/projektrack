<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import DashboardController from '@/actions/Modules/Controlling/Http/DashboardController';
import ShareController from '@/actions/Modules/Controlling/Http/ShareController';
import DashboardTabs from '@/components/DashboardTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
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
import SharedActions from '../components/SharedActions.vue';
import type { Boards } from '../lib/cards';

/** What other people share, and what stays behind when an owner has left (S-1922). */
type Named = { id: string; name: string; owner: string };

defineProps<{
    offers: (Named & { beside: boolean; first: boolean })[];
    left: Named[];
    boards: Boards | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('controlling:share.offered'),
                href: ShareController.index(),
            },
        ],
    }),
});

const removing = ref<Named | null>(null);

function remove(): void {
    if (removing.value) {
        router.delete(ShareController.removeLeft.url(removing.value.id), {
            preserveScroll: true,
        });
    }

    removing.value = null;
}
</script>

<template>
    <Head :title="$t('controlling:share.offered')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:share.offered')"
            :description="$t('controlling:share.offered_help')"
        />
        <DashboardTabs
            v-if="boards"
            :boards="boards"
            :current="boards.shared ?? ''"
        />
        <EmptyState
            v-if="offers.length === 0"
            :title="$t('controlling:share.none')"
        />
        <ul v-else class="space-y-3">
            <li
                v-for="one in offers"
                :key="one.id"
                class="flex flex-wrap items-center gap-3 rounded-card border bg-card p-4"
                data-test="offer"
            >
                <div class="me-auto">
                    <Link
                        :href="DashboardController.show(one.id)"
                        class="font-medium underline-offset-4 hover:underline"
                        ><bdi>{{ one.name }}</bdi></Link
                    >
                    <p class="text-sm text-muted-foreground">
                        {{ $t('controlling:share.by', { name: one.owner }) }}
                    </p>
                </div>
                <SharedActions
                    :id="one.id"
                    :beside="one.beside"
                    :first="one.first"
                />
            </li>
        </ul>

        <section v-if="left.length" class="space-y-3" data-test="left">
            <Heading
                variant="small"
                :title="$t('controlling:share.left')"
                :description="$t('controlling:share.left_help')"
            />
            <ul class="space-y-3">
                <li
                    v-for="one in left"
                    :key="one.id"
                    class="flex flex-wrap items-center gap-3 rounded-card border bg-card p-4"
                >
                    <div class="me-auto">
                        <p class="font-medium">
                            <bdi>{{ one.name }}</bdi>
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{
                                $t('controlling:share.by', { name: one.owner })
                            }}
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        data-test="take-over"
                        @click="
                            router.post(ShareController.takeOver.url(one.id))
                        "
                        >{{ $t('controlling:share.take_over') }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        data-test="remove-left"
                        @click="removing = one"
                        >{{ $t('controlling:cards.remove') }}</Button
                    >
                </li>
            </ul>
        </section>

        <Dialog
            :open="removing !== null"
            @update:open="(is) => !is && (removing = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        $t('controlling:cards.remove')
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t('controlling:cards.remove_ask')
                    }}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" @click="removing = null">{{
                        $t('core:common.cancel')
                    }}</Button>
                    <Button
                        variant="destructive"
                        data-test="yes"
                        @click="remove"
                        >{{ $t('controlling:cards.remove') }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
