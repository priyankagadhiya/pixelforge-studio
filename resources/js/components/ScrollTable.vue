<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

const scroller = ref<HTMLElement | null>(null);
const overflows = ref(false);
const atEnd = ref(true);

function measure() {
    const el = scroller.value;

    if (!el) {
        return;
    }

    overflows.value = el.scrollWidth > el.clientWidth + 1;
    atEnd.value = el.scrollLeft + el.clientWidth >= el.scrollWidth - 1;
}

let observer: ResizeObserver | null = null;

onMounted(() => {
    measure();

    if (scroller.value && typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(measure);
        observer.observe(scroller.value);

        if (scroller.value.firstElementChild) {
            observer.observe(scroller.value.firstElementChild);
        }
    }
});

onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <div class="space-y-1">
        <div class="relative rounded-lg border">
            <div
                ref="scroller"
                class="overflow-x-auto rounded-lg"
                data-test="scroll-area"
                @scroll.passive="measure"
            >
                <slot />
            </div>
            <div
                v-if="overflows && !atEnd"
                class="pointer-events-none absolute inset-y-0 right-0 w-10 rounded-r-lg bg-gradient-to-l from-background to-transparent"
                data-test="scroll-fade"
                aria-hidden="true"
            />
        </div>
        <p
            v-if="overflows"
            class="text-xs text-muted-foreground"
            data-test="scroll-hint"
        >
            Scroll sideways to see all columns &rarr;
        </p>
    </div>
</template>
