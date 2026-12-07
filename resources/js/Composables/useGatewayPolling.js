import { onBeforeUnmount, onMounted, ref, watch } from "vue";
import { route } from "@/route";

/**
 * Suivi automatique (polling) du parcours de souscription ASACI d'un contrat.
 *
 * - Intervalle adapté à l'étape : rapide quand ça bouge côté ASACI (vérification eLink, paiement, émission),
 *   lent quand on attend une action de l'assuré (dépôt des pièces).
 * - Pause quand l'onglet est masqué, reprise immédiate au retour.
 * - Ralentissement exponentiel (max 60 s) en cas d'erreurs successives.
 * - Arrêt quand le parcours est terminé (attestation émise, lien expiré, erreur de transmission).
 *
 * @param {number} contractId
 * @param {() => object} source getter de l'état initial (props Inertia), resynchronisé après chaque action
 * @param {{ onAttestationIssued?: (state: object) => void }} options
 */
export function useGatewayPolling(contractId, source, { onAttestationIssued } = {}) {
    const state = ref(source() ?? { enabled: false });
    const lastSyncAt = ref(state.value?.synced_at ? new Date(state.value.synced_at) : null);
    const syncError = ref(null);
    const polling = ref(false);

    let timer = null;
    let failures = 0;
    let stopped = false;

    function isActive(s) {
        return Boolean(s?.enabled && s.request_id && !s.is_final);
    }

    function baseInterval(s) {
        switch (s?.status) {
            case "DOCUMENTS_RECUS":
            case "TRANSMIS_ELINK":
                return 5000;
            case "VALID":
            case "VALIDE":
                return s.payment_link ? 5000 : 15000;
            case "CLOTURE":
                return 4000;
            case "EN_ATTENTE_DOCUMENTS":
            case "A_CORRIGER":
                return 15000;
            default:
                return 10000;
        }
    }

    function schedule() {
        clearTimeout(timer);
        if (stopped || !isActive(state.value)) return;
        const delay = Math.min(60000, baseInterval(state.value) * 2 ** Math.min(failures, 4));
        timer = setTimeout(poll, delay);
    }

    async function poll() {
        clearTimeout(timer);
        if (stopped) return;
        if (document.hidden) {
            schedule();
            return;
        }
        polling.value = true;
        const hadAttestation = (state.value?.attestations ?? []).length > 0;
        try {
            const { data } = await window.axios.get(route("contracts.gateway.status", contractId), {
                headers: { Accept: "application/json" },
            });
            state.value = data.gateway;
            syncError.value = data.sync_error ?? null;
            failures = data.sync_error ? failures + 1 : 0;
            if (data.gateway?.synced_at) lastSyncAt.value = new Date(data.gateway.synced_at);
            if (!hadAttestation && (data.gateway?.attestations ?? []).length > 0) {
                onAttestationIssued?.(data.gateway);
            }
        } catch {
            failures += 1;
            syncError.value = "Connexion perdue, nouvelle tentative automatique…";
        } finally {
            polling.value = false;
            schedule();
        }
    }

    function onVisibilityChange() {
        if (!document.hidden && isActive(state.value)) poll();
    }

    // Après une action (router.post), les props Inertia changent : on repart de ce nouvel état.
    watch(source, (value) => {
        if (!value) return;
        state.value = value;
        if (value.synced_at) lastSyncAt.value = new Date(value.synced_at);
        failures = 0;
        syncError.value = null;
        schedule();
    });

    onMounted(() => {
        document.addEventListener("visibilitychange", onVisibilityChange);
        // Premier rafraîchissement rapide pour ne pas afficher un état périmé
        if (isActive(state.value)) timer = setTimeout(poll, 1500);
    });

    onBeforeUnmount(() => {
        stopped = true;
        clearTimeout(timer);
        document.removeEventListener("visibilitychange", onVisibilityChange);
    });

    return {
        state,
        lastSyncAt,
        syncError,
        polling,
        isActive: () => isActive(state.value),
        pollNow: poll,
    };
}
