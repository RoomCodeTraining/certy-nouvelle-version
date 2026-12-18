<?php

namespace App\Services\Asaci;

use App\Enums\EndorsementTypeEnum;
use App\Models\AsaciRequest;
use App\Models\Contract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Avenants sur la plateforme ASACI : elle les cote, encaisse la prime éventuelle et met la police à jour.
 */
class AsaciEndorsements
{
    /** Avenants encore exploitables sur la plateforme (ni émis, ni abandonnés). */
    private const OPEN_STATUSES = ['DRAFT', 'QUOTE', 'PENDING_PAYMENT'];

    public function __construct(private AsaciClient $client, private AsaciCatalog $catalog) {}

    /**
     * État actuel de la police sur la plateforme : il décide des avenants possibles.
     *
     * @return array{state: string, effective_date: ?string, expiry_date: ?string}
     *
     * @throws AsaciException
     */
    public function policy(Contract $contract): array
    {
        $data = $this->client->forCompany($contract->company)->contract((string) $contract->asaci_id)['contract'] ?? [];

        return [
            'state' => (string) ($data['status'] ?? ''),
            'effective_date' => filled($data['effectiveDate'] ?? null) ? substr((string) $data['effectiveDate'], 0, 10) : null,
            'expiry_date' => filled($data['expiryDate'] ?? null) ? substr((string) $data['expiryDate'], 0, 10) : null,
        ];
    }

    /**
     * Crée (ou reprend) l'avenant et renvoie sa prime. Un montant négatif est une ristourne : rien à payer,
     * la compagnie la reverse à l'assuré.
     *
     * @return array{reference: string, total: int, refund: int}
     *
     * @throws AsaciException
     */
    public function quote(AsaciRequest $request): array
    {
        $client = $this->client->forCompany($request->company);
        $contractId = self::contractId($request);
        $code = $request->endorsement_type->asaciCode($request->details['mode'] ?? null);
        $ids = (array) $request->asaci;
        $card = $request->details['card_path'] ?? null;

        // La nouvelle carte grise rejoint le dossier du contrat, une seule fois.
        if ($card !== null && ! isset($ids['card_sent']) && Storage::disk('local')->exists($card)) {
            $client->uploadContractDocument($contractId, (string) Storage::disk('local')->get($card), basename($card), 'CARTE_GRISE');
            $ids['card_sent'] = true;
            $request->update(['asaci' => $ids]);
        }

        if (! isset($ids['endorsement_id'])) {
            // Avenant du même type resté ouvert après une création interrompue.
            $open = collect($client->contractEndorsements($contractId))
                ->filter(fn (array $item): bool => ($item['endorsementCode'] ?? null) === $code && in_array($item['status'] ?? null, self::OPEN_STATUSES, true))
                ->sortByDesc(fn (array $item): string => (string) ($item['createdDate'] ?? ''))
                ->first();
            $created = $open ?? $client->createEndorsement($contractId, ['endorsementId' => $this->catalog->endorsementTypeId($request->company, $code), ...$this->payload($request, $contractId)]);
            $ids['endorsement_id'] = $created['id'] ?? $created['endorsement']['id'] ?? $created['data']['endorsementId'] ?? throw AsaciException::unavailable();
            $request->update(['asaci' => $ids]);
        }

        $data = $this->endorsement($client, $request);
        $delta = (int) round((float) ($data['premiumDelta'] ?? 0));

        return [
            'reference' => (string) ($data['reference'] ?? $ids['endorsement_id']),
            'total' => max(0, $delta),
            'refund' => max(0, -$delta),
        ];
    }

    /**
     * @return array{link: string, amount: int, reference: ?string, due_at: ?string}
     *
     * @throws AsaciException
     */
    public function paymentLink(AsaciRequest $request): array
    {
        $client = $this->client->forCompany($request->company);
        $id = self::endorsementId($request);
        $payment = AsaciNewBusiness::pendingPayment($client->endorsementPayments($id));

        if ($payment === null) {
            $client->initiateEndorsementPayment($id);
            $payment = AsaciNewBusiness::pendingPayment($client->endorsementPayments($id));
        }

        return AsaciNewBusiness::payment($payment, (int) $request->amount);
    }

    /**
     * Paiements ASAPay de l'avenant, tels que la plateforme les connaît.
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function payments(AsaciRequest $request): array
    {
        return $this->client->forCompany($request->company)->endorsementPayments(self::endorsementId($request));
    }

    /**
     * @throws AsaciException
     */
    public function isPaid(AsaciRequest $request): bool
    {
        return $this->client->forCompany($request->company)->isEndorsementPaid(self::endorsementId($request));
    }

    /**
     * La plateforme a-t-elle émis l'avenant ? Non tant qu'un paiement ou une date d'effet future est attendu.
     *
     * @throws AsaciException si elle l'a annulé
     */
    public function isIssued(AsaciRequest $request): bool
    {
        $status = $this->endorsement($this->client->forCompany($request->company), $request)['status'] ?? null;

        if ($status === 'CANCELLED') {
            throw AsaciException::refused('La plateforme ASACI a annulé cet avenant : créez une nouvelle demande.');
        }

        return $status === 'ISSUED';
    }

    public static function contractId(AsaciRequest $request): string
    {
        return (string) ($request->parentContract?->asaci_id ?? throw AsaciException::refused('Ce contrat n’est pas rattaché à la plateforme ASACI.'));
    }

    public static function endorsementId(AsaciRequest $request): string
    {
        return (string) ($request->asaci['endorsement_id'] ?? throw AsaciException::refused('Aucun avenant ASACI pour cette demande : relancez le calcul.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function endorsement(AsaciClient $client, AsaciRequest $request): array
    {
        $detail = $client->endorsement(self::endorsementId($request));

        return (array) ($detail['endorsement'] ?? $detail);
    }

    /**
     * Corps de l'avenant, propre à son type (documentation « Avenants » de la plateforme).
     *
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    private function payload(AsaciRequest $request, string $contractId): array
    {
        $details = $request->details;
        $date = Carbon::parse($details['effective_date'])->startOfDay();
        // Le jour même, la prise d'effet est immédiate.
        $start = $date->isToday() ? now() : $date;
        $vehicle = $request->parentContract->vehicle;
        $vehicleId = fn (): string => (string) ($vehicle?->asaci_id ?? throw AsaciException::refused('Le véhicule de ce contrat n’est pas rattaché à la plateforme ASACI.'));

        return match ($request->endorsement_type) {
            EndorsementTypeEnum::RegistrationChange => [
                'contractId' => $contractId,
                'vehicleId' => $vehicleId(),
                'registrationNumber' => AsaciVehicles::registrationKey($vehicle?->registration_number),
                'newRegistrationNumber' => AsaciVehicles::registrationKey($details['new_registration']),
                'selectedReason' => $details['reason'],
            ],
            EndorsementTypeEnum::InsuredChange => [
                'vehicleId' => $vehicleId(),
                'subscriberInfo' => AsaciNewBusiness::person($details['insured']),
                'selectedReason' => $details['reason'],
            ],
            // Clés déclencheuses de la plateforme (majuscule comprise).
            EndorsementTypeEnum::Suspension => ['SuspensionReason' => true, 'selectedReason' => $details['reason'], 'periodStart' => $start->toIso8601String()],
            EndorsementTypeEnum::Termination => ['cancellationReason' => true, 'selectedReason' => $details['reason'], 'periodStart' => $start->toIso8601String()],
            EndorsementTypeEnum::CancellationRequest => ['cancellationReason' => $details['reason']],
            EndorsementTypeEnum::Reinstatement => ['periodStart' => $date->format('Y-m-d H:i:s')],
            EndorsementTypeEnum::Renewal => ['durationId' => $this->catalog->durationId((int) $details['duration_months']), 'periodStart' => $date->format('Y-m-d H:i:s')],
            EndorsementTypeEnum::Extension => ['durationId' => $this->catalog->durationId((int) $details['duration_months'])],
        };
    }
}
