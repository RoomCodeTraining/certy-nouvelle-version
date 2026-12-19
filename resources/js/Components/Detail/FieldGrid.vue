<script setup>
import { computed } from 'vue';

/**
 * Grille de caractéristiques façon fiche technique. Chaque champ : { key, label, value, mono?, wide? }.
 * Les champs vides ne prennent pas de place : leurs libellés sont regroupés sur une ligne « Non renseigné ».
 * Un slot `field-<key>` remplace l'affichage de la valeur.
 */
const props = defineProps({
    fields: { type: Array, required: true },
    columns: { type: Number, default: 3 },
});

const isEmpty = (value) => value === null || value === undefined || value === '' || value === '—';
const filled = computed(() => props.fields.filter((field) => !isEmpty(field.value) || field.always));
const empty = computed(() => props.fields.filter((field) => isEmpty(field.value) && !field.always));
const gridClass = computed(
    () =>
        ({
            2: 'sm:grid-cols-2',
            3: 'sm:grid-cols-2 lg:grid-cols-3',
            4: 'sm:grid-cols-2 lg:grid-cols-4',
        })[props.columns] ?? 'sm:grid-cols-2 lg:grid-cols-3',
);
</script>

<template>
    <div>
        <div v-if="filled.length" class="rounded-xl overflow-hidden shadow-[0_0_0_1px_var(--color-slate-200)]">
            <!-- Chaque case trace ses filets droit et bas ; ceux du bord sont rognés par le conteneur. -->
            <dl class="grid grid-cols-1 -mr-px -mb-px" :class="gridClass">
                <div
                    v-for="field in filled"
                    :key="field.key ?? field.label"
                    class="px-4 py-3 min-w-0 shadow-[inset_-1px_-1px_0_var(--color-slate-100)]"
                    :class="field.wide ? 'sm:col-span-full' : ''"
                >
                    <dt class="text-xs text-slate-500">{{ field.label }}</dt>
                    <dd class="mt-1 text-sm text-slate-900 font-medium break-words" :class="field.mono ? 'font-mono tracking-tight' : ''">
                        <slot :name="`field-${field.key}`" :field="field">{{ field.value }}</slot>
                    </dd>
                </div>
            </dl>
        </div>
        <p v-if="empty.length" class="mt-3 text-xs text-slate-400 leading-relaxed">
            <span class="font-medium text-slate-500">Non renseigné&nbsp;:</span>
            {{ empty.map((field) => field.label).join(' · ') }}
        </p>
    </div>
</template>
