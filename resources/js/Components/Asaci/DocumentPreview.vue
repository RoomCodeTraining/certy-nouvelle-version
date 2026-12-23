<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import Icon from '@/Components/Icon.vue';
import { secondaryButton } from '@/utils/asaci';

/**
 * Aperçu d'un document émis par la plateforme ASACI (attestation CIMA, carte brune CEDEAO) : le fichier est
 * redemandé à la plateforme puis affiché dans la page, PDF ou image. Un refus s'affiche à la place du document.
 */
const props = defineProps({
    label: { type: String, required: true },
    number: { type: String, default: null },
    url: { type: String, required: true },
});

const objectUrl = ref(null);
const mime = ref(null);
const error = ref('');
const loading = ref(true);

const isPdf = computed(() => mime.value === 'application/pdf');
const isImage = computed(() => (mime.value ?? '').startsWith('image/'));
const previewUrl = computed(() => `${props.url}${props.url.includes('?') ? '&' : '?'}preview=1`);

async function load() {
    loading.value = true;
    error.value = '';

    try {
        const response = await axios.get(previewUrl.value, { responseType: 'blob' });
        const type = (response.headers['content-type'] ?? response.data.type ?? '').split(';')[0].trim();

        if (type !== 'application/pdf' && !type.startsWith('image/')) {
            throw new Error('Aperçu indisponible pour ce document : ouvrez-le dans un nouvel onglet.');
        }

        mime.value = type;
        objectUrl.value = URL.createObjectURL(response.data);
    } catch (exception) {
        let message = exception.message;
        const data = exception.response?.data;

        if (data instanceof Blob) {
            try {
                message = JSON.parse(await data.text()).message ?? message;
            } catch {
                message = 'Plateforme ASACI indisponible : réessayez dans quelques instants.';
            }
        }

        error.value = message || 'Plateforme ASACI indisponible : réessayez dans quelques instants.';
    } finally {
        loading.value = false;
    }
}

function retry() {
    if (objectUrl.value) URL.revokeObjectURL(objectUrl.value);
    objectUrl.value = null;
    load();
}

onMounted(load);
onBeforeUnmount(() => objectUrl.value && URL.revokeObjectURL(objectUrl.value));
</script>

<template>
    <article class="flex h-full flex-col overflow-hidden rounded-xl shadow-[inset_0_0_0_1px_var(--color-slate-200)]">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
            <div class="min-w-0">
                <h3 class="text-sm font-semibold text-slate-900">{{ label }}</h3>
                <p v-if="number" class="mt-0.5 font-mono text-xs text-slate-500">{{ number }}</p>
            </div>
            <a :href="url" target="_blank" rel="noopener noreferrer" :class="secondaryButton">
                <Icon name="download" :size="15" /> Ouvrir
            </a>
        </header>

        <div class="relative flex-1 bg-slate-50">
            <div v-if="loading" class="h-[min(70vh,520px)] animate-pulse bg-slate-100" role="status" :aria-label="`Chargement : ${label}`" />
            <iframe v-else-if="objectUrl && isPdf" :src="objectUrl" :title="label" class="h-[min(70vh,520px)] w-full border-0 bg-white" />
            <div v-else-if="objectUrl && isImage" class="flex min-h-[min(70vh,520px)] items-center justify-center p-4">
                <img :src="objectUrl" :alt="label" class="max-h-[min(68vh,500px)] w-auto max-w-full rounded-lg bg-white shadow-sm" />
            </div>
            <div v-else class="flex min-h-[16rem] flex-col items-center justify-center gap-3 px-6 py-10 text-center">
                <span class="grid size-11 place-items-center rounded-full bg-slate-100 text-slate-400">
                    <Icon name="file" :size="20" />
                </span>
                <p class="max-w-xs text-sm text-slate-600">{{ error }}</p>
                <button type="button" class="text-sm font-medium text-slate-700 underline-offset-2 hover:underline" @click="retry">Réessayer</button>
            </div>
        </div>
    </article>
</template>
