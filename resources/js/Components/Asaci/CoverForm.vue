<script setup>
import { useForm } from '@inertiajs/vue3';
import CoverChoices from '@/Components/Asaci/CoverChoices.vue';
import FormField from '@/Components/Asaci/FormField.vue';
import { route } from '@/route';
import { cardClass, inputClass, secondaryButton } from '@/utils/asaci';

/** Formule, garanties optionnelles et ajustements ; la plateforme ASACI recalcule la prime. */
const props = defineProps({
    requestId: { type: Number, required: true },
    options: { type: Object, required: true },
    cover: { type: Object, default: null },
});

const hasBase = props.options.formulas.some((item) => item.code === 'BASE');
const form = useForm({
    formula: props.cover?.formula ?? (hasBase ? 'BASE' : null),
    damage: [...(props.cover?.damage ?? [])],
    ipt: props.cover?.ipt ?? null,
    ic: props.cover?.ic ?? null,
    assistance: props.cover?.assistance ?? null,
    discount_rate: props.cover?.discount_rate || '',
    accessory_rate: props.cover?.accessory_rate || '',
    bns_rate: props.cover?.bns_rate || '',
});

const hint = (rate) => (rate == null ? '' : `${rate} % maximum.`);
const noBns = props.options.max_bns === 0;
const bnsHint = noBns ? 'Ce véhicule n’ouvre pas droit au BNS.' : `Bonus pour non-sinistre, sur la responsabilité civile.${props.options.max_bns == null ? '' : ` ${props.options.max_bns} % maximum.`}`;

function submit() {
    form.put(route('asaci-requests.cover', props.requestId), {
        preserveScroll: true,
        preserveState: true,
        only: ['request', 'flash', 'errors'],
        onSuccess: () => form.defaults(),
    });
}
</script>

<template>
    <form :class="[cardClass, 'space-y-5']" @submit.prevent="submit">
        <h2 class="text-sm font-semibold text-slate-900">Garanties</h2>

        <CoverChoices :choice="form" :options="options" :errors="form.errors" />

        <div class="grid gap-4 sm:grid-cols-2">
            <FormField label="BNS (%)" :hint="bnsHint" :error="form.errors.bns_rate">
                <input v-model="form.bns_rate" type="number" min="0" :max="options.max_bns ?? 100" step="0.01" placeholder="0" :disabled="noBns" :class="inputClass" />
            </FormField>
            <FormField label="Réduction commerciale (%)" :hint="hint(options.max_discount)" :error="form.errors.discount_rate">
                <input v-model="form.discount_rate" type="number" min="0" :max="options.max_discount ?? 100" step="0.01" placeholder="0" :class="inputClass" />
            </FormField>
            <FormField label="Accessoire courtier (%)" :hint="hint(options.max_accessory)" :error="form.errors.accessory_rate">
                <input v-model="form.accessory_rate" type="number" min="0" :max="options.max_accessory ?? 100" step="0.01" placeholder="0" :class="inputClass" />
            </FormField>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-3">
            <p v-if="form.errors.cover" class="mr-auto text-sm text-red-600">{{ form.errors.cover }}</p>
            <p v-else-if="form.isDirty" class="mr-auto text-sm text-amber-700">La prime affichée ne tient pas encore compte de ces choix.</p>
            <button type="submit" :class="secondaryButton" :disabled="form.processing || !form.isDirty">
                {{ form.processing ? 'Calcul en cours…' : 'Recalculer la prime' }}
            </button>
        </div>
    </form>
</template>
