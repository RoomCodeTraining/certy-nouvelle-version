<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { router, usePage } from "@inertiajs/vue3";
import { route } from "@/route";
import { useGatewayPolling } from "@/Composables/useGatewayPolling";

const props = defineProps({
    contractId: { type: Number, required: true },
    gateway: { type: Object, required: true },
    pdfUrl: { type: String, default: null },
    isDoubleCabine: { type: Boolean, default: false },
});

const page = usePage();
const errors = computed(() => page.props.errors ?? {});

const { state, lastSyncAt, syncError, polling, isActive, pollNow } = useGatewayPolling(
    props.contractId,
    () => props.gateway,
    {
        // Attestation émise : on recharge le reste de la fiche (statut du contrat, bloc attestation…)
        onAttestationIssued: () =>
            router.reload({ only: ["contract", "has_attestation", "can_edit_attestation", "gateway"] }),
    },
);

const g = computed(() => state.value ?? {});
const busy = ref(false);
const copied = ref(null);

/* ---------- Horloge (« mis à jour il y a … », expiration du lien) ---------- */
const now = ref(Date.now());
let clock = null;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 1000)));
onBeforeUnmount(() => clearInterval(clock));

const lastSyncLabel = computed(() => {
    if (!lastSyncAt.value) return "jamais synchronisé";
    const s = Math.max(0, Math.round((now.value - lastSyncAt.value.getTime()) / 1000));
    if (s < 5) return "à l'instant";
    if (s < 60) return `il y a ${s} s`;
    const m = Math.round(s / 60);
    return m < 60 ? `il y a ${m} min` : `le ${formatDateTime(lastSyncAt.value)}`;
});

const linkExpiresIn = computed(() => {
    if (!g.value.magic_link_expires_at) return null;
    const ms = new Date(g.value.magic_link_expires_at).getTime() - now.value;
    if (ms <= 0) return "expiré";
    const h = Math.floor(ms / 3600000);
    const m = Math.floor((ms % 3600000) / 60000);
    return h > 0 ? `${h} h ${String(m).padStart(2, "0")}` : `${m} min`;
});

/* ---------- Étapes ---------- */
const status = computed(() => g.value.status ?? null);
const premiumOk = computed(() => g.value.premium_check?.status === "OK");
const premiumKo = computed(() => g.value.premium_check && g.value.premium_check.status !== "OK");
const paid = computed(() => g.value.payment?.paid === true || g.value.payment?.status === "PAID");
const paymentFailed = computed(() => g.value.payment?.status === "FAILED");
const attestations = computed(() => g.value.attestations ?? []);
const isValid = computed(() => ["VALID", "VALIDE"].includes(status.value));

const STEP_DEFS = [
    { key: "request", label: "Demande" },
    { key: "documents", label: "Pièces assuré" },
    { key: "elink", label: "Vérification" },
    { key: "premium", label: "Contrôle prime" },
    { key: "payment", label: "Paiement" },
    { key: "certificate", label: "Attestation" },
];

/** État de chaque étape : done | current | failed | todo */
const steps = computed(() => {
    const st = status.value;
    let done = 0;
    let current = 0;
    let failed = null;

    if (!g.value.request_id) {
        current = 0;
    } else if (st === "EN_ATTENTE_DOCUMENTS") {
        done = 1; current = 1;
    } else if (st === "A_CORRIGER") {
        done = 1; current = 1; failed = 1;
    } else if (st === "EXPIRE") {
        done = 1; current = 1; failed = 1;
    } else if (st === "DOCUMENTS_RECUS" || st === "TRANSMIS_ELINK") {
        done = 2; current = 2;
    } else if (st === "ERREUR_TRANSMISSION") {
        done = 2; current = 2; failed = 2;
    } else if (isValid.value) {
        done = 3; current = 3;
        if (premiumKo.value) failed = 3;
        if (premiumOk.value) { done = 4; current = 4; }
        if (paymentFailed.value) failed = 4;
        if (paid.value) { done = 5; current = 5; }
    } else if (st === "CLOTURE") {
        done = 5; current = 5;
    }
    if (attestations.value.length > 0) {
        done = 6; current = -1;
    }

    return STEP_DEFS.map((def, i) => ({
        ...def,
        state: i === failed ? "failed" : i < done ? "done" : i === current ? "current" : "todo",
    }));
});

/* ---------- Étape courante (panneau principal) ---------- */
const stage = computed(() => {
    if (attestations.value.length > 0) return "issued";
    if (g.value.can_start) return g.value.request_id ? "restart" : "start";
    const st = status.value;
    if (st === "EN_ATTENTE_DOCUMENTS") return "waiting_documents";
    if (st === "A_CORRIGER") return "to_fix";
    if (st === "DOCUMENTS_RECUS" || st === "TRANSMIS_ELINK") return "checking";
    if (isValid.value) {
        if (paid.value) return "issuing";
        if (g.value.payment_link) return "awaiting_payment";
        if (premiumOk.value) return "open_payment";
        return "premium";
    }
    if (st === "CLOTURE") return "issuing";
    return "unknown";
});

const STATUS_TONES = {
    CLOTURE: "bg-emerald-100 text-emerald-800 ring-emerald-200",
    VALID: "bg-sky-100 text-sky-800 ring-sky-200",
    VALIDE: "bg-sky-100 text-sky-800 ring-sky-200",
    A_CORRIGER: "bg-amber-100 text-amber-800 ring-amber-200",
    EXPIRE: "bg-red-100 text-red-800 ring-red-200",
    ERREUR_TRANSMISSION: "bg-red-100 text-red-800 ring-red-200",
};
const statusTone = computed(() => STATUS_TONES[status.value] ?? "bg-slate-100 text-slate-700 ring-slate-200");

const DOCUMENT_LABELS = {
    CARTE_GRISE: "Carte grise",
    PIECE_IDENTITE: "Pièce d'identité",
    RCCM: "RCCM",
    CNI: "CNI",
    PERMIS_DE_CONDUIRE: "Permis de conduire",
    PASSEPORT: "Passeport",
};
const REJECTION_LABELS = {
    wrong_document_type: "mauvais type de document",
    wrong_side: "mauvaise face",
    unreadable: "illisible",
    too_bright: "trop claire",
    too_dark: "trop sombre",
    file_missing: "fichier manquant",
};
function docLabel(type) {
    return DOCUMENT_LABELS[type] ?? type;
}

/* ---------- Formulaire de lancement ---------- */
const form = ref({
    socio_professional_category: props.gateway?.socio_professional_category ?? "",
    claim_free_years: props.gateway?.claim_free_years ?? null,
    gross_vehicle_weight: props.gateway?.vehicle_ptac ?? null,
    second_gross_vehicle_weight: props.gateway?.second_vehicle_ptac ?? null,
});
const hasBlockingRequirements = computed(() => {
    // Le PTAC manquant est saisi ici même : il ne bloque pas le bouton.
    return (g.value.requirements ?? []).some((r) => !r.includes("PTAC (poids total"));
});

/* ---------- Actions ---------- */
function post(routeName, data = {}) {
    if (busy.value) return;
    busy.value = true;
    router.post(route(routeName, props.contractId), data, {
        preserveScroll: true,
        onFinish: () => (busy.value = false),
    });
}

function start() {
    const f = form.value;
    post("contracts.gateway.start", {
        socio_professional_category: f.socio_professional_category || null,
        claim_free_years:
            f.claim_free_years === "" || f.claim_free_years === null ? null : Number(f.claim_free_years),
        gross_vehicle_weight: f.gross_vehicle_weight || null,
        second_gross_vehicle_weight: f.second_gross_vehicle_weight || null,
    });
}

/* ---------- Annulation de la demande en cours ---------- */
const confirmCancel = ref(false);
const cancelReason = ref("");
function cancelRequest() {
    if (busy.value) return;
    busy.value = true;
    router.post(route("contracts.gateway.cancel", props.contractId), { reason: cancelReason.value || null }, {
        preserveScroll: true,
        onSuccess: () => {
            confirmCancel.value = false;
            cancelReason.value = "";
        },
        onFinish: () => (busy.value = false),
    });
}

async function copy(text, key) {
    if (!text) return;
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => (copied.value = null), 2000);
    } catch {
        copied.value = null;
    }
}

/* ---------- Formats ---------- */
function fcfa(value) {
    return value === null || value === undefined ? "—" : `${Number(value).toLocaleString("fr-FR")} FCFA`;
}
function formatDateTime(value) {
    if (!value) return "—";
    return new Date(value).toLocaleString("fr-FR", { dateStyle: "short", timeStyle: "short" });
}

const btnPrimary =
    "inline-flex items-center justify-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-medium text-white shadow-sm hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-50 transition-colors";
const btnSuccess =
    "inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-medium text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50 transition-colors";
const btnSecondary =
    "inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50 transition-colors";
const btnDanger =
    "inline-flex items-center justify-center gap-2 rounded-lg border border-red-200 bg-white px-3.5 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:opacity-50 transition-colors";
const inputClass =
    "w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-slate-400 focus:outline-none focus:ring-1 focus:ring-slate-400";
</script>

<template>
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <!-- En-tête -->
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/70 px-6 py-4">
            <div class="flex items-center gap-3">
                <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-slate-900 text-white">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Souscription &amp; attestation ASACI</h2>
                    <p class="text-xs text-slate-500">Pièces de l'assuré, contrôle de prime, paiement ASAPay, attestation</p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <span
                    v-if="g.status"
                    :class="['inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset', statusTone]"
                >
                    {{ g.status_label }}
                </span>
                <button
                    v-if="g.request_id"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-lg px-2 py-1 text-xs text-slate-500 hover:bg-slate-100"
                    :title="isActive() ? 'Actualiser maintenant' : 'Suivi terminé'"
                    @click="pollNow"
                >
                    <span class="relative flex h-2 w-2">
                        <span
                            v-if="isActive()"
                            class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75"
                        />
                        <span :class="['relative inline-flex h-2 w-2 rounded-full', isActive() ? 'bg-emerald-500' : 'bg-slate-300']" />
                    </span>
                    <span>{{ isActive() ? "Suivi auto" : "Suivi terminé" }} · {{ polling ? "synchronisation…" : lastSyncLabel }}</span>
                </button>
            </div>
        </header>

        <!-- Stepper -->
        <ol class="grid grid-cols-3 gap-y-4 border-b border-slate-100 px-6 py-5 sm:grid-cols-6">
            <li v-for="(step, i) in steps" :key="step.key" class="relative flex flex-col items-center text-center">
                <div
                    v-if="i > 0"
                    :class="[
                        'absolute right-1/2 top-3.5 hidden h-0.5 w-full -translate-y-1/2 sm:block',
                        step.state === 'todo' ? 'bg-slate-200' : 'bg-emerald-400',
                    ]"
                />
                <span
                    :class="[
                        'relative z-10 flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold ring-4 ring-white',
                        step.state === 'done' && 'bg-emerald-500 text-white',
                        step.state === 'current' && 'bg-slate-900 text-white',
                        step.state === 'failed' && 'bg-amber-500 text-white',
                        step.state === 'todo' && 'bg-slate-100 text-slate-400',
                    ]"
                >
                    <svg v-if="step.state === 'done'" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                    <span v-else-if="step.state === 'failed'">!</span>
                    <span v-else>{{ i + 1 }}</span>
                </span>
                <span
                    :class="[
                        'mt-2 text-xs',
                        step.state === 'current' || step.state === 'failed' ? 'font-semibold text-slate-900' : 'text-slate-500',
                    ]"
                >
                    {{ step.label }}
                </span>
            </li>
        </ol>

        <div class="space-y-5 px-6 py-6">
            <p v-if="syncError" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ syncError }}</p>

            <!-- ===== Lancement ===== -->
            <div
                v-if="g.last_cancelled && stage === 'start'"
                class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"
            >
                <p class="font-medium">
                    Demande précédente annulée{{ g.last_cancelled.cancelled_at ? ` le ${formatDateTime(g.last_cancelled.cancelled_at)}` : "" }}{{ g.last_cancelled.cancelled_by_name ? ` par ${g.last_cancelled.cancelled_by_name}` : "" }}
                </p>
                <p v-if="g.last_cancelled.reason">Motif : {{ g.last_cancelled.reason }}</p>
                <p class="text-amber-800">L'ancien lien n'est plus suivi. Corrigez si besoin le contrat ou le véhicule, puis générez un nouveau lien ci-dessous.</p>
            </div>

            <template v-if="stage === 'start' || stage === 'restart'">
                <div>
                    <h3 class="text-base font-semibold text-slate-900">
                        {{ stage === "restart" ? "Relancer la demande" : "Envoyer la demande de souscription" }}
                    </h3>
                    <p class="mt-1 text-sm text-slate-600">
                        L'assuré recevra par e-mail / SMS un lien sécurisé (24 h) pour déposer sa carte grise et sa pièce d'identité.
                    </p>
                </div>

                <ul
                    v-if="g.requirements?.length"
                    class="space-y-1.5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"
                >
                    <li v-for="(req, i) in g.requirements" :key="i" class="flex gap-2">
                        <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-red-400" />
                        <span>{{ req }}</span>
                    </li>
                </ul>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-slate-700">Catégorie socio-professionnelle</label>
                        <select v-model="form.socio_professional_category" :class="inputClass">
                            <option value="">Valeur par défaut du compte ASACI</option>
                            <option v-for="opt in g.socio_categories" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">Réduction calculée par la plateforme ASACI.</p>
                        <p v-if="errors.socio_professional_category" class="mt-1 text-sm text-red-600">{{ errors.socio_professional_category }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-slate-700">Années sans sinistre</label>
                        <input v-model.number="form.claim_free_years" type="number" min="0" max="99" placeholder="Non renseigné" :class="inputClass" />
                        <p class="mt-1 text-xs text-slate-500">Sinistralité (bonus) appliquée par le marché. 0 est une valeur.</p>
                        <p v-if="errors.claim_free_years" class="mt-1 text-sm text-red-600">{{ errors.claim_free_years }}</p>
                    </div>
                    <div v-if="g.needs_ptac">
                        <label class="mb-1 block text-sm font-medium text-slate-700">
                            PTAC{{ g.needs_second_ptac ? " véhicule 1" : "" }} (kg)
                        </label>
                        <input v-model.number="form.gross_vehicle_weight" type="number" min="1" :class="inputClass" />
                        <p v-if="errors.gross_vehicle_weight" class="mt-1 text-sm text-red-600">{{ errors.gross_vehicle_weight }}</p>
                    </div>
                    <div v-if="g.needs_second_ptac">
                        <label class="mb-1 block text-sm font-medium text-slate-700">PTAC véhicule 2 (kg)</label>
                        <input v-model.number="form.second_gross_vehicle_weight" type="number" min="1" :class="inputClass" />
                    </div>
                </div>

                <button type="button" :class="btnPrimary" :disabled="busy || hasBlockingRequirements" @click="start">
                    {{ busy ? "Envoi…" : stage === "restart" ? "Relancer la souscription" : "Envoyer la demande à l'assuré" }}
                </button>
            </template>

            <!-- ===== En attente des pièces / à corriger ===== -->
            <template v-else-if="stage === 'waiting_documents' || stage === 'to_fix'">
                <div>
                    <h3 class="text-base font-semibold text-slate-900">
                        {{ stage === "to_fix" ? "Des pièces doivent être corrigées" : "En attente des pièces de l'assuré" }}
                    </h3>
                    <p class="mt-1 text-sm text-slate-600">
                        {{
                            stage === "to_fix"
                                ? "Un nouveau lien a été envoyé à l'assuré pour redéposer les pièces rejetées."
                                : "L'assuré dépose ses pièces via le lien reçu. Cette page se met à jour automatiquement."
                        }}
                    </p>
                </div>

                <div v-if="stage === 'to_fix' && g.rejected_documents?.length" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3">
                    <p class="mb-2 text-sm font-medium text-amber-900">Pièces rejetées</p>
                    <ul class="space-y-1 text-sm text-amber-900">
                        <li v-for="(doc, i) in g.rejected_documents" :key="i">
                            <strong>{{ docLabel(doc.type) }}</strong>
                            <span v-if="doc.face"> ({{ doc.face.toLowerCase() }})</span>
                            : {{ doc.reason || REJECTION_LABELS[doc.code] || doc.code }}
                        </li>
                    </ul>
                </div>

                <div v-if="g.required_documents?.length" class="flex flex-wrap gap-2">
                    <span
                        v-for="(doc, i) in g.required_documents"
                        :key="i"
                        class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-xs text-slate-700"
                    >
                        <svg class="h-3.5 w-3.5 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                        </svg>
                        {{ docLabel(doc.type) }}
                        <span v-if="doc.faces?.length" class="text-slate-400">· {{ doc.faces.join(" / ").toLowerCase() }}</span>
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 p-4">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-slate-800">Lien de dépôt des pièces</p>
                        <p class="text-xs text-slate-500">
                            À transmettre à l'assuré, ou à ouvrir ici pour déposer les pièces avec lui.
                        </p>
                        <p class="text-xs text-slate-500">
                            Expire {{ linkExpiresIn === "expiré" ? "— lien expiré" : `dans ${linkExpiresIn ?? "—"}` }}
                        </p>
                    </div>
                    <a
                        v-if="g.magic_link && linkExpiresIn !== 'expiré'"
                        :href="g.magic_link"
                        target="_blank"
                        rel="noopener noreferrer"
                        :class="btnPrimary"
                    >
                        Ouvrir le lien
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 0 0 3 8.25v10.5A2.25 2.25 0 0 0 5.25 21h10.5A2.25 2.25 0 0 0 18 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25" />
                        </svg>
                    </a>
                    <button v-if="g.magic_link" type="button" :class="btnSecondary" @click="copy(g.magic_link, 'magic')">
                        {{ copied === "magic" ? "Lien copié ✓" : "Copier le lien" }}
                    </button>
                    <button type="button" :class="btnSecondary" :disabled="busy" @click="post('contracts.gateway.link')">
                        Renvoyer le lien (même demande)
                    </button>
                </div>
            </template>

            <!-- ===== Vérification eLink ===== -->
            <div v-else-if="stage === 'checking'" class="flex items-start gap-4 rounded-xl bg-sky-50 p-4">
                <svg class="mt-0.5 h-5 w-5 shrink-0 animate-spin text-sky-600" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                </svg>
                <div>
                    <p class="text-sm font-semibold text-sky-900">Pièces reçues — vérification en cours</p>
                    <p class="text-sm text-sky-800">La lecture automatique (eLink) prend en général quelques instants.</p>
                </div>
            </div>

            <!-- ===== Contrôle de prime ===== -->
            <template v-else-if="stage === 'premium'">
                <div>
                    <h3 class="text-base font-semibold text-slate-900">Dossier validé — contrôle de la prime</h3>
                    <p class="mt-1 text-sm text-slate-600">
                        ASACI compare la prime RC déclarée au tarif du marché puis émet le devis.
                    </p>
                </div>
                <div v-if="premiumKo" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    <p class="font-medium">Contrôle refusé par ASACI</p>
                    <p v-for="(err, i) in g.premium_check.errors" :key="i">
                        {{ err.code === "RC_BELOW_MARKET" ? "Prime RC inférieure à la RC du marché : vérifiez la grille du contrat." : err.detail || err.title || err.code }}
                    </p>
                </div>
                <button type="button" :class="btnPrimary" :disabled="busy" @click="post('contracts.gateway.premium')">
                    {{ busy ? "Contrôle…" : premiumKo ? "Relancer le contrôle de prime" : "Contrôler la prime et obtenir le devis" }}
                </button>
            </template>

            <!-- ===== Ouverture du paiement ===== -->
            <template v-else-if="stage === 'open_payment'">
                <div class="flex flex-wrap items-end justify-between gap-4 rounded-xl bg-emerald-50 p-5">
                    <div>
                        <p class="text-sm font-medium text-emerald-900">Devis émis — montant à encaisser</p>
                        <p class="mt-1 text-2xl font-semibold text-emerald-950">{{ fcfa(g.amount_due) }}</p>
                    </div>
                    <button type="button" :class="btnSuccess" :disabled="busy" @click="post('contracts.gateway.payment')">
                        {{ busy ? "Ouverture…" : "Générer le lien de paiement" }}
                    </button>
                </div>
            </template>

            <!-- ===== Paiement en attente ===== -->
            <template v-else-if="stage === 'awaiting_payment'">
                <div class="rounded-xl border border-emerald-200 p-5">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <p class="text-sm font-medium text-slate-700">Paiement ASAPay en attente</p>
                            <p class="mt-1 text-2xl font-semibold text-slate-900">{{ fcfa(g.payment?.amount ?? g.amount_due) }}</p>
                            <p class="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
                                <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-500" />
                                Confirmation détectée automatiquement dès réception du paiement
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" :class="btnSecondary" @click="copy(g.payment_link, 'payment')">
                                {{ copied === "payment" ? "Lien copié ✓" : "Copier le lien" }}
                            </button>
                            <a :href="g.payment_link" target="_blank" rel="noopener noreferrer" :class="btnSuccess">
                                Ouvrir la page de paiement
                            </a>
                        </div>
                    </div>
                    <p v-if="paymentFailed" class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                        Le dernier paiement a échoué{{ g.payment?.error ? ` : ${g.payment.error}` : "" }}. L'assuré peut réessayer avec le même lien.
                    </p>
                </div>
            </template>

            <!-- ===== Paiement reçu, émission ===== -->
            <div v-else-if="stage === 'issuing'" class="flex items-start gap-4 rounded-xl bg-emerald-50 p-4">
                <svg class="mt-0.5 h-5 w-5 shrink-0 animate-spin text-emerald-600" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
                </svg>
                <div>
                    <p class="text-sm font-semibold text-emerald-900">
                        Paiement reçu{{ g.payment?.paid_at ? ` le ${formatDateTime(g.payment.paid_at)}` : "" }}
                    </p>
                    <p class="text-sm text-emerald-800">Émission de l'attestation en cours…</p>
                </div>
            </div>

            <!-- ===== Attestation(s) émise(s) ===== -->
            <template v-else-if="stage === 'issued'">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                        </svg>
                    </div>
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">
                            {{ attestations.length > 1 ? "Attestations émises" : "Attestation émise" }}
                        </h3>
                        <p v-if="g.payment?.paid_at" class="text-sm text-slate-600">Payée le {{ formatDateTime(g.payment.paid_at) }}</p>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div
                        v-for="(att, i) in attestations"
                        :key="i"
                        class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 p-4"
                    >
                        <div class="min-w-0">
                            <p class="text-xs text-slate-500">{{ isDoubleCabine ? `Véhicule ${i + 1}` : "N° d'attestation" }}</p>
                            <p class="truncate font-mono text-sm font-semibold text-slate-900">{{ att.number ?? "—" }}</p>
                        </div>
                        <a v-if="att.link" :href="att.link" target="_blank" rel="noopener noreferrer" :class="btnSuccess">PDF</a>
                    </div>
                </div>
            </template>

            <!-- ===== Erreur de transmission / inconnu ===== -->
            <div v-else-if="status === 'ERREUR_TRANSMISSION'" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                Les pièces n'ont pas pu être transmises au service de vérification. Relancez une nouvelle demande.
            </div>

            <!-- Annuler la demande en cours et en générer une nouvelle -->
            <div v-if="g.can_cancel" class="rounded-xl border border-dashed border-slate-200 p-4">
                <div v-if="!confirmCancel" class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs text-slate-500">
                        Mauvaises informations envoyées, lien perdu ou erroné ? Annulez cette demande pour en générer une nouvelle.
                    </p>
                    <button type="button" :class="btnDanger" :disabled="busy" @click="confirmCancel = true">
                        Annuler et générer un nouveau lien
                    </button>
                </div>
                <div v-else class="space-y-3">
                    <p class="text-sm font-medium text-slate-800">Annuler la demande {{ g.request_id }} ?</p>
                    <p class="text-xs text-slate-500">
                        L'ancien lien ne sera plus suivi (les pièces déposées dessus seront ignorées). Vous pourrez ensuite
                        corriger le contrat ou le véhicule et générer un nouveau lien.
                    </p>
                    <input v-model="cancelReason" type="text" maxlength="255" placeholder="Motif (facultatif)" :class="inputClass" />
                    <p v-if="errors.reason" class="text-sm text-red-600">{{ errors.reason }}</p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" :class="btnDanger" :disabled="busy" @click="cancelRequest">
                            {{ busy ? "Annulation…" : "Confirmer l'annulation" }}
                        </button>
                        <button type="button" :class="btnSecondary" :disabled="busy" @click="confirmCancel = false">
                            Garder la demande
                        </button>
                    </div>
                </div>
            </div>

            <!-- Récapitulatif + rappel ASACI -->
            <dl
                v-if="g.request_id"
                class="grid grid-cols-2 gap-x-6 gap-y-3 border-t border-slate-100 pt-5 text-sm sm:grid-cols-4"
            >
                <div>
                    <dt class="text-xs text-slate-500">N° de demande</dt>
                    <dd class="flex items-center gap-1 font-mono text-xs text-slate-900">
                        <span class="truncate" :title="g.request_id">{{ g.request_id }}</span>
                        <button type="button" class="text-slate-400 hover:text-slate-700" title="Copier" @click="copy(g.request_id, 'req')">
                            {{ copied === "req" ? "✓" : "⧉" }}
                        </button>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Prime RC déclarée</dt>
                    <dd class="font-medium text-slate-900">{{ fcfa(g.declared_rc) }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Prime TTC déclarée</dt>
                    <dd class="font-medium text-slate-900">{{ fcfa(g.declared_ttc) }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Montant retenu (ASAPay)</dt>
                    <dd class="font-medium text-slate-900">{{ fcfa(g.amount_due) }}</dd>
                </div>
            </dl>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="flex items-start gap-2 text-xs text-slate-500">
                    <svg class="mt-0.5 h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" />
                    </svg>
                    Contrôle effectué par ASACI : prime RC = grille, prime TTC strictement supérieure à la RC.
                </p>
                <a v-if="pdfUrl" :href="pdfUrl" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-slate-700 underline-offset-4 hover:underline">
                    Contrat en PDF →
                </a>
            </div>
        </div>
    </section>
</template>
