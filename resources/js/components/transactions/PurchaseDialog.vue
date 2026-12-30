<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { ShoppingBag } from 'lucide-vue-next';
import { ref, computed, watch, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    Dialog,
    DialogTrigger,
    DialogTitle,
    DialogContent,
    DialogDescription,
} from '@/components/ui/dialog';
import { useAmountMask } from '@/composables/useAmountMask';
import { useVault } from '@/composables/useVault';
import { formatAppDate } from '@/lib/date';
import { intlLocale, localizeDigits } from '@/lib/locale';
import { convert, formatCurrencyDisplay } from '@/lib/money';
import type { Rates, CurrencyCode } from '@/lib/money';
import { parsePrice, simulate } from '@/lib/purchase';
import type { PurchasePlan } from '@/lib/purchase';
import { purchasePlan } from '@/routes';
import type { Encrypted } from '@/types/vault';

type Amount = Encrypted<number | string>;
type Payload = {
    days: number;
    available: boolean;
    rates: Rates;
    rows: {
        kind: 'income' | 'cost' | 'bill';
        future: string | null;
        amount: Amount;
        currency: CurrencyCode;
    }[];
    goals: {
        title: Encrypted<string>;
        target: Amount;
        holdings: Amount[];
        price: number;
        days: number;
    }[];
};

const props = defineProps<{ currency: CurrencyCode; calendar: string }>();
const { t, locale } = useI18n();
const { masked } = useAmountMask();
const { revealAsync, unlocked, isArmed } = useVault();
const open = ref(false);
const input = ref('');
const failed = ref(false);
const retry = ref(0);
const plan = shallowRef<PurchasePlan | null>(null);
const http = useHttp<Record<string, never>, Payload>({});
const price = computed(() =>
    parsePrice(input.value, props.currency, locale.value),
);
const result = computed(() =>
    plan.value && price.value !== null
        ? simulate(plan.value, price.value)
        : null,
);
const breakdown = ['balance', 'bills', 'reserve', 'limit'] as const;

function money(value: number) {
    return formatCurrencyDisplay(
        value,
        props.currency,
        intlLocale(locale.value),
    );
}

async function resolvePlan(
    data: Payload,
    currency: CurrencyCode,
): Promise<PurchasePlan> {
    if (!data.available) {
        throw new Error();
    }

    const rows = await Promise.all(
        data.rows.map(async (row) => {
            const raw = await revealAsync<string | number>(
                row.amount,
                row.kind === 'bill' ? 'bills' : 'transactions',
                'decimal',
            );

            if (raw === undefined || !Number.isFinite(Number(raw))) {
                throw new Error();
            }

            return {
                ...row,
                amount: convert(raw, row.currency, currency, data.rates),
            };
        }),
    );
    const goals = await Promise.all(
        data.goals.map(async (goal) => {
            const title = await revealAsync<string>(
                goal.title,
                'savings_goals',
            );
            const target = Number(
                await revealAsync<string | number>(
                    goal.target,
                    'savings_goals',
                    'quantity',
                ),
            );
            const holdings = await Promise.all(
                goal.holdings.map(async (value) =>
                    Number(
                        await revealAsync<string | number>(
                            value,
                            'investments',
                            'decimal',
                        ),
                    ),
                ),
            );

            if (
                title === undefined ||
                !Number.isFinite(target) ||
                !holdings.every(Number.isFinite)
            ) {
                throw new Error();
            }

            return { ...goal, title, target, holdings };
        }),
    );

    return { days: data.days, available: true, rows, goals };
}

watch(
    [open, () => props.currency, unlocked, masked, retry],
    async ([visible, currency], _, onCleanup) => {
        plan.value = null;
        failed.value = false;

        if (!visible || masked.value) {
            input.value = '';

            return;
        }

        if (isArmed() && !unlocked.value) {
            failed.value = true;

            return;
        }

        let active = true;
        onCleanup(() => {
            active = false;
            http.cancel();
        });

        try {
            const data = await http.get(
                purchasePlan.url({ query: { currency } }),
            );
            const resolved = await resolvePlan(data, currency);

            if (active) {
                plan.value = resolved;
            }
        } catch {
            if (active) {
                failed.value = true;
            }
        }
    },
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger
            class="mt-4 inline-flex items-center gap-2 rounded-full bg-[#02cd86] px-4 py-2.5 text-sm font-semibold text-black transition hover:brightness-110"
        >
            <ShoppingBag class="size-4" />{{ t('purchase.title') }}
        </DialogTrigger>
        <DialogContent class="max-h-[90dvh] overflow-y-auto">
            <DialogTitle class="px-6 text-center text-lg font-semibold">{{
                t('purchase.title')
            }}</DialogTitle>
            <DialogDescription class="text-sm text-white/65">{{
                t('purchase.detail')
            }}</DialogDescription>
            <p v-if="masked">{{ t('purchase.masked') }}</p>
            <template v-else>
                <label class="grid gap-2 text-sm">
                    <span class="flex flex-wrap justify-between gap-1">
                        <span
                            >{{ t('purchase.price') }} ·
                            {{ t('finance.currencies.' + currency) }}</span
                        >
                        <bdi
                            v-if="price !== null"
                            class="font-semibold text-[#02cd86]"
                            >{{ money(price) }}</bdi
                        >
                    </span>
                    <input
                        v-model="input"
                        type="text"
                        dir="ltr"
                        autocomplete="off"
                        maxlength="24"
                        :inputmode="
                            currency === 'toman' ? 'numeric' : 'decimal'
                        "
                        placeholder="0"
                        class="w-full rounded-xl bg-black/25 px-4 py-3 text-xl font-medium tabular-nums ring-1 ring-white/15 focus:ring-[#02cd86] focus:outline-none"
                    />
                </label>
                <p
                    v-if="input && price === null"
                    role="alert"
                    class="text-sm text-amber-300"
                >
                    {{ t('purchase.invalid') }}
                </p>
                <div
                    v-if="failed || (plan && price !== null && !result)"
                    role="alert"
                    class="text-sm text-amber-300"
                >
                    {{ t('purchase.unavailable') }}
                    <button
                        type="button"
                        class="ms-2 underline"
                        @click="retry++"
                    >
                        {{ t('purchase.retry') }}
                    </button>
                </div>
                <div
                    v-else-if="!plan"
                    class="h-28 animate-pulse rounded-xl bg-white/5"
                    aria-busy="true"
                />
                <div
                    v-else-if="result"
                    aria-live="polite"
                    class="grid gap-4 text-sm"
                >
                    <div
                        class="rounded-2xl p-4"
                        :class="
                            result.status === 'fits'
                                ? 'bg-emerald-400/10 text-emerald-300'
                                : result.status === 'tight'
                                  ? 'bg-amber-400/10 text-amber-300'
                                  : 'bg-red-400/10 text-red-300'
                        "
                    >
                        <p class="font-semibold">
                            {{ t('purchase.' + result.status) }}
                        </p>
                        <div class="mt-4 grid grid-cols-2 gap-3 text-white">
                            <div
                                v-for="key in ['before', 'after'] as const"
                                :key="key"
                                class="min-w-0"
                            >
                                <p class="text-xs text-white/65">
                                    {{ t('purchase.' + key) }}
                                </p>
                                <bdi
                                    class="mt-1 block text-lg font-semibold wrap-anywhere"
                                    >{{ money(result[key]) }}</bdi
                                >
                            </div>
                        </div>
                        <div
                            v-if="result.before > 0"
                            class="mt-3 h-1.5 overflow-hidden rounded-full bg-white/15"
                        >
                            <div
                                class="h-full rounded-full bg-current transition-all"
                                :style="{
                                    width:
                                        (100 * result.after) / result.before +
                                        '%',
                                }"
                            />
                        </div>
                    </div>
                    <dl class="grid gap-2">
                        <div
                            v-for="key in breakdown"
                            :key="key"
                            class="flex flex-wrap justify-between gap-2"
                        >
                            <dt class="text-white/65">
                                {{ t('purchase.' + key) }}
                            </dt>
                            <dd>
                                <bdi>{{ money(result[key]) }}</bdi>
                            </dd>
                        </div>
                    </dl>
                    <div
                        v-if="result.gap > 0"
                        class="grid gap-2 border-t border-white/10 pt-3"
                    >
                        <p class="text-amber-300">
                            {{ t('purchase.gap') }} ·
                            <bdi>{{ money(result.gap) }}</bdi>
                        </p>
                        <p
                            v-for="(delay, i) in result.delays"
                            :key="i"
                            class="wrap-anywhere"
                        >
                            {{ delay.title }} · {{ t('purchase.delay') }} ·
                            {{ localizeDigits(delay.days, locale) }}
                        </p>
                        <p v-if="result.date">
                            {{ t('purchase.date') }} ·
                            <bdi>{{
                                formatAppDate(result.date, calendar)
                            }}</bdi>
                        </p>
                        <p v-else>{{ t('purchase.no_date') }}</p>
                    </div>
                </div>
                <p class="text-xs leading-5 text-white/55">
                    {{ t('purchase.note') }}
                </p>
            </template>
        </DialogContent>
    </Dialog>
</template>
