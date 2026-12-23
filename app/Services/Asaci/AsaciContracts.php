<?php

namespace App\Services\Asaci;

use App\Enums\EndorsementTypeEnum;
use App\Models\AsaciRequest;
use App\Models\Client;
use App\Models\Contract;
use App\Models\EnergySource;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleCategory;
use App\Models\VehicleGender;
use App\Models\VehicleModel;
use App\Models\VehicleType;
use App\Models\VehicleUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Contrats émis par la plateforme ASACI, repris dans l'application avec leur prime et leurs documents.
 */
class AsaciContracts
{
    /** État de la police ASACI → statut du contrat. */
    private const STATUSES = [
        'ACTIVE' => Contract::STATUS_ACTIVE,
        'SUSPENDED' => Contract::STATUS_SUSPENDED,
        'EXPIRED' => Contract::STATUS_EXPIRED,
        'TERMINATED' => Contract::STATUS_CANCELLED,
        'CANCELLED' => Contract::STATUS_CANCELLED,
    ];

    /** Catégorie ASACI → type de contrat ; les autres catégories gardent leur code (« CAT_04 »). */
    private const CONTRACT_TYPES = [
        '01' => Contract::TYPE_VP,
        '12' => Contract::TYPE_VP,
        '02' => Contract::TYPE_TPC,
        '03' => Contract::TYPE_TPM,
        '05' => Contract::TYPE_TWO_WHEELER,
    ];

    public function __construct(private AsaciClient $client, private AsaciCatalog $catalog) {}

    /**
     * Contrat de l'affaire nouvelle, s'il est émis (police attribuée) ; null sinon.
     *
     * @throws AsaciException
     */
    public function importNewBusiness(AsaciRequest $request): ?Contract
    {
        $asaciId = AsaciNewBusiness::contractId($request);
        $client = $this->client->forCompany($request->company);
        $detail = $client->contract($asaciId);
        $data = (array) ($detail['contract'] ?? []);

        if (! isset(self::STATUSES[$data['status'] ?? '']) || blank($data['policyNumber'] ?? null) || ($data['proposal'] ?? false)) {
            return null;
        }

        $cover = $client->contractCovers($asaciId)[0] ?? [];
        $asaciVehicle = filled($cover['vehicle']['id'] ?? null) ? $cover['vehicle'] : $client->vehicle((string) ($cover['vehicleId'] ?? $request->details['vehicle']['asaci_id']));
        $category = (string) ($asaciVehicle['vehicleCategory']['categoryCode'] ?? $request->details['vehicle']['category_code'] ?? '');
        $type = self::CONTRACT_TYPES[$category] ?? 'CAT_'.$category;
        $quotation = filled($detail['breakdown'] ?? null) ? AsaciNewBusiness::quotation((array) $detail['breakdown'], '') : (array) $request->quotation;

        $request->client->forceFill(['asaci_id' => $request->asaci['subscriber_id'] ?? null])->save();
        $vehicle = $this->saveVehicle($request->client, $asaciVehicle, $type);

        $contract = Contract::query()->where('asaci_id', $asaciId)->whereNull('asaci_endorsement_id')->first()
            ?? new Contract(['reference' => Contract::generateUniqueReference()]);
        $contract->forceFill([
            'asaci_id' => $asaciId,
            'issued_on_asaci_platform' => true,
            'policy_number' => (string) $data['policyNumber'],
            'organization_id' => $request->organization_id,
            'created_by_id' => $request->created_by_id,
            'updated_by_id' => $request->created_by_id,
            'client_id' => $request->client_id,
            'vehicle_id' => $vehicle->id,
            'company_id' => $request->company_id,
            'parent_id' => $request->parent_contract_id,
            'contract_type' => $type,
            'status' => self::STATUSES[$data['status']],
            'start_date' => substr((string) ($data['effectiveDate'] ?? $request->details['effective_date']), 0, 10),
            'end_date' => substr((string) ($data['expiryDate'] ?? ''), 0, 10) ?: null,
            'metadata' => array_filter([
                'creation_mode' => $request->parent_contract_id ? 'renewal' : null,
                'asaci_category' => $category ?: null,
                'formula' => $request->quotation['formula_label'] ?? null,
                'optional_guarantees' => self::otherGuarantees($quotation),
            ]),
            ...self::amounts($quotation),
        ])->save();

        $this->attachAttestation($client, $contract);

        return $contract;
    }

    /**
     * Avenant émis : la police d'origine est mise à jour et l'avenant devient un contrat enfant portant sa prime.
     *
     * @throws AsaciException
     */
    public function importEndorsement(AsaciRequest $request): Contract
    {
        $parent = $request->parentContract;
        $type = $request->endorsement_type;
        $endorsementId = AsaciEndorsements::endorsementId($request);
        $client = $this->client->forCompany($request->company);
        $detail = $client->contract((string) $parent->asaci_id);
        $data = (array) ($detail['contract'] ?? []);
        $details = $request->details;
        $isRenewal = $type === EndorsementTypeEnum::Renewal;
        $endDate = substr((string) ($data['expiryDate'] ?? ''), 0, 10) ?: $parent->end_date?->toDateString();
        $clientId = $parent->client_id;

        if ($type === EndorsementTypeEnum::RegistrationChange) {
            $parent->vehicle->update(['registration_number' => $details['new_registration']]);
        }

        if ($type === EndorsementTypeEnum::InsuredChange) {
            $clientId = $this->newInsured($request)->id;
            $parent->vehicle->update(['client_id' => $clientId]);
        }

        // Le renouvellement ouvre une nouvelle période : celle du contrat d'origine ne change pas.
        if (! $isRenewal) {
            $parent->update([
                'client_id' => $clientId,
                'status' => self::STATUSES[$data['status'] ?? ''] ?? $parent->status,
                'end_date' => $endDate,
                'updated_by_id' => $request->created_by_id,
            ]);
        }

        // La plateforme donne le détail de la prime de la police, pas celui de l'avenant.
        $policyPremium = filled($detail['breakdown'] ?? null) ? AsaciNewBusiness::quotation((array) $detail['breakdown'], '') : null;
        $quotation = $isRenewal && $policyPremium !== null && $policyPremium['total'] === (int) $request->amount
            ? $policyPremium
            : ['total' => (int) $request->amount];

        $child = Contract::query()->where('asaci_endorsement_id', $endorsementId)->first()
            ?? new Contract(['reference' => Contract::generateUniqueReference()]);
        $child->forceFill([
            ...$parent->only(['organization_id', 'vehicle_id', 'company_id', 'contract_type']),
            'asaci_id' => $parent->asaci_id,
            'asaci_endorsement_id' => $endorsementId,
            'issued_on_asaci_platform' => true,
            'policy_number' => (string) ($data['policyNumber'] ?? $parent->policy_number),
            'client_id' => $clientId,
            'created_by_id' => $request->created_by_id,
            'updated_by_id' => $request->created_by_id,
            'parent_id' => $parent->id,
            'endorsement_type' => $isRenewal ? null : $type->value,
            'status' => $isRenewal ? Contract::STATUS_ACTIVE : Contract::STATUS_VALIDATED,
            'start_date' => $details['effective_date'],
            'end_date' => $endDate,
            'metadata' => array_filter([
                'creation_mode' => $isRenewal ? 'renewal' : 'endorsement',
                'endorsement_type' => $isRenewal ? null : $type->value,
                'asaci_reference' => $request->quotation['reference'] ?? null,
                'reason' => $details['reason'] ?? null,
                'refund' => ($request->quotation['refund'] ?? 0) ?: null,
                'asaci_category' => $parent->metadata['asaci_category'] ?? null,
                'optional_guarantees' => self::otherGuarantees($quotation),
            ]),
            ...self::amounts($quotation),
        ])->save();

        $this->attachAttestation($client, $child);

        return $child;
    }

    /**
     * Rattache un contrat de l'application à sa police ASACI, à condition qu'elle couvre le même véhicule.
     *
     * @throws AsaciException
     */
    public function attach(Contract $contract, string $policyNumber): void
    {
        $client = $this->client->forCompany(null);
        $found = collect($client->contracts())->first(fn (array $item): bool => strcasecmp((string) ($item['policyNumber'] ?? ''), trim($policyNumber)) === 0);
        $vehicle = $found === null ? null : collect($client->contractCovers((string) $found['id']))
            ->map(fn (array $cover): array => filled($cover['vehicle']['id'] ?? null) ? $cover['vehicle'] : $client->vehicle((string) $cover['vehicleId']))
            ->first(fn (array $vehicle): bool => AsaciVehicles::registrationKey($vehicle['registrationNumber'] ?? null) === AsaciVehicles::registrationKey($contract->vehicle->registration_number));

        if ($vehicle === null) {
            throw AsaciException::refused('Aucune police ASACI ne correspond à ce numéro et à l’immatriculation de ce contrat.');
        }

        $data = (array) ($client->contract((string) $found['id'])['contract'] ?? []);
        $companyCode = $data['company']['companyCode'] ?? $found['company']['companyCode'] ?? null;
        $contract->vehicle->forceFill(['asaci_id' => (string) $vehicle['id']])->save();
        $contract->forceFill([
            'asaci_id' => (string) $found['id'],
            'policy_number' => (string) $found['policyNumber'],
            'status' => self::STATUSES[$data['status'] ?? ''] ?? $contract->status,
            ...(filled($companyCode) ? ['company_id' => $this->catalog->company((string) $companyCode)->id] : []),
        ])->save();
    }

    /**
     * Documents du contrat sur la plateforme, attestation comprise. Leur nature (attestation CIMA, carte brune CEDEAO
     * ou autre document) permet à la fiche d'afficher les deux documents officiels côte à côte. Quand la prime comprend
     * la carte brune et que la plateforme ne la sert pas, chaque attestation est suivie de sa carte brune, lue sur le
     * service CEDEAO d'après le numéro d'attestation (cedeao).
     *
     * @return list<array{id: string, name: string, kind: 'attestation'|'brown_card'|'document', cedeao?: string}>
     *
     * @throws AsaciException
     */
    public function documents(Contract $contract): array
    {
        $files = collect($this->files($contract));
        $withCedeao = (int) ($contract->cedeao_amount ?? 0) > 0 && ! $files->contains(fn (array $file): bool => $file['kind'] === 'brown_card');

        return $files
            ->flatMap(fn (array $document): array => [
                ['id' => $document['id'], 'name' => $document['name'], 'kind' => $document['kind']],
                ...($withCedeao && $document['kind'] === 'attestation' && filled($document['number'])
                    ? [['id' => 'cedeao-'.$document['id'], 'name' => 'Carte brune CEDEAO', 'kind' => 'brown_card', 'cedeao' => $document['number']]]
                    : []),
            ])
            ->values()
            ->all();
    }

    /**
     * Numéros des attestations CIMA du contrat sur la plateforme : seules leurs cartes brunes peuvent être demandées.
     *
     * @return list<string>
     *
     * @throws AsaciException
     */
    public function attestationNumbers(Contract $contract): array
    {
        return collect($this->files($contract))->where('kind', 'attestation')->pluck('number')->filter()->values()->all();
    }

    /**
     * Télécharge un document ; sans identifiant, l'attestation. Les liens de la plateforme expirent : ils sont
     * redemandés à chaque fois.
     *
     * @return array{name: string, response: Response}
     *
     * @throws AsaciException
     */
    public function download(Contract $contract, ?string $documentId = null): array
    {
        $file = collect($this->files($contract))->first(fn (array $file): bool => $documentId === null ? $file['attestation'] : $file['id'] === $documentId);

        if ($file === null || blank($file['url'])) {
            throw AsaciException::refused('Ce document n’est pas encore disponible sur la plateforme ASACI.');
        }

        return ['name' => $file['name'], 'response' => $this->client->download($file['url'])];
    }

    /**
     * @return list<array{id: string, name: string, url: string, attestation: bool, kind: 'attestation'|'brown_card'|'receipt'|'document', number: ?string}>
     *
     * @throws AsaciException
     */
    private function files(Contract $contract): array
    {
        $client = $this->client->forCompany($contract->company);
        $asaciId = (string) $contract->asaci_id;
        $attestations = self::attestations($client, $asaciId)
            ->filter(fn (array $item): bool => filled($item['id'] ?? null) && filled($item['documentUrl'] ?? null))
            // L'attestation CIMA passe devant la carte brune : c'est elle que l'on télécharge par défaut.
            ->sortBy(fn (array $item): bool => self::isBrownCard($item))
            ->map(fn (array $item): array => [
                'id' => (string) $item['id'],
                'name' => trim((self::isBrownCard($item) ? 'Carte brune CEDEAO ' : 'Attestation ').($item['attestationNumber'] ?? '')),
                'url' => (string) $item['documentUrl'],
                'attestation' => ! self::isBrownCard($item),
                'kind' => self::isBrownCard($item) ? 'brown_card' : 'attestation',
                'number' => filled($item['attestationNumber'] ?? null) ? (string) $item['attestationNumber'] : null,
            ]);
        $files = $contract->asaci_endorsement_id
            ? self::listOrNone(fn (): array => $client->endorsementDocuments((string) $contract->asaci_endorsement_id))
            : self::listOrNone(fn (): array => $client->contractDocuments($asaciId));

        $documents = collect($files)
            ->filter(fn (array $item): bool => filled($item['id'] ?? null) && filled($item['file'] ?? null))
            ->map(fn (array $item): array => ['id' => (string) $item['id'], 'name' => (string) ($item['name'] ?? basename((string) $item['id'])), 'url' => (string) $item['file'], 'attestation' => false, 'kind' => self::isReceipt($item) ? 'receipt' : 'document', 'number' => null]);
        // Un reçu déjà dans le dossier du contrat suffit ; sinon, celui que porte le paiement, s'il y en a un.
        $receipts = $documents->contains(fn (array $document): bool => $document['kind'] === 'receipt') ? [] : $this->paymentReceipts($client, $contract);

        return $attestations
            ->concat($receipts)
            ->concat($documents)
            ->values()
            ->all();
    }

    /** Statuts d'un paiement abouti sur la plateforme : son reçu, s'il en a un, se montre avec les documents. */
    private const PAID_STATUSES = ['PAID', 'SUCCESS', 'SUCCESSFUL', 'SUCCEEDED', 'COMPLETED', 'CONFIRMED', 'VALIDATED'];

    /**
     * Reçus des paiements aboutis (affaire nouvelle ou avenant), quand la plateforme en joint le lien au paiement.
     * Une plateforme qui ne répond pas n'empêche pas d'afficher les autres documents.
     *
     * @return list<array{id: string, name: string, url: string, attestation: false, kind: 'receipt', number: ?string}>
     */
    private function paymentReceipts(AsaciClient $client, Contract $contract): array
    {
        try {
            $payments = $contract->asaci_endorsement_id
                ? $client->endorsementPayments((string) $contract->asaci_endorsement_id)
                : $client->contractPayments((string) $contract->asaci_id);
        } catch (AsaciException) {
            return [];
        }

        return collect($payments)
            ->filter(fn (mixed $payment): bool => is_array($payment) && in_array(strtoupper((string) ($payment['status'] ?? '')), self::PAID_STATUSES, true))
            ->map(fn (array $payment): ?array => ($url = self::receiptLink($payment)) === null ? null : [
                'id' => 'receipt-'.($payment['id'] ?? $payment['paymentReference'] ?? substr(hash('sha256', $url), 0, 16)),
                'name' => trim('Reçu de paiement '.($payment['paymentReference'] ?? '')),
                'url' => $url,
                'attestation' => false,
                'kind' => 'receipt',
                'number' => isset($payment['paymentReference']) ? (string) $payment['paymentReference'] : null,
            ])
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Le lien du reçu joint à un paiement, sous l'une des clés où la plateforme peut le placer.
     *
     * @param  array<string, mixed>  $payment
     */
    private static function receiptLink(array $payment): ?string
    {
        return collect(['receiptUrl', 'receiptLink', 'receiptFileUrl', 'receiptDocumentUrl', 'receipt.url', 'receipt.file', 'receipt.documentUrl', 'receipt', 'invoiceUrl'])
            ->map(fn (string $key): mixed => data_get($payment, $key))
            ->first(fn (mixed $value): bool => is_string($value) && str_starts_with($value, 'https://'));
    }

    /**
     * Un document du dossier du contrat qui est le reçu (ou la quittance) du paiement.
     *
     * @param  array<string, mixed>  $document
     */
    private static function isReceipt(array $document): bool
    {
        return (bool) preg_match('/re[çc]u|receipt|quittance/iu', implode(' ', array_filter([
            $document['name'] ?? null, $document['type'] ?? null, $document['documentType'] ?? null, $document['category'] ?? null,
        ], 'is_string')));
    }

    /**
     * Un dossier pas encore créé (refus de la plateforme) signifie qu'aucun document n'est disponible.
     *
     * @param  callable(): list<array<string, mixed>>  $read
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    private static function listOrNone(callable $read): array
    {
        try {
            return $read();
        } catch (AsaciException $exception) {
            if ($exception->isRefusal() || $exception->response()?->status() === 404) {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * Numéro d'attestation CIMA et lien interne de téléchargement ; numéro de la carte brune CEDEAO à part,
     * dans les métadonnées. L'émission n'est pas bloquée s'ils manquent.
     */
    private function attachAttestation(AsaciClient $client, Contract $contract): void
    {
        try {
            $attestations = self::attestations($client, (string) $contract->asaci_id)
                ->filter(fn (array $item): bool => filled($item['attestationNumber'] ?? null));
        } catch (AsaciException) {
            return;
        }

        $attestation = $attestations->first(fn (array $item): bool => ! self::isBrownCard($item));
        $brownCard = $attestations->first(fn (array $item): bool => self::isBrownCard($item));
        $changes = [];

        if ($attestation !== null) {
            $changes = [
                'attestation_number' => (string) $attestation['attestationNumber'],
                'attestation_link' => route('contracts.asaci-document', $contract),
                'attestation_issued_at' => $attestation['issuedDate'] ?? now(),
            ];
        }

        if ($brownCard !== null) {
            $changes['metadata'] = [
                ...(array) $contract->metadata,
                'brown_card_number' => (string) $brownCard['attestationNumber'],
                'brown_card_issued_at' => (string) ($brownCard['issuedDate'] ?? now()->toDateTimeString()),
            ];
        }

        if ($changes !== []) {
            $contract->update($changes);
        }
    }

    /**
     * Attestations valides du contrat sur la plateforme, la plus récente d'abord.
     *
     * @return Collection<int, array<string, mixed>>
     *
     * @throws AsaciException
     */
    private static function attestations(AsaciClient $client, string $asaciId): Collection
    {
        return collect(self::listOrNone(fn (): array => $client->contractAttestations($asaciId)))
            ->filter(fn (array $item): bool => ($item['status'] ?? null) !== 'CANCELLED')
            ->sortByDesc(fn (array $item): string => (string) ($item['issuedDate'] ?? ''))
            ->values();
    }

    /**
     * La plateforme émet sur le même contrat l'attestation CIMA (jaune ou verte) et, le cas échéant, la carte
     * brune CEDEAO : celle-ci se reconnaît à son type, sa catégorie ou son libellé.
     *
     * @param  array<string, mixed>  $attestation
     */
    private static function isBrownCard(array $attestation): bool
    {
        $hints = collect(['type', 'attestationType', 'certificateType', 'documentType', 'category', 'kind', 'variant', 'color', 'colour', 'name', 'label'])
            ->map(fn (string $key): mixed => $attestation[$key] ?? null)
            ->flatMap(fn (mixed $value): array => is_array($value) ? array_values($value) : [$value])
            ->filter(fn (mixed $value): bool => is_string($value))
            ->implode(' ');

        return (bool) preg_match('/brun|brown|cedeao|ecowas/i', $hints);
    }

    /**
     * Client au nom du nouvel assuré, retrouvé par son téléphone ou créé chez le même propriétaire.
     */
    private function newInsured(AsaciRequest $request): Client
    {
        $insured = $request->details['insured'];
        $name = trim($insured['last_name'].' '.($insured['first_name'] ?? ''));

        return Client::query()->firstOrCreate(
            ['organization_id' => $request->organization_id, 'owner_id' => $request->client->owner_id, 'full_name' => $name, 'phone' => $insured['phone']],
            ['reference' => Client::generateUniqueReference(), 'email' => $insured['email'] ?? null, 'type_assure' => $insured['type']],
        );
    }

    /**
     * @param  array<string, mixed>  $data  véhicule de la plateforme
     */
    private function saveVehicle(Client $client, array $data, string $type): Vehicle
    {
        $fields = AsaciVehicles::fields($data, AsaciException::UNAVAILABLE);
        $key = AsaciVehicles::registrationKey($fields['registration']);
        $vehicle = $client->vehicles()->get()->first(fn (Vehicle $vehicle): bool => $vehicle->asaci_id === $fields['asaci_id'] || AsaciVehicles::registrationKey($vehicle->registration_number) === $key)
            ?? new Vehicle(['client_id' => $client->id, 'reference' => Vehicle::generateUniqueReference()]);
        $brand = VehicleBrand::query()->firstOrCreate(['name' => $fields['make']], ['slug' => Str::slug($fields['make'])]);
        $model = VehicleModel::query()->firstOrCreate(['vehicle_brand_id' => $brand->id, 'name' => $fields['model']], ['slug' => Str::slug($fields['model'])]);

        $vehicle->forceFill([
            'asaci_id' => $fields['asaci_id'],
            'registration_number' => $vehicle->registration_number ?: $fields['registration'],
            'vehicle_brand_id' => $brand->id,
            'vehicle_model_id' => $model->id,
            'pricing_type' => $type,
            ...array_filter([
                'chassis_number' => $fields['chassis_number'],
                'fiscal_power' => $fields['fiscal_power'],
                'engine_capacity' => $fields['engine_capacity'],
                'seat_count' => $data['numberOfSeats'] ?? null,
                'payload_capacity' => $data['payloadTons'] ?? null,
                'first_registration_date' => $fields['first_registration_date'],
                'year_of_first_registration' => $fields['first_registration_date'] ? (int) substr($fields['first_registration_date'], 0, 4) : null,
                'registration_card_number' => $data['numberOfCard'] ?? null,
                'new_value' => $data['newValue'] ?? null,
                'replacement_value' => $data['marketValue'] ?? null,
                'energy_source_id' => self::reference(EnergySource::class, $data['energy']['energyCode'] ?? null, $fields['energy']),
                'vehicle_usage_id' => self::reference(VehicleUsage::class, $data['usage']['usageCode'] ?? null, $fields['usage']),
                'vehicle_type_id' => self::reference(VehicleType::class, $data['vehicleType']['typeCode'] ?? null, $data['vehicleType']['typeLabel'] ?? null),
                'vehicle_gender_id' => self::reference(VehicleGender::class, $data['vehicleGender']['genderCode'] ?? null, $data['vehicleGender']['genderLabel'] ?? null),
                'vehicle_category_id' => self::reference(VehicleCategory::class, $fields['category_code'], $fields['category_label']),
            ], fn (mixed $value): bool => $value !== null),
        ])->save();

        return $vehicle;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private static function reference(string $model, ?string $code, ?string $name): ?int
    {
        return $code === null && $name === null ? null : $model::query()
            ->when($code, fn ($query) => $query->orWhere('code', $code))
            ->when($name, fn ($query) => $query->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))
            ->value('id');
    }

    /**
     * Montants du contrat, repris tels que la plateforme les a calculés.
     *
     * @param  array<string, mixed>  $quotation
     * @return array<string, int|null>
     */
    private static function amounts(array $quotation): array
    {
        $guarantees = collect($quotation['guarantees'] ?? [])->pluck('amount', 'code');

        return [
            'base_amount' => 0,
            'rc_amount' => (int) ($guarantees['RC'] ?? 0),
            'defence_appeal_amount' => (int) ($guarantees['DR'] ?? 0),
            'person_transport_amount' => (int) ($guarantees['IPT'] ?? 0),
            'optional_guarantees_amount' => (int) $guarantees->except(['RC', 'DR', 'IPT'])->sum(),
            'accessory_amount' => (int) ($quotation['accessory'] ?? 0),
            'agency_accessory' => (int) ($quotation['broker_accessory'] ?? 0),
            'taxes_amount' => (int) ($quotation['taxes'] ?? 0),
            'fga_amount' => (int) ($quotation['fga'] ?? 0),
            'cedeao_amount' => (int) ($quotation['cedeao'] ?? 0),
            'cp_amount' => (int) ($quotation['cima'] ?? 0),
            'reduction_amount' => 0,
            'total_reduction_amount' => 0,
            'prime_ttc' => (int) $quotation['total'],
            'total_amount' => (int) $quotation['total'],
        ];
    }

    /**
     * @param  array<string, mixed>  $quotation
     * @return list<array{code: string, label: string, amount: int}>
     */
    private static function otherGuarantees(array $quotation): array
    {
        return array_values(array_filter($quotation['guarantees'] ?? [], fn (array $line): bool => ! in_array($line['code'], ['RC', 'DR', 'IPT'], true)));
    }
}
