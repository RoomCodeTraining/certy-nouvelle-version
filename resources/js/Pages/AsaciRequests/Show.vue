<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Deferred, Link, router, usePage } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import CoverForm from '@/Components/Asaci/CoverForm.vue';
import CoverSimulator from '@/Components/Asaci/CoverSimulator.vue';
import IconTabs from '@/Components/IconTabs.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { cardClass, expiryDate, money, primaryButton, quotationLines, requestStatusClass, secondaryButton } from '@/utils/asaci';

const props = defineProps({
    request: { type: Object, required: true },
    options: { type: Object, default: null },
});

const breadcrumbs = [
    { label: 'Demandes en cours', href: '/asaci-requests' },
    { label: props.request.reference },
];
const isEndorsement = computed(() => props.request.kind === 'endorsement');
const errors = computed(() => usePage().props.errors ?? {});
const quotation = computed(() => props.request.quotation);

const summary = computed(() => {
    const details = props.request.details;
    return [
        ['Assuré', props.request.client],
        ['Véhicule', [details.vehicle?.make, details.vehicle?.model, props.request.registration].filter(Boolean).join(' ')],
        ['Catégorie', details.vehicle?.category_code],
        ['Compagnie', props.request.company],
        ['Contrat', props.request.parent ? (props.request.parent.policy_number ?? props.request.parent.reference) : null],
        ['Nouvelle immatriculation', details.new_registration],
        ['Nouvel assuré', isEndorsement.value && details.insured ? [details.insured.last_name, details.insured.first_name].filter(Boolean).join(' ') : null],
        ['Date d’effet', formatDate(details.effective_date)],
        ['Durée', details.duration_months ? `${details.duration_months} mois` : null],
        ['Date d’échéance', !isEndorsement.value && details.duration_months ? formatDate(expiryDate(details.effective_date, details.duration_months)) : null],
        ['Motif', details.reason],
        ['Créée par', props.request.created_by],
    ].filter(([, value]) => value);
});

const lines = computed(() => quotationLines(quotation.value));

/* Simulation (par défaut) : essais calculés sans rien enregistrer. Garanties : choix enregistré et taux. */
const coverTab = ref(new URLSearchParams(usePage().url.split('?')[1] ?? '').get('tab') === 'cover' ? 'cover' : 'simulation');
const coverTabs = [
    { value: 'simulation', label: 'Simulation', icon: 'sliders', description: 'Comparer sans rien enregistrer' },
    { value: 'cover', label: 'Garanties et taux', icon: 'shieldCheck', description: 'Choix enregistré, réduction, BNS' },
];
// Essai de simulation affiché mais pas appliqué : la prime validée resterait celle de la proposition.
const simulationPending = ref(false);

/* Parcours d'une nouvelle affaire, du calcul de la prime au contrat émis. */
const journey = ['Prime calculée', 'Choisir les garanties', 'Valider : lien de paiement', 'Paiement du client', 'Contrat émis'];
const journeyStep = computed(() => ({ draft: 0, quoted: 1, payment: 3, issuing: 4, issued: 5 })[props.request.status] ?? 0);
const validation = ref(null);
const goToValidation = () => validation.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
// Le formulaire repart des garanties enregistrées après chaque application.
const coverKey = computed(() => JSON.stringify(props.request.details.cover ?? null));

const busy = ref('');
function act(action) {
    router.post(route(`asaci-requests.${action}`, props.request.id), {}, {
        preserveScroll: true,
        onStart: () => (busy.value = action),
        onFinish: () => (busy.value = ''),
    });
}

const { confirm } = useConfirm();
async function confirmAct(action, title, message) {
    if (await confirm({ title, message, confirmLabel: 'Confirmer', variant: 'danger' })) act(action);
}

const copied = ref(false);
async function copyLink() {
    await navigator.clipboard.writeText(props.request.payment.link);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}

/* Le contrat arrive dès que le client a payé : vérification silencieuse tant que la page est ouverte. */
let timer = null;
onMounted(() => {
    timer = setInterval(() => {
        if (['payment', 'issuing'].includes(props.request.status) && !busy.value && document.visibilityState === 'visible') {
            router.post(route('asaci-requests.check', props.request.id), { auto: true }, {
                preserveScroll: true,
                preserveState: true,
                showProgress: false,
                only: ['request', 'flash', 'errors'],
            });
        }
    }, 30000);
});
onUnmounted(() => clearInterval(timer));
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" :title="request.label">
                <template #actions>
                    <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-medium" :class="requestStatusClass(request.status)">
                        {{ request.status_label }}
                    </span>
                </template>
            </PageHeader>
        </template>

        <!-- Parcours -->
        <nav v-if="!isEndorsement && request.status !== 'cancelled'" :class="[cardClass, 'mb-5 !py-4']" aria-label="Étapes de la nouvelle affaire">
            <ol class="flex items-center gap-2">
                <li v-for="(label, index) in journey" :key="label" class="flex min-w-0 flex-1 items-center gap-2 last:flex-none">
                    <span class="flex min-w-0 items-center gap-2.5" :aria-current="index === journeyStep ? 'step' : undefined">
                        <span
                            class="grid size-7 shrink-0 place-items-center rounded-full text-xs font-semibold"
                            :class="
                                index < journeyStep
                                    ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600/20'
                                    : index === journeyStep
                                      ? 'bg-slate-900 text-white'
                                      : 'bg-white text-slate-400 ring-1 ring-slate-200'
                            "
                        >
                            <template v-if="index < journeyStep">✓</template>
                            <template v-else>{{ index + 1 }}</template>
                        </span>
                        <span
                            class="truncate text-sm"
                            :class="[index === journeyStep ? 'font-semibold text-slate-900' : index < journeyStep ? 'text-slate-700' : 'text-slate-400', index === journeyStep ? 'block' : 'hidden lg:block']"
                        >
                            {{ label }}
                        </span>
                    </span>
                    <span v-if="index < journey.length - 1" class="h-px min-w-3 flex-1" :class="index < journeyStep ? 'bg-emerald-600' : 'bg-slate-200'" aria-hidden="true" />
                </li>
            </ol>
        </nav>

        <div class="grid items-start gap-5 lg:grid-cols-3">
            <div class="space-y-5 lg:col-span-2">
                <p v-if="request.error || errors.action" class="rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-700" role="alert">
                    {{ errors.action ?? request.error }}
                </p>
                <p v-if="request.warning" class="rounded-xl border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-800">{{ request.warning }}</p>

                <section v-if="request.status === 'issued'" :class="cardClass">
                    <h2 class="text-sm font-semibold text-slate-900">{{ isEndorsement ? 'Avenant émis' : 'Contrat émis' }}</h2>
                    <p v-if="request.contract" class="mt-1 text-sm text-slate-600">
                        Police <span class="font-mono font-medium text-slate-900">{{ request.contract.policy_number }}</span>
                    </p>
                    <Link v-if="request.contract" :href="route('contracts.show', request.contract.id)" :class="[primaryButton, 'mt-4']">
                        Voir le contrat et ses documents
                    </Link>
                </section>

                <section v-if="request.status === 'payment' && request.payment" :class="cardClass">
                    <h2 class="text-sm font-semibold text-slate-900">Lien de paiement</h2>
                    <p class="mt-1 mb-4 text-sm text-slate-600">À transmettre au client. {{ isEndorsement ? 'L’avenant' : 'Le contrat' }} est émis après son paiement.</p>
                    <p v-if="request.payment_failed" class="mb-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
                        ASAPay signale ce paiement comme échoué ou expiré : annulez le lien, puis générez-en un nouveau pour le client.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" :class="primaryButton" @click="copyLink">{{ copied ? 'Lien copié' : 'Copier le lien' }}</button>
                        <a :href="request.payment.link" target="_blank" rel="noopener noreferrer" :class="secondaryButton">Ouvrir</a>
                        <button type="button" :class="secondaryButton" :disabled="!!busy" @click="act('check')">
                            {{ busy === 'check' ? 'Vérification…' : 'Vérifier le paiement' }}
                        </button>
                        <button
                            type="button"
                            class="min-h-[40px] px-3 text-sm font-medium text-slate-500 hover:text-red-600"
                            :disabled="!!busy"
                            @click="confirmAct('cancel-payment', 'Annuler le lien', 'Le client ne pourra plus payer avec ce lien. La prime redeviendra modifiable.')"
                        >
                            Annuler le lien
                        </button>
                    </div>
                </section>

                <section v-if="request.status === 'issuing'" :class="cardClass">
                    <h2 class="text-sm font-semibold text-slate-900">Émission en attente</h2>
                    <p class="mt-1 mb-4 text-sm text-slate-600">La plateforme ASACI n’a pas encore émis {{ isEndorsement ? 'l’avenant' : 'le contrat' }}.</p>
                    <button type="button" :class="secondaryButton" :disabled="!!busy" @click="act('check')">{{ busy === 'check' ? 'Vérification…' : 'Vérifier' }}</button>
                </section>

                <template v-if="request.status === 'quoted' && !isEndorsement">
                    <Deferred data="options">
                        <template #fallback>
                            <section :class="cardClass">
                                <p class="text-sm text-slate-500" role="status">Chargement des garanties…</p>
                            </section>
                        </template>
                        <section v-if="options?.error" :class="cardClass">
                            <h2 class="text-sm font-semibold text-slate-900">Garanties</h2>
                            <p class="mt-1 text-sm text-red-600">{{ options.error }}</p>
                            <button type="button" :class="[secondaryButton, 'mt-4']" @click="router.reload({ only: ['options'] })">Réessayer</button>
                        </section>
                        <div v-else-if="options" class="space-y-4">
                            <IconTabs v-model="coverTab" label="Garanties de la proposition" :tabs="coverTabs" />
                            <!-- Reste monté : les essais gardés survivent au changement d'onglet et à l'application. -->
                            <CoverSimulator
                                v-show="coverTab === 'simulation'"
                                :request-id="request.id"
                                :options="options"
                                :cover="request.details.cover"
                                :current-total="request.amount"
                                @pending="simulationPending = $event"
                                @validate="goToValidation"
                            />
                            <CoverForm v-show="coverTab === 'cover'" :key="coverKey" :request-id="request.id" :options="options" :cover="request.details.cover" />
                        </div>
                    </Deferred>
                </template>

                <section :class="cardClass">
                    <div class="mb-4 flex items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold text-slate-900">Demande</h2>
                        <Link
                            v-if="!isEndorsement && ['draft', 'quoted'].includes(request.status)"
                            :href="`${route('contracts.create')}?request=${request.id}`"
                            class="text-sm font-medium text-slate-600 hover:text-slate-900"
                        >
                            Modifier
                        </Link>
                    </div>
                    <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        <div v-for="[label, value] in summary" :key="label">
                            <dt class="text-slate-500">{{ label }}</dt>
                            <dd class="font-medium text-slate-900">{{ value }}</dd>
                        </div>
                    </dl>
                </section>
            </div>

            <aside ref="validation" :class="[cardClass, 'lg:sticky lg:top-20']">
                <template v-if="quotation">
                    <h2 class="text-sm font-semibold text-slate-900">Prime</h2>
                    <p v-if="quotation.formula_label" class="mt-0.5 text-sm text-slate-500">{{ quotation.formula_label }}</p>
                    <dl v-if="lines.length" class="mt-4 space-y-2 text-sm">
                        <div v-for="[label, amount, subtotal] in lines" :key="label" class="flex justify-between gap-4" :class="subtotal && '-mx-2 rounded-md bg-slate-50 px-2 py-1'">
                            <dt :class="subtotal ? 'font-semibold text-slate-900' : 'text-slate-600'">{{ label }}</dt>
                            <dd class="tabular-nums" :class="subtotal ? 'font-semibold text-slate-900' : 'text-slate-900'">{{ money(amount) }}</dd>
                        </div>
                    </dl>
                    <div class="mt-4 flex items-baseline justify-between gap-4 border-t border-slate-200 pt-4">
                        <span class="text-sm font-medium text-slate-700">{{ quotation.refund ? 'Ristourne au client' : 'À payer' }}</span>
                        <span class="text-lg font-semibold tabular-nums text-slate-900">{{ money(quotation.refund || request.amount) }}</span>
                    </div>
                    <div v-if="quotation.guarantees" class="mt-4">
                        <a :href="route('asaci-requests.quote-pdf', request.id)" :class="[secondaryButton, 'w-full']">Télécharger le devis (PDF)</a>
                        <p class="mt-1.5 text-center text-xs text-slate-500">À transmettre au client : garanties, prime nette et prime TTC.</p>
                    </div>
                    <div v-if="request.status === 'quoted' && !isEndorsement" class="mt-4 space-y-1">
                        <p class="text-sm font-semibold text-slate-900">Valider la prime</p>
                        <p v-if="simulationPending" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                            La simulation affichée n’est pas appliquée : appliquez-la d’abord si c’est le choix du client.
                        </p>
                        <p v-else class="text-xs text-slate-500">C’est la prime ci-dessus qui sera proposée au client. Valider génère le lien de paiement à lui transmettre.</p>
                    </div>
                    <button v-if="request.status === 'quoted'" type="button" :class="[primaryButton, 'mt-4 w-full']" :disabled="!!busy" @click="act('accept')">
                        {{ busy === 'accept' ? 'En cours…' : request.amount > 0 ? (isEndorsement ? 'Générer le lien de paiement' : 'Valider et générer le lien de paiement') : 'Émettre l’avenant' }}
                    </button>
                </template>
                <template v-else>
                    <h2 class="text-sm font-semibold text-slate-900">Prime à obtenir</h2>
                    <button v-if="request.status === 'draft'" type="button" :class="[primaryButton, 'mt-4 w-full']" :disabled="!!busy" @click="act('quote')">
                        {{ busy === 'quote' ? 'Calcul en cours…' : 'Recalculer la prime' }}
                    </button>
                </template>
                <button
                    v-if="['draft', 'quoted'].includes(request.status)"
                    type="button"
                    class="mt-2 w-full py-2 text-sm font-medium text-slate-500 hover:text-red-600"
                    :disabled="!!busy"
                    @click="confirmAct('abandon', 'Abandonner la demande', 'La demande sera fermée sans être émise.')"
                >
                    Abandonner
                </button>
            </aside>
        </div>
    </DashboardLayout>
</template>
