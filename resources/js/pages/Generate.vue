<script setup lang="ts">
import { Form, Head, Link, router, usePoll } from '@inertiajs/vue3';
import type {
    FormDataConvertible,
    HttpExceptionResponse,
} from '@inertiajs/core';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import GenerationController from '@/actions/App/Http/Controllers/GenerationController';
import GenerationStatusCard from '@/components/GenerationStatusCard.vue';
import Heading from '@/components/Heading.vue';
import ReferenceImagesField from '@/components/ReferenceImagesField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { index as credits } from '@/routes/credits';
import { create } from '@/routes/generations';
import type { GenerateCredit, GenerateOptions, Generation } from '@/types';

const props = defineProps<{
    options: GenerateOptions;
    credit: GenerateCredit;
    generation?: Generation | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Generate',
                href: create(),
            },
        ],
    },
});

const selectClass =
    'border-input dark:bg-input/30 h-9 w-full rounded-md border bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const prompt = ref('');
const references = ref<string[]>([]);
const size = ref(props.options.default_size);
const quality = ref(props.options.default_quality);

// The server worked out every estimate and whether it fits; the browser only picks one.
const estimate = computed(() => {
    const count = Math.min(
        references.value.filter((url) => url.trim() !== '').length,
        props.options.reference_images_max,
    );

    return props.credit.estimates[size.value]?.[quality.value]?.[count];
});

const affordable = computed(() => estimate.value?.affordable ?? false);

const promptLeft = computed(
    () => props.options.prompt_max_length - prompt.value.length,
);

// Blank reference rows are dropped; an empty list is not sent at all.
function transform(
    data: Record<string, FormDataConvertible>,
): Record<string, FormDataConvertible> {
    const urls = references.value.map((url) => url.trim()).filter(Boolean);
    const rest = { ...data };
    delete rest.reference_images;

    return urls.length > 0 ? { ...rest, reference_images: urls } : rest;
}

// Throttle (429) message with a live countdown.
const retryIn = ref(0);
let timer: ReturnType<typeof setInterval> | undefined;

function startCountdown(seconds: number) {
    retryIn.value = Math.max(1, seconds);
    clearInterval(timer);
    timer = setInterval(() => {
        retryIn.value -= 1;

        if (retryIn.value <= 0) {
            clearInterval(timer);
        }
    }, 1000);
}

onBeforeUnmount(() => clearInterval(timer));

function onHttpException(response: HttpExceptionResponse) {
    if (response.status !== 429) {
        return;
    }

    const header =
        response.headers['retry-after'] ?? response.headers['Retry-After'];
    startCountdown(Number.parseInt(header ?? '', 10) || 60);

    // We show our own message instead of the raw error page.
    return false;
}

function onFlash(flash: { generation?: { id: number } }) {
    if (flash.generation) {
        retryIn.value = 0;
        router.reload({
            data: { generation: flash.generation.id },
            only: ['generation'],
        });
    }
}

function onSuccess() {
    prompt.value = '';
    references.value = [];
}

// Poll only that generation, and only while it can still change.
const { start, stop } = usePoll(
    3000,
    () => ({
        only: ['generation'],
        data: { generation: props.generation?.id },
    }),
    { autoStart: false },
);

const active = computed(
    () =>
        props.generation?.status === 'queued' ||
        props.generation?.status === 'processing',
);

watch(active, (isActive) => (isActive ? start() : stop()), { immediate: true });

// A finished generation settles the balance, so refresh it once the status is final.
watch(
    () => props.generation?.status,
    (status, previous) => {
        if (previous && status !== previous && !active.value) {
            router.reload({ only: ['credit'] });
        }
    },
);
</script>

<template>
    <Head title="Generate" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-8 p-4">
        <Heading
            compact
            title="Generate an image"
            description="Describe what you want to see. You are only charged for images that are created."
        />

        <div
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4 text-sm"
            data-test="credit-summary"
        >
            <p>
                <span class="text-muted-foreground">Credit available</span>
                <strong
                    class="ml-2 text-base"
                    :class="credit.owed ? 'text-destructive' : ''"
                    data-test="credit-available"
                    >{{ credit.available }}</strong
                >
                <span
                    v-if="credit.owed"
                    class="ml-2 text-destructive"
                    data-test="credit-owed"
                    >(you owe {{ credit.balance.replace('-', '') }})</span
                >
            </p>
            <Link
                :href="credits()"
                class="font-medium underline underline-offset-4"
                data-test="buy-credits-link"
            >
                Buy credits
            </Link>
        </div>

        <Form
            v-bind="GenerationController.store.form()"
            :transform="transform"
            :on-http-exception="onHttpException"
            :on-flash="onFlash"
            :on-success="onSuccess"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <div
                v-if="retryIn > 0"
                class="rounded-md border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
                role="alert"
                data-test="throttle-message"
            >
                Too many requests. Please try again in {{ retryIn }}
                {{ retryIn === 1 ? 'second' : 'seconds' }}.
            </div>

            <div class="grid gap-2">
                <Label for="prompt">Prompt</Label>
                <textarea
                    id="prompt"
                    v-model="prompt"
                    name="prompt"
                    rows="5"
                    required
                    :maxlength="options.prompt_max_length"
                    placeholder="A lighthouse on a cliff at dawn"
                    :class="[selectClass, 'h-auto py-2']"
                />
                <p class="text-xs text-muted-foreground">
                    {{ promptLeft }} characters left
                </p>
                <InputError :message="errors.prompt" />
            </div>

            <div class="grid gap-6 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="size">Size</Label>
                    <select
                        id="size"
                        name="size"
                        :class="selectClass"
                        v-model="size"
                    >
                        <option
                            v-for="size in options.sizes"
                            :key="size"
                            :value="size"
                        >
                            {{ size }}
                        </option>
                    </select>
                    <InputError :message="errors.size" />
                </div>

                <div class="grid gap-2">
                    <Label for="quality">Quality</Label>
                    <select
                        id="quality"
                        name="quality"
                        :class="selectClass"
                        v-model="quality"
                    >
                        <option
                            v-for="quality in options.qualities"
                            :key="quality"
                            :value="quality"
                            class="capitalize"
                        >
                            {{ quality }}
                        </option>
                    </select>
                    <InputError :message="errors.quality" />
                </div>
            </div>

            <ReferenceImagesField
                v-model="references"
                :max="options.reference_images_max"
                :max-length="options.reference_image_max_length"
                :errors="errors"
            />

            <div class="space-y-3">
                <p class="text-sm" data-test="estimate">
                    <span class="text-muted-foreground"
                        >This can cost up to</span
                    >
                    <strong class="ml-1">{{ estimate?.charge }}</strong>
                    <span class="text-muted-foreground">
                        and you are only charged for the actual cost.</span
                    >
                </p>

                <p
                    v-if="!affordable"
                    class="rounded-md border border-destructive/50 bg-destructive/10 p-3 text-sm"
                    role="alert"
                    data-test="not-enough-credit"
                >
                    Not enough credit for this size and quality.
                    <Link
                        :href="credits()"
                        class="font-medium underline underline-offset-4"
                    >
                        Buy credits
                    </Link>
                    or choose a smaller option.
                </p>
                <InputError :message="errors.credit" data-test="credit-error" />

                <Button
                    type="submit"
                    :disabled="processing || retryIn > 0 || !affordable"
                    data-test="generate-button"
                >
                    Generate
                </Button>
            </div>
        </Form>

        <GenerationStatusCard v-if="generation" :generation="generation" />
    </div>
</template>
