<script setup lang="ts">
import {
    ArrowDownLeft,
    ArrowUpRight,
    Plus,
    ChevronLeft,
} from 'lucide-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

const props = defineProps<{ endpoint: string }>();
type Kind = 'income' | 'cost';
type Category = { id: number; name: string };
type Row = {
    id: number;
    title: string;
    type: Kind;
    amount: string;
    currency: string;
    occurred_at: string;
    category: Category | null;
};
type Dashboard = {
    today: string;
    currency: string;
    currencies: string[];
    categories: Record<Kind, Category[]>;
    totals: Record<string, Record<Kind, number>>;
    rows: Row[];
    more: boolean;
};
const dashboard = ref<Dashboard>();
const form = reactive({
    type: 'cost' as Kind,
    amount: '',
    currency: '',
    category_id: 0,
    title: '',
    occurred_at: '',
});
const screen = ref<'home' | 'history' | 'add'>('home');
const busy = ref(false);
const error = ref('');
const page = ref(1);
let launch = '';
const totals = computed(
    () => dashboard.value?.totals[form.currency] ?? { cost: 0, income: 0 },
);
function money(amount: number, currency = form.currency) {
    return (
        amount.toLocaleString(undefined, { maximumFractionDigits: 2 }) +
        ' ' +
        currency.toUpperCase()
    );
}
function choose(kind: Kind) {
    form.type = kind;
    form.category_id = dashboard.value?.categories[kind][0]?.id ?? 0;
}
async function request(next = 1, save = false) {
    if (busy.value) {
        return;
    }

    busy.value = true;
    error.value = '';

    try {
        const headers = {
            Authorization: 'Bearer ' + launch,
            Accept: 'application/json',
            'Content-Type': 'application/json',
        };

        if (save) {
            const result = await fetch(props.endpoint, {
                method: 'POST',
                headers,
                body: JSON.stringify(form),
            });

            if (!result.ok) {
                throw new Error(
                    result.status === 422
                        ? (await result.json()).message
                        : 'Could not save. Check history before retrying.',
                );
            }

            form.title = '';
            form.amount = '';
            screen.value = 'home';
            dashboard.value = undefined;
        }

        const response = await fetch(props.endpoint + '?page=' + next, {
            headers,
            cache: 'no-store',
        });

        if (response.status === 403) {
            throw new Error(
                'Check your verified account, Telegram connection and Vault settings in CashPilot.',
            );
        }

        if (response.status === 401) {
            throw new Error(
                'Reopen CashPilot from the Telegram bot to sign in.',
            );
        }

        if (!response.ok) {
            throw new Error('Unable to load transactions.');
        }

        const data = await response.json();

        if (next === 1) {
            dashboard.value = data;
            form.currency = form.currency || data.currency;
            form.occurred_at = data.today;
            choose(form.type);
        } else if (dashboard.value) {
            dashboard.value.rows.push(...data.rows);
            dashboard.value.more = data.more;
        }

        page.value = next;
    } catch (reason) {
        error.value =
            reason instanceof Error ? reason.message : 'Connection failed.';
    } finally {
        busy.value = false;
    }
}
onMounted(() => {
    const app = (
        window as Window & {
            Telegram?: {
                WebApp: {
                    initData: string;
                    ready: () => void;
                    expand: () => void;
                };
            };
        }
    ).Telegram?.WebApp;
    app?.ready();
    launch = app?.initData ?? '';

    if (!launch) {
        error.value = 'Open CashPilot from your linked Telegram bot.';

        return;
    }

    app?.expand();
    void request();
});
</script>
<template>
    <main
        class="min-h-dvh bg-[#f3f6fa] text-slate-950 dark:bg-slate-950 dark:text-white"
        dir="ltr"
    >
        <section class="mx-auto max-w-lg px-5 pt-6 pb-12">
            <header class="mb-6 flex items-center gap-3">
                <button
                    v-if="screen !== 'home'"
                    aria-label="Back"
                    :disabled="busy"
                    @click="
                        screen = 'home';
                        error = '';
                    "
                >
                    <ChevronLeft />
                </button>
                <h1 class="text-xl font-bold tracking-tight">
                    {{
                        screen === 'home'
                            ? 'CashPilot'
                            : screen === 'add'
                              ? 'New transaction'
                              : 'Transaction history'
                    }}
                </h1>
            </header>
            <p
                v-if="error"
                role="alert"
                class="mb-4 rounded-xl bg-rose-100 p-4 text-rose-900"
            >
                {{ error }}
            </p>
            <button v-if="error && launch && !dashboard" @click="request()">
                Retry
            </button>
            <p v-if="busy && !dashboard">Loading transactions…</p>
            <template v-if="dashboard">
                <template v-if="screen === 'home'">
                    <div
                        class="rounded-3xl bg-gradient-to-br from-indigo-700 to-indigo-950 p-6 text-white"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-sm text-indigo-100"
                                >Net this month</span
                            >
                            <select
                                v-model="form.currency"
                                aria-label="Dashboard currency"
                                class="rounded-lg bg-indigo-800 p-2 text-sm uppercase"
                            >
                                <option
                                    v-for="code in dashboard.currencies"
                                    :key="code"
                                    :value="code"
                                >
                                    {{ code.toUpperCase() }}
                                </option>
                            </select>
                        </div>
                        <p
                            class="my-5 text-3xl font-semibold tracking-tight break-words"
                        >
                            {{ money((totals.income - totals.cost) / 100) }}
                        </p>
                        <div class="grid grid-cols-2 gap-3 text-sm">
                            <div>
                                <p class="text-emerald-200">Income</p>
                                {{ money(totals.income / 100) }}
                            </div>
                            <div>
                                <p class="text-orange-200">Expenses</p>
                                {{ money(totals.cost / 100) }}
                            </div>
                        </div>
                    </div>
                    <button class="primary my-5" @click="screen = 'add'">
                        <Plus :size="19" />Add transaction
                    </button>
                    <div class="flex justify-between py-3">
                        <h2 class="font-semibold">Recent transactions</h2>
                        <button
                            class="text-indigo-500"
                            @click="screen = 'history'"
                        >
                            See all
                        </button>
                    </div>
                </template>
                <form
                    v-if="screen === 'add'"
                    class="space-y-4"
                    @submit.prevent="request(1, true)"
                >
                    <div class="flex gap-2">
                        <button
                            v-for="kind in ['cost', 'income'] as const"
                            :key="kind"
                            type="button"
                            class="flex-1 rounded-xl border p-3 aria-pressed:bg-indigo-600 aria-pressed:text-white"
                            :aria-pressed="form.type === kind"
                            @click="choose(kind)"
                        >
                            {{ kind === 'cost' ? 'Expense' : 'Income' }}
                        </button>
                    </div>
                    <div class="flex gap-3">
                        <label class="min-w-0 flex-1"
                            >Amount<input
                                v-model="form.amount"
                                required
                                type="number"
                                step="0.01"
                                min="0.01"
                                inputmode="decimal"
                                placeholder="0.00"
                        /></label>
                        <label
                            >Currency<select v-model="form.currency">
                                <option
                                    v-for="code in dashboard.currencies"
                                    :key="code"
                                    :value="code"
                                >
                                    {{ code.toUpperCase() }}
                                </option>
                            </select></label
                        >
                    </div>
                    <label
                        >Title<input
                            v-model.trim="form.title"
                            required
                            maxlength="255"
                            placeholder="e.g. Lunch"
                    /></label>
                    <label
                        >Category<select v-model="form.category_id" required>
                            <option
                                v-for="category in dashboard.categories[
                                    form.type
                                ]"
                                :key="category.id"
                                :value="category.id"
                            >
                                {{ category.name }}
                            </option>
                        </select></label
                    >
                    <p v-if="!form.category_id">
                        Create a category in CashPilot first.
                    </p>
                    <label
                        >Date<input
                            v-model="form.occurred_at"
                            type="date"
                            required
                    /></label>
                    <button
                        class="primary"
                        :disabled="busy || !form.category_id"
                    >
                        {{ busy ? 'Saving…' : 'Save transaction' }}
                    </button>
                </form>
                <div
                    v-else
                    class="divide-y divide-slate-200 rounded-2xl bg-white px-4 dark:divide-slate-700 dark:bg-slate-900"
                >
                    <p v-if="!dashboard.rows.length" class="py-6 text-center">
                        No transactions yet
                    </p>
                    <div
                        v-for="row in screen === 'home'
                            ? dashboard.rows.slice(0, 5)
                            : dashboard.rows"
                        :key="row.id"
                        class="flex items-center gap-3 py-4"
                    >
                        <ArrowDownLeft
                            v-if="row.type === 'income'"
                            class="shrink-0 text-emerald-500"
                        /><ArrowUpRight
                            v-else
                            class="shrink-0 text-orange-500"
                        />
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">{{ row.title }}</p>
                            <p class="text-xs opacity-70">
                                {{ row.category?.name }} · {{ row.occurred_at }}
                            </p>
                        </div>
                        <span
                            class="max-w-[48%] text-right text-sm font-semibold break-words"
                            :class="{
                                'text-emerald-600': row.type === 'income',
                            }"
                            >{{ row.type === 'income' ? '+' : '−'
                            }}{{
                                money(Number(row.amount), row.currency)
                            }}</span
                        >
                    </div>
                    <button
                        v-if="screen === 'history' && dashboard.more"
                        :disabled="busy"
                        class="w-full py-4"
                        @click="request(page + 1)"
                    >
                        {{ busy ? 'Loading…' : 'Load more' }}
                    </button>
                </div>
            </template>
        </section>
    </main>
</template>
<style scoped>
.primary {
    display: flex;
    width: 100%;
    justify-content: center;
    align-items: center;
    gap: 0.5rem;
    background: #4f46e5;
    color: white;
    font-weight: 600;
    border-radius: 1rem;
    padding: 1rem;
}
label {
    display: block;
    font-size: 0.875rem;
}
input,
label select {
    display: block;
    width: 100%;
    margin-top: 0.4rem;
    padding: 0.8rem;
    border: 1px solid #94a3b8;
    border-radius: 0.8rem;
    font-size: 1rem;
    background: transparent;
}
option {
    background: white;
    color: #101827;
}
button:disabled {
    opacity: 0.55;
}
</style>
