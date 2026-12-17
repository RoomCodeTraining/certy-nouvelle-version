<script setup>
import { useForm } from '@inertiajs/vue3';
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

const formulas = [
    ...(hasBase ? [] : [{ code: null, label: 'Responsabilité civile', description: 'Garanties obligatoires.' }]),
    ...props.options.formulas,
];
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

        <fieldset>
            <legend class="mb-2 text-sm font-medium text-slate-700">Formule</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                <label
                    v-for="formula in formulas"
                    :key="formula.code ?? 'base'"
                    class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5"
                    :class="form.formula === formula.code ? 'border-slate-900 bg-slate-50' : 'border-slate-200 hover:bg-slate-50'"
                >
                    <input v-model="form.formula" type="radio" name="formula" :value="formula.code" class="mt-0.5 accent-slate-900" />
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-slate-900">{{ formula.label }}</span>
                        <span v-if="formula.description" class="block text-xs text-slate-500">{{ formula.description }}</span>
                    </span>
                </label>
            </div>
            <p v-if="form.errors.formula" class="mt-1 text-sm text-red-600">{{ form.errors.formula }}</p>
        </fieldset>

        <template v-for="group in options.groups" :key="group.key">
            <fieldset v-if="group.multiple">
                <legend class="mb-2 text-sm font-medium text-slate-700">{{ group.label }}</legend>
                <div class="grid gap-x-4 gap-y-2 sm:grid-cols-2">
                    <label v-for="option in group.options" :key="option.code" class="flex cursor-pointer items-center gap-2.5 text-sm text-slate-700">
                        <input v-model="form[group.key]" type="checkbox" :value="option.code" class="accent-slate-900" />
                        {{ option.label }}
                    </label>
                </div>
            </fieldset>
        </template>

        <div class="grid gap-4 sm:grid-cols-2">
            <FormField v-for="group in options.groups.filter((item) => !item.multiple)" :key="group.key" :label="group.label" :error="form.errors[group.key]">
                <select v-model="form[group.key]" :class="inputClass">
                    <option :value="null">Aucune</option>
                    <option v-for="option in group.options" :key="option.code" :value="option.code">{{ option.label }}</option>
                </select>
            </FormField>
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
