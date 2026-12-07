<?php

namespace App\Services;

use App\Models\Contract;
use Illuminate\Validation\ValidationException;

/**
 * Contrôles de prime imposés par la plateforme ASACI (gateway eAttestation CI) :
 *  - la prime RC déclarée est celle de la grille tarifaire (une RC inférieure est rejetée : RC_BELOW_MARKET) ;
 *  - la prime TTC doit être strictement supérieure à la prime RC (sinon 422 sur PRIME_RC).
 *
 * Les réductions (BNS, commission, profession, « autre ») ne s'appliquent qu'à la TTC : trop de réduction fait
 * passer la TTC sous la RC et le dossier est rejeté par ASACI. On bloque donc en amont, avec un message explicite.
 * Les avenants (TTC = CEDEAO seule) ne sont pas concernés.
 */
class ContractPremiumGuard
{
    public function __construct(
        protected ContractPricingService $pricingService
    ) {}

    /** RC de la grille tarifaire pour ce contrat, ou null si aucune ligne de grille ne correspond. */
    public function gridRcAmount(Contract $contract): ?int
    {
        $amounts = $this->pricingService->calculate($contract);
        $rc = (int) ($amounts['rc_amount'] ?? 0);

        return $rc > 0 ? $rc : null;
    }

    /** Prime RC à déclarer à ASACI : celle de la grille, à défaut la RC enregistrée sur le contrat. */
    public function declaredRcAmount(Contract $contract): int
    {
        return $this->gridRcAmount($contract) ?? (int) ($contract->rc_amount ?? 0);
    }

    /** Prime TTC à déclarer à ASACI (montant encaissé via ASAPay). */
    public function declaredTtcAmount(Contract $contract): int
    {
        return (int) ($contract->prime_ttc ?? $contract->total_amount ?? 0);
    }

    /** Message d'erreur si le contrat sera rejeté par ASACI, null sinon. */
    public function violation(Contract $contract): ?string
    {
        if ($contract->isEndorsementContract()) {
            return null;
        }

        $gridRc = $this->gridRcAmount($contract);
        $contractRc = (int) ($contract->rc_amount ?? 0);
        $rc = $gridRc ?? $contractRc;
        $ttc = $this->declaredTtcAmount($contract);

        if ($rc <= 0) {
            return 'Prime RC introuvable : aucune ligne de grille tarifaire ne correspond à ce véhicule et à cette durée. '
                .'La plateforme ASACI exige une prime RC strictement positive.';
        }

        if ($gridRc !== null && $contractRc > 0 && $contractRc < $gridRc) {
            return sprintf(
                'La prime RC du contrat (%s FCFA) est inférieure à celle de la grille (%s FCFA). '
                .'Le contrôle est effectué sur la plateforme ASACI : une RC inférieure au tarif du marché fait rejeter le dossier.',
                self::fcfa($contractRc),
                self::fcfa($gridRc)
            );
        }

        if ($ttc <= $rc) {
            return sprintf(
                'Prime TTC (%s FCFA) inférieure ou égale à la prime RC de la grille (%s FCFA). '
                .'Le contrôle est effectué sur la plateforme ASACI : la prime TTC doit être strictement supérieure à la prime RC, '
                .'sinon le dossier est rejeté. Diminuez les réductions (BNS, commission, profession, autre).',
                self::fcfa($ttc),
                self::fcfa($rc)
            );
        }

        return null;
    }

    /**
     * @throws ValidationException
     */
    public function assertValid(Contract $contract, string $errorKey = 'prime_ttc'): void
    {
        $message = $this->violation($contract);
        if ($message !== null) {
            throw ValidationException::withMessages([$errorKey => $message]);
        }
    }

    private static function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ');
    }
}
