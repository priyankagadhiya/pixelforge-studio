<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

const urls = defineModel<string[]>({ required: true });

const props = defineProps<{
    max: number;
    maxLength: number;
    errors: Record<string, string>;
}>();

function add() {
    if (urls.value.length < props.max) {
        urls.value = [...urls.value, ''];
    }
}

function update(index: number, value: string) {
    urls.value = urls.value.map((url, i) => (i === index ? value : url));
}

function remove(index: number) {
    urls.value = urls.value.filter((_, i) => i !== index);
}
</script>

<template>
    <div class="grid gap-2">
        <Label>Reference images (optional, up to {{ max }})</Label>

        <div v-for="(url, index) in urls" :key="index" class="grid gap-1">
            <div class="flex gap-2">
                <input
                    :value="url"
                    class="h-9 w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-1 text-base shadow-xs transition-[color,box-shadow] outline-none selection:bg-primary selection:text-primary-foreground placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20 md:text-sm dark:bg-input/30 dark:aria-invalid:ring-destructive/40"
                    type="url"
                    inputmode="url"
                    placeholder="https://example.com/style.png"
                    :maxlength="maxLength"
                    :aria-invalid="Boolean(errors['reference_images.' + index])"
                    :aria-label="`Reference image ${index + 1}`"
                    @input="
                        update(index, ($event.target as HTMLInputElement).value)
                    "
                />
                <Button type="button" variant="outline" @click="remove(index)">
                    Remove
                </Button>
            </div>
            <InputError :message="errors[`reference_images.${index}`]" />
        </div>

        <div v-if="urls.length < max">
            <Button type="button" variant="outline" size="sm" @click="add">
                Add reference image
            </Button>
        </div>

        <InputError :message="errors.reference_images" />
    </div>
</template>
