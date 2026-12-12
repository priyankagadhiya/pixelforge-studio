<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 32 32"
        :class="className"
        v-bind="$attrs"
    >
        <rect
            x="3"
            y="3"
            width="26"
            height="26"
            rx="7"
            fill="none"
            stroke="currentColor"
            stroke-width="2.5"
        />
        <path
            fill="currentColor"
            d="M16 8c.8 4.5 3.5 7.2 8 8-4.5.8-7.2 3.5-8 8-.8-4.5-3.5-7.2-8-8 4.5-.8 7.2-3.5 8-8Z"
        />
    </svg>
</template>
