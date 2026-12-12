<script setup lang="ts">
import { Deferred, Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import ScrollTable from '@/components/ScrollTable.vue';
import { Button } from '@/components/ui/button';
import { report } from '@/routes/admin';
import type {
    AdminProblems,
    Reconciliation,
    ReportRow,
    ReportUsers,
} from '@/types';

const props = defineProps<{
    range: { from: string; to: string };
    days: ReportRow[];
    total: ReportRow;
    open_holds: { open: string; users: string; matches: boolean };
    users: ReportUsers;
    problems: AdminProblems;
    reconciliation?: Reconciliation;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: report() }],
    },
});

const showEmptyDays = ref(false);
const showEmptyReconciliationDays = ref(false);

// Folding away empty days only hides rows; the Total row still covers every day.
const visibleDays = computed(() =>
    showEmptyDays.value ? props.days : props.days.filter((day) => !day.empty),
);
const hiddenDays = computed(() => props.days.length - visibleDays.value.length);

const reconciliationRows = computed(() => {
    if (props.reconciliation?.status !== 'ok') {
        return [];
    }

    const days = showEmptyReconciliationDays.value
        ? props.reconciliation.days
        : props.reconciliation.days.filter((day) => !day.empty);

    return [props.reconciliation.total, ...days];
});
const hiddenReconciliationDays = computed(() =>
    props.reconciliation?.status === 'ok'
        ? props.reconciliation.days.length -
          (reconciliationRows.value.length - 1)
        : 0,
);

const form = reactive({ from: props.range.from, to: props.range.to });

function apply() {
    router.get(report({ query: { from: form.from, to: form.to } }));
}

function when(value: string | null): string {
    return value
        ? new Date(value).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '-';
}

const problemCards = [
    { key: 'unbilled_losses', label: 'Unbilled losses' },
    { key: 'pricing_failures', label: 'Pricing failures' },
    { key: 'stuck', label: 'Stuck generations' },
    { key: 'unmatched_events', label: 'Unmatched events' },
] as const;
</script>

<template>
    <Head title="Admin report" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-8 p-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <Heading
                title="Admin report"
                description="UTC days, both ends included. Amounts are exact."
            />
            <form
                class="flex flex-wrap items-end gap-2"
                data-test="range-form"
                @submit.prevent="apply"
            >
                <label class="text-sm">
                    From (UTC)
                    <input
                        v-model="form.from"
                        type="date"
                        class="ml-1 rounded-md border bg-background px-2 py-1"
                        data-test="range-from"
                    />
                </label>
                <label class="text-sm">
                    To (UTC)
                    <input
                        v-model="form.to"
                        type="date"
                        class="ml-1 rounded-md border bg-background px-2 py-1"
                        data-test="range-to"
                    />
                </label>
                <Button type="submit" size="sm">Apply</Button>
            </form>
        </div>

        <section class="space-y-3" data-test="problems">
            <h2 class="text-lg font-medium">Problems</h2>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div
                    v-for="card in problemCards"
                    :key="card.key"
                    class="rounded-lg border p-3"
                    :class="
                        problems[card.key].count > 0
                            ? 'border-destructive/60'
                            : ''
                    "
                >
                    <p class="text-sm text-muted-foreground">
                        {{ card.label }}
                    </p>
                    <p
                        class="text-2xl font-semibold tabular-nums"
                        :data-test="`count-${card.key}`"
                    >
                        {{ problems[card.key].count }}
                    </p>
                    <p
                        v-if="card.key === 'unbilled_losses'"
                        class="text-xs text-muted-foreground"
                    >
                        Lost: {{ problems.unbilled_losses.total_cost }}
                    </p>
                </div>
            </div>

            <div
                v-if="problems.unbilled_losses.rows.length"
                class="overflow-x-auto rounded-lg border"
                data-test="list-unbilled-losses"
            >
                <p class="border-b p-2 text-sm font-medium">
                    Unbilled losses (failed here, billed by Pixelforge)
                </p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="row in problems.unbilled_losses.rows"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="p-2">#{{ row.id }}</td>
                            <td class="p-2">{{ row.user }}</td>
                            <td class="p-2 tabular-nums">
                                {{ row.provider_cost }}
                            </td>
                            <td class="p-2">{{ row.failure_code }}</td>
                            <td class="p-2">{{ when(row.completed_at) }}</td>
                            <td class="p-2 text-xs text-muted-foreground">
                                {{ row.events.length }} unbilled-loss event(s)
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="problems.pricing_failures.rows.length"
                class="overflow-x-auto rounded-lg border"
                data-test="list-pricing-failures"
            >
                <p class="border-b p-2 text-sm font-medium">
                    Pricing failures (php artisan generations:reprice)
                </p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="row in problems.pricing_failures.rows"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="p-2">#{{ row.id }}</td>
                            <td class="p-2">{{ row.user }}</td>
                            <td class="p-2">{{ row.status }}</td>
                            <td class="p-2">{{ row.error }}</td>
                            <td class="p-2">{{ when(row.failed_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="problems.stuck.rows.length"
                class="overflow-x-auto rounded-lg border"
                data-test="list-stuck"
            >
                <p class="border-b p-2 text-sm font-medium">
                    Stuck in queued or processing
                </p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="row in problems.stuck.rows"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="p-2">#{{ row.id }}</td>
                            <td class="p-2">{{ row.user }}</td>
                            <td class="p-2">{{ row.status }}</td>
                            <td class="p-2">
                                since {{ when(row.waiting_since) }}
                            </td>
                            <td class="p-2 text-xs">
                                {{ row.pixelforge_id ?? 'no Pixelforge id' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="problems.unmatched_events.rows.length"
                class="overflow-x-auto rounded-lg border"
                data-test="list-unmatched"
            >
                <p class="border-b p-2 text-sm font-medium">
                    Webhook events with no matching generation
                </p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr
                            v-for="row in problems.unmatched_events.rows"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="p-2 text-xs">{{ row.event_id }}</td>
                            <td class="p-2">{{ row.type }}</td>
                            <td class="p-2 text-xs">
                                {{ row.pixelforge_id }}
                            </td>
                            <td class="p-2">{{ when(row.received_at) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-medium">Per day</h2>
                <label class="flex items-center gap-2 text-sm">
                    <input
                        v-model="showEmptyDays"
                        type="checkbox"
                        data-test="toggle-empty-days"
                    />
                    Show empty days
                </label>
            </div>
            <ScrollTable>
                <table class="w-full text-sm tabular-nums" data-test="days">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="p-2">Day</th>
                            <th class="p-2">Queued</th>
                            <th class="p-2">Processing</th>
                            <th class="p-2">Succeeded</th>
                            <th class="p-2">Failed</th>
                            <th class="p-2">Provider cost</th>
                            <th class="p-2">Markup</th>
                            <th class="p-2">Revenue</th>
                            <th class="p-2">Margin</th>
                            <th class="p-2">Credit granted</th>
                            <th class="p-2">Credit purchased</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            class="border-t bg-muted/30 font-medium"
                            data-test="total-row"
                        >
                            <td class="p-2 whitespace-nowrap">Total</td>
                            <td class="p-2">{{ total.generations.queued }}</td>
                            <td class="p-2">
                                {{ total.generations.processing }}
                            </td>
                            <td class="p-2">
                                {{ total.generations.succeeded }}
                            </td>
                            <td class="p-2">{{ total.generations.failed }}</td>
                            <td class="p-2" data-test="total-cost">
                                {{ total.provider_cost }}
                            </td>
                            <td class="p-2" data-test="total-markup">
                                {{ total.markup }}
                            </td>
                            <td class="p-2" data-test="total-revenue">
                                {{ total.revenue }}
                            </td>
                            <td
                                class="p-2"
                                :class="
                                    total.margin_negative
                                        ? 'text-destructive'
                                        : ''
                                "
                                data-test="total-margin"
                            >
                                {{ total.margin }}
                            </td>
                            <td class="p-2">{{ total.credit_granted }}</td>
                            <td class="p-2">{{ total.credit_purchased }}</td>
                        </tr>
                        <tr
                            v-for="day in visibleDays"
                            :key="day.date ?? ''"
                            class="border-t"
                            data-test="day-row"
                        >
                            <td class="p-2 whitespace-nowrap">
                                {{ day.date }}
                            </td>
                            <td class="p-2">{{ day.generations.queued }}</td>
                            <td class="p-2">
                                {{ day.generations.processing }}
                            </td>
                            <td class="p-2">
                                {{ day.generations.succeeded }}
                            </td>
                            <td class="p-2">{{ day.generations.failed }}</td>
                            <td class="p-2">{{ day.provider_cost }}</td>
                            <td class="p-2">{{ day.markup }}</td>
                            <td class="p-2">{{ day.revenue }}</td>
                            <td
                                class="p-2"
                                :class="
                                    day.margin_negative
                                        ? 'text-destructive'
                                        : ''
                                "
                            >
                                {{ day.margin }}
                            </td>
                            <td class="p-2">{{ day.credit_granted }}</td>
                            <td class="p-2">{{ day.credit_purchased }}</td>
                        </tr>
                    </tbody>
                </table>
            </ScrollTable>
            <p
                v-if="hiddenDays > 0"
                class="text-xs text-muted-foreground"
                data-test="hidden-days"
            >
                {{ hiddenDays }} empty day(s) hidden. The Total row includes
                every day.
            </p>
            <p class="text-xs text-muted-foreground">
                Counts by the day created. Cost, markup, revenue and margin by
                the day charged (completed, for an unbilled loss). Credit by the
                day of the ledger entry. Margin is revenue minus provider cost,
                so unbilled losses pull it down.
            </p>
            <p class="text-sm" data-test="open-holds">
                Open holds now:
                <strong>{{ open_holds.open }}</strong>
                <span
                    v-if="!open_holds.matches"
                    class="ml-2 text-destructive"
                    data-test="holds-mismatch"
                >
                    differs from the {{ open_holds.users }} held on user
                    accounts
                </span>
            </p>
        </section>

        <section class="space-y-3" data-test="users">
            <h2 class="text-lg font-medium">Per user</h2>
            <p class="text-sm text-muted-foreground" data-test="users-count">
                {{ users.count }} user(s) with activity in this range<template
                    v-if="users.count > users.rows.length"
                    >, showing the {{ users.rows.length }} with the most
                    revenue</template
                >.
            </p>
            <p
                v-if="users.rows.length === 0"
                class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                No activity in this range.
            </p>
            <ScrollTable v-else>
                <table class="w-full text-sm tabular-nums">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="p-2">Email</th>
                            <th class="p-2">Queued</th>
                            <th class="p-2">Processing</th>
                            <th class="p-2">Succeeded</th>
                            <th class="p-2">Failed</th>
                            <th class="p-2">Provider cost</th>
                            <th class="p-2">Revenue</th>
                            <th class="p-2">Margin</th>
                            <th class="p-2">Credit granted</th>
                            <th class="p-2">Credit purchased</th>
                            <th class="p-2">Balance</th>
                            <th class="p-2">Held</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="user in users.rows"
                            :key="user.id"
                            class="border-t"
                            data-test="user-row"
                        >
                            <td class="p-2">
                                {{ user.email }}
                                <span
                                    v-if="user.deleted"
                                    class="text-xs text-muted-foreground"
                                    >(deleted)</span
                                >
                            </td>
                            <td class="p-2">{{ user.generations.queued }}</td>
                            <td class="p-2">
                                {{ user.generations.processing }}
                            </td>
                            <td class="p-2">
                                {{ user.generations.succeeded }}
                            </td>
                            <td class="p-2">{{ user.generations.failed }}</td>
                            <td class="p-2">{{ user.provider_cost }}</td>
                            <td class="p-2">{{ user.revenue }}</td>
                            <td
                                class="p-2"
                                :class="
                                    user.margin_negative
                                        ? 'text-destructive'
                                        : ''
                                "
                            >
                                {{ user.margin }}
                            </td>
                            <td class="p-2">{{ user.credit_granted }}</td>
                            <td class="p-2">{{ user.credit_purchased }}</td>
                            <td
                                class="p-2"
                                :class="
                                    user.balance_negative
                                        ? 'text-destructive'
                                        : ''
                                "
                            >
                                {{ user.balance }}
                            </td>
                            <td class="p-2">{{ user.held }}</td>
                        </tr>
                    </tbody>
                </table>
            </ScrollTable>
            <p class="text-xs text-muted-foreground">
                Same day rules as the table above. Balance and held are the
                current figures, not for the range.
            </p>
        </section>

        <section class="space-y-3" data-test="reconciliation">
            <h2 class="text-lg font-medium">Reconciliation with Pixelforge</h2>
            <div
                class="rounded-md border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
                data-test="shared-key-note"
            >
                Usage is per API key. If production and a development machine
                use the same key, the generations made on the other side appear
                here as positive differences (Pixelforge minus ours). They are
                not hidden. Pixelforge bills a generation on the day it
                completed.
            </div>

            <Deferred data="reconciliation">
                <template #fallback>
                    <p class="text-sm text-muted-foreground">
                        Asking Pixelforge for its usage...
                    </p>
                </template>

                <template v-if="reconciliation">
                    <p
                        v-if="reconciliation.status === 'unavailable'"
                        class="rounded-md border border-destructive/50 p-3 text-sm"
                        data-test="reconciliation-unavailable"
                    >
                        Reconciliation skipped: {{ reconciliation.reason }}
                        Not asking again before
                        {{ when(reconciliation.retry_at) }}.
                    </p>

                    <template v-else>
                        <p class="text-sm" data-test="reconciliation-summary">
                            <Badge
                                :variant="
                                    reconciliation.matches
                                        ? 'default'
                                        : 'destructive'
                                "
                            >
                                {{
                                    reconciliation.matches
                                        ? 'Matches'
                                        : `${reconciliation.mismatched_days} day(s) differ`
                                }}
                            </Badge>
                        </p>
                        <label class="flex items-center gap-2 text-sm">
                            <input
                                v-model="showEmptyReconciliationDays"
                                type="checkbox"
                                data-test="toggle-empty-reconciliation-days"
                            />
                            Show empty days
                        </label>
                        <ScrollTable>
                            <table
                                class="w-full text-sm tabular-nums"
                                data-test="reconciliation-days"
                            >
                                <thead class="bg-muted/50 text-left">
                                    <tr>
                                        <th class="p-2">Day</th>
                                        <th class="p-2">Pixelforge cost</th>
                                        <th class="p-2">Our cost</th>
                                        <th class="p-2">Difference</th>
                                        <th class="p-2">Pixelforge gens</th>
                                        <th class="p-2">Our gens</th>
                                        <th class="p-2">Difference</th>
                                        <th class="p-2">Pixelforge tokens</th>
                                        <th class="p-2">Our tokens</th>
                                        <th class="p-2">Difference</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="row in reconciliationRows"
                                        :key="row.date ?? 'total'"
                                        class="border-t"
                                        :class="[
                                            row.matches
                                                ? ''
                                                : 'bg-destructive/10',
                                            row.date === null
                                                ? 'font-medium'
                                                : '',
                                        ]"
                                        data-test="reconciliation-row"
                                        :data-matches="row.matches"
                                    >
                                        <td class="p-2 whitespace-nowrap">
                                            {{ row.date ?? 'Total' }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.cost.pixelforge }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.cost.ours }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.cost.difference }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.generations.pixelforge }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.generations.ours }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.generations.difference }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.tokens.pixelforge }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.tokens.ours }}
                                        </td>
                                        <td class="p-2">
                                            {{ row.tokens.difference }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </ScrollTable>
                        <p
                            v-if="hiddenReconciliationDays > 0"
                            class="text-xs text-muted-foreground"
                            data-test="hidden-reconciliation-days"
                        >
                            {{ hiddenReconciliationDays }} empty day(s) hidden.
                            Days that differ are never hidden.
                        </p>
                    </template>
                </template>
            </Deferred>
        </section>
    </div>
</template>
