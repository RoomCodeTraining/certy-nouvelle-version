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
import { CONTRACT_STATUS_LABELS, contractStatusTone } from "@/utils/contractStatus";
import { primaryButton, secondaryButton } from "@/utils/asaci";
import Icon from "@/Components/Icon.vue";
import Avatar from "@/Components/Avatar.vue";
import CompanyLogo from "@/Components/CompanyLogo.vue";
import StatusDot from "@/Components/StatusDot.vue";
import DetailHero from "@/Components/Detail/DetailHero.vue";
import DetailSection from "@/Components/Detail/DetailSection.vue";
import FieldGrid from "@/Components/Detail/FieldGrid.vue";
import CoverageBar from "@/Components/Detail/CoverageBar.vue";
import EndorsementTypePicker from "@/Components/Contracts/EndorsementTypePicker.vue";
import DocumentPreview from "@/Components/Asaci/DocumentPreview.vue";
import { formatDate } from "@/utils/formatDate";
import { useConfirm } from "@/Composables/useConfirm";

const props = defineProps({
    contract: Object,
    can_edit_attestation: { type: Boolean, default: false },
    has_attestation: { type: Boolean, default: false },
    gateway: { type: Object, default: () => ({ enabled: false }) },
    asaciDocuments: { type: Array, default: null },
    endorsementTypes: { type: Array, default: () => [] },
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
    { label: contractReference.value !== "—" ? contractReference.value : contractTitle },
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

/** Adresse d'un document : la carte brune lue sur le service CEDEAO a la sienne, d'après le numéro d'attestation. */
const documentUrl = (item) =>
    item.cedeao ? route("contracts.cedeao", props.contract.id, item.cedeao) : route("contracts.asaci-document", props.contract.id, item.id);

/** Affichés côte à côte quand la plateforme les fournit : attestation CIMA, carte brune CEDEAO et reçu de paiement. */
const officialDocuments = computed(() =>
    [
        { kind: "attestation", label: "Attestation CIMA", number: props.contract?.attestation_number },
        { kind: "brown_card", label: "Carte brune CEDEAO", number: props.contract?.metadata?.brown_card_number },
        { kind: "receipt", label: "Reçu de paiement", number: null },
    ]
        .map((official) => ({ ...official, document: (props.asaciDocuments ?? []).find((item) => item.kind === official.kind) }))
        .filter((official) => official.document),
);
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

const fcfa = (value) => `${Number(value ?? 0).toLocaleString("fr-FR")} FCFA`;
const statusTone = computed(() => contractStatusTone(props.contract?.status));
const dealLabel = computed(() =>
    isNewBusiness.value ? "Nouvelle affaire" : isEndorsementContract.value ? "Avenant" : "Renouvellement",
);
const dealDot = computed(() =>
    isNewBusiness.value ? "bg-emerald-500" : isEndorsementContract.value ? "bg-amber-500" : "bg-violet-500",
);
const typeLabel = computed(() => contractTypeLabel(props.contract?.contract_type));

/** Frais d'intermédiation ajoutés à la prime TTC. */
const agencyAccessory = computed(() => Number(props.contract?.agency_accessory ?? 0));
const companyAccessory = computed(() => Number(props.contract?.company_accessory ?? 0));
const amountToPay = computed(() => totalDisplay.value + agencyAccessory.value + companyAccessory.value);

/** Composition de la prime TTC, pour la barre et le détail (les postes nuls après les trois premiers sont masqués). */
const premiumParts = computed(() => {
    const c = props.contract ?? {};
    return [
        { key: "net", label: "Prime après réduction", amount: montantApresReduction.value, color: "bg-brand-primary", always: true },
        { key: "accessory", label: "Accessoire", amount: Number(c.accessory_amount ?? 0), color: "bg-slate-800", always: true },
        { key: "taxes", label: "Taxes", amount: taxesAmount.value, color: "bg-slate-400", always: true },
        { key: "fga", label: "Taxe FGA", amount: Number(c.fga_amount ?? 0), color: "bg-slate-300" },
        { key: "cedeao", label: "CEDEAO", amount: Number(c.cedeao_amount ?? 0), color: "bg-slate-200" },
        { key: "cp", label: "Prime ASACI", amount: Number(c.cp_amount ?? 0), color: "bg-sky-300" },
    ].filter((part) => part.always || part.amount > 0);
});
const premiumPartsTotal = computed(() => premiumParts.value.reduce((sum, part) => sum + Math.max(0, part.amount), 0));

const reductionChips = computed(() =>
    [
        ["BNS", reductionBnsPct.value, "%"],
        ["Commission", reductionCommPct.value, "%"],
        ["Profession", reductionProfPct.value, "%"],
    ]
        .filter(([, value]) => value > 0)
        .map(([label, value]) => `${label} −${value.toLocaleString("fr-FR", { maximumFractionDigits: 1 })} %`)
        .concat(reductionOther.value > 0 ? [`Autre −${reductionOther.value.toLocaleString("fr-FR")}`] : []),
);

const contractFields = computed(() => {
    const c = props.contract ?? {};
    return [
        { key: "reference", label: "Référence", value: c.reference, mono: true },
        { key: "policy", label: "Numéro de police", value: c.policy_number, mono: true },
        { key: "type", label: "Type de contrat", value: typeLabel.value },
        { key: "company", label: "Compagnie", value: c.company?.name },
        { key: "start", label: "Date d'effet", value: c.start_date ? formatDate(c.start_date) : null },
        { key: "end", label: "Date d'échéance", value: c.end_date ? formatDate(c.end_date) : null },
        { key: "endorsement", label: "Type d'avenant", value: currentEndorsementTypeLabel.value || null },
        {
            key: "attestation",
            label: c.is_double_cabine ? "Attestation véhicule 1" : "N° d'attestation",
            value: c.attestation_number,
            mono: true,
        },
        ...(c.is_double_cabine
            ? [{ key: "attestation2", label: "Attestation véhicule 2", value: secondAttestationNumber.value, mono: true }]
            : []),
        ...(isAsaci.value || c.metadata?.brown_card_number
            ? [{ key: "brownCard", label: "N° carte brune CEDEAO", value: c.metadata?.brown_card_number, mono: true }]
            : []),
        {
            key: "optional",
            label: "Garanties optionnelles",
            value: Number(c.optional_guarantees_amount ?? 0) > 0 ? fcfa(c.optional_guarantees_amount) : null,
        },
    ];
});

const linkedContracts = computed(() => [
    ...(parentContract.value ? [{ ...parentContract.value, relation: "Contrat d'origine" }] : []),
    ...childContractsSorted.value.map((child) => ({ ...child, relation: null })),
]);

function vehicleName(vehicle) {
    return [vehicle?.brand?.name, vehicle?.model?.name].filter(Boolean).join(" ") || "Véhicule";
}

/** Historique : création, dernière modification, prise d'effet et échéance (les dates à venir en creux). */
const timeline = computed(() => {
    const c = props.contract ?? {};
    const now = Date.now();
    const at = (value) => (value ? new Date(String(value).length <= 10 ? `${value}T00:00:00` : value).getTime() : null);
    const items = [];
    if (c.created_at) items.push({ key: "created", label: "Création", who: c.created_by?.name, date: c.created_at });
    if (c.updated_at && String(c.updated_at).slice(0, 16) !== String(c.created_at ?? "").slice(0, 16)) {
        items.push({ key: "updated", label: "Dernière modification", who: c.updated_by?.name, date: c.updated_at });
    }
    if (c.start_date) items.push({ key: "start", label: "Prise d'effet", date: c.start_date });
    if (c.end_date) items.push({ key: "end", label: "Échéance", date: c.end_date });
    return items
        .map((item) => ({ ...item, done: at(item.date) <= now }))
        .sort((a, b) => at(a.date) - at(b.date));
});

function markAttestationIssued(contract) {
    router.post(route("contracts.mark-attestation-issued", contract.id));
}
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" crumbs-only />
        </template>

        <div class="space-y-6">
            <!-- Identité du contrat et faits clés -->
            <DetailHero :title="contractReference">
                <template #media>
                    <span
                        class="w-14 h-14 rounded-2xl bg-white grid place-items-center shadow-[0_0_0_1px_var(--color-slate-200),0_2px_6px_rgba(0,0,0,0.05)]"
                    >
                        <CompanyLogo
                            :name="contract.company?.name ?? ''"
                            :logo-url="contract.company?.logo_url"
                            :size="40"
                        />
                    </span>
                </template>
                <template #eyebrow>
                    <span
                        class="inline-flex items-center gap-1.5 h-6 px-2 rounded-md bg-white text-xs font-medium text-slate-700 shadow-[0_0_0_1px_var(--color-slate-200)]"
                    >
                        <span class="w-1.5 h-1.5 rounded-full" :class="dealDot" aria-hidden="true" />
                        {{ dealLabel }}
                    </span>
                    <StatusDot :label="statusConfig.label" :tone="statusTone" />
                    <span
                        v-if="contract.contract_type"
                        :class="[
                            'inline-flex items-center h-6 rounded-md border px-2 text-xs font-medium',
                            attestationColorClasses(contract.contract_type),
                        ]"
                    >
                        Attestation {{ attestationColorLabel(contract.contract_type) }}
                    </span>
                </template>
                <template #subtitle>
                    <span>{{ typeLabel }}</span>
                    <template v-if="contract.company?.name">
                        <span class="text-slate-300" aria-hidden="true">·</span>
                        <span>{{ contract.company.name }}</span>
                    </template>
                    <template v-if="contract.policy_number">
                        <span class="text-slate-300" aria-hidden="true">·</span>
                        <span>Police <span class="font-mono text-slate-800">{{ contract.policy_number }}</span></span>
                    </template>
                </template>
                <template #actions>
                    <template v-if="canEdit">
                        <Link :href="route('contracts.edit', contract.id)" :class="secondaryButton">
                            <Icon name="pen" :size="15" /> Modifier
                        </Link>
                        <button type="button" :class="primaryButton" @click="validateContract(contract)">
                            <Icon name="check" :size="15" />
                            {{ isEndorsementContract ? "Valider l'avenant" : "Valider le contrat" }}
                        </button>
                    </template>
                    <a
                        v-else
                        :href="route('contracts.pdf', contract.id)"
                        target="_blank"
                        rel="noopener noreferrer"
                        :class="secondaryButton"
                    >
                        <Icon name="download" :size="15" /> PDF
                    </a>
                    <Link v-if="canRenew" :href="route('contracts.renew', contract.id)" :class="secondaryButton">
                        <Icon name="refresh" :size="15" /> Renouveler
                    </Link>
                    <a v-if="canEndorse && endorsementTypes.length" href="#avenant" :class="primaryButton">
                        <Icon name="filePlus" :size="15" /> Créer un avenant
                    </a>
                    <Link v-else-if="canEndorse" :href="route('contracts.endorse', contract.id)" :class="primaryButton">
                        <Icon name="filePlus" :size="15" /> Créer un avenant
                    </Link>
                    <button
                        v-if="canCancel"
                        type="button"
                        class="inline-flex items-center justify-center gap-2 min-h-[38px] px-3 rounded-[10px] text-sm font-medium text-red-600 hover:bg-red-50"
                        @click="cancel(contract)"
                    >
                        <Icon name="ban" :size="15" /> Annuler
                    </button>
                </template>
                <template #facts>
                    <div>
                        <dt class="text-xs text-slate-500">Prime TTC</dt>
                        <dd class="mt-1 text-[22px] leading-7 font-semibold tracking-[-0.02em] text-slate-900 tabular-nums">
                            {{ totalDisplay > 0 ? totalDisplay.toLocaleString("fr-FR") : "—" }}
                            <span v-if="totalDisplay > 0" class="text-sm font-medium text-slate-500">FCFA</span>
                        </dd>
                        <p v-if="amountToPay !== totalDisplay" class="mt-1 text-xs text-slate-500">
                            À payer <span class="font-medium text-slate-700 tabular-nums">{{ fcfa(amountToPay) }}</span>
                        </p>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500 mb-1">Couverture</dt>
                        <dd>
                            <CoverageBar :start="contract.start_date" :end="contract.end_date" :status="contract.status" />
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Assuré</dt>
                        <dd class="mt-1.5">
                            <Link
                                v-if="contract.client"
                                :href="route('clients.show', contract.client.id)"
                                class="group flex items-center gap-2.5 min-w-0"
                            >
                                <Avatar :name="contract.client.full_name" :size="32" />
                                <span class="min-w-0">
                                    <span class="block text-sm font-medium text-slate-900 truncate group-hover:underline">{{
                                        contract.client.full_name
                                    }}</span>
                                    <span class="block text-xs text-slate-500 truncate">{{
                                        contract.client.phone || contract.client.email || contract.client.reference
                                    }}</span>
                                </span>
                            </Link>
                            <span v-else class="text-sm text-slate-400">—</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Véhicule{{ contract.is_double_cabine ? "s" : "" }}</dt>
                        <dd class="mt-1.5">
                            <Link
                                v-if="contract.vehicle"
                                :href="route('vehicles.show', contract.vehicle.id)"
                                class="group flex items-center gap-2.5 min-w-0"
                            >
                                <span class="w-8 h-8 shrink-0 rounded-full grid place-items-center bg-slate-900 text-white">
                                    <Icon name="car" :size="15" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-sm font-medium text-slate-900 truncate group-hover:underline">{{
                                        vehicleName(contract.vehicle)
                                    }}</span>
                                    <span
                                        v-if="contract.vehicle.registration_number"
                                        class="inline-block mt-0.5 px-1.5 rounded border border-slate-300 bg-white font-mono text-[11px] leading-[18px] text-slate-700"
                                        >{{ contract.vehicle.registration_number }}</span
                                    >
                                </span>
                            </Link>
                            <span v-else class="text-sm text-slate-400">—</span>
                        </dd>
                    </div>
                </template>
            </DetailHero>

            <!-- Contrat en brouillon : explication du parcours ASACI qui suivra la validation -->
            <GatewayJourneyNotice
                v-if="gatewayEnabled && contract.status === 'draft'"
                intro="Après la validation de ce contrat, un lien sera généré pour que l'assuré dépose ses pièces ; ASACI vérifie ensuite la prime RC, puis l'assuré procède au paiement et l'attestation est émise."
            />

            <!-- Souscription & attestation ASACI (gateway) -->
            <GatewaySubscriptionCard
                v-if="gatewayEnabled && showPostValidateRecap"
                :contract-id="contract.id"
                :gateway="gateway"
                :pdf-url="route('contracts.pdf', contract.id)"
                :is-double-cabine="!!contract.is_double_cabine"
            />

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
                <div class="lg:col-span-2 space-y-6 min-w-0">
                    <!-- Attestation (hors parcours gateway et hors ASACI) -->
                    <DetailSection
                        v-if="showPostValidateRecap && !gatewayEnabled && !isAsaci"
                        title="Attestation"
                        icon="shieldCheck"
                        :description="
                            can_edit_attestation
                                ? 'Le contrat est validé : l\'attestation digitale peut être générée.'
                                : isActive && has_attestation
                                  ? 'L\'attestation digitale a été générée pour ce contrat.'
                                  : 'Une fois le contrat actif, l\'attestation digitale pourra être générée.'
                        "
                    >
                        <div
                            v-if="isActive && has_attestation && (contract.attestation_number || contract.attestation_link)"
                            class="grid gap-3"
                            :class="contract.is_double_cabine && hasSecondAttestation ? 'sm:grid-cols-2' : ''"
                        >
                            <div
                                v-for="item in [
                                    { n: contract.attestation_number, link: contract.attestation_link, label: contract.is_double_cabine ? 'Véhicule 1' : 'Attestation digitale' },
                                    ...(contract.is_double_cabine && hasSecondAttestation
                                        ? [{ n: secondAttestationNumber, link: secondAttestationLink, label: 'Véhicule 2' }]
                                        : []),
                                ]"
                                :key="item.label"
                                class="flex items-center gap-3 rounded-xl p-3.5 bg-emerald-50/60 shadow-[inset_0_0_0_1px_rgb(16_185_129/0.18)]"
                            >
                                <span class="w-9 h-9 shrink-0 rounded-[10px] grid place-items-center bg-emerald-500 text-white">
                                    <Icon name="shieldCheck" :size="17" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-xs text-emerald-800/80">{{ item.label }}</span>
                                    <span class="block font-mono text-sm font-semibold text-slate-900 truncate">{{
                                        item.n ? `N° ${item.n}` : "Attestation émise"
                                    }}</span>
                                </span>
                                <a
                                    v-if="item.link"
                                    :href="item.link"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :class="secondaryButton"
                                >
                                    <Icon name="download" :size="15" /> PDF
                                </a>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2" :class="isActive && has_attestation && (contract.attestation_number || contract.attestation_link) ? 'mt-4' : ''">
                            <template v-if="can_edit_attestation">
                                <form
                                    :action="route('contracts.generate-attestation', contract.id)"
                                    method="post"
                                    class="inline"
                                    @submit="generatingAttestation = true"
                                >
                                    <input type="hidden" name="_token" :value="csrfToken" />
                                    <button type="submit" :disabled="generatingAttestation" :class="primaryButton">
                                        <Icon name="shieldCheck" :size="15" />
                                        {{ generatingAttestation ? "Génération…" : "Générer l'attestation digitale" }}
                                    </button>
                                </form>
                                <button type="button" :class="secondaryButton" @click="markAttestationIssued(contract)">
                                    J'ai déjà généré l'attestation
                                </button>
                            </template>
                            <Link
                                v-else-if="!(isActive && has_attestation && (contract.attestation_number || contract.attestation_link))"
                                :href="route('digital.attestations')"
                                :class="secondaryButton"
                            >
                                Consulter les attestations
                            </Link>
                            <a
                                :href="route('contracts.pdf', contract.id)"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1.5 px-2 text-sm font-medium text-slate-600 hover:text-slate-900"
                            >
                                Contrat en PDF <Icon name="arrowRight" :size="14" />
                            </a>
                        </div>
                    </DetailSection>

                    <!-- Documents du contrat émis par la plateforme ASACI -->
                    <DetailSection v-if="isAsaci" title="Documents" icon="files" description="Émis par la plateforme ASACI">
                        <Deferred data="asaciDocuments">
                            <template #fallback>
                                <div class="grid sm:grid-cols-2 gap-2" role="status" aria-label="Chargement des documents">
                                    <div v-for="n in 2" :key="n" class="h-[58px] rounded-xl bg-slate-100 animate-pulse" />
                                </div>
                            </template>
                            <p v-if="asaciDocuments === null" class="flex items-center gap-2 text-sm text-red-600">
                                <Icon name="alert" :size="16" /> Plateforme ASACI indisponible. Rechargez la page dans
                                quelques instants.
                            </p>
                            <p v-else-if="!asaciDocuments.length" class="text-sm text-slate-500">
                                Aucun document disponible pour l'instant.
                            </p>
                            <div v-else class="space-y-4">
                                <div v-if="officialDocuments.length" class="grid gap-4 xl:grid-cols-2">
                                    <DocumentPreview
                                        v-for="official in officialDocuments"
                                        :key="official.kind"
                                        :label="official.label"
                                        :number="official.number"
                                        :url="documentUrl(official.document)"
                                    />
                                </div>
                                <div class="grid sm:grid-cols-2 gap-2">
                                    <a
                                        v-for="item in asaciDocuments"
                                        :key="item.id"
                                        :href="documentUrl(item)"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="group flex items-center gap-3 rounded-xl p-3 shadow-[inset_0_0_0_1px_var(--color-slate-200)] hover:bg-slate-50"
                                    >
                                        <span class="w-9 h-9 shrink-0 rounded-[10px] grid place-items-center bg-red-50 text-red-600">
                                            <Icon name="file" :size="17" />
                                        </span>
                                        <span class="flex-1 min-w-0 text-sm font-medium text-slate-900 truncate">{{ item.name }}</span>
                                        <Icon name="download" :size="16" class="text-slate-400 group-hover:text-slate-900" />
                                    </a>
                                </div>
                            </div>
                        </Deferred>
                    </DetailSection>

                    <!-- Avenant rapide : chaque carte ouvre le formulaire avec le type choisi -->
                    <DetailSection
                        v-if="canEndorse && endorsementTypes.length"
                        id="avenant"
                        title="Faire un avenant"
                        icon="filePlus"
                        description="Choisissez le changement à apporter au contrat."
                        class="scroll-mt-6"
                    >
                        <EndorsementTypePicker :types="endorsementTypes" :contract-id="contract.id" :columns="3" />
                    </DetailSection>

                    <!-- Informations -->
                    <DetailSection title="Informations du contrat" icon="file">
                        <FieldGrid :fields="contractFields">
                            <template #field-type="{ field }">
                                {{ field.value }}
                            </template>
                            <template #field-company="{ field }">
                                <span class="inline-flex items-center gap-2">
                                    <CompanyLogo :name="field.value" :logo-url="contract.company?.logo_url" :size="20" />
                                    {{ field.value }}
                                </span>
                            </template>
                        </FieldGrid>
                    </DetailSection>

                    <!-- Assuré et véhicule(s) -->
                    <DetailSection title="Assuré et véhicule" icon="users">
                        <div class="grid sm:grid-cols-2 gap-3">
                            <Link
                                v-if="contract.client"
                                :href="route('clients.show', contract.client.id)"
                                class="group rounded-xl p-4 shadow-[inset_0_0_0_1px_var(--color-slate-200)] hover:bg-slate-50/70 transition-colors"
                            >
                                <div class="flex items-center gap-3">
                                    <Avatar :name="contract.client.full_name" :size="40" />
                                    <div class="min-w-0 flex-1">
                                        <p class="text-xs text-slate-500">Assuré</p>
                                        <p class="text-[15px] font-semibold text-slate-900 truncate">{{ contract.client.full_name }}</p>
                                    </div>
                                    <Icon name="chevronRight" :size="16" class="text-slate-300 group-hover:text-slate-900" />
                                </div>
                                <ul class="mt-3 space-y-1.5 text-[13px] text-slate-600">
                                    <li v-if="contract.client.phone" class="flex items-center gap-2">
                                        <Icon name="phone" :size="14" class="text-slate-400" /> {{ contract.client.phone }}
                                    </li>
                                    <li v-if="contract.client.email" class="flex items-center gap-2 min-w-0">
                                        <Icon name="mail" :size="14" class="text-slate-400" />
                                        <span class="truncate">{{ contract.client.email }}</span>
                                    </li>
                                    <li v-if="contract.client.reference" class="flex items-center gap-2">
                                        <Icon name="hash" :size="14" class="text-slate-400" />
                                        <span class="font-mono">{{ contract.client.reference }}</span>
                                    </li>
                                </ul>
                            </Link>
                            <Link
                                v-for="(vehicle, index) in [contract.vehicle, contract.is_double_cabine ? contract.second_vehicle : null].filter(Boolean)"
                                :key="vehicle.id"
                                :href="route('vehicles.show', vehicle.id)"
                                class="group rounded-xl p-4 shadow-[inset_0_0_0_1px_var(--color-slate-200)] hover:bg-slate-50/70 transition-colors"
                            >
                                <div class="flex items-center gap-3">
                                    <span class="w-10 h-10 shrink-0 rounded-full grid place-items-center bg-slate-900 text-white">
                                        <Icon name="car" :size="18" />
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-xs text-slate-500">
                                            {{
                                                contract.is_double_cabine
                                                    ? index === 0
                                                        ? "Véhicule 1 · charge utile"
                                                        : "Véhicule 2 · cabine"
                                                    : "Véhicule"
                                            }}
                                        </p>
                                        <p class="text-[15px] font-semibold text-slate-900 truncate">{{ vehicleName(vehicle) }}</p>
                                    </div>
                                    <Icon name="chevronRight" :size="16" class="text-slate-300 group-hover:text-slate-900" />
                                </div>
                                <div class="mt-3 flex flex-wrap items-center gap-2 text-[13px] text-slate-600">
                                    <span
                                        v-if="vehicle.registration_number"
                                        class="inline-flex items-center h-6 px-2 rounded-md border border-slate-300 bg-white font-mono text-xs font-medium text-slate-800 shadow-[0_1px_0_rgba(0,0,0,0.04)]"
                                        >{{ vehicle.registration_number }}</span
                                    >
                                    <span v-if="vehicle.reference" class="font-mono text-slate-500">{{ vehicle.reference }}</span>
                                </div>
                            </Link>
                        </div>
                    </DetailSection>

                    <!-- Contrats liés -->
                    <DetailSection
                        title="Contrats liés"
                        icon="link"
                        :description="
                            linkedContracts.length
                                ? [parentContract ? 'Contrat d\'origine' : '', childCountsSummary].filter(Boolean).join(' · ')
                                : 'Renouvellements et avenants rattachés'
                        "
                        :flush="linkedContracts.length > 0"
                    >
                        <p v-if="!linkedContracts.length" class="text-sm text-slate-500">
                            Aucun renouvellement ni avenant lié à ce contrat pour l'instant.
                        </p>
                        <ul v-else class="divide-y divide-slate-100">
                            <li v-for="linked in linkedContracts" :key="linked.id">
                                <Link
                                    :href="route('contracts.show', linked.id)"
                                    class="group flex items-center gap-3 px-5 sm:px-6 py-3.5 hover:bg-slate-50/70 transition-colors"
                                    :aria-label="`Voir le contrat ${linked.reference ?? linked.id}`"
                                >
                                    <span
                                        class="w-9 h-9 shrink-0 rounded-[10px] grid place-items-center"
                                        :class="contractDealTypeBadgeClass(linked)"
                                    >
                                        <Icon
                                            :name="!linked.parent_id ? 'file' : contractIsEndorsement(linked) ? 'pen' : 'refresh'"
                                            :size="16"
                                        />
                                    </span>
                                    <span class="flex-1 min-w-0">
                                        <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                            <span class="font-mono text-sm font-medium text-slate-900">{{ linked.reference ?? "—" }}</span>
                                            <span class="text-xs text-slate-500">
                                                {{ linked.relation ?? contractDealTypeLabel(linked) }}
                                                <template v-if="contractIsEndorsement(linked) && childEndorsementTypeLabel(linked)">
                                                    · {{ childEndorsementTypeLabel(linked) }}</template
                                                >
                                            </span>
                                        </span>
                                        <span class="block text-[13px] text-slate-500 truncate">
                                            {{ formatDate(linked.start_date) }} → {{ formatDate(linked.end_date) }}
                                            <template v-if="linked.company?.name"> · {{ linked.company.name }}</template>
                                        </span>
                                    </span>
                                    <span class="hidden sm:flex flex-col items-end gap-0.5 shrink-0">
                                        <span class="text-sm font-medium text-slate-900 tabular-nums">{{
                                            linked.total_amount != null ? fcfa(linked.total_amount) : "—"
                                        }}</span>
                                        <StatusDot
                                            :label="CONTRACT_STATUS_LABELS[linked.status] ?? linked.status"
                                            :tone="contractStatusTone(linked.status)"
                                        />
                                    </span>
                                    <Icon name="chevronRight" :size="16" class="text-slate-300 group-hover:text-slate-900" />
                                </Link>
                            </li>
                        </ul>
                    </DetailSection>
                </div>

                <!-- Colonne droite : prime et historique -->
                <div class="space-y-6 lg:sticky lg:top-6 min-w-0">
                    <DetailSection v-if="hasPremiumData" title="Prime" icon="coins">
                        <template #actions>
                            <button
                                v-if="canEditReductions"
                                type="button"
                                class="text-xs font-medium text-slate-600 hover:text-slate-900"
                                @click="showReductionsForm = !showReductionsForm"
                            >
                                {{ showReductionsForm ? "Fermer" : "Réductions" }}
                            </button>
                        </template>

                        <p class="text-xs text-slate-500">Prime TTC</p>
                        <p class="mt-0.5 text-[30px] leading-9 font-semibold tracking-[-0.03em] text-slate-900 tabular-nums">
                            {{ totalDisplay.toLocaleString("fr-FR") }}
                            <span class="text-base font-medium text-slate-400">FCFA</span>
                        </p>

                        <!-- Composition de la prime -->
                        <div
                            v-if="premiumPartsTotal > 0"
                            class="mt-4 flex h-2 gap-[2px] rounded-full overflow-hidden"
                            role="img"
                            :aria-label="premiumParts.map((part) => `${part.label} ${part.amount.toLocaleString('fr-FR')}`).join(', ')"
                        >
                            <span
                                v-for="part in premiumParts.filter((p) => p.amount > 0)"
                                :key="part.key"
                                :class="part.color"
                                :style="{ width: `${(part.amount / premiumPartsTotal) * 100}%` }"
                            />
                        </div>
                        <dl class="mt-4 space-y-2 text-sm">
                            <div v-for="part in premiumParts" :key="part.key" class="flex items-center gap-2">
                                <span class="w-2 h-2 rounded-[3px]" :class="part.color" aria-hidden="true" />
                                <dt class="flex-1 text-slate-600">{{ part.label }}</dt>
                                <dd class="font-medium text-slate-900 tabular-nums">{{ part.amount.toLocaleString("fr-FR") }}</dd>
                            </div>
                        </dl>

                        <div v-if="reductionChips.length" class="mt-3 flex flex-wrap gap-1.5">
                            <span
                                v-for="chip in reductionChips"
                                :key="chip"
                                class="inline-flex items-center gap-1 h-6 px-2 rounded-md bg-emerald-50 text-xs font-medium text-emerald-700"
                            >
                                <Icon name="percent" :size="12" /> {{ chip }}
                            </span>
                        </div>

                        <div v-if="canEditReductions && showReductionsForm" class="mt-4 rounded-xl bg-slate-50 p-3.5 space-y-3">
                            <p class="text-xs font-medium text-slate-600">Modifier les réductions (root uniquement)</p>
                            <div class="grid grid-cols-3 gap-2 text-xs">
                                <label
                                    v-for="[key, label] in [
                                        ['reduction_bns', 'BNS %'],
                                        ['reduction_on_commission', 'Commission %'],
                                        ['reduction_on_profession_percent', 'Profession %'],
                                    ]"
                                    :key="key"
                                    class="flex flex-col gap-1"
                                >
                                    <span class="text-slate-600">{{ label }}</span>
                                    <input
                                        v-model.number="reductionsForm[key]"
                                        type="number"
                                        min="0"
                                        max="100"
                                        step="0.01"
                                        class="w-full h-8 rounded-lg border border-slate-200 bg-white px-2 text-xs focus:border-slate-900 focus:ring-4 focus:ring-slate-900/5 focus:outline-none"
                                    />
                                </label>
                            </div>
                            <div class="flex justify-end gap-2">
                                <button type="button" :class="secondaryButton" class="!min-h-8 !text-xs" @click="showReductionsForm = false">
                                    Annuler
                                </button>
                                <button
                                    type="button"
                                    :class="primaryButton"
                                    class="!min-h-8 !text-xs"
                                    :disabled="updatingReductions"
                                    @click="submitReductions"
                                >
                                    {{ updatingReductions ? "Enregistrement…" : "Enregistrer" }}
                                </button>
                            </div>
                        </div>

                        <!-- Garanties -->
                        <div v-if="guaranteeDisplayItems.length" class="mt-5 pt-4 border-t border-dashed border-slate-200">
                            <p class="text-xs font-medium text-slate-500 mb-2">Garanties · après réduction</p>
                            <ul class="space-y-1.5 text-sm">
                                <li v-for="item in guaranteeDisplayItems" :key="item.key" class="flex items-center justify-between gap-3">
                                    <span class="flex items-center gap-2 text-slate-700 min-w-0">
                                        <Icon name="shield" :size="14" class="text-slate-400" />
                                        <span class="truncate">{{ item.label }}</span>
                                    </span>
                                    <span class="font-medium text-slate-900 tabular-nums">{{
                                        item.amountReduced.toLocaleString("fr-FR")
                                    }}</span>
                                </li>
                                <li class="flex items-center justify-between gap-3 pt-1.5 text-slate-900 font-semibold">
                                    <span>Prime nette</span>
                                    <span class="tabular-nums">{{ primeNette.toLocaleString("fr-FR") }}</span>
                                </li>
                            </ul>
                        </div>

                        <!-- Frais d'intermédiation -->
                        <div v-if="amountToPay !== totalDisplay" class="mt-5 rounded-xl bg-slate-900 text-white p-4">
                            <dl class="space-y-1.5 text-[13px] text-white/70">
                                <div v-if="agencyAccessory > 0" class="flex justify-between gap-2">
                                    <dt>Accessoire agence</dt>
                                    <dd class="tabular-nums">{{ agencyAccessory.toLocaleString("fr-FR") }}</dd>
                                </div>
                                <div v-if="companyAccessory > 0" class="flex justify-between gap-2">
                                    <dt>Accessoire compagnie</dt>
                                    <dd class="tabular-nums">{{ companyAccessory.toLocaleString("fr-FR") }}</dd>
                                </div>
                            </dl>
                            <div class="mt-2 pt-2 border-t border-white/10 flex items-baseline justify-between gap-2">
                                <span class="text-sm font-medium">Montant à payer</span>
                                <span class="text-lg font-semibold tabular-nums">{{ fcfa(amountToPay) }}</span>
                            </div>
                        </div>
                    </DetailSection>
                    <DetailSection v-else title="Prime" icon="coins">
                        <p v-if="contract.total_amount > 0" class="text-[30px] leading-9 font-semibold tracking-[-0.03em] text-slate-900 tabular-nums">
                            {{ Number(contract.total_amount).toLocaleString("fr-FR") }}
                            <span class="text-base font-medium text-slate-400">FCFA</span>
                        </p>
                        <p v-else class="text-sm text-slate-500">Aucune donnée de prime pour ce contrat.</p>
                    </DetailSection>

                    <!-- Historique -->
                    <DetailSection v-if="timeline.length" title="Historique" icon="history">
                        <ol class="relative">
                            <li v-for="(item, index) in timeline" :key="item.key" class="relative flex gap-3 pb-4 last:pb-0">
                                <span
                                    v-if="index < timeline.length - 1"
                                    class="absolute left-[5px] top-4 bottom-0 w-px"
                                    :class="timeline[index + 1].done ? 'bg-slate-300' : 'bg-[repeating-linear-gradient(to_bottom,var(--color-slate-300)_0_3px,transparent_3px_6px)]'"
                                    aria-hidden="true"
                                />
                                <span
                                    class="relative mt-1 w-[11px] h-[11px] shrink-0 rounded-full"
                                    :class="item.done ? 'bg-slate-900 ring-4 ring-white' : 'bg-white ring-[1.5px] ring-inset ring-slate-300'"
                                    aria-hidden="true"
                                />
                                <div class="min-w-0">
                                    <p class="text-sm font-medium" :class="item.done ? 'text-slate-900' : 'text-slate-500'">
                                        {{ item.label }}
                                    </p>
                                    <p class="text-xs text-slate-500">
                                        {{ formatDate(item.date) }}<template v-if="item.who"> · par {{ item.who }}</template>
                                    </p>
                                </div>
                            </li>
                        </ol>
                    </DetailSection>
                </div>
            </div>
        </div>
    </DashboardLayout>
</template>
