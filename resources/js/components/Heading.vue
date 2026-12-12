<script setup lang="ts">
type Props = {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
    // No space below: the page's own gap separates the heading from what follows.
    compact?: boolean;
};

withDefaults(defineProps<Props>(), {
    variant: 'default',
    compact: false,
});
</script>

<template>
    <header
        :class="
            variant === 'small' ? '' : ['space-y-0.5', compact ? '' : 'mb-8']
        "
    >
        <h2
            :class="
                variant === 'small'
                    ? 'mb-0.5 text-base font-medium'
                    : 'text-xl font-semibold tracking-tight'
            "
        >
            {{ title }}
        </h2>
        <p v-if="description" class="text-sm text-muted-foreground">
            {{ description }}
        </p>
    </header>
</template>
