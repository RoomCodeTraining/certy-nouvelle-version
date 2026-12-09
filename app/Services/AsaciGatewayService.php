<?php

namespace App\Services;

use App\Exceptions\AsaciGatewayException;
use App\Models\Contract;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Parcours de souscription via la gateway eAttestation CI v3 (ASACI).
 *
 *  1. POST /souscriptions                     → demande créée, lien magique envoyé à l'assuré (pièces : carte grise, identité…)
 *  2. (assuré) dépôt des pièces via le lien    → lecture eLink → statut VALID
 *  3. POST /souscriptions/{id}/prime           → contrôle de la prime RC déclarée + devis marché
 *  4. POST /souscriptions/{id}/paiement        → lien de paiement ASAPay
 *  5. GET  /souscriptions/{id}/reglement       → paiement et attestations émises (statut CLOTURE)
 *
 * Les statuts sont aussi poussés par webhook (signé HMAC-SHA256).
 */
class AsaciGatewayService
{
    public const STATUS_LABELS = [
        'EN_ATTENTE_DOCUMENTS' => 'En attente des pièces de l\'assuré',
        'DOCUMENTS_RECUS' => 'Pièces reçues',
        'TRANSMIS_ELINK' => 'Vérification des pièces en cours',
        'A_CORRIGER' => 'Pièces à corriger',
        'VALID' => 'Dossier validé — contrôle prime / paiement',
        'VALIDE' => 'Dossier validé — contrôle prime / paiement',
        'CLOTURE' => 'Payé — attestation émise',
        'EXPIRE' => 'Lien expiré',
        'ERREUR_TRANSMISSION' => 'Erreur de transmission eLink',
    ];

    /** Statuts finaux : une nouvelle demande peut être créée après EXPIRE / ERREUR_TRANSMISSION. */
    public const RESTARTABLE_STATUSES = ['EXPIRE', 'ERREUR_TRANSMISSION'];

    /** Catégories pour lesquelles la doc gateway indique que le devis marché échoue ou est refusé. */
    public const UNSUPPORTED_CATEGORIES = ['06', '07', '08', '09', '10', '11'];

    public function __construct(
        protected ContractPremiumGuard $premiumGuard,
        protected PolicyNumberService $policyNumberService
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('services.asaci_gateway.enabled')
            && $this->baseUrl() !== ''
            && (string) config('services.asaci_gateway.token') !== '';
    }

    public static function statusLabel(?string $status): ?string
    {
        return $status === null ? null : (self::STATUS_LABELS[$status] ?? $status);
    }

    /** Statuts où plus rien ne bouge côté gateway (le polling s'arrête). */
    public const FINAL_STATUSES = ['CLOTURE', 'EXPIRE', 'ERREUR_TRANSMISSION'];

    /**
     * État du parcours pour la fiche contrat (props Inertia et réponse du polling).
     */
    public function present(Contract $contract, ?User $user = null): array
    {
        if (! $this->isEnabled() || $contract->isEndorsementContract()
            || ! Schema::hasColumn('contracts', 'gateway_request_id')) {
            return ['enabled' => false];
        }

        $hasAttestation = $contract->attestation_number !== null || $contract->attestation_link !== null;
        $isValidated = in_array($contract->status, [Contract::STATUS_VALIDATED, Contract::STATUS_ACTIVE], true);
        $canStart = $isValidated && ! $hasAttestation
            && (! $contract->gateway_request_id || in_array($contract->gateway_status, self::RESTARTABLE_STATUSES, true));

        $contract->loadMissing(['vehicle.vehicleCategory', 'secondVehicle.vehicleCategory']);
        $needsPtac = fn ($vehicle) => $vehicle && in_array($vehicle->vehicleCategory?->code, ['02', '03'], true);
        $data = $contract->gateway_data ?? [];
        $meta = is_array($contract->metadata) ? $contract->metadata : [];

        $lastCancelled = collect($meta['gateway_cancelled_requests'] ?? [])->last();

        return [
            'enabled' => true,
            'can_start' => $canStart,
            'can_cancel' => ! $canStart && $this->cancelBlockReason($contract) === null,
            'last_cancelled' => is_array($lastCancelled) && ! $contract->gateway_request_id ? [
                'request_id' => $lastCancelled['request_id'] ?? null,
                'cancelled_at' => $lastCancelled['cancelled_at'] ?? null,
                'cancelled_by_name' => $lastCancelled['cancelled_by_name'] ?? null,
                'reason' => $lastCancelled['reason'] ?? null,
            ] : null,
            'request_id' => $contract->gateway_request_id,
            'status' => $contract->gateway_status,
            'status_label' => self::statusLabel($contract->gateway_status),
            'magic_link' => $contract->gateway_magic_link,
            'magic_link_expires_at' => $contract->gateway_magic_link_expires_at?->toIso8601String(),
            'payment_link' => $contract->gateway_payment_link,
            'payment' => $data['settlement']['payment'] ?? null,
            'amount_due' => $contract->gateway_amount_due,
            'declared_rc' => $contract->gateway_declared_rc,
            'declared_ttc' => $contract->gateway_declared_ttc,
            'progress' => $data['progress'] ?? null,
            'premium_check' => $data['premium_check'] ?? null,
            'rejected_documents' => $data['rejected_documents'] ?? [],
            'required_documents' => $data['required_documents'] ?? [],
            'synced_at' => $contract->gateway_synced_at?->toIso8601String(),
            'requirements' => $canStart ? $this->missingRequirements($contract, $user) : [],
            'contract_status' => $contract->status,
            'attestations' => array_values(array_filter([
                $hasAttestation ? ['number' => $contract->attestation_number, 'link' => $contract->attestation_link] : null,
                ! empty($meta['second_attestation_number']) || ! empty($meta['second_attestation_link'])
                    ? ['number' => $meta['second_attestation_number'] ?? null, 'link' => $meta['second_attestation_link'] ?? null]
                    : null,
            ])),
            'is_final' => $contract->gateway_request_id !== null
                && in_array($contract->gateway_status, self::FINAL_STATUSES, true)
                && ($contract->gateway_status !== 'CLOTURE' || $hasAttestation),
            'socio_professional_category' => $contract->socio_professional_category,
            'claim_free_years' => $contract->claim_free_years,
            'needs_ptac' => $needsPtac($contract->vehicle),
            'vehicle_ptac' => $contract->vehicle?->gross_vehicle_weight,
            'needs_second_ptac' => $contract->is_double_cabine && $needsPtac($contract->secondVehicle),
            'second_vehicle_ptac' => $contract->secondVehicle?->gross_vehicle_weight,
            'socio_categories' => collect(Contract::SOCIO_PROFESSIONAL_CATEGORIES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $value.' — '.$label])
                ->values(),
        ];
    }

    /**
     * Polling : resynchronise auprès de la gateway (au plus une fois toutes les $minInterval secondes par contrat,
     * un seul appel à la fois même si plusieurs onglets interrogent).
     *
     * @return string|null message d'erreur de synchronisation (l'état local reste renvoyé)
     */
    public function pollRefresh(Contract $contract, int $minInterval = 4): ?string
    {
        if (! $this->isEnabled() || ! $contract->gateway_request_id) {
            return null;
        }
        $hasAttestation = $contract->attestation_number !== null || $contract->attestation_link !== null;
        if (in_array($contract->gateway_status, self::FINAL_STATUSES, true)
            && ($contract->gateway_status !== 'CLOTURE' || $hasAttestation)) {
            return null;
        }
        if ($contract->gateway_synced_at && $contract->gateway_synced_at->gt(now()->subSeconds($minInterval))) {
            return null;
        }

        $lock = Cache::lock('asaci-gateway-poll-'.$contract->id, 15);
        if (! $lock->get()) {
            return null;
        }
        try {
            $this->refresh($contract);
        } catch (AsaciGatewayException $e) {
            return $e->getMessage();
        } catch (ConnectionException $e) {
            return 'Plateforme ASACI injoignable, nouvelle tentative automatique.';
        } finally {
            $lock->release();
        }

        return null;
    }

    /**
     * Données manquantes / incohérentes qui feraient rejeter la demande (422 gateway ou devis refusé).
     *
     * @return list<string>
     */
    public function missingRequirements(Contract $contract, ?User $user = null): array
    {
        $contract->loadMissing($this->relations($contract));
        $errors = [];

        if ($contract->isEndorsementContract()) {
            return ['Un avenant ne passe pas par le parcours de souscription gateway.'];
        }

        if ($violation = $this->premiumGuard->violation($contract)) {
            $errors[] = $violation;
        }

        $client = $contract->client;
        if (! $client) {
            $errors[] = 'Client introuvable.';
        } else {
            if (! filter_var((string) $client->email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'E-mail du client manquant ou invalide (il reçoit le lien de dépôt des pièces).';
            }
            if (self::normalizePhone($client->phone) === null) {
                $errors[] = 'Téléphone du client invalide : 10 chiffres attendus, sans indicatif (ex. 0701020304).';
            }
            if (self::postalBox($client) === '') {
                $errors[] = 'Boîte postale ou adresse du client manquante.';
            }
        }

        $start = $contract->start_date ? Carbon::parse($contract->start_date)->startOfDay() : null;
        if (! $start) {
            $errors[] = 'Date d\'effet manquante.';
        } elseif ($start->lt(now()->startOfDay())) {
            $errors[] = 'La date d\'effet doit être aujourd\'hui ou dans le futur.';
        }

        $vehicles = array_filter([$contract->vehicle, $contract->is_double_cabine ? $contract->secondVehicle : null]);
        if ($vehicles === []) {
            $errors[] = 'Véhicule introuvable.';
        }
        foreach (array_values($vehicles) as $i => $vehicle) {
            $label = count($vehicles) > 1 ? 'Véhicule '.($i + 1).' : ' : 'Véhicule : ';
            foreach ($this->vehicleRequirements($vehicle) as $message) {
                $errors[] = $label.$message;
            }
        }

        if ($this->organizationCode($contract) === '') {
            $errors[] = 'Code ASACI de la compagnie manquant : renseignez le code de la compagnie du contrat.';
        }
        if ($this->officeCode($user) === '') {
            $errors[] = 'Code de l\'entité de courtage introuvable : reconnectez-vous à ASACI ou renseignez ASACI_GATEWAY_OFFICE_CODE.';
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function vehicleRequirements(Vehicle $vehicle): array
    {
        $errors = [];
        $category = $vehicle->vehicleCategory?->code;

        if (strlen(self::normalizePlate($vehicle->registration_number)) < 5) {
            $errors[] = 'immatriculation manquante ou trop courte.';
        }
        if (strlen(trim((string) $vehicle->chassis_number)) < 3) {
            $errors[] = 'numéro de châssis manquant.';
        }
        foreach ([
            'catégorie' => $category,
            'genre' => $vehicle->vehicleGender?->code,
            'type' => $vehicle->vehicleType?->code,
            'usage' => $vehicle->vehicleUsage?->code,
            'énergie' => $vehicle->energySource?->code,
            'marque' => $vehicle->brand?->name,
            'modèle' => $vehicle->model?->name,
        ] as $label => $value) {
            if ($value === null || trim((string) $value) === '') {
                $errors[] = $label.' manquant(e).';
            }
        }
        if ((int) ($vehicle->seat_count ?? 0) < 1) {
            $errors[] = 'nombre de places manquant.';
        }
        if (in_array($category, self::UNSUPPORTED_CATEGORIES, true)) {
            $errors[] = "catégorie {$category} non tarifable via la gateway ASACI pour le moment.";
        }
        if (in_array($category, ['02', '03'], true) && (int) ($vehicle->gross_vehicle_weight ?? 0) < 1) {
            $errors[] = 'PTAC (poids total autorisé en charge, kg) obligatoire pour la catégorie '.$category.'.';
        }
        if ((int) ($vehicle->gross_vehicle_weight ?? 0) > 3500 && self::payloadKg($vehicle) === null) {
            $errors[] = 'charge utile obligatoire lorsque le PTAC dépasse 3 500 kg.';
        }
        if ($category === '05' && (int) ($vehicle->engine_capacity ?? 0) < 1) {
            $errors[] = 'cylindrée obligatoire pour un 2/3 roues.';
        }

        return $errors;
    }

    /**
     * Corps de POST /souscriptions.
     */
    public function buildPayload(Contract $contract, ?User $user = null): array
    {
        $contract->loadMissing($this->relations($contract));
        $client = $contract->client;

        if (! $contract->policy_number) {
            $contract->update(['policy_number' => $this->policyNumberService->generate($contract->company?->code)]);
        }

        $start = Carbon::parse($contract->start_date)->startOfDay();

        $common = [
            'TYPE_DE_SOUSCRIPTEUR' => ($client->type_assure ?? null) === 'TAPM' ? 'TSPM' : 'TSPP',
            'NOM_DU_SOUSCRIPTEUR' => Str::limit((string) $client->full_name, 150, ''),
            'ADRESSE_EMAIL_DU_SOUSCRIPTEUR' => (string) $client->email,
            'NUMERO_DE_TELEPHONE_DU_SOUSCRIPTEUR' => self::normalizePhone($client->phone),
            'BOITE_POSTALE_DU_SOUSCRIPTEUR' => self::postalBox($client),
            'NOM_DE_L_ASSURE' => Str::limit((string) $client->full_name, 150, ''),
            'ADRESSE_EMAIL_DE_L_ASSURE' => (string) $client->email,
            'TELEPHONE_MOBILE_DE_L_ASSURE' => self::normalizePhone($client->phone),
            'BOITE_POSTALE_DE_L_ASSURE' => self::postalBox($client),
            'COULEUR_D_ATTESTATION_A_EDITER' => $contract->contract_type === Contract::TYPE_TWO_WHEELER ? 'cima-verte' : 'cima-jaune',
            // RC = grille tarifaire ; TTC strictement supérieure (vérifié par ContractPremiumGuard avant l'envoi)
            'PRIME_RC' => $this->premiumGuard->declaredRcAmount($contract),
            'PRIME_TTC' => $this->premiumGuard->declaredTtcAmount($contract),
            'NUMERO_DE_POLICE' => (string) $contract->policy_number,
            'DATE_D_EFFET_DU_CONTRAT' => $start->format('Y-m-d'),
            'DATE_D_ECHEANCE_DU_CONTRAT' => self::expiryDateForGateway($start, $contract->end_date)->format('Y-m-d'),
        ];

        if ($contract->socio_professional_category) {
            $common['CATEGORIE_SOCIO_PROFESSIONNELLE'] = $contract->socio_professional_category;
        }
        if ($contract->claim_free_years !== null) {
            $common['NOMBRE_D_ANNEES_SANS_SINISTRE'] = (int) $contract->claim_free_years;
        }

        $productions = [array_merge($common, $this->vehicleFields($contract->vehicle))];
        if ($contract->is_double_cabine && $contract->secondVehicle) {
            $productions[] = array_merge($common, $this->vehicleFields($contract->secondVehicle));
        }

        return [
            'organization_code' => $this->organizationCode($contract),
            'office_code' => $this->officeCode($user),
            'certificate_type' => 'cima',
            'productions' => $productions,
        ];
    }

    private function vehicleFields(Vehicle $vehicle): array
    {
        $category = (string) $vehicle->vehicleCategory?->code;
        $fields = [
            'IMMATRICULATION_DU_VEHICULE' => self::normalizePlate($vehicle->registration_number),
            'NUMERO_DE_CHASSIS_DU_VEHICULE' => strtoupper(trim((string) $vehicle->chassis_number)),
            'GENRE_DU_VEHICULE' => $vehicle->vehicleGender?->code,
            'CATEGORIE_DU_VEHICULE' => $category,
            'TYPE_DU_VEHICULE' => $vehicle->vehicleType?->code,
            'ENERGIE_DU_VEHICULE' => $vehicle->energySource?->code,
            'USAGE_DU_VEHICULE' => $vehicle->vehicleUsage?->code,
            'MARQUE_DU_VEHICULE' => Str::limit((string) $vehicle->brand?->name, 100, ''),
            'MODELE_DU_VEHICULE' => Str::limit((string) $vehicle->model?->name, 100, ''),
            'NOMBRE_DE_PLACE_DU_VEHICULE' => (int) $vehicle->seat_count,
        ];

        if ($vehicle->first_registration_date && ! $vehicle->first_registration_date->isFuture()) {
            $fields['DATE_DE_PREMIERE_MISE_EN_CIRCULATION'] = $vehicle->first_registration_date->format('Y-m-d');
        }
        if ($category === '05') {
            $fields['PUISSANCE_FISCALE_DU_VEHICULE'] = 0;
        } elseif ($vehicle->fiscal_power !== null && (int) $vehicle->fiscal_power > 0) {
            $fields['PUISSANCE_FISCALE_DU_VEHICULE'] = min(100, (int) $vehicle->fiscal_power);
        }
        if ((int) ($vehicle->engine_capacity ?? 0) > 0) {
            $fields['CYLINDREE_DU_VEHICULE'] = (int) $vehicle->engine_capacity;
        }
        if (($payloadKg = self::payloadKg($vehicle)) !== null) {
            $fields['CHARGE_UTILE_DU_VEHICULE'] = $payloadKg;
        }
        if ((int) ($vehicle->gross_vehicle_weight ?? 0) > 0) {
            $fields['POIDS_TOTAL_AUTORISE_EN_CHARGE'] = (int) $vehicle->gross_vehicle_weight;
        }
        if ((int) ($vehicle->new_value ?? 0) > 0) {
            $fields['VALEUR_A_NEUF_DU_VEHICULE'] = (int) $vehicle->new_value;
        }
        if ((int) ($vehicle->replacement_value ?? 0) > 0) {
            $fields['VALEUR_VENALE_DU_VEHICULE'] = (int) $vehicle->replacement_value;
        }

        return $fields;
    }

    /**
     * Étape 1 : crée la demande de souscription et récupère le lien magique.
     *
     * @throws AsaciGatewayException
     */
    public function createSubscription(Contract $contract, ?User $user = null): Contract
    {
        $this->ensureEnabled();

        if ($contract->gateway_request_id && ! in_array($contract->gateway_status, self::RESTARTABLE_STATUSES, true)) {
            throw new AsaciGatewayException('Une demande de souscription ASACI est déjà en cours pour ce contrat.');
        }

        $missing = $this->missingRequirements($contract, $user);
        if ($missing !== []) {
            throw new AsaciGatewayException(implode(' ', $missing));
        }

        $payload = $this->buildPayload($contract, $user);

        // Clé d'idempotence persistée avant l'appel : un rejeu (timeout réseau) ne crée pas de doublon.
        if (! $contract->gateway_idempotency_key || $contract->gateway_request_id) {
            $contract->forceFill(['gateway_idempotency_key' => (string) Str::uuid()])->saveQuietly();
        }

        $response = $this->http()
            ->withHeaders(['Idempotency-Key' => $contract->gateway_idempotency_key])
            ->post('/souscriptions', $payload);

        $data = $this->json($response);
        if ($response->status() !== 201) {
            $this->logFailure('createSubscription', $contract, $response, $payload);
            throw new AsaciGatewayException($this->errorMessage($data, 'La gateway ASACI a refusé la demande de souscription.'));
        }

        $info = $data['additional_information'] ?? [];
        $firstInfo = $data['infos'][0] ?? [];

        $contract->forceFill([
            'gateway_request_id' => $data['numero_demande'] ?? ($info['request_id'] ?? null),
            'gateway_status' => $info['status'] ?? 'EN_ATTENTE_DOCUMENTS',
            'gateway_magic_link' => $firstInfo['lien_pdf'] ?? null,
            'gateway_magic_link_expires_at' => self::parseDate($info['magic_link_expires_at'] ?? null),
            'gateway_payment_link' => null,
            'gateway_amount_due' => null,
            'gateway_declared_rc' => $payload['productions'][0]['PRIME_RC'],
            'gateway_declared_ttc' => $payload['productions'][0]['PRIME_TTC'],
            'gateway_data' => [
                'required_documents' => $info['required_documents'] ?? [],
                'document_limits' => $info['document_limits'] ?? null,
            ],
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        return $contract;
    }

    /**
     * Synchronise le statut, l'avancement et (si payé) les attestations.
     *
     * @throws AsaciGatewayException
     */
    public function refresh(Contract $contract): Contract
    {
        $requestId = $this->requireRequestId($contract);

        $response = $this->http()->get("/souscriptions/{$requestId}/statut");
        $data = $this->json($response);
        if (! $response->successful()) {
            $this->logFailure('statut', $contract, $response);
            throw new AsaciGatewayException($this->errorMessage($data, 'Impossible de récupérer le statut de la souscription.'));
        }

        $gatewayData = $contract->gateway_data ?? [];
        $gatewayData['progress'] = [
            'current_step' => $data['current_step'] ?? null,
            'progress' => $data['progress'] ?? null,
            'completed' => $data['completed'] ?? false,
            'next_action' => $data['next_action'] ?? null,
            'steps' => $data['steps'] ?? [],
        ];
        if (isset($data['quote'])) {
            $gatewayData['quote'] = $data['quote'];
        }

        $contract->forceFill([
            'gateway_status' => $data['status'] ?? $contract->gateway_status,
            'gateway_data' => $gatewayData,
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        if (in_array($contract->gateway_status, ['VALID', 'VALIDE', 'CLOTURE'], true)) {
            $this->syncSettlement($contract);
        }

        return $contract;
    }

    /**
     * @throws AsaciGatewayException
     */
    public function regenerateLink(Contract $contract): Contract
    {
        $requestId = $this->requireRequestId($contract);

        $response = $this->http()->post("/souscriptions/{$requestId}/lien");
        $data = $this->json($response);
        if (! $response->successful()) {
            $this->logFailure('lien', $contract, $response);
            throw new AsaciGatewayException($this->errorMessage($data, 'Le lien ne peut être régénéré qu\'en attente de pièces ou de correction.'));
        }

        $contract->forceFill([
            'gateway_status' => $data['additional_information']['status'] ?? $contract->gateway_status,
            'gateway_magic_link' => $data['infos'][0]['lien_pdf'] ?? $contract->gateway_magic_link,
            'gateway_magic_link_expires_at' => self::parseDate($data['additional_information']['magic_link_expires_at'] ?? null)
                ?? $contract->gateway_magic_link_expires_at,
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        return $contract;
    }

    /**
     * Raison pour laquelle la demande en cours ne peut pas être annulée (null = annulation possible).
     * Une fois le paiement ASAPay ouvert ou l'attestation émise, la demande doit aller à son terme.
     */
    public function cancelBlockReason(Contract $contract): ?string
    {
        if (! $contract->gateway_request_id) {
            return 'Aucune demande de souscription ASACI en cours pour ce contrat.';
        }
        if ($contract->attestation_number !== null || $contract->attestation_link !== null
            || $contract->gateway_status === 'CLOTURE') {
            return 'L\'attestation est déjà émise : la demande ASACI ne peut plus être annulée.';
        }
        $payment = ($contract->gateway_data ?? [])['settlement']['payment'] ?? null;
        $paid = is_array($payment) && (($payment['paid'] ?? false) === true || ($payment['status'] ?? null) === 'PAID');
        if ($paid || $contract->gateway_payment_link) {
            return 'Le paiement ASAPay est déjà ouvert : la demande ASACI ne peut plus être annulée.';
        }

        return null;
    }

    /**
     * Annule la demande en cours côté application pour pouvoir en générer une nouvelle (lien neuf, données à jour).
     *
     * La gateway n'expose pas d'annulation : la demande est détachée du contrat et archivée dans
     * metadata.gateway_cancelled_requests. L'ancien lien n'est plus suivi (ni polling ni webhook) et
     * expire de lui-même côté ASACI.
     *
     * @throws AsaciGatewayException
     */
    public function cancelSubscription(Contract $contract, ?User $user = null, ?string $reason = null): Contract
    {
        $this->ensureEnabled();

        // Même verrou que le polling : pas de resynchronisation concurrente qui réécrirait l'ancien statut.
        $lock = Cache::lock('asaci-gateway-poll-'.$contract->id, 15);
        if (! $lock->block(5)) {
            throw new AsaciGatewayException('Synchronisation ASACI en cours, réessayez dans quelques secondes.');
        }

        try {
            $contract->refresh();
            if ($blocked = $this->cancelBlockReason($contract)) {
                throw new AsaciGatewayException($blocked);
            }

            $meta = is_array($contract->metadata) ? $contract->metadata : [];
            $meta['gateway_cancelled_requests'] = array_values(array_merge($meta['gateway_cancelled_requests'] ?? [], [[
                'request_id' => $contract->gateway_request_id,
                'status' => $contract->gateway_status,
                'created_magic_link_expires_at' => $contract->gateway_magic_link_expires_at?->toIso8601String(),
                'cancelled_at' => now()->toIso8601String(),
                'cancelled_by' => $user?->id,
                'cancelled_by_name' => $user?->name,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ]]));

            $contract->forceFill([
                'metadata' => $meta,
                'gateway_request_id' => null,
                // Nouvelle clé à la prochaine demande : sinon la gateway renverrait l'ancienne (idempotence).
                'gateway_idempotency_key' => null,
                'gateway_status' => null,
                'gateway_magic_link' => null,
                'gateway_magic_link_expires_at' => null,
                'gateway_payment_link' => null,
                'gateway_amount_due' => null,
                'gateway_declared_rc' => null,
                'gateway_declared_ttc' => null,
                'gateway_data' => null,
                'gateway_synced_at' => null,
            ])->saveQuietly();
        } finally {
            $lock->release();
        }

        return $contract;
    }

    /**
     * Étape 3 : contrôle de la prime RC déclarée et devis marché.
     *
     * @throws AsaciGatewayException
     */
    public function requestPremium(Contract $contract): Contract
    {
        $requestId = $this->requireRequestId($contract);

        $response = $this->http()->post("/souscriptions/{$requestId}/prime");
        $data = $this->json($response);

        if ($response->status() === 409) {
            throw new AsaciGatewayException('Pièces non encore validées par eLink : réessayez dans quelques instants.');
        }
        if (! $response->successful()) {
            $this->logFailure('prime', $contract, $response);
            throw new AsaciGatewayException($this->errorMessage($data, 'Le contrôle de prime a échoué.'));
        }

        $gatewayData = $contract->gateway_data ?? [];
        $gatewayData['premium_check'] = [
            'status' => $data['status'] ?? null,
            'checks' => $data['checks'] ?? [],
            'errors' => $data['errors'] ?? [],
            'premium_recap' => $data['premium_recap'] ?? null,
            'vehicles' => $data['vehicles'] ?? [],
            'contract_id' => $data['contract_id'] ?? null,
            'checked_at' => now()->toIso8601String(),
        ];

        $contract->forceFill([
            'gateway_amount_due' => $data['amount_due'] ?? null,
            'gateway_payment_link' => $data['payment_link'] ?? $contract->gateway_payment_link,
            'gateway_data' => $gatewayData,
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        if (($data['status'] ?? null) !== 'OK') {
            throw new AsaciGatewayException($this->premiumRefusalMessage($data));
        }

        return $contract;
    }

    /**
     * Étape 4 : ouvre (ou récupère) le paiement ASAPay.
     *
     * @throws AsaciGatewayException
     */
    public function openPayment(Contract $contract): Contract
    {
        $requestId = $this->requireRequestId($contract);

        $response = $this->http()->post("/souscriptions/{$requestId}/paiement");
        $data = $this->json($response);
        if (! $response->successful()) {
            $this->logFailure('paiement', $contract, $response);
            $fallback = $response->status() === 409
                ? 'Le devis n\'est pas encore émis : lancez d\'abord le contrôle de prime.'
                : 'Lien de paiement indisponible pour le moment.';
            throw new AsaciGatewayException($this->errorMessage($data, $fallback));
        }

        $gatewayData = $contract->gateway_data ?? [];
        $gatewayData['payment'] = [
            'reference' => $data['payment_reference'] ?? null,
            'amount' => $data['amount'] ?? null,
            'next_step' => $data['next_step'] ?? null,
        ];

        $contract->forceFill([
            'gateway_payment_link' => $data['payment_link'] ?? $contract->gateway_payment_link,
            'gateway_amount_due' => $data['amount'] ?? $contract->gateway_amount_due,
            'gateway_data' => $gatewayData,
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        return $contract;
    }

    /**
     * Étape 5 : état du paiement et attestations émises ; reporte les attestations sur le contrat.
     */
    public function syncSettlement(Contract $contract): Contract
    {
        $requestId = $this->requireRequestId($contract);

        $response = $this->http()->get("/souscriptions/{$requestId}/reglement");
        if (! $response->successful()) {
            $this->logFailure('reglement', $contract, $response);

            return $contract;
        }
        $data = $this->json($response);

        $gatewayData = $contract->gateway_data ?? [];
        $gatewayData['settlement'] = [
            'payment' => $data['payment'] ?? null,
            'quote' => $data['quote'] ?? null,
            'certificates_issued' => (bool) ($data['certificates']['issued'] ?? false),
        ];
        $contract->forceFill([
            'gateway_payment_link' => $data['payment']['link'] ?? $contract->gateway_payment_link,
            'gateway_amount_due' => $data['quote']['amount_due'] ?? $contract->gateway_amount_due,
            'gateway_data' => $gatewayData,
            'gateway_synced_at' => now(),
        ])->saveQuietly();

        if (! empty($data['certificates']['issued'])) {
            $this->applyCertificates($contract, $data['certificates']['items'] ?? []);
        }

        return $contract;
    }

    /**
     * Applique un webhook gateway (déjà authentifié par signature).
     */
    public function applyWebhook(array $payload): ?Contract
    {
        $requestId = $payload['request_id'] ?? null;
        if (! is_string($requestId) || $requestId === '') {
            return null;
        }

        $contract = Contract::where('gateway_request_id', $requestId)->first();
        if (! $contract) {
            return null;
        }

        $update = [
            'gateway_status' => $payload['to_status'] ?? $contract->gateway_status,
            'gateway_synced_at' => now(),
        ];
        if (! empty($payload['magic_link']['url'])) {
            $update['gateway_magic_link'] = $payload['magic_link']['url'];
            $update['gateway_magic_link_expires_at'] = self::parseDate($payload['magic_link']['expires_at'] ?? null);
        }
        $gatewayData = $contract->gateway_data ?? [];
        if (array_key_exists('rejected_documents', $payload)) {
            $gatewayData['rejected_documents'] = $payload['rejected_documents'] ?? [];
        }
        if (! empty($payload['payment'])) {
            $gatewayData['settlement']['payment'] = $payload['payment'];
        }
        $update['gateway_data'] = $gatewayData;

        $contract->forceFill($update)->saveQuietly();

        if (! empty($payload['certificates']['items'])) {
            $this->applyCertificates($contract, $payload['certificates']['items']);
        }

        return $contract;
    }

    /**
     * Vérifie X-Gateway-Signature = hex(HMAC-SHA256("{timestamp}.{corps brut}", secret)), horodatage < 5 min.
     */
    public static function verifySignature(string $rawBody, ?string $timestamp, ?string $signature, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || ! $timestamp || ! $signature || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > 300) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret), strtolower($signature));
    }

    private function applyCertificates(Contract $contract, array $items): void
    {
        $items = array_values(array_filter($items, 'is_array'));
        if ($items === []) {
            return;
        }

        $update = [
            'attestation_issued_at' => $contract->attestation_issued_at ?? now(),
            'attestation_number' => $items[0]['reference'] ?? $contract->attestation_number,
            'attestation_link' => $items[0]['download_link'] ?? $contract->attestation_link,
        ];
        if (isset($items[1])) {
            $update['metadata'] = array_merge(is_array($contract->metadata) ? $contract->metadata : [], [
                'second_attestation_number' => $items[1]['reference'] ?? null,
                'second_attestation_link' => $items[1]['download_link'] ?? null,
            ]);
        }
        if ($contract->status === Contract::STATUS_VALIDATED) {
            $update['status'] = Contract::STATUS_ACTIVE;
        }

        $contract->forceFill($update)->saveQuietly();
    }

    private function premiumRefusalMessage(array $data): string
    {
        $codes = array_filter(array_map(fn ($e) => is_array($e) ? ($e['code'] ?? null) : null, $data['errors'] ?? []));
        if (in_array('RC_BELOW_MARKET', $codes, true)) {
            return 'Devis refusé par ASACI : la prime RC déclarée est inférieure à la RC calculée par le marché. '
                .'Vérifiez la grille tarifaire (durée, puissance, charge utile) du contrat.';
        }

        return $this->errorMessage($data, 'Devis refusé par la plateforme ASACI.');
    }

    private function errorMessage(array $data, string $fallback): string
    {
        $messages = [];
        foreach ($data['errors'] ?? [] as $error) {
            if (is_array($error)) {
                $msg = $error['detail'] ?? $error['title'] ?? $error['message'] ?? null;
                if (is_string($msg) && trim($msg) !== '') {
                    $messages[] = trim($msg);
                }
            }
        }
        if ($messages !== []) {
            return implode(' ', array_unique($messages));
        }

        return is_string($data['message'] ?? null) && $data['message'] !== '' ? $data['message'] : $fallback;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout((int) config('services.asaci_gateway.timeout', 20))
            ->withToken((string) config('services.asaci_gateway.token'))
            ->acceptJson()
            ->asJson();
    }

    private function json(Response $response): array
    {
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.asaci_gateway.base_url', ''), '/');
    }

    /**
     * @throws AsaciGatewayException
     */
    private function ensureEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw new AsaciGatewayException('Gateway ASACI non configurée (ASACI_GATEWAY_ENABLED / ASACI_GATEWAY_TOKEN).');
        }
    }

    /**
     * @throws AsaciGatewayException
     */
    private function requireRequestId(Contract $contract): string
    {
        $this->ensureEnabled();
        if (! $contract->gateway_request_id) {
            throw new AsaciGatewayException('Aucune demande de souscription ASACI pour ce contrat.');
        }

        return $contract->gateway_request_id;
    }

    /** organization_code = code de la compagnie d'assurance du contrat. */
    private function organizationCode(Contract $contract): string
    {
        return trim((string) ($contract->company?->code ?? ''));
    }

    /**
     * office_code = code de l'entité de courtage : celui synchronisé depuis ASACI à la connexion de l'utilisateur
     * (users.external_entity_code), à défaut ASACI_GATEWAY_OFFICE_CODE.
     */
    private function officeCode(?User $user): string
    {
        return trim((string) ($user?->external_entity_code ?: config('services.asaci_gateway.office_code', '')));
    }

    private function relations(Contract $contract): array
    {
        $vehicleRelations = ['brand', 'model', 'energySource', 'vehicleUsage', 'vehicleType', 'vehicleGender', 'vehicleCategory'];
        $relations = ['client', 'company', 'vehicle.energySource'];
        foreach ($vehicleRelations as $r) {
            $relations[] = 'vehicle.'.$r;
            if ($contract->is_double_cabine) {
                $relations[] = 'secondVehicle.'.$r;
            }
        }

        return array_values(array_unique($relations));
    }

    private function logFailure(string $step, Contract $contract, Response $response, ?array $payload = null): void
    {
        Log::warning("AsaciGateway {$step} failed", [
            'contract_id' => $contract->id,
            'request_id' => $contract->gateway_request_id,
            'status' => $response->status(),
            'body' => $response->body(),
            'payload_productions' => $payload ? count($payload['productions'] ?? []) : null,
        ]);
    }

    /** 10 chiffres sans indicatif (+225 / 00225 retirés), sinon null. */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($digits) === 15 && str_starts_with($digits, '00225')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) === 13 && str_starts_with($digits, '225')) {
            $digits = substr($digits, 3);
        }

        return strlen($digits) === 10 ? $digits : null;
    }

    public static function normalizePlate(?string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $plate));
    }

    /**
     * La gateway exige une échéance ≥ effet + 1 mois calendaire et ≤ 365 jours.
     * Nos contrats finissent à effet + N mois − 1 jour : pour 1 mois on remonte donc au minimum accepté.
     */
    public static function expiryDateForGateway(Carbon $start, $endDate): Carbon
    {
        $min = $start->copy()->addMonthNoOverflow();
        $max = $start->copy()->addDays(365);
        $end = $endDate ? Carbon::parse($endDate)->startOfDay() : $start->copy()->addMonthsNoOverflow(12)->subDay();

        if ($end->lt($min)) {
            return $min;
        }

        return $end->gt($max) ? $max : $end;
    }

    private static function payloadKg(Vehicle $vehicle): ?int
    {
        $tonnes = (float) ($vehicle->payload_capacity ?? 0);

        return $tonnes > 0 ? (int) round($tonnes * 1000) : null;
    }

    private static function postalBox($client): string
    {
        return Str::limit(trim((string) ($client->postal_address ?: $client->address)), 50, '');
    }

    private static function parseDate($value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
