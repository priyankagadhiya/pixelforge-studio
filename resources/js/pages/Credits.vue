<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import CreditController from '@/actions/App/Http/Controllers/CreditController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/credits';
import { computed } from 'vue';
import type { CreditFigures, CreditPack, LedgerPage } from '@/types';

const page = usePage();

defineProps<
    CreditFigures & {
        packs: CreditPack[];
        purchasable: string;
        daily_cap: string;
        window_hours: number;
        reference: string;
        entries: LedgerPage;
    }
>();

const errors = computed(() => page.props.errors as Record<string, string>);

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Credits',
                href: index(),
            },
        ],
    },
});

function when(value: string | null): string {
    return value
        ? new Date(value).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '-';
}
</script>

<template>
    <Head title="Credits" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-8 p-4">
        <Heading
            compact
            title="Credits"
            description="Your balance and everything that changed it."
        />

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="rounded-lg border p-4">
                <p class="text-sm text-muted-foreground">Balance</p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    :class="owed ? 'text-destructive' : ''"
                    data-test="balance"
                >
                    {{ balance }}
                </p>
                <p v-if="owed" class="text-sm text-destructive">
                    A charge came in above its estimate. Add credit to submit
                    again.
                </p>
            </div>
            <div class="rounded-lg border p-4">
                <p class="text-sm text-muted-foreground">
                    Available (balance minus credit reserved for running
                    generations)
                </p>
                <p
                    class="text-2xl font-semibold tabular-nums"
                    data-test="available"
                >
                    {{ available }}
                </p>
            </div>
        </div>

        <section class="space-y-4" data-test="buy-credits">
            <div
                class="rounded-md border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
                data-test="fake-notice"
            >
                <strong>Demo credits, not real money.</strong> No payment is
                taken. Credit you add here is spent on real image generations,
                so each account can add up to {{ daily_cap }} every
                {{ window_hours }} hours ({{ purchasable }} left right now).
            </div>

            <div class="flex flex-wrap gap-3">
                <Form
                    v-for="pack in packs"
                    :key="pack.amount"
                    v-bind="CreditController.store.form()"
                    v-slot="{ processing }"
                >
                    <input type="hidden" name="reference" :value="reference" />
                    <input type="hidden" name="pack" :value="pack.amount" />
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="processing || !pack.affordable"
                        :data-test="`pack-${pack.amount}`"
                    >
                        Add {{ pack.label }} demo credit
                    </Button>
                </Form>
            </div>
            <InputError :message="errors.pack" data-test="pack-error" />
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-medium">Ledger</h2>

            <p
                v-if="entries.data.length === 0"
                class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
                data-test="ledger-empty"
            >
                Nothing here yet.
            </p>

            <ul v-else class="divide-y rounded-lg border" data-test="ledger">
                <li
                    v-for="entry in entries.data"
                    :key="entry.id"
                    class="flex items-center justify-between gap-4 p-3 text-sm"
                    data-test="ledger-row"
                >
                    <div>
                        <p class="font-medium">{{ entry.label }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ when(entry.created_at) }}
                            <template v-if="entry.generation_id">
                                ·
                                <Link
                                    :href="`/generations/${entry.generation_id}`"
                                    class="underline underline-offset-4"
                                >
                                    generation {{ entry.generation_id }}
                                </Link>
                            </template>
                        </p>
                    </div>
                    <span class="tabular-nums" data-test="ledger-amount">{{
                        entry.amount
                    }}</span>
                </li>
            </ul>

            <nav
                v-if="entries.meta.last_page > 1"
                class="flex items-center justify-between gap-4 text-sm"
                aria-label="Pagination"
            >
                <span class="text-muted-foreground">
                    {{ entries.meta.from }}–{{ entries.meta.to }} of
                    {{ entries.meta.total }}
                </span>
                <div class="flex gap-2">
                    <Button
                        v-if="entries.links.prev"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <Link :href="entries.links.prev">Previous</Link>
                    </Button>
                    <Button
                        v-if="entries.links.next"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <Link :href="entries.links.next">Next</Link>
                    </Button>
                </div>
            </nav>
        </section>
    </div>
</template>
