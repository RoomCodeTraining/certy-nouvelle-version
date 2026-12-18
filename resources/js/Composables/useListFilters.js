import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';

/** Clés qui règlent l'affichage de la liste sans être des filtres (pas de « Réinitialiser » pour elles). */
const DISPLAY_KEYS = ['per_page', 'sort', 'order'];

/**
 * Filtres serveur d'une page de liste : la recherche part après une courte pause, les autres filtres
 * s'appliquent aussitôt, et chaque changement revient à la première page. Les valeurs vides restent hors de l'URL.
 *
 * @param {string} url   URL de la liste (ex. "/clients")
 * @param {object} initial valeurs de départ, ex. { search: '', status: '', per_page: 25, sort: 'created_at', order: 'desc' }
 */
export function useListFilters(url, initial) {
    const filters = reactive({ ...initial });
    const loading = ref(false);

    function visit(extra = {}) {
        const query = Object.fromEntries(
            Object.entries({ ...filters, ...extra }).filter(([, value]) => value !== '' && value !== null && value !== undefined),
        );
        router.get(url, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        });
    }

    let timer;
    onBeforeUnmount(() => clearTimeout(timer));

    for (const key of Object.keys(initial)) {
        if (DISPLAY_KEYS.includes(key)) continue;
        watch(
            () => filters[key],
            () => {
                clearTimeout(timer);
                timer = setTimeout(() => visit(), key === 'search' ? 300 : 0);
            },
        );
    }

    const hasFilters = computed(() =>
        Object.entries(filters).some(([key, value]) => !DISPLAY_KEYS.includes(key) && value !== '' && value != null),
    );

    function reset(except = []) {
        for (const key of Object.keys(filters)) {
            if (!DISPLAY_KEYS.includes(key) && !except.includes(key)) filters[key] = '';
        }
    }

    return { filters, loading, hasFilters, reset, visit };
}
