<?php

namespace App\Enums;

/**
 * Avenants que la plateforme ASACI sait coter et émettre sur un contrat à un seul véhicule.
 */
enum EndorsementTypeEnum: string
{
    case RegistrationChange = 'registration_change';
    case InsuredChange = 'insured_change';
    case Suspension = 'suspension';
    case Reinstatement = 'reinstatement';
    case Extension = 'extension';
    case Renewal = 'renewal';
    case Termination = 'termination';
    case CancellationRequest = 'cancellation_request';

    public function label(): string
    {
        return match ($this) {
            self::RegistrationChange => 'Changement d’immatriculation',
            self::InsuredChange => 'Changement d’assuré',
            self::Suspension => 'Suspension',
            self::Reinstatement => 'Remise en vigueur',
            self::Extension => 'Prorogation',
            self::Renewal => 'Renouvellement',
            self::Termination => 'Résiliation',
            self::CancellationRequest => 'Demande d’annulation',
        };
    }

    /**
     * Code de l'avenant sur la plateforme ASACI (la remise en vigueur en a un par mode).
     */
    public function asaciCode(?string $reinstatementMode = null): string
    {
        return match ($this) {
            self::RegistrationChange => 'CHANGEMENT_IMMATRICULATION',
            self::InsuredChange => 'CHANGEMENT_ASSURE',
            self::Suspension => 'SUSPENSION',
            self::Reinstatement => match ($reinstatementMode) {
                'extension' => 'REMISE_VIGUEUR_PROROGATION',
                'refund' => 'REMISE_VIGUEUR_RISTOURNE',
                default => 'REMISE_VIGUEUR_NORMAL',
            },
            self::Extension => 'PROROGATION',
            self::Renewal => 'RENOUVELLEMENT',
            self::Termination => 'RESILIATION',
            self::CancellationRequest => 'DEMANDE_ANNULATION',
        };
    }

    /**
     * États du contrat, sur la plateforme ASACI, qui permettent cet avenant.
     *
     * @return list<string>
     */
    public function eligibleStates(): array
    {
        return match ($this) {
            self::Reinstatement => ['SUSPENDED'],
            self::Termination, self::CancellationRequest => ['ACTIVE', 'SUSPENDED'],
            self::Renewal => ['ACTIVE', 'EXPIRED'],
            default => ['ACTIVE'],
        };
    }

    /** Avenant gratuit, appliqué par la plateforme dès sa soumission. */
    public function appliesOnSubmission(): bool
    {
        return in_array($this, [self::Suspension, self::CancellationRequest], true);
    }
}
