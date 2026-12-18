<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import FormField from '@/Components/Asaci/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { cardClass, inputClass, money, primaryButton, secondaryButton } from '@/utils/asaci';

const props = defineProps({
    balance: { type: Number, default: null },
    accounts: { type: Array, default: () => [] },
    withdrawals: { type: Array, default: () => [] },
    operators: { type: Array, default: () => [] },
    max_accounts: { type: Number, default: 5 },
    error: { type: String, default: null },
});

const page = usePage();

/* Retrait ---------------------------------------------------------------- */
const withdrawal = useForm({ payout_account_id: props.accounts[0]?.id ?? '', amount: null });
watch(
    () => props.accounts,
    (accounts) => {
        if (!accounts.some((account) => account.id === withdrawal.payout_account_id)) withdrawal.payout_account_id = accounts[0]?.id ?? '';
    },
);
const tooMuch = computed(() => props.balance != null && Number(withdrawal.amount) > props.balance);
const canWithdraw = computed(() => props.balance > 0 && props.accounts.length > 0);

function withdraw() {
    withdrawal.post(route('commissions.withdrawals.store'), {
        preserveScroll: true,
        onSuccess: () => withdrawal.reset('amount'),
    });
}

/* Moyens de reversement ------------------------------------------------- */
const TYPES = [
    { value: 'MOBILE_MONEY', label: 'Mobile Money', description: 'Orange, MTN, Moov, Wave' },
    { value: 'BANK', label: 'Virement bancaire', description: 'Compte en banque' },
];
const adding = ref(false);
const account = useForm({ type: 'MOBILE_MONEY', operator: props.operators[0]?.value ?? '', phone_number: '', bank_name: '', account_number: '', holder_name: '' });
const canAdd = computed(() => props.accounts.length < props.max_accounts);

function addAccount() {
    account.post(route('commissions.accounts.store'), {
        preserveScroll: true,
        onSuccess: () => {
            account.reset();
            adding.value = false;
        },
    });
}

const { confirm } = useConfirm();
const removing = ref('');
async function removeAccount(item) {
    const ok = await confirm({
        title: 'Retirer le moyen de reversement',
        message: `${item.label} · ${item.detail} ne pourra plus recevoir de retrait. Les retraits déjà demandés ne changent pas.`,
        confirmLabel: 'Retirer',
        variant: 'danger',
    });
    if (!ok) return;
    removing.value = item.id;
    router.delete(route('commissions.accounts.destroy', item.id), { preserveScroll: true, onFinish: () => (removing.value = '') });
}

/* Historique ------------------------------------------------------------- */
const STATUS_TONES = {
    PENDING: 'bg-amber-50 text-amber-800',
    PROCESSING: 'bg-sky-50 text-sky-700',
    PAID: 'bg-emerald-50 text-emerald-700',
    COMPLETED: 'bg-emerald-50 text-emerald-700',
    SUCCESS: 'bg-emerald-50 text-emerald-700',
    FAILED: 'bg-red-50 text-red-700',
    REJECTED: 'bg-red-50 text-red-700',
};

const breadcrumbs = [{ label: 'Finances' }, { label: 'Mes commissions', href: '/commissions' }, { label: 'Retrait de commissions' }];
</script>

<template>
    <DashboardLayout>
        <Head title="Retrait de commissions" />

        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Retrait de commissions" />
        </template>

        <div class="space-y-5">
            <p class="text-sm text-slate-600">Solde du portefeuille ASACI du cabinet, à reverser sur Mobile Money ou en banque.</p>

            <p v-if="error" class="rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-700" role="alert">{{ error }}</p>

            <div class="grid gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <!-- Solde -->
                <div class="flex flex-col justify-between gap-6 rounded-xl bg-slate-900 p-6 text-white">
                    <div>
                        <p class="text-sm text-slate-300">Solde disponible</p>
                        <p class="mt-3 text-3xl font-semibold tracking-tight tabular-nums">{{ balance == null ? '—' : money(balance) }}</p>
                        <p class="mt-2 text-sm text-slate-400">Net des commissions non encore payées, moins les retraits en cours ou versés.</p>
                    </div>
                    <Link :href="route('commissions.index')" class="text-sm font-medium text-slate-300 hover:text-white">Voir le détail des commissions →</Link>
                </div>

                <!-- Demande de retrait -->
                <form :class="cardClass" @submit.prevent="withdraw">
                    <h2 class="text-sm font-semibold text-slate-900">Retirer des commissions</h2>
                    <p class="mt-1 text-sm text-slate-500">Le retrait est enregistré en attente par la plateforme ASACI, qui le verse sur le moyen choisi.</p>

                    <p v-if="!accounts.length && !error" class="mt-5 rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-950">Ajoutez d’abord un moyen de reversement, ci-dessous.</p>
                    <div v-else-if="accounts.length" class="mt-5 space-y-4">
                        <fieldset>
                            <legend class="mb-2 text-sm font-medium text-slate-700">Vers</legend>
                            <div class="grid gap-2">
                                <label
                                    v-for="item in accounts"
                                    :key="item.id"
                                    class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5"
                                    :class="withdrawal.payout_account_id === item.id ? 'border-slate-900 bg-slate-50' : 'border-slate-200 hover:bg-slate-50'"
                                >
                                    <input v-model="withdrawal.payout_account_id" type="radio" name="payout_account_id" :value="item.id" class="mt-0.5 accent-slate-900" />
                                    <span class="min-w-0">
                                        <span class="block text-sm font-medium text-slate-900">{{ item.label }} · {{ item.detail }}</span>
                                        <span class="block text-xs text-slate-500">{{ item.holder }}</span>
                                    </span>
                                </label>
                            </div>
                            <p v-if="withdrawal.errors.payout_account_id" class="mt-1 text-sm text-red-600">{{ withdrawal.errors.payout_account_id }}</p>
                        </fieldset>
                        <div>
                            <div class="mb-1 flex items-baseline justify-between gap-3">
                                <span class="text-sm font-medium text-slate-700">Montant (FCFA)</span>
                                <button v-if="balance > 0" type="button" class="text-sm font-medium text-slate-600 hover:text-slate-900" @click="withdrawal.amount = balance">Tout le solde</button>
                            </div>
                            <input v-model.number="withdrawal.amount" type="number" min="1" :max="balance ?? undefined" step="1" inputmode="numeric" aria-label="Montant" :class="inputClass" />
                            <p v-if="withdrawal.errors.amount || tooMuch" class="mt-1 text-sm text-red-600">{{ withdrawal.errors.amount || 'Le montant dépasse le solde disponible.' }}</p>
                        </div>
                        <p v-if="withdrawal.errors.withdrawal" class="text-sm text-red-600" role="alert">{{ withdrawal.errors.withdrawal }}</p>
                        <button type="submit" :class="primaryButton" :disabled="withdrawal.processing || !canWithdraw || !withdrawal.amount || tooMuch">
                            {{ withdrawal.processing ? 'Demande en cours…' : withdrawal.amount && !tooMuch ? `Retirer ${money(withdrawal.amount)}` : 'Demander le retrait' }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- Moyens de reversement -->
            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="flex items-baseline justify-between gap-3 border-b border-slate-200 px-5 py-3">
                    <h2 class="text-sm font-semibold text-slate-900">Moyens de reversement</h2>
                    <span class="text-xs text-slate-500">{{ accounts.length }} / {{ max_accounts }}</span>
                </div>
                <p v-if="page.props.errors?.account_delete" class="border-b border-slate-100 px-5 py-3 text-sm text-red-600" role="alert">{{ page.props.errors.account_delete }}</p>
                <ul v-if="accounts.length" class="divide-y divide-slate-100">
                    <li v-for="item in accounts" :key="item.id" class="flex items-center gap-3 px-5 py-3">
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-medium text-slate-900">{{ item.label }} <span class="font-mono tabular-nums text-slate-600">{{ item.detail }}</span></p>
                            <p class="truncate text-slate-500">{{ item.holder }}</p>
                        </div>
                        <button type="button" class="text-sm font-medium text-slate-500 hover:text-red-600" :disabled="removing === item.id" @click="removeAccount(item)">
                            {{ removing === item.id ? 'Retrait…' : 'Retirer' }}
                        </button>
                    </li>
                </ul>

                <div class="border-t border-slate-100 p-5">
                    <button v-if="!adding" type="button" :class="secondaryButton" :disabled="!canAdd || !!error" @click="adding = true">+ Ajouter un moyen de reversement</button>
                    <p v-if="!canAdd" class="mt-2 text-xs text-slate-500">Cinq moyens au plus : retirez-en un pour en ajouter un autre.</p>

                    <form v-if="adding" class="space-y-4" @submit.prevent="addAccount">
                        <fieldset>
                            <div class="grid gap-2 sm:grid-cols-2">
                                <label
                                    v-for="type in TYPES"
                                    :key="type.value"
                                    class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5"
                                    :class="account.type === type.value ? 'border-slate-900 bg-slate-50' : 'border-slate-200 hover:bg-slate-50'"
                                >
                                    <input v-model="account.type" type="radio" name="type" :value="type.value" class="mt-0.5 accent-slate-900" />
                                    <span class="min-w-0">
                                        <span class="block text-sm font-medium text-slate-900">{{ type.label }}</span>
                                        <span class="block text-xs text-slate-500">{{ type.description }}</span>
                                    </span>
                                </label>
                            </div>
                            <p v-if="account.errors.type" class="mt-1 text-sm text-red-600">{{ account.errors.type }}</p>
                        </fieldset>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <template v-if="account.type === 'MOBILE_MONEY'">
                                <FormField label="Opérateur" :error="account.errors.operator">
                                    <select v-model="account.operator" :class="inputClass">
                                        <option v-for="operator in operators" :key="operator.value" :value="operator.value">{{ operator.label }}</option>
                                    </select>
                                </FormField>
                                <FormField label="Numéro" :error="account.errors.phone_number">
                                    <input v-model="account.phone_number" type="tel" inputmode="tel" placeholder="07 00 00 00 00" :class="inputClass" />
                                </FormField>
                            </template>
                            <template v-else>
                                <FormField label="Banque" :error="account.errors.bank_name">
                                    <input v-model="account.bank_name" type="text" :class="inputClass" />
                                </FormField>
                                <FormField label="Numéro de compte (RIB)" :error="account.errors.account_number">
                                    <input v-model="account.account_number" type="text" :class="[inputClass, 'font-mono uppercase']" />
                                </FormField>
                            </template>
                            <FormField label="Titulaire" :error="account.errors.holder_name" class="sm:col-span-2">
                                <input v-model="account.holder_name" type="text" placeholder="Nom du titulaire du compte" :class="inputClass" />
                            </FormField>
                        </div>
                        <p v-if="account.errors.account" class="text-sm text-red-600" role="alert">{{ account.errors.account }}</p>
                        <div class="flex gap-2">
                            <button type="submit" :class="primaryButton" :disabled="account.processing">{{ account.processing ? 'Ajout…' : 'Ajouter' }}</button>
                            <button type="button" class="px-3 text-sm font-medium text-slate-600 hover:text-slate-900" @click="adding = false">Annuler</button>
                        </div>
                    </form>
                </div>
            </section>

            <!-- Historique -->
            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="border-b border-slate-200 px-5 py-3">
                    <h2 class="text-sm font-semibold text-slate-900">Retraits</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left font-medium text-slate-600">Retrait</th>
                                <th class="hidden px-4 py-3 text-left font-medium text-slate-600 md:table-cell">Vers</th>
                                <th class="px-4 py-3 text-right font-medium text-slate-600">Montant</th>
                                <th class="px-4 py-3 text-left font-medium text-slate-600">Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in withdrawals" :key="row.id" class="border-b border-slate-100 last:border-0">
                                <td class="px-4 py-3">
                                    <p class="font-medium text-slate-900">{{ row.reference }}</p>
                                    <p class="text-xs tabular-nums text-slate-500">{{ row.requested_at ? formatDate(row.requested_at) : '—' }}</p>
                                </td>
                                <td class="hidden px-4 py-3 md:table-cell" :class="row.account ? 'text-slate-700' : 'text-slate-400'">{{ row.account ?? 'Moyen retiré' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-slate-900">{{ money(row.amount) }}</td>
                                <td class="px-4 py-3">
                                    <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-medium" :class="STATUS_TONES[row.status] ?? 'bg-slate-100 text-slate-700'">{{ row.status_label }}</span>
                                </td>
                            </tr>
                            <tr v-if="!withdrawals.length">
                                <td colspan="4" class="px-4 py-10 text-center">
                                    <p class="text-sm font-medium text-slate-900">Aucun retrait</p>
                                    <p class="mt-1 text-sm text-slate-500">Les retraits demandés apparaissent ici avec leur statut.</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </DashboardLayout>
</template>
