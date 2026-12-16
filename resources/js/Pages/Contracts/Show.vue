<script setup>
import { computed, ref } from "vue";
import { Deferred, Link, router, usePage } from "@inertiajs/vue3";
import DashboardLayout from "@/Layouts/DashboardLayout.vue";
import PageHeader from "@/Components/PageHeader.vue";
import GatewaySubscriptionCard from "@/Components/Contracts/GatewaySubscriptionCard.vue";
import GatewayJourneyNotice from "@/Components/Contracts/GatewayJourneyNotice.vue";
import { route } from "@/route";
import {
    contractTypeLabel,
    attestationColorLabel,
    attestationColorClasses,
    contractIsEndorsement,
    contractDealTypeLabel,
    contractDealTypeBadgeClass,
} from "@/utils/contractTypes";
import { CONTRACT_STATUS_LABELS } from "@/utils/contractStatus";
import { formatDate } from "@/utils/formatDate";
import { useConfirm } from "@/Composables/useConfirm";

const props = defineProps({
    contract: Object,
    can_edit_attestation: { type: Boolean, default: false },
    has_attestation: { type: Boolean, default: false },
    gateway: { type: Object, default: () => ({ enabled: false }) },
    asaciDocuments: { type: Array, default: null },
});

const contractReference = computed(() => props.contract?.reference ?? "—");
const _typeLabel = contractTypeLabel(props.contract?.contract_type);
const _companyName = props.contract?.company?.name ?? "";
const contractTitle =
    [
        contractReference.value,
        _typeLabel !== "—" ? _typeLabel : "",
        _companyName,
    ]
        .filter(Boolean)
        .join(" — ") || "Fiche contrat";
const breadcrumbs = [
    { label: "Tableau de bord", href: "/dashboard" },
    { label: "Contrats", href: "/contracts" },
    { label: contractTitle },
];

const statusConfig = computed(() => {
    const s = props.contract?.status ?? "draft";
    const map = {
        draft: { label: "Brouillon", class: "bg-slate-100 text-slate-700" },
        validated: { label: "Validé", class: "bg-emerald-50 text-emerald-700" },
        active: { label: "Actif", class: "bg-emerald-50 text-emerald-700" },
        cancelled: { label: "Annulé", class: "bg-red-50 text-red-700" },
        expired: { label: "Expiré", class: "bg-red-100 text-red-800" },
        suspended: { label: "Suspendu", class: "bg-amber-50 text-amber-700" },
    };
    return {
        label: CONTRACT_STATUS_LABELS[s] ?? s,
        class: (map[s] ?? map.draft).class,
    };
});

const guaranteeFieldsPdf = [
    { code: "RC", key: "rc_amount", label: "Responsabilité Civile" },
    { code: "DR", key: "defence_appeal_amount", label: "Défense et Recours" },
    {
        code: "TP",
        key: "person_transport_amount",
        label: "Transport de personnes",
    },
];

const hasPremiumData = computed(
    () =>
        props.contract?.rc_amount != null ||
        props.contract?.total_premium != null,
);

const optionalGuaranteesList = computed(() =>
    Array.isArray(props.contract?.metadata?.optional_guarantees)
        ? props.contract.metadata.optional_guarantees
        : [],
);

/** Montants par garantie : RC, DR, TP, puis chaque optionnelle (identique au modèle Contract) */
const guaranteeAmounts = computed(() => {
    const c = props.contract;
    const amounts = [];
    const rc = Number(c?.rc_amount ?? 0);
    const dr = Number(c?.defence_appeal_amount ?? 0);
    const tp = Number(c?.person_transport_amount ?? 0);
    if (rc > 0) amounts.push({ key: "rc", amount: rc, label: "Responsabilité Civile" });
    if (dr > 0) amounts.push({ key: "dr", amount: dr, label: "Défense et Recours" });
    if (tp > 0) amounts.push({ key: "tp", amount: tp, label: "Transport de personnes" });
    const optional = optionalGuaranteesList.value;
    optional.forEach((g) => {
        const amt = Number(g?.amount ?? 0);
        if (amt > 0) {
            amounts.push({
                key: g.code ?? "opt",
                amount: amt,
                label: g.label || "Autre garantie",
            });
        }
    });
    const optTotal = Number(c?.optional_guarantees_amount ?? 0);
    const optSum = optional.reduce((s, g) => s + Number(g?.amount ?? 0), 0);
    if (optTotal > 0 && optSum === 0) {
        amounts.push({ key: "optional", amount: optTotal, label: "Autres garanties" });
    } else if (optTotal > optSum) {
        amounts.push({ key: "optional", amount: optTotal - optSum, label: "Autres garanties" });
    }
    return amounts;
});

/** Réductions % et fixe : chaque réduction s'applique à chaque garantie (identique à Create.vue et PDF) */
const pctBns = computed(() => Number(props.contract?.reduction_bns ?? 0));
const pctComm = computed(() => Number(props.contract?.reduction_on_commission ?? 0));
const pctProf = computed(() => Number(props.contract?.reduction_on_profession_percent ?? 0));
const profFixed = computed(() =>
    Number(
        props.contract?.reduction_on_profession_amount_stored ??
            props.contract?.reduction_on_profession_amount ??
            0,
    ),
);
const totalPct = computed(() => pctBns.value + pctComm.value + pctProf.value);
const reductionOther = computed(() => Number(props.contract?.reduction_amount ?? 0));

/** Montant réduit pour une garantie donnée */
function amountAfterReductionForGuarantee(guaranteeAmount, totalGuarantees) {
    if (totalGuarantees <= 0) return guaranteeAmount;
    let reduced = guaranteeAmount;
    if (totalPct.value > 0) {
        reduced = Math.max(0, guaranteeAmount - Math.round((guaranteeAmount * totalPct.value) / 100));
    }
    if (profFixed.value > 0) {
        const share = Math.round((guaranteeAmount / totalGuarantees) * profFixed.value);
        reduced = Math.max(0, reduced - share);
    }
    return reduced;
}

/** Garanties avec montants réduits : backend (aligné PDF/tableaux) ou calcul frontend */
const guaranteeDisplayItems = computed(() => {
    const fromBackend = props.contract?.guarantee_amounts_reduced;
    if (Array.isArray(fromBackend) && fromBackend.length > 0) {
        return fromBackend.map((g) => ({
            key: g.code,
            label: g.label,
            amountReduced: Number(g.amount ?? 0),
        }));
    }
    const amounts = guaranteeAmounts.value;
    const total = amounts.reduce((s, a) => s + a.amount, 0);
    return amounts.map(({ key, amount, label }) => ({
        key,
        label,
        amountReduced: amountAfterReductionForGuarantee(amount, total),
    }));
});

/** Total des garanties avant réduction (pour affichage équivalent %) */
const totalGarantiesAvantReduction = computed(() =>
    guaranteeAmounts.value.reduce((s, a) => s + a.amount, 0),
);

/** Prime nette : backend (aligné PDF/tableaux) ou calcul frontend */
const primeNette = computed(() => {
    const fromBackend = props.contract?.prime_nette;
    if (fromBackend != null && Number(fromBackend) >= 0) return Number(fromBackend);
    const amounts = guaranteeAmounts.value;
    const total = totalGarantiesAvantReduction.value;
    if (total <= 0) return 0;
    return amounts.reduce((s, { amount }) => s + amountAfterReductionForGuarantee(amount, total), 0);
});

/** Montant après réduction : backend ou calcul frontend */
const montantApresReduction = computed(() => {
    const fromBackend = props.contract?.montant_apres_reduction;
    if (fromBackend != null && Number(fromBackend) >= 0) return Number(fromBackend);
    return Math.max(0, primeNette.value - reductionOther.value);
});

/** Taxe : backend ou calcul frontend */
const taxesAmount = computed(() => {
    const fromBackend = props.contract?.taxes_amount_display ?? props.contract?.taxes_amount;
    if (fromBackend != null && Number(fromBackend) > 0) return Number(fromBackend);
    return Math.round((montantApresReduction.value + (props.contract?.accessory_amount ?? 0)) * 0.145);
});

/** Total à afficher : backend (aligné PDF) ou calcul frontend */
const totalDisplay = computed(() => {
    const fromBackend = props.contract?.total_amount_display ?? props.contract?.total_amount ?? props.contract?.prime_ttc;
    if (fromBackend != null && Number(fromBackend) > 0) return Number(fromBackend);
    return (
        montantApresReduction.value +
        (props.contract?.accessory_amount ?? 0) +
        taxesAmount.value +
        (props.contract?.fga_amount ?? 0) +
        (props.contract?.cedeao_amount ?? 0) +
        (props.contract?.cp_amount ?? 0)
    );
});

const reductionBnsPct = computed(() =>
    Number(props.contract?.reduction_bns ?? 0),
);
const reductionCommPct = computed(() =>
    Number(props.contract?.reduction_on_commission ?? 0),
);
const reductionProfPct = computed(() => {
    const c = props.contract;
    const pct = Number(c?.reduction_on_profession_percent ?? 0);
    if (pct > 0) return pct;
    const amt = Number(
        c?.reduction_on_profession_amount_stored ??
            c?.reduction_on_profession_amount ??
            0,
    );
    const total = totalGarantiesAvantReduction.value;
    if (total > 0 && amt > 0)
        return Math.round((amt / total) * 1000) / 10;
    return 0;
});

/** Émis par la plateforme ASACI : le contrat ne change que par avenant. */
const isAsaci = computed(() => !!props.contract?.asaci_id);
const canEdit = computed(() => props.contract?.status === "draft");
const canCancel = computed(
    () =>
        !isAsaci.value &&
        ["draft", "validated", "active"].includes(props.contract?.status),
);
const canEndorse = computed(
    () =>
        !canEdit.value &&
        props.contract?.status !== "cancelled" &&
        !contractIsEndorsement(props.contract),
);
const canRenew = canEndorse;

const showPostValidateRecap = computed(() =>
    ["validated", "active"].includes(props.contract?.status),
);

const isActive = computed(() => props.contract?.status === "active");

const isNewBusiness = computed(() => !props.contract?.parent_id);
const isEndorsementContract = computed(() =>
    contractIsEndorsement(props.contract),
);
const parentContract = computed(() => props.contract?.parent ?? null);
const childContracts = computed(() => props.contract?.children ?? []);

const secondAttestationNumber = computed(
    () => props.contract?.metadata?.second_attestation_number ?? null,
);
const secondAttestationLink = computed(
    () => props.contract?.metadata?.second_attestation_link ?? null,
);
const hasSecondAttestation = computed(
    () => !!(secondAttestationNumber.value || secondAttestationLink.value),
);

/** Libellés des types d'avenant. */
const ENDORSEMENT_TYPE_LABELS = {
    registration_change: "Changement d'immatriculation",
    vehicle_info_update: "Mise à jour infos véhicule",
    client_info_update: "Mise à jour infos client",
    insured_change: "Changement d'assuré",
    suspension: "Suspension",
    reinstatement: "Remise en vigueur",
    extension: "Prorogation",
    termination: "Résiliation",
    cancellation_request: "Demande d'annulation",
    other: "Autre",
};

const childContractsSorted = computed(() => {
    const list = [...(props.contract?.children ?? [])];
    return list.sort((a, b) => {
        const ta = a.created_at ? new Date(a.created_at).getTime() : 0;
        const tb = b.created_at ? new Date(b.created_at).getTime() : 0;
        return tb - ta;
    });
});

const childCountsSummary = computed(() => {
    const list = props.contract?.children ?? [];
    const renewals = list.filter((c) => !contractIsEndorsement(c)).length;
    const endorsements = list.filter((c) => contractIsEndorsement(c)).length;
    const parts = [];
    if (renewals > 0) {
        parts.push(
            `${renewals} renouvellement${renewals > 1 ? "s" : ""}`,
        );
    }
    if (endorsements > 0) {
        parts.push(`${endorsements} avenant${endorsements > 1 ? "s" : ""}`);
    }
    return parts.join(" · ");
});

function childEndorsementTypeLabel(child) {
    const code =
        child?.endorsement_type ?? child?.metadata?.endorsement_type;
    if (!code) return "";
    return ENDORSEMENT_TYPE_LABELS[code] ?? code;
}

function childKindBadgeClass(child) {
    return contractDealTypeBadgeClass(child);
}

/** Libellé du type d'avenant sur la fiche courante (colonne ou metadata). */
const currentEndorsementTypeLabel = computed(() => {
    const c = props.contract;
    if (!contractIsEndorsement(c)) return "";
    const code = c?.endorsement_type ?? c?.metadata?.endorsement_type;
    if (!code) return "";
    return ENDORSEMENT_TYPE_LABELS[code] ?? code;
});

const page = usePage();
const isRoot = computed(() => page.props.auth?.user?.is_root === true);

const canEditReductions = computed(
    () =>
        !isAsaci.value &&
        isRoot.value &&
        ["validated", "active"].includes(props.contract?.status),
);

const reductionsForm = ref({
    reduction_bns: props.contract?.reduction_bns ?? null,
    reduction_on_commission: props.contract?.reduction_on_commission ?? null,
    reduction_on_profession_percent:
        props.contract?.reduction_on_profession_percent ?? null,
});

const updatingReductions = ref(false);
const showReductionsForm = ref(false);

function submitReductions() {
    if (!canEditReductions.value) return;
    updatingReductions.value = true;
    router.put(
        route("contracts.update-reductions", props.contract.id),
        {
            reduction_bns: reductionsForm.value.reduction_bns,
            reduction_on_commission: reductionsForm.value.reduction_on_commission,
            reduction_on_profession_percent:
                reductionsForm.value.reduction_on_profession_percent,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                updatingReductions.value = false;
            },
        },
    );
}

const { confirm: confirmDialog } = useConfirm();
function cancel(contract) {
    confirmDialog({
        title: "Annuler le contrat",
        message:
            "Cette action est irréversible et changera le statut du contrat en « Annulé ». Aucune modification ultérieure ne sera possible. Continuer ?",
        confirmLabel: "Annuler le contrat",
        variant: "danger",
    }).then((ok) => {
        if (ok) router.post(route("contracts.cancel", contract.id));
    });
}

function validateContract(contract) {
    const isAvenant = contractIsEndorsement(contract);
    confirmDialog({
        title: isAvenant ? "Valider l'avenant" : "Valider le contrat",
        message: isAvenant
            ? "Voulez-vous valider cet avenant ? Il passera au statut « Validé » et ne pourra plus être modifié en brouillon."
            : "Voulez-vous valider ce contrat ? Il passera au statut « Validé » et ne pourra plus être modifié en brouillon.",
        confirmLabel: "Valider",
        variant: "default",
    }).then((ok) => {
        if (ok) router.post(route("contracts.validate", contract.id));
    });
}

const generatingAttestation = ref(false);

/* Parcours de souscription gateway ASACI : carte dédiée avec suivi automatique (polling). */
const gatewayEnabled = computed(
    () => !isAsaci.value && props.gateway?.enabled === true,
);
const csrfToken =
    typeof document !== "undefined"
        ? document
              .querySelector('meta[name="csrf-token"]')
              ?.getAttribute("content") || ""
        : "";

function markAttestationIssued(contract) {
    router.post(route("contracts.mark-attestation-issued", contract.id));
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="contractTitle">
                <template #actions>
                    <span
                        :class="[
                            'inline-flex items-center rounded-full px-3 py-1 text-xs font-medium',
                            statusConfig.class,
                        ]"
                    >
                        {{ statusConfig.label }}
                    </span>
                    <Link
                        v-if="canEdit"
                        :href="route('contracts.edit', contract.id)"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-slate-200 text-slate-700 text-sm font-medium hover:bg-slate-50 transition-colors"
                    >
                        Modifier
                    </Link>
                    <button
                        v-if="canEdit"
                        type="button"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-emerald-200 bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                        @click="validateContract(contract)"
                    >
                        {{
                            isEndorsementContract
                                ? "Valider l'avenant"
                                : "Valider le contrat"
                        }}
                    </button>
                    <Link
                        v-if="canRenew"
                        :href="route('contracts.renew', contract.id)"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-violet-200 bg-violet-50 text-violet-700 text-sm font-medium hover:bg-violet-100 transition-colors"
                    >
                        Renouveler
                    </Link>
                    <Link
                        v-if="canEndorse"
                        :href="route('contracts.endorse', contract.id)"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-sky-200 bg-sky-50 text-sky-700 text-sm font-medium hover:bg-sky-100 transition-colors"
                    >
                        Créer un avenant
                    </Link>
                    <button
                        v-if="canCancel"
                        type="button"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-amber-200 text-amber-700 text-sm font-medium hover:bg-amber-50 transition-colors"
                        @click="cancel(contract)"
                    >
                        Annuler le contrat
                    </button>
                </template>
            </PageHeader>
        </template>

        <div class="space-y-8">
            <!-- Nouvelle affaire / Renouvellement + lien contrat de base ou liste des renouvellements -->
            <section class="rounded-2xl border border-slate-200 bg-white p-6">
                <div class="flex flex-wrap items-center gap-4">
                    <span
                        :class="[
                            'inline-flex shrink-0 items-center rounded-full px-3 py-1 text-xs font-medium whitespace-nowrap',
                            isNewBusiness
                                ? 'bg-emerald-100 text-emerald-800'
                                : contractDealTypeBadgeClass(contract),
                        ]"
                    >
                        {{
                            isNewBusiness
                                ? "Nouvelle affaire"
                                : isEndorsementContract
                                  ? "Avenant"
                                  : "Renouvellement"
                        }}
                    </span>
                    <template
                        v-if="
                            contract.created_by ||
                            contract.updated_by ||
                            contract.updated_at
                        "
                    >
                        <span class="text-slate-400">|</span>
                        <span class="text-sm text-slate-600">
                            <template v-if="contract.created_by">
                                Créé par
                                <strong>{{ contract.created_by.name }}</strong>
                                <template v-if="contract.created_at">
                                    le
                                    {{
                                        formatDate(contract.created_at)
                                    }}</template
                                >
                            </template>
                            <template
                                v-if="
                                    (contract.created_by ||
                                        contract.created_at) &&
                                    (contract.updated_by || contract.updated_at)
                                "
                            >
                                ·
                            </template>
                            <template
                                v-if="
                                    contract.updated_by || contract.updated_at
                                "
                            >
                                Modifié par
                                <strong>{{
                                    contract.updated_by?.name ?? "—"
                                }}</strong>
                                <template v-if="contract.updated_at">
                                    le
                                    {{
                                        formatDate(contract.updated_at)
                                    }}</template
                                >
                            </template>
                        </span>
                    </template>
                </div>
                <p
                    v-if="currentEndorsementTypeLabel"
                    class="mt-3 text-sm text-slate-600"
                >
                    Type d'avenant&nbsp;:
                    <strong>{{ currentEndorsementTypeLabel }}</strong>
                </p>
                <div
                    v-if="parentContract"
                    class="mt-4 pt-4 border-t border-slate-200"
                >
                    <h3 class="text-sm font-semibold text-slate-800">
                        Contrat parent
                    </h3>
                    <p class="text-xs text-slate-500 mt-1 mb-3">
                        Contrat dont dépend ce renouvellement ou cet avenant
                    </p>
                    <div
                        class="rounded-lg border border-slate-200 bg-slate-50/50 overflow-hidden"
                    >
                        <ul class="divide-y divide-slate-200">
                            <li>
                                <Link
                                    :href="
                                        route('contracts.show', parentContract.id)
                                    "
                                    class="flex flex-wrap sm:flex-nowrap sm:items-start justify-between gap-3 px-4 py-3 hover:bg-slate-100/50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sky-500 transition-colors"
                                    :aria-label="`Voir le détail du contrat ${parentContract.reference ?? parentContract.id}`"
                                >
                                    <div class="flex-1 min-w-0 space-y-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span
                                                class="font-mono text-sm font-medium text-slate-900"
                                            >
                                                {{
                                                    parentContract.reference ??
                                                    "—"
                                                }}
                                            </span>
                                            <span
                                                :class="[
                                                    'inline-flex px-2 py-0.5 rounded-full text-xs font-medium',
                                                    contractDealTypeBadgeClass(
                                                        parentContract,
                                                    ),
                                                ]"
                                            >
                                                {{
                                                    contractDealTypeLabel(
                                                        parentContract,
                                                    )
                                                }}
                                            </span>
                                            <span
                                                v-if="
                                                    contractIsEndorsement(
                                                        parentContract,
                                                    )
                                                "
                                                class="text-xs text-slate-600"
                                            >
                                                {{
                                                    childEndorsementTypeLabel(
                                                        parentContract,
                                                    )
                                                }}
                                            </span>
                                        </div>
                                        <p class="text-sm text-slate-600">
                                            {{
                                                formatDate(
                                                    parentContract.start_date,
                                                )
                                            }}
                                            →
                                            {{
                                                formatDate(
                                                    parentContract.end_date,
                                                )
                                            }}
                                        </p>
                                        <p class="text-sm text-slate-600">
                                            <span
                                                class="font-medium text-slate-700"
                                                >{{
                                                    parentContract.client
                                                        ?.full_name ?? "—"
                                                }}</span
                                            >
                                            <span class="text-slate-400 mx-1.5"
                                                >·</span
                                            >
                                            <span class="font-mono text-slate-700">{{
                                                parentContract.vehicle
                                                    ?.registration_number ??
                                                    "—"
                                            }}</span>
                                        </p>
                                        <p class="text-xs text-slate-500">
                                            {{
                                                parentContract.company?.name ??
                                                "—"
                                            }}
                                            <span
                                                v-if="parentContract.contract_type"
                                                class="text-slate-400"
                                            >
                                                ·
                                                {{
                                                    contractTypeLabel(
                                                        parentContract.contract_type,
                                                    )
                                                }}
                                            </span>
                                        </p>
                                        <p
                                            v-if="parentContract.policy_number"
                                            class="text-xs text-slate-500"
                                        >
                                            N° police&nbsp;:
                                            <span class="font-mono">{{
                                                parentContract.policy_number
                                            }}</span>
                                        </p>
                                    </div>
                                    <div
                                        class="flex flex-wrap sm:flex-nowrap items-center gap-3 shrink-0 w-full sm:w-auto justify-between sm:justify-end"
                                    >
                                        <span
                                            class="text-sm font-medium text-slate-900 tabular-nums"
                                        >
                                            {{
                                                parentContract.total_amount !=
                                                null
                                                    ? Number(
                                                          parentContract.total_amount,
                                                      ).toLocaleString(
                                                          "fr-FR",
                                                      ) + " F CFA"
                                                    : "—"
                                            }}
                                        </span>
                                        <span
                                            :class="[
                                                'inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium',
                                                parentContract.status ===
                                                    'active' ||
                                                parentContract.status ===
                                                    'validated'
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-slate-100 text-slate-600',
                                            ]"
                                        >
                                            {{
                                                CONTRACT_STATUS_LABELS[
                                                    parentContract.status
                                                ] ?? parentContract.status
                                            }}
                                        </span>
                                        <span
                                            class="text-sm font-medium text-sky-600"
                                        >
                                            Voir le détail →
                                        </span>
                                    </div>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>
                <div
                    v-if="childContracts.length > 0"
                    class="mt-4 pt-4 border-t border-slate-200"
                >
                    <h3 class="text-sm font-semibold text-slate-800">
                        Contrats liés (renouvellements et avenants)
                    </h3>
                    <p class="text-xs text-slate-500 mt-1 mb-3">
                        {{ childCountsSummary }}
                    </p>
                    <div class="rounded-lg border border-slate-200 bg-slate-50/50 overflow-hidden">
                        <ul class="divide-y divide-slate-200">
                            <li
                                v-for="child in childContractsSorted"
                                :key="child.id"
                            >
                                <Link
                                    :href="route('contracts.show', child.id)"
                                    class="flex flex-wrap sm:flex-nowrap sm:items-start justify-between gap-3 px-4 py-3 hover:bg-slate-100/50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sky-500 transition-colors"
                                    :aria-label="`Voir le détail du contrat ${child.reference ?? child.id}`"
                                >
                                    <div class="flex-1 min-w-0 space-y-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span
                                                class="font-mono text-sm font-medium text-slate-900"
                                            >
                                                {{ child.reference ?? "—" }}
                                            </span>
                                            <span
                                                :class="[
                                                    'inline-flex px-2 py-0.5 rounded-full text-xs font-medium',
                                                    childKindBadgeClass(child),
                                                ]"
                                            >
                                                {{
                                                    contractDealTypeLabel(
                                                        child,
                                                    )
                                                }}
                                            </span>
                                            <span
                                                v-if="contractIsEndorsement(child)"
                                                class="text-xs text-slate-600"
                                            >
                                                {{
                                                    childEndorsementTypeLabel(
                                                        child,
                                                    )
                                                }}
                                            </span>
                                        </div>
                                        <p
                                            class="text-sm text-slate-600"
                                        >
                                            {{
                                                formatDate(child.start_date)
                                            }}
                                            →
                                            {{ formatDate(child.end_date) }}
                                        </p>
                                        <p
                                            class="text-sm text-slate-600"
                                        >
                                            <span class="font-medium text-slate-700">{{
                                                child.client?.full_name ?? "—"
                                            }}</span>
                                            <span class="text-slate-400 mx-1.5"
                                                >·</span
                                            >
                                            <span class="font-mono text-slate-700">{{
                                                child.vehicle
                                                    ?.registration_number ??
                                                    "—"
                                            }}</span>
                                        </p>
                                        <p class="text-xs text-slate-500">
                                            {{
                                                child.company?.name ?? "—"
                                            }}
                                            <span
                                                v-if="child.contract_type"
                                                class="text-slate-400"
                                            >
                                                ·
                                                {{
                                                    contractTypeLabel(
                                                        child.contract_type,
                                                    )
                                                }}
                                            </span>
                                        </p>
                                        <p
                                            v-if="child.policy_number"
                                            class="text-xs text-slate-500"
                                        >
                                            N° police&nbsp;:
                                            <span class="font-mono">{{
                                                child.policy_number
                                            }}</span>
                                        </p>
                                    </div>
                                    <div
                                        class="flex flex-wrap sm:flex-nowrap items-center gap-3 shrink-0 w-full sm:w-auto justify-between sm:justify-end"
                                    >
                                        <span
                                            class="text-sm font-medium text-slate-900 tabular-nums"
                                        >
                                            {{
                                                child.total_amount != null
                                                    ? Number(
                                                          child.total_amount,
                                                      ).toLocaleString(
                                                          "fr-FR",
                                                      ) + " F CFA"
                                                    : "—"
                                            }}
                                        </span>
                                        <span
                                            :class="[
                                                'inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium',
                                                child.status === 'active' ||
                                                child.status === 'validated'
                                                    ? 'bg-emerald-100 text-emerald-800'
                                                    : 'bg-slate-100 text-slate-600',
                                            ]"
                                        >
                                            {{
                                                CONTRACT_STATUS_LABELS[
                                                    child.status
                                                ] ?? child.status
                                            }}
                                        </span>
                                        <span
                                            class="text-sm font-medium text-sky-600"
                                        >
                                            Voir le détail →
                                        </span>
                                    </div>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>
                <p
                    v-else-if="isNewBusiness"
                    class="mt-4 pt-4 border-t border-slate-200 text-sm text-slate-500"
                >
                    Aucun renouvellement ni avenant lié à ce contrat pour
                    l’instant.
                </p>
            </section>

            <!-- Contrat émis par la plateforme ASACI : ses documents -->
            <section
                v-if="isAsaci"
                class="rounded-2xl border border-slate-200 bg-white p-6"
            >
                <h2 class="text-sm font-semibold text-slate-800 mb-3">
                    Documents
                </h2>
                <Deferred data="asaciDocuments">
                    <template #fallback>
                        <p class="text-sm text-slate-500" role="status">
                            Chargement…
                        </p>
                    </template>
                    <p
                        v-if="asaciDocuments === null"
                        class="text-sm text-red-600"
                    >
                        Plateforme ASACI indisponible. Rechargez la page dans
                        quelques instants.
                    </p>
                    <p
                        v-else-if="!asaciDocuments.length"
                        class="text-sm text-slate-500"
                    >
                        Aucun document disponible pour l'instant.
                    </p>
                    <div v-else class="flex flex-wrap gap-2">
                        <a
                            v-for="item in asaciDocuments"
                            :key="item.id"
                            :href="
                                route(
                                    'contracts.asaci-document',
                                    contract.id,
                                    item.id,
                                )
                            "
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center px-4 py-2 rounded-lg border border-slate-200 text-slate-700 text-sm font-medium hover:bg-slate-50 transition-colors"
                        >
                            {{ item.name }}
                        </a>
                    </div>
                </Deferred>
            </section>

            <!-- Récap après validation ; pour contrat actif : édition d'attestation si pas encore faite -->
            <section
                v-if="showPostValidateRecap && !gatewayEnabled && !isAsaci"
                class="rounded-2xl border border-emerald-200 bg-emerald-50/80 p-6"
            >
                <h2 class="text-sm font-semibold text-emerald-900 mb-3">
                    Contrat validé
                </h2>
                <p
                    v-if="can_edit_attestation"
                    class="text-sm text-emerald-800 mb-4"
                >
                    Ce contrat peut faire l'objet d'édition d'attestation. Si ce
                    n'est pas encore fait, générez une attestation digitale
                    ci-dessous.
                </p>
                <p
                    v-else-if="isActive && has_attestation"
                    class="text-sm text-emerald-800 mb-4"
                >
                    L'attestation digitale a été générée pour ce contrat. Vous
                    pouvez la télécharger ci‑dessous.
                </p>
                <p v-else class="text-sm text-emerald-800 mb-4">
                    Vous pouvez consulter le contrat en PDF et, une fois le
                    contrat actif, générer l'attestation digitale si ce n'est
                    pas encore fait.
                </p>
                <div class="flex flex-wrap gap-3 items-center">
                    <template v-if="can_edit_attestation">
                        <form
                            v-if="!gatewayEnabled"
                            :action="
                                route(
                                    'contracts.generate-attestation',
                                    contract.id,
                                )
                            "
                            method="post"
                            class="inline"
                            @submit="generatingAttestation = true"
                        >
                            <input
                                type="hidden"
                                name="_token"
                                :value="csrfToken"
                            />
                            <button
                                type="submit"
                                :disabled="generatingAttestation"
                                :class="[
                                    'inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors disabled:opacity-60 disabled:cursor-not-allowed',
                                ]"
                            >
                                <span v-if="generatingAttestation"
                                    >Génération…</span
                                >
                                <span v-else
                                    >Générer une attestation digitale</span
                                >
                            </button>
                        </form>
                        <button
                            type="button"
                            class="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-emerald-300 text-emerald-700 text-sm font-medium bg-white hover:bg-emerald-50 transition-colors"
                            @click="markAttestationIssued(contract)"
                        >
                            J'ai déjà généré l'attestation
                        </button>
                    </template>
                    <template v-else-if="isActive && has_attestation">
                        <template
                            v-if="
                                contract.attestation_number ||
                                contract.attestation_link
                            "
                        >
                            <!-- Véhicule 1 (ou unique) -->
                            <div class="flex items-center gap-3">
                                <span
                                    v-if="contract.attestation_number"
                                    class="text-sm font-medium text-emerald-800"
                                >
                                    <template v-if="contract.is_double_cabine">Véh. 1 —&nbsp;</template>N° {{ contract.attestation_number }}
                                </span>
                                <a
                                    v-if="contract.attestation_link"
                                    :href="contract.attestation_link"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                                >
                                    {{ contract.is_double_cabine ? 'Attestation véhicule 1 (PDF)' : 'Télécharger l\'attestation (PDF)' }}
                                </a>
                            </div>
                            <!-- Véhicule 2 (double cabine) -->
                            <div v-if="contract.is_double_cabine && hasSecondAttestation" class="flex items-center gap-3">
                                <span
                                    v-if="secondAttestationNumber"
                                    class="text-sm font-medium text-emerald-800"
                                >
                                    Véh. 2 — N° {{ secondAttestationNumber }}
                                </span>
                                <a
                                    v-if="secondAttestationLink"
                                    :href="secondAttestationLink"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                                >
                                    Attestation véhicule 2 (PDF)
                                </a>
                            </div>
                        </template>
                        <Link
                            v-else
                            :href="route('digital.attestations')"
                            class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                        >
                            Consulter les attestations
                        </Link>
                    </template>
                    <template v-else>
                        <Link
                            :href="route('digital.attestations')"
                            class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                        >
                            Consulter les attestations
                        </Link>
                    </template>
                    <a
                        :href="route('contracts.pdf', contract.id)"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg border border-emerald-300 text-emerald-800 text-sm font-medium bg-white hover:bg-emerald-50 transition-colors"
                    >
                        Consulter le contrat en PDF
                    </a>
                </div>
            </section>

            <!-- Contrat en brouillon : explication du parcours ASACI qui suivra la validation -->
            <GatewayJourneyNotice
                v-if="gatewayEnabled && contract.status === 'draft'"
                intro="Après la validation de ce contrat, un lien sera généré pour que l'assuré dépose ses pièces ; ASACI vérifie ensuite la prime RC, puis l'assuré procède au paiement et l'attestation est émise."
            />

            <!-- Souscription & attestation ASACI (gateway) : remplace le bloc « Contrat validé » -->
            <GatewaySubscriptionCard
                v-if="gatewayEnabled && showPostValidateRecap"
                :contract-id="contract.id"
                :gateway="gateway"
                :pdf-url="route('contracts.pdf', contract.id)"
                :is-double-cabine="!!contract.is_double_cabine"
            />

            <!-- Bloc principal : 2 colonnes sur grand écran -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <!-- Colonne gauche : Infos contrat + Période -->
                <div class="lg:col-span-2 space-y-6">
                    <!-- Carte Détails du contrat -->
                    <section
                        class="rounded-2xl border border-slate-200 bg-white overflow-hidden"
                    >
                        <div
                            class="px-6 py-4 border-b border-slate-100 bg-slate-50/80 flex items-center justify-between gap-3"
                        >
                            <h2 class="text-sm font-semibold text-slate-800">
                                Détails du contrat
                            </h2>
                            <Link
                                v-if="canEdit"
                                :href="route('contracts.edit', contract.id)"
                                class="inline-flex items-center gap-2 px-3 py-1.5 rounded-lg border border-slate-200 text-slate-700 text-sm font-medium hover:bg-slate-50 transition-colors"
                            >
                                Modifier
                            </Link>
                            <button
                                v-if="canEdit"
                                type="button"
                                class="inline-flex items-center gap-2 px-3 py-1.5 rounded-lg border border-emerald-200 bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                                @click="validateContract(contract)"
                            >
                                Valider
                            </button>
                        </div>
                        <div class="p-6">
                            <dl
                                class="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-5 text-sm"
                            >
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Référence
                                    </dt>
                                    <dd
                                        class="text-slate-900 font-mono font-semibold"
                                    >
                                        {{ contractReference }}
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Numéro de police
                                    </dt>
                                    <dd
                                        class="text-slate-900 font-mono font-semibold"
                                    >
                                        {{ contract.policy_number ?? "—" }}
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Type de contrat
                                    </dt>
                                    <dd class="text-slate-900 font-semibold">
                                        {{
                                            contractTypeLabel(
                                                contract.contract_type,
                                            )
                                        }}
                                        <span
                                            :class="[
                                                'ml-2 inline-flex rounded-full border px-2 py-0.5 text-xs font-medium',
                                                attestationColorClasses(
                                                    contract.contract_type,
                                                ),
                                            ]"
                                        >
                                            Attestation
                                            {{
                                                attestationColorLabel(
                                                    contract.contract_type,
                                                )
                                            }}
                                        </span>
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Compagnie
                                    </dt>
                                    <dd class="text-slate-900">
                                        {{ contract.company?.name ?? "—" }}
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Date d'effet
                                    </dt>
                                    <dd class="text-slate-900">
                                        {{ formatDate(contract.start_date) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt
                                        class="text-slate-500 font-medium mb-0.5"
                                    >
                                        Date d'échéance
                                    </dt>
                                    <dd class="text-slate-900">
                                        {{ formatDate(contract.end_date) }}
                                    </dd>
                                </div>
                                <!-- Attestation : numéro et lien téléchargement si présents -->
                                <template
                                    v-if="
                                        contract.attestation_number ||
                                        contract.attestation_link
                                    "
                                >
                                    <div
                                        class="sm:col-span-2 pt-4 mt-4 border-t border-slate-100"
                                    >
                                        <dt
                                            class="text-slate-500 font-medium mb-2"
                                        >
                                            {{ contract.is_double_cabine ? 'Attestations' : 'Attestation' }}
                                        </dt>
                                        <dd class="flex flex-col gap-2">
                                            <!-- Véhicule 1 (ou unique) -->
                                            <div class="flex flex-wrap items-center gap-3">
                                                <span
                                                    v-if="contract.attestation_number"
                                                    class="font-semibold text-slate-900"
                                                >
                                                    <template v-if="contract.is_double_cabine">Véh. 1 — </template>N° {{ contract.attestation_number }}
                                                </span>
                                                <a
                                                    v-if="contract.attestation_link"
                                                    :href="contract.attestation_link"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                                                >
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                    </svg>
                                                    {{ contract.is_double_cabine ? 'Attestation véhicule 1 (PDF)' : 'Télécharger l\'attestation (PDF)' }}
                                                </a>
                                            </div>
                                            <!-- Véhicule 2 (double cabine) -->
                                            <div v-if="contract.is_double_cabine && hasSecondAttestation" class="flex flex-wrap items-center gap-3">
                                                <span
                                                    v-if="secondAttestationNumber"
                                                    class="font-semibold text-slate-900"
                                                >
                                                    Véh. 2 — N° {{ secondAttestationNumber }}
                                                </span>
                                                <a
                                                    v-if="secondAttestationLink"
                                                    :href="secondAttestationLink"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700 transition-colors"
                                                >
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                    </svg>
                                                    Attestation véhicule 2 (PDF)
                                                </a>
                                            </div>
                                        </dd>
                                    </div>
                                </template>
                                <template
                                    v-if="
                                        (contract.optional_guarantees_amount ||
                                            0) > 0
                                    "
                                >
                                    <div
                                        class="sm:col-span-2 pt-4 mt-4 border-t border-slate-100"
                                    >
                                        <dt
                                            class="text-slate-500 font-medium mb-1"
                                        >
                                            Garanties
                                        </dt>
                                        <dd class="text-sm text-slate-700">
                                            Montant des garanties :
                                            <span
                                                class="font-semibold text-slate-900"
                                            >
                                                {{
                                                    Number(
                                                        contract.optional_guarantees_amount,
                                                    ).toLocaleString("fr-FR")
                                                }}
                                                FCFA
                                            </span>
                                        </dd>
                                    </div>
                                </template>
                            </dl>
                        </div>
                    </section>

                    <!-- Carte Partie prenante -->
                    <section
                        class="rounded-2xl border border-slate-200 bg-white overflow-hidden"
                    >
                        <div
                            class="px-6 py-4 border-b border-slate-100 bg-slate-50/80"
                        >
                            <h2 class="text-sm font-semibold text-slate-800">
                                Partie prenante
                            </h2>
                        </div>
                        <div class="p-6">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
                                <div
                                    class="flex gap-4 p-4 rounded-xl bg-slate-50/60 border border-slate-100"
                                >
                                    <div
                                        class="w-10 h-10 rounded-full bg-slate-200 flex items-center justify-center text-slate-600 font-semibold text-sm shrink-0"
                                    >
                                        {{
                                            contract.client?.full_name
                                                ?.slice(0, 2)
                                                ?.toUpperCase() ?? "—"
                                        }}
                                    </div>
                                    <div class="min-w-0">
                                        <p
                                            class="text-xs font-medium text-slate-500 uppercase tracking-wide"
                                        >
                                            Client
                                        </p>
                                        <Link
                                            :href="
                                                route(
                                                    'clients.show',
                                                    contract.client?.id,
                                                )
                                            "
                                            class="font-semibold text-slate-900 hover:text-slate-700 hover:underline truncate block"
                                        >
                                            {{
                                                contract.client?.full_name ??
                                                "—"
                                            }}
                                        </Link>
                                    </div>
                                </div>
                                <div
                                    class="flex gap-4 p-4 rounded-xl bg-slate-50/60 border border-slate-100"
                                >
                                    <div
                                        class="w-10 h-10 rounded-full bg-slate-200 flex items-center justify-center text-slate-600 font-semibold text-sm shrink-0"
                                    >
                                        <span class="font-normal">🚗</span>
                                    </div>
                                    <div class="min-w-0">
                                        <p
                                            class="text-xs font-medium text-slate-500 uppercase tracking-wide"
                                        >
                                            Véhicule{{ contract.is_double_cabine ? ' 1 (charge utile)' : '' }}
                                        </p>
                                        <Link
                                            :href="
                                                route(
                                                    'vehicles.show',
                                                    contract.vehicle?.id,
                                                )
                                            "
                                            class="font-semibold text-slate-900 hover:text-slate-700 hover:underline block"
                                        >
                                            <span
                                                v-if="
                                                    contract.vehicle?.brand
                                                        ?.name ||
                                                    contract.vehicle?.model
                                                        ?.name
                                                "
                                            >
                                                {{
                                                    contract.vehicle?.brand
                                                        ?.name
                                                }}
                                                {{
                                                    contract.vehicle?.model
                                                        ?.name
                                                }}
                                            </span>
                                            <span v-else class="text-slate-500"
                                                >—</span
                                            >
                                            <span
                                                v-if="
                                                    contract.vehicle
                                                        ?.registration_number
                                                "
                                                class="text-slate-600 font-normal"
                                            >
                                                ·
                                                {{
                                                    contract.vehicle
                                                        .registration_number
                                                }}
                                            </span>
                                        </Link>
                                    </div>
                                </div>
                            </div>

                            <!-- Second véhicule (double cabine) -->
                            <div
                                v-if="contract.is_double_cabine && contract.second_vehicle"
                                class="flex items-start gap-3"
                            >
                                <div class="shrink-0 w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center mt-0.5">
                                    <svg class="w-4 h-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0M13 6h3l3 7H4l3-7h3" />
                                    </svg>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-xs font-medium text-slate-500 uppercase tracking-wide">
                                        Véhicule 2 (cabine)
                                    </p>
                                    <Link
                                        :href="route('vehicles.show', contract.second_vehicle?.id)"
                                        class="font-semibold text-slate-900 hover:text-slate-700 hover:underline block"
                                    >
                                        <span v-if="contract.second_vehicle?.brand?.name || contract.second_vehicle?.model?.name">
                                            {{ contract.second_vehicle?.brand?.name }}
                                            {{ contract.second_vehicle?.model?.name }}
                                        </span>
                                        <span v-else class="text-slate-500">—</span>
                                        <span v-if="contract.second_vehicle?.registration_number" class="text-slate-600 font-normal">
                                            · {{ contract.second_vehicle.registration_number }}
                                        </span>
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Colonne droite : Récap prime (sticky sur desktop) -->
                <div class="lg:col-span-1">
                    <section
                        v-if="hasPremiumData"
                        class="rounded-2xl border border-slate-200 bg-white overflow-hidden sticky top-4"
                    >
                        <div
                            class="px-6 py-4 border-b border-slate-100 bg-slate-900"
                        >
                            <h2 class="text-sm font-semibold text-white">
                                Récapitulatif prime
                            </h2>
                        </div>
                        <div class="p-6 space-y-4">
                            <!-- Garanties : chaque réduction s'applique à chaque garantie, puis prime nette (comme Create.vue et PDF) -->
                            <div
                                v-if="guaranteeDisplayItems.length > 0"
                                class="space-y-2 overflow-x-auto"
                            >
                                <p
                                    class="text-xs font-medium text-slate-500 uppercase tracking-wide"
                                >
                                    Garanties (montants après réduction)
                                </p>
                                <table
                                    class="w-full min-w-[240px] text-sm border border-slate-200 rounded-lg overflow-hidden"
                                >
                                    <thead>
                                        <tr class="bg-slate-900 text-white">
                                            <th
                                                class="px-2 py-2 text-left font-semibold text-xs"
                                            >
                                                Désignation
                                            </th>
                                            <th
                                                class="w-28 px-2 py-2 text-right font-semibold text-xs shrink-0"
                                            >
                                                Primes (FCFA)
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="item in guaranteeDisplayItems"
                                            :key="item.key"
                                            class="border-t border-slate-100"
                                        >
                                            <td
                                                class="px-2 py-2 text-slate-700"
                                            >
                                                {{ item.label }}
                                            </td>
                                            <td
                                                class="w-28 px-2 py-2 text-right font-medium text-slate-900 tabular-nums shrink-0 whitespace-nowrap"
                                            >
                                                {{
                                                    item.amountReduced.toLocaleString("fr-FR")
                                                }}
                                            </td>
                                        </tr>
                                        <tr
                                            class="border-t border-slate-200 bg-slate-50 font-semibold"
                                        >
                                            <td
                                                class="px-2 py-2 text-slate-700 text-right"
                                            >
                                                Prime nette
                                            </td>
                                            <td
                                                class="w-28 px-2 py-2 text-right text-slate-900 tabular-nums shrink-0 whitespace-nowrap"
                                            >
                                                {{
                                                    primeNette.toLocaleString("fr-FR")
                                                }}
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Résumé financier -->
                            <div class="flex items-center justify-between pt-2">
                                <p
                                    class="text-xs font-medium text-slate-500 uppercase tracking-wide"
                                >
                                    Résumé Financier
                                </p>
                                <button
                                    v-if="canEditReductions"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                                    @click="showReductionsForm = !showReductionsForm"
                                >
                                    {{ showReductionsForm ? "Fermer l'édition" : "Modifier les réductions" }}
                                </button>
                            </div>
                            <dl class="space-y-2 text-sm">
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">Prime nette</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{ primeNette.toLocaleString("fr-FR") }}
                                    </dd>
                                </div>
                                <div
                                    v-if="reductionBnsPct > 0"
                                    class="flex justify-between gap-2"
                                >
                                    <dt class="text-slate-600">
                                        Réduction BNS
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            reductionBnsPct.toLocaleString(
                                                "fr-FR",
                                                { minimumFractionDigits: 1 },
                                            )
                                        }}
                                        %
                                    </dd>
                                </div>
                                <div
                                    v-if="reductionCommPct > 0"
                                    class="flex justify-between gap-2"
                                >
                                    <dt class="text-slate-600">
                                        Réduction commission
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            reductionCommPct.toLocaleString(
                                                "fr-FR",
                                                { minimumFractionDigits: 1 },
                                            )
                                        }}
                                        %
                                    </dd>
                                </div>
                                <div
                                    v-if="reductionProfPct > 0"
                                    class="flex justify-between gap-2"
                                >
                                    <dt class="text-slate-600">
                                        Réduction profession
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            reductionProfPct.toLocaleString(
                                                "fr-FR",
                                                { minimumFractionDigits: 1 },
                                            )
                                        }}
                                        %
                                    </dd>
                                </div>
                                <div
                                    v-if="reductionOther > 0"
                                    class="flex justify-between gap-2"
                                >
                                    <dt class="text-slate-600">
                                        Réduction autre
                                    </dt>
                                    <dd
                                        class="font-medium text-red-600 tabular-nums text-right"
                                    >
                                        − {{ reductionOther.toLocaleString("fr-FR") }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">
                                        Montant après réduction
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            montantApresReduction.toLocaleString(
                                                "fr-FR",
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div
                                    v-if="canEditReductions && showReductionsForm"
                                    class="mt-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-3 space-y-2"
                                >
                                    <p class="text-[11px] font-medium text-slate-600 uppercase">
                                        Modifier les réductions (root uniquement)
                                    </p>
                                    <div class="grid grid-cols-2 gap-2 text-xs">
                                        <label class="flex flex-col gap-1">
                                            <span class="text-slate-600">% Réduction BNS</span>
                                            <input
                                                v-model.number="reductionsForm.reduction_bns"
                                                type="number"
                                                min="0"
                                                max="100"
                                                step="0.01"
                                                class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs focus:border-slate-500 focus:ring-1 focus:ring-slate-500 focus:outline-none"
                                            />
                                        </label>
                                        <label class="flex flex-col gap-1">
                                            <span class="text-slate-600">% Réduction commission</span>
                                            <input
                                                v-model.number="reductionsForm.reduction_on_commission"
                                                type="number"
                                                min="0"
                                                max="100"
                                                step="0.01"
                                                class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs focus:border-slate-500 focus:ring-1 focus:ring-slate-500 focus:outline-none"
                                            />
                                        </label>
                                        <label class="flex flex-col gap-1">
                                            <span class="text-slate-600">% Réduction profession</span>
                                            <input
                                                v-model.number="reductionsForm.reduction_on_profession_percent"
                                                type="number"
                                                min="0"
                                                max="100"
                                                step="0.01"
                                                class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs focus:border-slate-500 focus:ring-1 focus:ring-slate-500 focus:outline-none"
                                            />
                                        </label>
                                    </div>
                                    <div class="flex justify-end gap-2 pt-1">
                                        <button
                                            type="button"
                                            class="px-3 py-1 rounded-md border border-slate-200 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
                                            @click="showReductionsForm = false"
                                        >
                                            Annuler
                                        </button>
                                        <button
                                            type="button"
                                            class="px-3 py-1 rounded-md bg-slate-900 text-[11px] font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                                            :disabled="updatingReductions"
                                            @click="submitReductions"
                                        >
                                            {{ updatingReductions ? "Enregistrement…" : "Enregistrer" }}
                                        </button>
                                    </div>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">Accessoire</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.accessory_amount ?? 0,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">Taxes</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{ taxesAmount.toLocaleString("fr-FR") }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">Taxe FGA</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.fga_amount ?? 0,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">CEDEAO</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.cedeao_amount ?? 0,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-2">
                                    <dt class="text-slate-600">Prime ASACI</dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.cp_amount ?? 0,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                            </dl>

                            <div
                                class="pt-4 border-t-2 border-slate-200 space-y-2"
                            >
                                <div
                                    class="flex justify-between items-baseline gap-2"
                                >
                                    <span
                                        class="text-sm font-semibold text-slate-700"
                                        >Prime TTC</span
                                    >
                                    <span
                                        class="text-xl font-bold text-slate-900 tabular-nums"
                                    >
                                        {{
                                            totalDisplay.toLocaleString("fr-FR")
                                        }}
                                        FCFA
                                    </span>
                                </div>
                                <div
                                    v-if="(contract.agency_accessory ?? 0) > 0"
                                    class="flex justify-between gap-2 text-sm"
                                >
                                    <dt class="text-slate-600">
                                        Accessoire agence
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.agency_accessory,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                                <div
                                    v-if="(contract.company_accessory ?? 0) > 0"
                                    class="flex justify-between gap-2 text-sm"
                                >
                                    <dt class="text-slate-600">
                                        Accessoire compagnie
                                    </dt>
                                    <dd
                                        class="font-medium text-slate-900 tabular-nums text-right"
                                    >
                                        {{
                                            Number(
                                                contract.company_accessory,
                                            ).toLocaleString("fr-FR")
                                        }}
                                    </dd>
                                </div>
                                <div
                                    v-if="
                                        (contract.agency_accessory ?? 0) > 0 ||
                                        (contract.company_accessory ?? 0) > 0
                                    "
                                    class="flex justify-between items-baseline gap-2 pt-2 border-t border-slate-200"
                                >
                                    <span
                                        class="text-sm font-semibold text-slate-800"
                                        >Montant à payer</span
                                    >
                                    <span
                                        class="text-lg font-bold text-slate-900 tabular-nums"
                                    >
                                        {{
                                            (
                                                totalDisplay +
                                                Number(
                                                    contract.agency_accessory ??
                                                        0,
                                                ) +
                                                Number(
                                                    contract.company_accessory ??
                                                        0,
                                                )
                                            ).toLocaleString("fr-FR")
                                        }}
                                        FCFA
                                    </span>
                                </div>
                            </div>
                        </div>
                    </section>
                    <section
                        v-else-if="contract.total_amount > 0"
                        class="rounded-2xl border border-slate-200 bg-white p-6 flex items-baseline justify-between gap-4"
                    >
                        <h2 class="text-sm font-semibold text-slate-800">
                            Prime TTC
                        </h2>
                        <span
                            class="text-lg font-semibold tabular-nums text-slate-900"
                        >
                            {{
                                Number(contract.total_amount).toLocaleString(
                                    "fr-FR",
                                )
                            }}
                            FCFA
                        </span>
                    </section>
                    <section
                        v-else
                        class="rounded-2xl border border-slate-200 bg-slate-50/50 p-6 text-center text-slate-500 text-sm"
                    >
                        Aucune donnée de prime pour ce contrat.
                    </section>
                </div>
            </div>

            <!-- Pied de page -->
            <div class="flex flex-wrap items-center gap-3 pt-2">
                <Link
                    :href="route('contracts.index')"
                    class="inline-flex items-center gap-2 text-sm font-medium text-slate-600 hover:text-slate-900 transition-colors"
                >
                    ← Retour à la liste des contrats
                </Link>
            </div>
        </div>
    </DashboardLayout>
</template>
