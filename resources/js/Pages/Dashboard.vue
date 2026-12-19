<script setup>
import { ref, computed, defineAsyncComponent, onMounted } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import DashboardLayout from "@/Layouts/DashboardLayout.vue";
import ChartSkeleton from "@/Components/ChartSkeleton.vue";
import EmptyState from "@/Components/EmptyState.vue";
import Icon from "@/Components/Icon.vue";
import AreaChart from "@/Components/AreaChart.vue";
import CompanyLogo from "@/Components/CompanyLogo.vue";
import StatusDot from "@/Components/StatusDot.vue";
import { useStatistics } from "@/Composables/useStatistics";
import { formatDate } from "@/utils/formatDate";
import { expiresSoon } from "@/utils/expiresSoon";
import { primaryButton } from "@/utils/asaci";
import { route } from "@/route";

const DashboardCharts = defineAsyncComponent(() => import("@/Components/DashboardCharts.vue"));

const props = defineProps({
    recentContracts: { type: Array, default: () => [] },
    contractsExpiringSoon: { type: Array, default: () => [] },
    todo: {
        type: Object,
        default: () => ({ to_validate: 0, awaiting_payment: 0, failed_payment: 0, expiring: 0 }),
    },
    showProductionExportHint: { type: Boolean, default: false },
});

const page = usePage();
const viewMode = ref("ensemble"); // 'ensemble' | 'detaillé'

const {
    revenusTotaux,
    contratsActifs,
    clients,
    vehicules,
    chartLabels,
    chartContratsParMois,
    chartClientsParMois,
    chartRevenusParMois,
    loading,
    error,
} = useStatistics();

const firstName = computed(() => (page.props.auth?.user?.name || "").split(" ")[0]);

/** 1 870 000 → « 1,87 M » ; en dessous du million, le montant entier. */
function compact(value) {
    const n = Number(value) || 0;
    if (Math.abs(n) >= 1_000_000) {
        return `${(n / 1_000_000).toLocaleString("fr-FR", { maximumFractionDigits: n >= 100_000_000 ? 1 : 2 })} M`;
    }
    return n.toLocaleString("fr-FR");
}
const fcfa = (value) => `${Number(value || 0).toLocaleString("fr-FR")} FCFA`;

const yearTotal = computed(() => chartRevenusParMois.value.reduce((sum, v) => sum + Number(v || 0), 0));
/** Évolution du dernier mois par rapport au précédent ; rien si le mois précédent est vide. */
const monthTrend = computed(() => {
    const values = chartRevenusParMois.value;
    if (values.length < 2) return null;
    const [previous, current] = values.slice(-2).map(Number);
    if (!previous) return null;
    return ((current - previous) / previous) * 100;
});

const todoItems = computed(() => [
    {
        key: "awaiting_payment",
        label: "Paiements en attente",
        hint: "Liens envoyés, pas encore payés",
        icon: "card",
        tone: "bg-amber-50 text-amber-700",
        href: "/encaissements?tab=pending",
    },
    {
        key: "expiring",
        label: "Échéances à 7 jours",
        hint: "À renouveler avec le client",
        icon: "calendar",
        tone: "bg-sky-50 text-sky-700",
        href: "#echeances",
    },
    {
        key: "failed_payment",
        label: "Paiements échoués",
        hint: "Un nouveau lien est à générer",
        icon: "alert",
        tone: "bg-red-50 text-red-700",
        href: "/asaci-requests",
    },
    {
        key: "to_validate",
        label: "Propositions à valider",
        hint: "Prime calculée par ASACI",
        icon: "file",
        tone: "bg-slate-100 text-slate-700",
        href: "/asaci-requests",
    },
]);
const todoTotal = computed(() => todoItems.value.reduce((sum, item) => sum + (props.todo[item.key] || 0), 0));

const summary = computed(() => {
    const parts = [];
    if (props.todo.expiring) {
        parts.push(`${props.todo.expiring} contrat${props.todo.expiring > 1 ? "s arrivent" : " arrive"} à échéance`);
    }
    if (props.todo.awaiting_payment) {
        parts.push(
            `${props.todo.awaiting_payment} client${props.todo.awaiting_payment > 1 ? "s doivent" : " doit"} encore payer`,
        );
    }
    return parts.length ? `Cette semaine : ${parts.join(" et ")}.` : "Rien d'urgent cette semaine.";
});

const statusMap = {
    draft: ["En attente", "wait"],
    validated: ["Validé", "ok"],
    active: ["Actif", "ok"],
    suspended: ["Suspendu", "wait"],
    cancelled: ["Annulé", "bad"],
    expired: ["Expiré", "off"],
};
const status = (value) => statusMap[value] ?? [value ?? "—", "off"];

const avatarTones = [
    "bg-violet-100 text-violet-700",
    "bg-pink-100 text-pink-700",
    "bg-sky-100 text-sky-700",
    "bg-amber-100 text-amber-800",
    "bg-emerald-100 text-emerald-700",
    "bg-rose-100 text-rose-700",
    "bg-indigo-100 text-indigo-700",
];
function initials(name) {
    return (name || "?")
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join("")
        .toUpperCase();
}
function avatarTone(name) {
    const hash = [...(name || "")].reduce((sum, char) => sum + char.charCodeAt(0), 0);
    return avatarTones[hash % avatarTones.length];
}
/** « Toyota Yaris, AB 123 CD 01 » → [« Toyota Yaris », « AB 123 CD 01 »]. */
function vehicleParts(vehicle) {
    if (!vehicle || vehicle === "—") return ["", ""];
    const parts = vehicle.split(", ");
    return parts.length > 1 ? [parts.slice(0, -1).join(", "), parts.at(-1)] : ["", parts[0]];
}

const PRODUCTION_HINT_STORAGE_KEY = "dashboard:production-report-hint-dismissed";
const isProductionHintDismissed = ref(false);
onMounted(() => {
    try {
        isProductionHintDismissed.value = window.localStorage.getItem(PRODUCTION_HINT_STORAGE_KEY) === "1";
    } catch (_) {
        isProductionHintDismissed.value = false;
    }
});
const canViewProduction = computed(() => page.props.auth?.user?.can_view_production ?? false);
const showProductionHint = computed(
    () => canViewProduction.value && props.showProductionExportHint && !isProductionHintDismissed.value,
);
function dismissProductionHint() {
    isProductionHintDismissed.value = true;
    try {
        window.localStorage.setItem(PRODUCTION_HINT_STORAGE_KEY, "1");
    } catch (_) {
        // ignore
    }
}

// Les quatre plus proches d'abord ; le reste se déplie.
const showAllExpiring = ref(false);
const visibleExpiring = computed(() =>
    showAllExpiring.value ? props.contractsExpiringSoon : props.contractsExpiringSoon.slice(0, 4),
);

const card = "rounded-2xl bg-white shadow-[0_0_0_1px_var(--color-slate-200)]";
</script>

<template>
    <DashboardLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
                <div class="min-w-0">
                    <h1 class="text-[28px] sm:text-[30px] leading-tight font-semibold tracking-[-0.035em]">
                        Bonjour{{ firstName ? `, ${firstName}` : "" }}
                    </h1>
                    <p class="mt-1.5 text-[15px] text-slate-600">{{ summary }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <div role="tablist" aria-label="Affichage" class="inline-flex p-[3px] rounded-[11px] bg-slate-100">
                        <button
                            v-for="mode in [
                                ['ensemble', 'Vue d\'ensemble'],
                                ['detaillé', 'Analytique'],
                            ]"
                            :key="mode[0]"
                            type="button"
                            role="tab"
                            :aria-selected="viewMode === mode[0] ? 'true' : 'false'"
                            class="h-[30px] px-3 rounded-lg text-[13px] transition-colors"
                            :class="
                                viewMode === mode[0]
                                    ? 'bg-white text-slate-900 font-medium shadow-[0_1px_2px_rgba(0,0,0,0.08),0_0_0_1px_rgba(0,0,0,0.04)]'
                                    : 'text-slate-600 hover:text-slate-900'
                            "
                            @click="viewMode = mode[0]"
                        >
                            {{ mode[1] }}
                        </button>
                    </div>
                    <Link :href="route('contracts.create')" :class="primaryButton">
                        <Icon name="plus" :stroke="2" />
                        Nouvelle affaire
                    </Link>
                </div>
            </div>
        </template>

        <div class="flex flex-col gap-6 sm:gap-7">
            <p v-if="error" class="rounded-xl bg-amber-50 text-amber-800 px-4 py-3 text-sm">{{ error }}</p>

            <div
                v-if="showProductionHint && viewMode === 'ensemble'"
                class="flex flex-col sm:flex-row sm:items-center gap-3 rounded-2xl bg-slate-50 px-4 py-3.5 shadow-[inset_0_0_0_1px_var(--color-slate-200)]"
            >
                <span class="w-9 h-9 shrink-0 rounded-[10px] bg-white text-slate-700 grid place-items-center shadow-[0_0_0_1px_var(--color-slate-200)]">
                    <Icon name="bars" />
                </span>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium">Nouveau : le rapport de production</p>
                    <p class="text-[13px] text-slate-600">
                        La production par utilisateur, par type de véhicule et par réduction, exportable en Excel.
                    </p>
                </div>
                <div class="flex items-center gap-1">
                    <Link
                        :href="route('reports.production.index')"
                        class="h-8 px-3 inline-flex items-center rounded-lg text-[13px] font-medium text-slate-900 hover:bg-white"
                        >Voir le rapport</Link
                    >
                    <button
                        type="button"
                        class="h-8 px-3 rounded-lg text-[13px] text-slate-500 hover:text-slate-900 hover:bg-white"
                        @click="dismissProductionHint"
                    >
                        Masquer
                    </button>
                </div>
            </div>

            <!-- Vue analytique : les graphiques détaillés -->
            <template v-if="viewMode === 'detaillé'">
                <ChartSkeleton v-if="loading" />
                <DashboardCharts
                    v-else-if="!error"
                    :labels="chartLabels"
                    :contrats-par-mois="chartContratsParMois"
                    :clients-par-mois="chartClientsParMois"
                    :revenus-par-mois="chartRevenusParMois"
                    mode="full"
                />
            </template>

            <template v-else>
                <section class="flex flex-wrap gap-4">
                    <!-- Primes encaissées sur 12 mois -->
                    <div :class="card" class="flex-[2_1_520px] min-w-0 px-5 sm:px-6 pt-5 pb-4">
                        <p class="text-[13px] text-slate-600">Primes TTC · 12 derniers mois</p>
                        <template v-if="loading">
                            <div class="mt-3 h-10 w-48 rounded-lg bg-slate-100 animate-pulse" />
                            <div class="mt-6 h-[200px] rounded-xl bg-slate-50 animate-pulse" />
                        </template>
                        <template v-else>
                            <p class="mt-2 text-[34px] sm:text-[38px] leading-none font-semibold tracking-[-0.035em] tabular-nums">
                                {{ compact(yearTotal) }}
                                <span class="text-base font-medium text-slate-400 tracking-normal">FCFA</span>
                            </p>
                            <p class="mt-2.5 text-[13px] text-slate-600">
                                <template v-if="monthTrend !== null">
                                    <span
                                        class="font-medium"
                                        :class="monthTrend >= 0 ? 'text-brand-primary' : 'text-red-600'"
                                        >{{ monthTrend >= 0 ? "↑" : "↓" }}
                                        {{ Math.abs(monthTrend).toLocaleString("fr-FR", { maximumFractionDigits: 1 }) }} %</span
                                    >
                                    ce mois-ci par rapport au précédent
                                </template>
                                <template v-else>Contrats validés et actifs, par mois de création</template>
                            </p>
                            <AreaChart
                                class="mt-5"
                                :labels="chartLabels"
                                :values="chartRevenusParMois"
                                :format="fcfa"
                                caption="Primes TTC par mois"
                            />
                        </template>
                    </div>

                    <!-- À traiter -->
                    <div :class="card" class="flex-[1_1_300px] min-w-0 px-2.5 pt-4 pb-2.5 flex flex-col">
                        <div class="flex items-baseline justify-between px-3 pb-2">
                            <h2 class="text-[15px] font-semibold">À traiter</h2>
                            <span class="text-xs text-slate-500">
                                {{ todoTotal ? `${todoTotal} élément${todoTotal > 1 ? "s" : ""}` : "Tout est à jour" }}
                            </span>
                        </div>
                        <component
                            :is="item.href.startsWith('#') ? 'a' : Link"
                            v-for="item in todoItems"
                            :key="item.key"
                            :href="item.href"
                            class="group flex items-center gap-3 p-3 rounded-xl hover:bg-slate-50 transition-colors"
                        >
                            <span class="w-9 h-9 shrink-0 rounded-[10px] grid place-items-center" :class="item.tone">
                                <Icon :name="item.icon" :size="17" />
                            </span>
                            <span class="flex-1 min-w-0">
                                <span class="block text-sm font-medium">{{ item.label }}</span>
                                <span class="block text-xs text-slate-500">{{ item.hint }}</span>
                            </span>
                            <span
                                class="text-[15px] font-semibold tabular-nums"
                                :class="todo[item.key] ? 'text-slate-900' : 'text-slate-300'"
                                >{{ todo[item.key] || 0 }}</span
                            >
                            <Icon name="chevronRight" :size="14" class="text-slate-300 group-hover:text-slate-500" />
                        </component>
                    </div>
                </section>

                <!-- Chiffres clés -->
                <section
                    aria-label="Chiffres clés"
                    :class="card"
                    class="grid grid-cols-2 lg:grid-cols-4 overflow-hidden [&>div]:border-slate-100 [&>div:nth-child(odd)]:border-r lg:[&>div:not(:last-child)]:border-r [&>div:nth-child(-n+2)]:border-b lg:[&>div]:border-b-0"
                >
                    <div v-for="kpi in [
                            ['Contrats validés', contratsActifs, null],
                            ['Clients', clients, null],
                            ['Véhicules', vehicules, null],
                            ['Primes TTC cumulées', compact(revenusTotaux), 'FCFA'],
                        ]"
                        :key="kpi[0]"
                        class="px-5 py-4 sm:px-6 sm:py-5"
                    >
                        <p class="text-[13px] text-slate-600">{{ kpi[0] }}</p>
                        <div v-if="loading" class="mt-2.5 h-7 w-20 rounded-md bg-slate-100 animate-pulse" />
                        <p v-else class="mt-2 text-2xl font-semibold tracking-[-0.03em] tabular-nums">
                            {{ typeof kpi[1] === "number" ? kpi[1].toLocaleString("fr-FR") : kpi[1] }}
                            <span v-if="kpi[2]" class="text-xs font-medium text-slate-400 tracking-normal">{{ kpi[2] }}</span>
                        </p>
                    </div>
                </section>

                <!-- Échéances à 7 jours -->
                <section v-if="contractsExpiringSoon.length" id="echeances" class="flex flex-col gap-3 scroll-mt-6">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="text-[15px] font-semibold">
                            Échéances à 7 jours
                            <span class="ml-1 font-normal text-slate-500 tabular-nums">{{ todo.expiring }}</span>
                        </h2>
                        <button
                            v-if="contractsExpiringSoon.length > 4"
                            type="button"
                            class="text-[13px] text-slate-600 hover:text-slate-900"
                            :aria-expanded="showAllExpiring ? 'true' : 'false'"
                            @click="showAllExpiring = !showAllExpiring"
                        >
                            {{ showAllExpiring ? "Réduire" : `Voir les ${contractsExpiringSoon.length} plus proches` }}
                        </button>
                    </div>
                    <div class="grid gap-3 grid-cols-[repeat(auto-fill,minmax(260px,1fr))]">
                        <Link
                            v-for="row in visibleExpiring"
                            :key="row.id"
                            :href="route('contracts.show', row.id)"
                            :class="card"
                            class="flex items-center gap-3 p-4 hover:shadow-[0_0_0_1px_var(--color-slate-300)] transition-shadow"
                        >
                            <span class="w-10 h-10 shrink-0 rounded-[10px] bg-sky-50 text-sky-700 grid place-items-center">
                                <Icon name="calendar" :size="17" />
                            </span>
                            <span class="flex-1 min-w-0">
                                <span class="block text-sm font-medium truncate">{{ row.client }}</span>
                                <span class="block text-xs text-slate-500 truncate">{{ row.vehicle }}</span>
                            </span>
                            <span class="text-xs text-slate-500 whitespace-nowrap">{{ formatDate(row.end_date) }}</span>
                        </Link>
                    </div>
                </section>

                <!-- Derniers contrats -->
                <section class="flex flex-col gap-3">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="text-[15px] font-semibold">Derniers contrats</h2>
                        <Link href="/contracts" class="text-[13px] text-slate-600 hover:text-slate-900">Tout voir →</Link>
                    </div>

                    <div :class="card" class="overflow-hidden">
                        <EmptyState
                            v-if="recentContracts.length === 0"
                            title="Aucun contrat"
                            description="Vos contrats apparaîtront ici dès la première affaire émise."
                            cta-label="Nouvelle affaire"
                            :cta-href="route('contracts.create')"
                            icon="credit"
                        />

                        <!-- Mobile : une carte par contrat -->
                        <ul v-else class="md:hidden divide-y divide-slate-100">
                            <li v-for="row in recentContracts" :key="row.id">
                                <Link :href="route('contracts.show', row.id)" class="flex items-start gap-3 p-4 active:bg-slate-50">
                                    <span
                                        class="w-8 h-8 shrink-0 rounded-full grid place-items-center text-[11px] font-semibold"
                                        :class="avatarTone(row.client)"
                                        >{{ initials(row.client) }}</span
                                    >
                                    <span class="flex-1 min-w-0">
                                        <span class="block text-sm font-medium truncate">{{ row.client }}</span>
                                        <span class="block text-xs text-slate-500 truncate">{{ row.vehicle }}</span>
                                        <span class="mt-1.5 flex items-center gap-2">
                                            <StatusDot :label="status(row.status)[0]" :tone="status(row.status)[1]" />
                                            <span v-if="expiresSoon(row.end_date, row.status)" class="text-xs text-amber-700"
                                                >Échéance {{ formatDate(row.end_date) }}</span
                                            >
                                        </span>
                                    </span>
                                    <span class="text-sm font-medium tabular-nums whitespace-nowrap">
                                        {{ row.prime_ttc != null ? row.prime_ttc.toLocaleString("fr-FR") : "—" }}
                                    </span>
                                </Link>
                            </li>
                        </ul>

                        <!-- Ordinateur : tableau -->
                        <div v-if="recentContracts.length" class="hidden md:block overflow-x-auto">
                            <table class="w-full min-w-[780px] text-[13px]">
                                <thead>
                                    <tr class="text-left text-xs text-slate-500 bg-slate-50/60">
                                        <th scope="col" class="w-[32%] font-medium py-2.5 pl-5 pr-3">Client</th>
                                        <th scope="col" class="w-[17%] font-medium py-2.5 px-3">Référence</th>
                                        <th scope="col" class="w-[17%] font-medium py-2.5 px-3">Compagnie</th>
                                        <th scope="col" class="w-[11%] font-medium py-2.5 px-3">Créé le</th>
                                        <th scope="col" class="w-[12%] font-medium py-2.5 px-3 text-right">Prime TTC</th>
                                        <th scope="col" class="w-[11%] font-medium py-2.5 pl-4 pr-5">Statut</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 border-t border-slate-100">
                                    <tr v-for="row in recentContracts" :key="row.id" class="group relative hover:bg-slate-50/70">
                                        <th scope="row" class="py-3 pl-5 pr-3 text-left font-normal">
                                            <Link :href="route('contracts.show', row.id)" class="flex items-center gap-3 after:absolute after:inset-0">
                                                <span
                                                    class="w-8 h-8 shrink-0 rounded-full grid place-items-center text-[11px] font-semibold"
                                                    :class="avatarTone(row.client)"
                                                    >{{ initials(row.client) }}</span
                                                >
                                                <span class="min-w-0">
                                                    <span class="block text-sm font-medium text-slate-900 truncate">{{ row.client }}</span>
                                                    <span class="block text-xs text-slate-500 truncate">
                                                        {{ vehicleParts(row.vehicle).filter(Boolean).join(" · ") || "—" }}
                                                    </span>
                                                </span>
                                            </Link>
                                        </th>
                                        <td class="py-3 px-3 font-mono text-xs text-slate-700">{{ row.reference }}</td>
                                        <td class="py-3 px-3 text-slate-700">
                                            <span v-if="row.company" class="inline-flex items-center gap-2 min-w-0">
                                                <CompanyLogo :name="row.company.name" :logo-url="row.company.logo_url" />
                                                <span class="truncate">{{ row.company.name }}</span>
                                            </span>
                                            <span v-else class="text-slate-400">—</span>
                                        </td>
                                        <td class="py-3 px-3 text-slate-700 whitespace-nowrap">
                                            {{ formatDate(row.created_at) }}
                                            <span
                                                v-if="expiresSoon(row.end_date, row.status)"
                                                class="block text-xs text-amber-700"
                                                >Échéance {{ formatDate(row.end_date) }}</span
                                            >
                                        </td>
                                        <td class="py-3 px-3 text-right font-medium tabular-nums text-slate-900">
                                            {{ row.prime_ttc != null ? row.prime_ttc.toLocaleString("fr-FR") : "—" }}
                                        </td>
                                        <td class="py-3 pl-4 pr-5">
                                            <StatusDot :label="status(row.status)[0]" :tone="status(row.status)[1]" />
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </template>
        </div>
    </DashboardLayout>
</template>
