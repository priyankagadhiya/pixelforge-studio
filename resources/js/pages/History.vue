<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { ImageIcon } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { index, show } from '@/routes/generations';
import type {
    GenerationStatus,
    HistoryFilter,
    HistoryGeneration,
    HistoryPage,
} from '@/types';

const props = defineProps<{
    filter: HistoryFilter;
    generations: HistoryPage;
    total_spent: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'History',
                href: index(),
            },
        ],
    },
});

const filters: { value: HistoryFilter; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'succeeded', label: 'Succeeded' },
    { value: 'failed', label: 'Failed' },
    { value: 'in_progress', label: 'In progress' },
];

const statusLabels: Record<GenerationStatus, string> = {
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Succeeded',
    failed: 'Failed',
};

function variant(status: GenerationStatus) {
    return status === 'failed'
        ? 'destructive'
        : status === 'succeeded'
          ? 'default'
          : 'secondary';
}

function createdAt(row: HistoryGeneration): string {
    return row.created_at
        ? new Date(row.created_at).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '-';
}

// The filter lives in the query string; changing it goes back to page 1.
function setFilter(value: HistoryFilter) {
    router.get(
        index({ query: value === 'all' ? {} : { status: value } }),
        {},
        { preserveScroll: true },
    );
}

// Poll the list and the total, and only while a row on this page can still change.
const { start, stop } = usePoll(
    3000,
    { only: ['generations', 'total_spent'] },
    { autoStart: false },
);

const active = computed(() =>
    props.generations.data.some(
        (row) => row.status === 'queued' || row.status === 'processing',
    ),
);

watch(active, (isActive) => (isActive ? start() : stop()), {
    immediate: true,
});

// A thumbnail that fails to load falls back to the placeholder.
const broken = reactive<Record<number, boolean>>({});
</script>

<template>
    <Head title="History" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <Heading
                title="History"
                description="Your generations, newest first."
            />
            <p class="text-sm text-muted-foreground" data-test="total-spent">
                Total spent
                <strong class="ml-1 text-base text-foreground">{{
                    total_spent
                }}</strong>
            </p>
        </div>

        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter">
            <Button
                v-for="item in filters"
                :key="item.value"
                size="sm"
                :variant="filter === item.value ? 'default' : 'outline'"
                :data-test="`filter-${item.value}`"
                @click="setFilter(item.value)"
            >
                {{ item.label }}
            </Button>
        </div>

        <p
            v-if="generations.data.length === 0"
            class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
            data-test="history-empty"
        >
            No generations here yet.
        </p>

        <ul v-else class="divide-y rounded-lg border" data-test="history-list">
            <li v-for="row in generations.data" :key="row.id">
                <Link
                    :href="show(row.id)"
                    class="flex items-center gap-4 p-3 transition-colors hover:bg-muted/50"
                    data-test="history-row"
                >
                    <img
                        v-if="row.image_url && !broken[row.id]"
                        :src="row.image_url"
                        :alt="row.prompt"
                        loading="lazy"
                        @error="broken[row.id] = true"
                        class="size-16 shrink-0 rounded-md border object-cover"
                        data-test="history-thumbnail"
                    />
                    <div
                        v-else
                        class="flex size-16 shrink-0 items-center justify-center rounded-md border border-dashed text-muted-foreground"
                        data-test="history-placeholder"
                    >
                        <ImageIcon class="size-5" />
                    </div>

                    <div class="min-w-0 flex-1 space-y-1">
                        <p class="truncate text-sm font-medium">
                            {{ row.prompt }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ row.size }} ·
                            <span class="capitalize">{{ row.quality }}</span> ·
                            {{ createdAt(row) }}
                        </p>
                    </div>

                    <Badge
                        :variant="variant(row.status)"
                        data-test="history-status"
                    >
                        {{ statusLabels[row.status] }}
                    </Badge>
                    <span
                        class="w-28 shrink-0 text-right text-sm tabular-nums"
                        data-test="history-charge"
                    >
                        {{ row.charge_label }}
                    </span>
                </Link>
            </li>
        </ul>

        <nav
            v-if="generations.meta.last_page > 1"
            class="flex items-center justify-between gap-4 text-sm"
            aria-label="Pagination"
            data-test="pagination"
        >
            <span class="text-muted-foreground">
                {{ generations.meta.from }}–{{ generations.meta.to }} of
                {{ generations.meta.total }}
            </span>
            <div class="flex gap-2">
                <Button
                    v-if="generations.links.prev"
                    as-child
                    size="sm"
                    variant="outline"
                >
                    <Link :href="generations.links.prev" data-test="page-prev">
                        Previous
                    </Link>
                </Button>
                <Button
                    v-if="generations.links.next"
                    as-child
                    size="sm"
                    variant="outline"
                >
                    <Link :href="generations.links.next" data-test="page-next">
                        Next
                    </Link>
                </Button>
            </div>
        </nav>
    </div>
</template>
