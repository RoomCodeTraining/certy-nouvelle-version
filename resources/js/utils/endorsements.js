/**
 * Présentation des avenants ASACI : description courte et teinte de l'illustration, par type.
 * Les types proposés et leurs libellés viennent du serveur (EndorsementTypeEnum).
 */
export const ENDORSEMENT_DISPLAY = {
    registration_change: { description: 'Nouvelle plaque et nouvelle carte grise.', accent: '#0ea5e9' },
    insured_change: { description: "Le contrat passe au nom d'un autre assuré.", accent: '#8b5cf6' },
    suspension: { description: 'Met la garantie en pause, véhicule immobilisé.', accent: '#f59e0b' },
    reinstatement: { description: 'Relance un contrat suspendu.', accent: '#10b981' },
    extension: { description: 'Prolonge la période de couverture.', accent: '#6366f1' },
    renewal: { description: 'Reconduit le contrat pour une nouvelle période.', accent: '#14b8a6' },
    termination: { description: "Met fin au contrat avant l'échéance.", accent: '#ef4444' },
    cancellation_request: { description: "Demande l'annulation du contrat à ASACI.", accent: '#e11d48' },
};

export function endorsementDisplay(type) {
    return ENDORSEMENT_DISPLAY[type] ?? { description: '', accent: '#64748b' };
}

/** Avenants appliqués par la plateforme dès l'envoi, sans prime à calculer. */
export const APPLIED_ON_SUBMISSION = ['suspension', 'cancellation_request'];
