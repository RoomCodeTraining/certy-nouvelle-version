<script setup>
import { computed } from 'vue';
import { endorsementDisplay } from '@/utils/endorsements';

/** Petite scène illustrant un type d'avenant ; la teinte d'accent vient de utils/endorsements.js. */
const props = defineProps({
    type: { type: String, required: true },
});

const accent = computed(() => endorsementDisplay(props.type).accent);
const ink = '#262624';
const line = '#d6d6d1';
const soft = '#e8e8e4';
</script>

<template>
    <svg viewBox="0 0 80 56" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="w-full h-full">
        <!-- Changement d'immatriculation : ancienne plaque → nouvelle plaque -->
        <template v-if="type === 'registration_change'">
            <rect x="6" y="7" width="40" height="15" rx="3" fill="#fff" :stroke="line" stroke-width="1.5" />
            <path d="M14 14.5h24" :stroke="line" stroke-width="2.5" stroke-dasharray="3 3" />
            <path d="M18 25c0 8 4 13 11 13" :stroke="accent" stroke-width="1.75" />
            <path d="M26 35l3 3-3 3" :stroke="accent" stroke-width="1.75" />
            <rect x="33" y="31" width="41" height="16" rx="3" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M36 31.75h4v14.5h-4a2.25 2.25 0 0 1-2.25-2.25V34A2.25 2.25 0 0 1 36 31.75z" :fill="accent" />
            <path d="M45 39h23" :stroke="ink" stroke-width="2.5" stroke-dasharray="4 2.5" />
        </template>

        <!-- Changement d'assuré : un assuré cède la place à un autre -->
        <template v-else-if="type === 'insured_change'">
            <circle cx="20" cy="18" r="6.5" :fill="soft" />
            <path d="M8.5 44a11.5 11.5 0 0 1 23 0z" :fill="soft" />
            <circle cx="60" cy="18" r="6.5" :fill="accent" />
            <path d="M48.5 44a11.5 11.5 0 0 1 23 0z" :fill="accent" />
            <path d="M34 22h12M43 19l3 3-3 3" :stroke="ink" stroke-width="1.75" />
            <path d="M46 31H34M37 28l-3 3 3 3" :stroke="line" stroke-width="1.75" />
        </template>

        <!-- Suspension : garantie mise en pause -->
        <template v-else-if="type === 'suspension'">
            <path d="M40 5l17 6v12c0 10.5-7.3 18-17 21-9.7-3-17-10.5-17-21V11z" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <rect x="33.5" y="16" width="4.5" height="15" rx="1.5" :fill="accent" />
            <rect x="42" y="16" width="4.5" height="15" rx="1.5" :fill="accent" />
            <path d="M10 14h6M8 20h8M64 30h8M64 36h6" :stroke="line" stroke-width="1.75" />
        </template>

        <!-- Remise en vigueur : la garantie repart -->
        <template v-else-if="type === 'reinstatement'">
            <path d="M40 5l17 6v12c0 10.5-7.3 18-17 21-9.7-3-17-10.5-17-21V11z" :fill="accent" fill-opacity="0.12" :stroke="ink" stroke-width="1.5" />
            <path d="M36 15.5v16l12.5-8z" :fill="accent" />
            <path d="M12 40a15 15 0 0 1 1-17" :stroke="line" stroke-width="1.75" />
            <path d="M9.5 25.5l3.5-2.5 2.5 3.5" :stroke="line" stroke-width="1.75" />
            <path d="M66 12v6M63 15h6M70 34v4M68 36h4" :stroke="accent" stroke-width="1.5" />
        </template>

        <!-- Prorogation : la période s'allonge -->
        <template v-else-if="type === 'extension'">
            <rect x="7" y="9" width="34" height="34" rx="4" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M7.75 17h32.5" :stroke="ink" stroke-width="1.5" />
            <path d="M15 5.5v6M33 5.5v6" :stroke="ink" stroke-width="1.75" />
            <g :fill="line">
                <circle cx="15" cy="24" r="1.75" /><circle cx="24" cy="24" r="1.75" /><circle cx="33" cy="24" r="1.75" />
                <circle cx="15" cy="32" r="1.75" /><circle cx="24" cy="32" r="1.75" />
            </g>
            <circle cx="33" cy="32" r="3" :fill="accent" />
            <rect x="45" y="27" width="28" height="10" rx="5" :fill="accent" fill-opacity="0.15" />
            <path d="M47 32h22M65 28l4 4-4 4" :stroke="accent" stroke-width="2" />
        </template>

        <!-- Renouvellement : le contrat repart pour un tour -->
        <template v-else-if="type === 'renewal'">
            <path d="M33 9h12l7 7v22a3 3 0 0 1-3 3H33a3 3 0 0 1-3-3V12a3 3 0 0 1 3-3z" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M36 22h10M36 28h7" :stroke="line" stroke-width="1.75" />
            <path d="M18 22a23 23 0 0 1 36-14" :stroke="accent" stroke-width="1.75" />
            <path d="M52 3.5l2.5 4.5-4.8 1.6" :stroke="accent" stroke-width="1.75" />
            <path d="M62 34a23 23 0 0 1-36 14" :stroke="accent" stroke-width="1.75" />
            <path d="M28 52.5L25.5 48l4.8-1.6" :stroke="accent" stroke-width="1.75" />
        </template>

        <!-- Résiliation : le contrat est arrêté -->
        <template v-else-if="type === 'termination'">
            <path d="M24 7h18l8 8v28a3 3 0 0 1-3 3H24a3 3 0 0 1-3-3V10a3 3 0 0 1 3-3z" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M27 18h14M27 24h17" :stroke="line" stroke-width="1.75" />
            <path d="M15 33h44" :stroke="accent" stroke-width="1.5" stroke-dasharray="3 3" />
            <circle cx="56" cy="40" r="9" :fill="accent" />
            <path d="M52.5 36.5l7 7M59.5 36.5l-7 7" stroke="#fff" stroke-width="2" />
        </template>

        <!-- Demande d'annulation : envoyée à ASACI -->
        <template v-else-if="type === 'cancellation_request'">
            <path d="M24 7h18l8 8v28a3 3 0 0 1-3 3H24a3 3 0 0 1-3-3V10a3 3 0 0 1 3-3z" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M27 18h14M27 24h17M27 30h10" :stroke="line" stroke-width="1.75" />
            <circle cx="56" cy="40" r="10" fill="#fff" :stroke="accent" stroke-width="2.5" />
            <path d="M49 33l14 14" :stroke="accent" stroke-width="2.5" />
            <path d="M8 20h7M6 26h9" :stroke="line" stroke-width="1.75" />
        </template>

        <!-- Autre avenant -->
        <template v-else>
            <path d="M31 7h14l8 8v26a3 3 0 0 1-3 3H31a3 3 0 0 1-3-3V10a3 3 0 0 1 3-3z" fill="#fff" :stroke="ink" stroke-width="1.5" />
            <path d="M34 22h12M34 28h9" :stroke="accent" stroke-width="1.75" />
        </template>
    </svg>
</template>
