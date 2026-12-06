<script setup lang="ts">
import { ImageIcon, LoaderCircle } from '@lucide/vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type { Generation, GenerationStatus } from '@/types';

const props = defineProps<{
    generation: Generation;
}>();

const labels: Record<GenerationStatus, string> = {
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Succeeded',
    failed: 'Failed',
};

const inProgress = computed(
    () =>
        props.generation.status === 'queued' ||
        props.generation.status === 'processing',
);
</script>

<template>
    <Card data-test="generation-card">
        <CardHeader class="flex flex-row items-center justify-between gap-4">
            <CardTitle class="line-clamp-2 text-base font-medium">
                {{ generation.prompt }}
            </CardTitle>
            <Badge
                :variant="
                    generation.status === 'failed'
                        ? 'destructive'
                        : generation.status === 'succeeded'
                          ? 'default'
                          : 'secondary'
                "
                data-test="generation-status"
            >
                {{ labels[generation.status] }}
            </Badge>
        </CardHeader>

        <CardContent class="space-y-3">
            <p
                v-if="inProgress"
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <LoaderCircle class="size-4 animate-spin" />
                {{
                    generation.status === 'queued'
                        ? 'Waiting to start…'
                        : 'Creating your image…'
                }}
            </p>

            <template v-else-if="generation.status === 'succeeded'">
                <img
                    v-if="generation.image_url"
                    :src="generation.image_url"
                    :alt="generation.prompt"
                    class="max-h-[32rem] w-full rounded-lg border object-contain"
                    data-test="generation-image"
                />
                <div
                    v-else
                    class="flex aspect-square max-h-64 items-center justify-center rounded-lg border border-dashed text-muted-foreground"
                    data-test="generation-placeholder"
                >
                    <ImageIcon class="size-8" />
                </div>
                <p class="text-sm" data-test="generation-charge">
                    <template v-if="generation.charge">
                        Charged: <strong>{{ generation.charge }}</strong>
                    </template>
                    <template v-else>Charge pending</template>
                </p>
            </template>

            <div
                v-else
                class="space-y-1 text-sm"
                data-test="generation-failure"
            >
                <p>{{ generation.failure_message }}</p>
                <p class="text-muted-foreground">You were not charged.</p>
            </div>
        </CardContent>
    </Card>
</template>
