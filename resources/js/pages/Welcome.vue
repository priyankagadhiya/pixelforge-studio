<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Button } from '@/components/ui/button';
import { login, register } from '@/routes';
import { create as generate } from '@/routes/generations';

defineProps<{
    startingCredit: string;
}>();

const page = usePage();
const name = page.props.name;
</script>

<template>
    <Head title="Welcome" />

    <div
        class="flex min-h-svh flex-col items-center justify-center bg-background p-6 text-foreground md:p-10"
    >
        <main class="flex w-full max-w-md flex-col items-center gap-8">
            <div class="flex flex-col items-center gap-4 text-center">
                <AppLogoIcon
                    class="size-10 fill-current text-[var(--foreground)] dark:text-white"
                />
                <h1 class="text-3xl font-semibold tracking-tight">
                    {{ name }}
                </h1>
                <p class="text-base text-muted-foreground">
                    Generate images from a text prompt. You only pay for images
                    that are created, at the provider's cost plus 25%.
                </p>
            </div>

            <div class="flex items-center gap-3">
                <Button v-if="page.props.auth.user" as-child>
                    <Link :href="generate()">Generate</Link>
                </Button>
                <template v-else>
                    <Button as-child>
                        <Link :href="login()">Log in</Link>
                    </Button>
                    <Button variant="outline" as-child>
                        <Link :href="register()">Register</Link>
                    </Button>
                </template>
            </div>

            <section
                class="w-full rounded-lg border p-4 text-sm text-muted-foreground"
            >
                <h2 class="mb-1 font-medium text-foreground">
                    How billing works
                </h2>
                <p>
                    New accounts start with
                    <span class="font-medium text-foreground">{{
                        startingCredit
                    }}</span>
                    of demo credit. Each generation is charged its exact cost
                    when the image is ready; failed generations are free.
                </p>
            </section>
        </main>
    </div>
</template>
