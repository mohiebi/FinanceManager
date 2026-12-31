<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, ChevronDown, ScanSearch } from 'lucide-vue-next';
import { ref, shallowRef, watchEffect } from 'vue';
import { useI18n } from 'vue-i18n';
import { useVault } from '@/composables/useVault';
import { formatAppDate } from '@/lib/date';
import { intlLocale, localizeDigits } from '@/lib/locale';
import { formatCurrencyDisplay } from '@/lib/money';
import type { CurrencyCode } from '@/lib/money';
import { detectLeaks, ninetyDayStart } from '@/lib/moneyLeaks';
import type { Expense, Finding } from '@/lib/moneyLeaks';
import { index as transactions } from '@/routes/transactions';
import type { Encrypted } from '@/types/vault';

type Cost = {
    id: number;
    title: Encrypted<string>;
    amount: Encrypted<string>;
    currency: CurrencyCode;
    category_id: number | null;
    category: { name: string } | null;
    occurred_at: string;
};

const props = defineProps<{
    costs: Cost[];
    amounts: Map<number, number>;
    currency: CurrencyCode;
    calendar: string;
    from: string;
    to: string;
}>();
defineEmits<{ extend: [from: string] }>();

const { t, locale } = useI18n();
const { trackKey, revealAsync, unlocked, isArmed } = useVault();
const findings = shallowRef<Finding[] | null>(null);
const failed = ref(false);
const expanded = shallowRef<Finding | null>(null);
const visible = ref(3);

watchEffect(async (onCleanup) => {
    trackKey();
    let active = true;
    onCleanup(() => {
        active = false;
    });
    findings.value = null;
    expanded.value = null;
    visible.value = 3;
    failed.value = false;
    const { costs, amounts, from, to } = props;

    if (isArmed() && !unlocked.value) {
        failed.value = true;

        return;
    }

    const fallback = t('finance.categories.uncategorized');

    try {
        const rows = await Promise.all(
            costs.map(async (row): Promise<Expense> => {
                const title = await revealAsync<string>(
                    row.title,
                    'transactions',
                );
                const original = Number(
                    await revealAsync<string>(
                        row.amount,
                        'transactions',
                        'decimal',
                    ),
                );
                const amount = amounts.get(row.id);

                if (
                    title === undefined ||
                    !Number.isFinite(original) ||
                    amount === undefined ||
                    !Number.isFinite(amount) ||
                    (original > 0 && amount === 0)
                ) {
                    throw new Error();
                }

                return {
                    id: row.id,
                    title,
                    original,
                    amount,
                    currency: row.currency,
                    category: row.category?.name ?? fallback,
                    categoryId: row.category_id,
                    date: row.occurred_at,
                };
            }),
        );

        if (active) {
            findings.value = detectLeaks(rows, from, to);
        }
    } catch {
        if (active) {
            failed.value = true;
        }
    }
});

function money(amount: number, currency = props.currency) {
    return formatCurrencyDisplay(amount, currency, intlLocale(locale.value));
}

function digits(value: number) {
    return localizeDigits(value, locale.value);
}
</script>

<template>
    <section
        class="mx-[18px] mt-[18px] rounded-[16px] bg-[#1a1a1a] p-5 text-sm text-white ring-1 ring-white/10"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-base font-semibold">
                <ScanSearch class="size-5 text-[#02cd86]" />
                {{ t('leaks.title') }}
                <span
                    v-if="findings?.length"
                    class="rounded-full bg-amber-400/10 px-2 text-xs text-amber-300"
                    >{{ digits(findings.length) }}</span
                >
            </h2>
            <button
                v-if="from > ninetyDayStart(to)"
                type="button"
                class="rounded-full bg-white/5 px-3 py-2 text-xs font-medium text-[#02cd86] hover:bg-white/10"
                @click="$emit('extend', ninetyDayStart(to))"
            >
                {{ t('leaks.extend') }}
            </button>
        </div>
        <p class="mt-2 text-xs leading-5 text-white/60">
            {{ t('leaks.scope') }}
        </p>
        <p v-if="failed" class="mt-3 text-amber-300">
            {{ t('leaks.unavailable') }}
        </p>
        <div
            v-else-if="!findings"
            aria-busy="true"
            class="mt-3 h-14 animate-pulse rounded-xl bg-white/5"
        />
        <p v-else-if="findings.length === 0" class="mt-3 text-white/80">
            {{ t('leaks.empty') }}
        </p>
        <template v-else>
            <article
                v-for="finding in findings.slice(0, visible)"
                :key="finding.kind + '-' + finding.rows[0].id"
                class="mt-3 border-t border-white/10 pt-3"
            >
                <button
                    type="button"
                    class="flex w-full items-center justify-between gap-2 text-start"
                    :aria-expanded="expanded === finding"
                    @click="expanded = expanded === finding ? null : finding"
                >
                    <span class="min-w-0">
                        <span
                            class="block text-xs font-medium text-amber-300"
                            >{{ t('leaks.' + finding.kind) }}</span
                        >
                        <span class="mt-1 block truncate font-semibold">{{
                            finding.label
                        }}</span>
                    </span>
                    <span class="flex shrink-0 items-center gap-2">
                        <bdi class="font-semibold tabular-nums">{{
                            money(finding.amount)
                        }}</bdi>
                        <ChevronDown
                            class="size-4 text-white/60 transition-transform"
                            :class="{ 'rotate-180': expanded === finding }"
                        />
                    </span>
                </button>
                <p class="mt-2 text-xs leading-5 text-white/70">
                    {{
                        t('leaks.' + finding.kind + '_reason', {
                            count: digits(finding.rows.length),
                            percent: digits(finding.percent ?? 0),
                            days: digits(finding.days ?? 0),
                        })
                    }}
                </p>
                <div
                    v-if="expanded === finding"
                    class="mt-3 rounded-xl bg-black/20 p-3"
                >
                    <p class="mb-2 text-sm text-[#02cd86]">
                        {{ t('leaks.' + finding.kind + '_action') }}
                    </p>
                    <ul
                        class="max-h-64 divide-y divide-white/5 overflow-y-auto"
                    >
                        <li v-for="row in finding.rows" :key="row.id">
                            <Link
                                :href="
                                    transactions({
                                        query: {
                                            type: 'cost',
                                            from: row.date,
                                            to: row.date,
                                            category: row.categoryId ?? 'none',
                                            currency,
                                        },
                                    })
                                "
                                class="flex flex-wrap items-center justify-between gap-2 py-2 hover:text-[#02cd86]"
                            >
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate">{{
                                        row.title || row.category
                                    }}</span>
                                    <bdi class="text-xs text-white/60">{{
                                        formatAppDate(row.date, calendar)
                                    }}</bdi>
                                </span>
                                <span class="text-end">
                                    <bdi class="block">{{
                                        money(row.amount)
                                    }}</bdi>
                                    <bdi
                                        v-if="row.currency !== currency"
                                        class="text-xs text-white/60"
                                        >{{
                                            money(row.original, row.currency)
                                        }}</bdi
                                    >
                                </span>
                                <ArrowUpRight
                                    class="size-4"
                                    :aria-label="t('leaks.open')"
                                />
                            </Link>
                        </li>
                    </ul>
                </div>
            </article>
            <button
                v-if="visible < findings.length"
                type="button"
                class="mt-4 text-[#02cd86] hover:underline"
                @click="visible += 5"
            >
                {{ t('leaks.more') }}
            </button>
        </template>
    </section>
</template>
