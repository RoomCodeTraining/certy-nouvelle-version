/**
 * Catégories socio-professionnelles reconnues par la plateforme ASACI.
 * Garder synchronisé avec App\Models\Contract::SOCIO_PROFESSIONAL_CATEGORIES.
 */
export const SOCIO_PROFESSIONAL_CATEGORIES = [
    { value: "SAR_01", label: "SAR_01 — Salariés (hors agents commerciaux, VRP, agents de recouvrement)" },
    { value: "SAR_02", label: "SAR_02 — Artisans" },
    { value: "SAR_03", label: "SAR_03 — Religieux" },
    { value: "SAR_04", label: "SAR_04 — Non-emploi (retraité, conjoint au foyer, sans emploi)" },
    { value: "SAR_05", label: "SAR_05 — Exploitants agricoles et professions connexes" },
    { value: "SAR_OTHER", label: "SAR_OTHER — Autres" },
];

/**
 * Contrôle ASACI (miroir de App\Services\ContractPremiumGuard) :
 * RC du contrat ≥ RC grille et prime TTC strictement supérieure à la RC grille.
 * Retourne un message d'erreur ou null.
 */
export function asaciPremiumViolation({ gridRc, contractRc, ttc }) {
    const fmt = (n) => Number(n || 0).toLocaleString("fr-FR");
    if (!gridRc || gridRc <= 0) return null;
    if (contractRc > 0 && contractRc < gridRc) {
        return `La prime RC (${fmt(contractRc)} FCFA) est inférieure à celle de la grille (${fmt(gridRc)} FCFA). Le contrôle est effectué sur la plateforme ASACI : le dossier serait rejeté.`;
    }
    if (ttc <= gridRc) {
        return `Prime TTC (${fmt(ttc)} FCFA) inférieure ou égale à la prime RC de la grille (${fmt(gridRc)} FCFA). Le contrôle est effectué sur la plateforme ASACI : la TTC doit être strictement supérieure à la RC, sinon le dossier est rejeté. Diminuez les réductions.`;
    }
    return null;
}
