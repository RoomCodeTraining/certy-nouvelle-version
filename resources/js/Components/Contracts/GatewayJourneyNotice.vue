<script setup>
/**
 * Explique au producteur le parcours ASACI qui suit la validation du contrat.
 */
defineProps({
    /** Texte d'introduction (ex. « Après la validation de ce contrat… ») */
    intro: {
        type: String,
        default: "Après la validation du contrat, un lien sécurisé est généré pour finaliser la souscription sur la plateforme ASACI.",
    },
});

const steps = [
    { title: "Validation du contrat", text: "Vous validez le contrat dans l'application." },
    { title: "Lien envoyé à l'assuré", text: "Un lien (valable 24 h) est envoyé par e-mail / SMS. Vous pouvez aussi l'ouvrir ou le copier depuis la fiche." },
    { title: "Dépôt des pièces", text: "Carte grise et pièce d'identité (RCCM pour une société), vérifiées automatiquement." },
    { title: "Vérification de la prime RC", text: "ASACI contrôle que la RC correspond au tarif et émet le devis." },
    { title: "Paiement ASAPay", text: "L'assuré paie en ligne via le lien de paiement." },
    { title: "Attestation", text: "Émise automatiquement et disponible sur la fiche du contrat." },
];
</script>

<template>
    <section class="rounded-2xl border border-sky-200 bg-sky-50/70 p-5">
        <div class="flex items-start gap-3">
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-600 text-white">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" />
                </svg>
            </div>
            <div class="min-w-0 flex-1">
                <h2 class="text-sm font-semibold text-sky-950">Comment se déroule la souscription ASACI</h2>
                <p class="mt-1 text-sm text-sky-900">{{ intro }}</p>
                <ol class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <li v-for="(step, i) in steps" :key="i" class="flex gap-3 rounded-xl bg-white/80 p-3 ring-1 ring-sky-100">
                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-sky-100 text-xs font-semibold text-sky-800">
                            {{ i + 1 }}
                        </span>
                        <div>
                            <p class="text-sm font-medium text-slate-900">{{ step.title }}</p>
                            <p class="text-xs text-slate-600">{{ step.text }}</p>
                        </div>
                    </li>
                </ol>
                <p class="mt-3 text-xs text-sky-900">
                    Important : la prime TTC doit rester strictement supérieure à la prime RC de la grille, sinon ASACI rejette le
                    dossier. Limitez les réductions en conséquence.
                </p>
            </div>
        </div>
    </section>
</template>
