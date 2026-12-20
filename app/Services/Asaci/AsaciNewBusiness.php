<?php

namespace App\Services\Asaci;

use App\Models\AsaciRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Affaire nouvelle sur la plateforme ASACI : souscripteur et proposition tarifée, garanties et ajustements
 * recalculés par la plateforme, lien de paiement ASAPay réglé par le client.
 */
class AsaciNewBusiness
{
    /** Lignes de la décomposition de prime qui ne sont pas des garanties. */
    private const FEE_KEYS = ['ACCESSOIRE', 'FGA', 'CEDEAO', 'CIMA_CERTIFICATE'];

    private const NOT_PRICED = 'Plateforme ASACI indisponible : la prime n’a pas pu être calculée. Réessayez dans quelques instants.';

    public function __construct(private AsaciClient $client, private AsaciCatalog $catalog, private AsaciVehicles $vehicles) {}

    /**
     * Crée (ou reprend) la proposition et renvoie sa prime. Les identifiants déjà obtenus sont conservés sur
     * la demande : une nouvelle tentative ne recrée rien en double.
     *
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    public function quote(AsaciRequest $request): array
    {
        $client = $this->client->forCompany($request->company);
        $details = $request->details;
        $ids = (array) $request->asaci;
        $vehicleId = (string) $details['vehicle']['asaci_id'];
        $isBusiness = $details['insured']['type'] === 'TAPM';
        $effectiveDate = max((string) $details['effective_date'], today()->toDateString());

        if (! isset($ids['contract_id'])) {
            try {
                $details['vehicle']['category_code'] = $this->vehicles->alignCategory($request->company, $vehicleId, $isBusiness);
                unset($ids['category_warning']);
            } catch (AsaciException $exception) {
                if (! $exception->isRefusal()) {
                    throw $exception;
                }

                // Véhicule non modifiable (déjà au contrat ailleurs) : la proposition suit, l'écart est signalé.
                $ids['category_warning'] = 'La catégorie du véhicule ne correspond pas au type d’assuré et la plateforme ASACI n’a pas permis de la corriger.';
            }
        }

        $ids['subscriber_id'] ??= self::id($client->createSubscriber(self::person($details['insured'])), 'souscripteur');
        $details['effective_date'] = $effectiveDate;
        $this->keep($request, $ids, $details);

        $ids['contract_id'] ??= $this->reusableProposal($client, $ids['subscriber_id'], $vehicleId, $effectiveDate, (int) $details['duration_months']);

        if (! isset($ids['contract_id'])) {
            try {
                $proposal = $client->createProposal([
                    'companyBrokerId' => (string) $this->catalog->brokerLink($request->company)['id'],
                    'subscriberId' => $ids['subscriber_id'],
                    // L'assuré est le souscripteur : la plateforme refuse une seconde fiche pour la même personne.
                    'insuredId' => $ids['subscriber_id'],
                    'durationCode' => "{$details['duration_months']}_MOIS",
                    'effectiveDate' => "{$effectiveDate} 00:00:00",
                    'vehicleIds' => [$vehicleId],
                ]);
            } catch (AsaciException $exception) {
                throw self::pricingRefusal($exception);
            }

            $ids['contract_id'] = self::id($proposal, 'proposition');
            $ids['proposal_number'] = $proposal['proposalNumber'] ?? $proposal['contract']['proposalNumber'] ?? null;
            $this->keep($request, $ids, $details);
        }

        try {
            $detail = $this->priced($client, $ids['contract_id']) ?? throw new AsaciException(self::NOT_PRICED);
        } catch (AsaciException $exception) {
            // Proposition inutilisable : la prochaine tentative en créera une nouvelle.
            unset($ids['contract_id'], $ids['proposal_number']);
            $this->keep($request, $ids, $details);

            throw $exception;
        }

        $ids['proposal_number'] ??= $detail['contract']['proposalNumber'] ?? null;
        $this->keep($request, $ids, $details);

        return self::quotation((array) $detail['breakdown'], (string) ($ids['proposal_number'] ?? $ids['contract_id']));
    }

    /**
     * Formules, garanties optionnelles et plafonds (en %) proposés pour la demande.
     *
     * @return array{formulas: list<array<string, string>>, groups: list<array<string, mixed>>, max_discount: ?float, max_accessory: ?float, max_bns: ?float}
     *
     * @throws AsaciException
     */
    public function options(AsaciRequest $request): array
    {
        $link = $this->catalog->brokerLink($request->company);
        $rate = fn (string $field): ?float => is_numeric($link[$field] ?? null) ? (float) $link[$field] : null;

        return [
            ...$this->catalog->covers($request->company, $request->details['vehicle']['category_code'] ?? null),
            'max_discount' => $rate('maxReductionRate'),
            'max_accessory' => $rate('maxBrokerAccessoryRate'),
            'max_bns' => $this->bnsMaxRate($request),
        ];
    }

    /**
     * Plafond BNS de la proposition. Tous les engins (deux-roues et engins de chantier compris) ouvrent droit au BNS :
     * un plafond nul, absent ou illisible laisse le champ ouvert, et la plateforme borne elle-même le taux.
     */
    private function bnsMaxRate(AsaciRequest $request): ?float
    {
        try {
            $maxRate = $this->client->forCompany($request->company)->bnsMaxRate(self::contractId($request));
        } catch (AsaciException) {
            return null;
        }

        return $maxRate > 0 ? $maxRate : null;
    }

    /**
     * Enregistre formule, garanties optionnelles, réduction et accessoire ; la plateforme recalcule la prime.
     *
     * @param  array{formula: ?string, damage: list<string>, ipt: ?string, ic: ?string, assistance: ?string, discount_rate: float, accessory_rate: float, bns_rate: float}  $cover
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    public function applyCover(AsaciRequest $request, array $cover): array
    {
        $client = $this->client->forCompany($request->company);
        $contractId = self::contractId($request);
        $vehicle = $this->coveredVehicle($client, $contractId);

        $client->saveCover($contractId, (string) $vehicle['vehicleId'], self::coverPayload($vehicle, $cover));

        $previous = (array) ($request->details['cover'] ?? []);

        if ((float) ($previous['bns_rate'] ?? 0) !== $cover['bns_rate']) {
            $client->setBnsRate($contractId, $cover['bns_rate']);
        }

        if ((float) ($previous['discount_rate'] ?? 0) !== $cover['discount_rate']) {
            $client->setCommercialDiscountRate($contractId, $cover['discount_rate']);
        }

        if ((float) ($previous['accessory_rate'] ?? 0) !== $cover['accessory_rate']) {
            $client->setBrokerAccessoryRate($contractId, $cover['accessory_rate']);
        }

        $client->calculatePremium($contractId);
        $detail = $this->priced($client, $contractId) ?? throw new AsaciException(self::NOT_PRICED);

        return self::quotation((array) $detail['breakdown'], (string) ($request->asaci['proposal_number'] ?? $contractId));
    }

    /**
     * Prime qu'aurait la proposition avec cette formule et ces garanties optionnelles, calculée par la plateforme
     * sans rien enregistrer : la proposition et sa prime restent inchangées.
     *
     * @param  array{formula: ?string, damage: list<string>, ipt: ?string, ic: ?string, assistance: ?string}  $cover
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    public function simulateCover(AsaciRequest $request, array $cover): array
    {
        $client = $this->client->forCompany($request->company);
        $contractId = self::contractId($request);
        $vehicle = $this->coveredVehicle($client, $contractId);

        $simulation = $client->simulateCover($contractId, (string) $vehicle['vehicleId'], self::coverPayload($vehicle, $cover));
        $breakdown = (array) ($simulation['breakdown'] ?? data_get($simulation, 'data.breakdown') ?? []);
        $total = $simulation['total'] ?? data_get($simulation, 'data.total') ?? $breakdown['total'] ?? null;

        return self::quotation([...$breakdown, ...($total === null ? [] : ['total' => $total])], (string) ($request->asaci['proposal_number'] ?? $contractId));
    }

    /**
     * Devis PDF de la plateforme ASACI, établi pour le client avec le véhicule, la période, la réduction commerciale
     * et la couverture enregistrées sur la demande.
     *
     * @throws AsaciException
     */
    public function proposalPdf(AsaciRequest $request): string
    {
        $client = $this->client->forCompany($request->company);
        $details = (array) $request->details;
        $vehicle = $client->vehicle((string) $details['vehicle']['asaci_id']);
        $cover = (array) ($details['cover'] ?? []);
        $damage = array_values((array) ($cover['damage'] ?? []));
        $start = CarbonImmutable::parse((string) $details['effective_date']);
        $insured = (array) ($details['insured'] ?? []);

        return $client->proposalPdf([
            'clientName' => $request->client?->full_name ?? trim(($insured['last_name'] ?? '').' '.($insured['first_name'] ?? '')),
            'simulation' => array_filter([
                'startsAt' => $start->format('Y-m-d').'T00:00:00',
                'endsAt' => self::expiryDate($start, (int) $details['duration_months'])->format('Y-m-d').'T23:59:59',
                'commercialDiscountRate' => (float) ($cover['discount_rate'] ?? 0) ?: null,
                'vehicles' => [array_filter([
                    'reference' => $vehicle['registrationNumber'] ?? $details['vehicle']['registration'] ?? null,
                    'categoryCode' => $vehicle['vehicleCategory']['categoryCode'] ?? $details['vehicle']['category_code'] ?? null,
                    'usageCode' => $vehicle['usage']['usageCode'] ?? null,
                    'brand' => $vehicle['brand']['brandLabel'] ?? $vehicle['brandText'] ?? null,
                    'model' => $vehicle['model']['modelLabel'] ?? $vehicle['modelText'] ?? null,
                    'energy' => $vehicle['energy']['energyCode'] ?? null,
                    'horsepower' => $vehicle['horsepower'] ?? null,
                    'engineDisplacementCc' => $vehicle['engineDisplacementCc'] ?? null,
                    'payloadTons' => $vehicle['payloadTons'] ?? null,
                    'numberOfSeats' => $vehicle['numberOfSeats'] ?? null,
                    'firstRegistrationDate' => isset($vehicle['firstRegistrationDate']) ? substr((string) $vehicle['firstRegistrationDate'], 0, 10) : null,
                    'newValue' => $vehicle['newValue'] ?? null,
                    'marketValue' => $vehicle['marketValue'] ?? null,
                    'formulaCode' => $cover['formula'] ?? null,
                    'withDamageGuarantee' => $damage !== [] ? true : null,
                    'damageGuarantees' => $damage,
                    'iptGuarantees' => array_values(array_filter([$cover['ipt'] ?? null])),
                    'icGuarantees' => array_values(array_filter([$cover['ic'] ?? null])),
                    'assistanceCodes' => array_values(array_filter([$cover['assistance'] ?? null])),
                ], fn (mixed $value): bool => filled($value))],
            ], fn (mixed $value): bool => filled($value)),
        ]);
    }

    /** Veille de la date anniversaire ; dernier jour du mois quand ce jour n'existe pas (31 janvier + 1 mois). */
    public static function expiryDate(CarbonImmutable $start, int $months): CarbonImmutable
    {
        $anniversary = $start->addMonthsNoOverflow($months);

        return $anniversary->day < $start->day ? $anniversary : $anniversary->subDay();
    }

    /**
     * Véhicule de la proposition, avec sa couverture actuelle.
     *
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    private function coveredVehicle(AsaciClient $client, string $contractId): array
    {
        $vehicle = $client->contractCovers($contractId)[0] ?? null;

        if (blank($vehicle['vehicleId'] ?? null)) {
            throw AsaciException::unavailable();
        }

        return $vehicle;
    }

    /**
     * Couverture au format de la plateforme : sans formule ni garantie optionnelle, la proposition revient aux
     * garanties obligatoires.
     *
     * @param  array<string, mixed>  $vehicle
     * @param  array{formula: ?string, damage: list<string>, ipt: ?string, ic: ?string, assistance: ?string}  $cover
     * @return array<string, mixed>
     */
    private static function coverPayload(array $vehicle, array $cover): array
    {
        return array_filter([
            'contractVehicleId' => $vehicle['cover']['contractVehicleId'] ?? null,
            'formulaCode' => $cover['formula'],
            'withDamageGuarantee' => $cover['damage'] !== [] ? true : null,
            'damageGuarantees' => $cover['damage'],
            'iptGuarantees' => array_filter([$cover['ipt']]),
            'icGuarantees' => array_filter([$cover['ic']]),
            'assistanceCodes' => array_filter([$cover['assistance']]),
        ], fn (mixed $value): bool => filled($value));
    }

    /**
     * Lien de paiement ASAPay de la proposition, généré ou retrouvé.
     *
     * @return array{link: string, amount: int, reference: ?string, due_at: ?string}
     *
     * @throws AsaciException
     */
    public function paymentLink(AsaciRequest $request): array
    {
        $client = $this->client->forCompany($request->company);
        $contractId = self::contractId($request);
        $payment = self::pendingPayment($client->contractPayments($contractId));

        if ($payment === null) {
            $client->initiatePayment($contractId);
            $payment = self::pendingPayment($client->contractPayments($contractId));
        }

        return self::payment($payment, (int) $request->amount);
    }

    /**
     * Paiements ASAPay de la proposition, tels que la plateforme les connaît.
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function payments(AsaciRequest $request): array
    {
        return $this->client->forCompany($request->company)->contractPayments(self::contractId($request));
    }

    /**
     * @throws AsaciException
     */
    public function isPaid(AsaciRequest $request): bool
    {
        return $this->client->forCompany($request->company)->isContractPaid(self::contractId($request));
    }

    public static function contractId(AsaciRequest $request): string
    {
        return (string) ($request->asaci['contract_id'] ?? throw AsaciException::refused('Aucune proposition ASACI pour cette demande : relancez le calcul de la prime.'));
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>|null
     */
    public static function pendingPayment(array $payments): ?array
    {
        return collect($payments)
            ->filter(fn (array $payment): bool => ($payment['status'] ?? null) === 'PENDING' && filled($payment['paymentLink'] ?? null))
            ->sortByDesc(fn (array $payment): string => (string) ($payment['createdDate'] ?? ''))
            ->first();
    }

    /**
     * @param  array<string, mixed>|null  $payment
     * @return array{link: string, amount: int, reference: ?string, due_at: ?string}
     *
     * @throws AsaciException
     */
    public static function payment(?array $payment, int $amount): array
    {
        if ($payment === null) {
            throw new AsaciException('Plateforme ASACI indisponible : le lien de paiement n’a pas été généré. Réessayez dans quelques instants.');
        }

        return [
            'link' => (string) $payment['paymentLink'],
            'amount' => (int) round((float) ($payment['amountDue'] ?? $amount)),
            'reference' => $payment['paymentReference'] ?? null,
            'due_at' => $payment['dueDate'] ?? null,
        ];
    }

    /**
     * Fiche personne de la plateforme à partir de l'assuré saisi.
     *
     * @param  array<string, mixed>  $insured
     * @return array<string, mixed>
     */
    public static function person(array $insured): array
    {
        $isBusiness = $insured['type'] === 'TAPM';

        return array_filter([
            'personType' => $isBusiness ? 'MORALE' : 'PHYSIQUE',
            'lastName' => $insured['last_name'],
            'firstNames' => $isBusiness ? null : ($insured['first_name'] ?? null),
            'companyName' => $isBusiness ? $insured['last_name'] : null,
            'rccmNumber' => $isBusiness ? ($insured['id_number'] ?? null) : null,
            'nationalIdNumber' => $isBusiness ? null : ($insured['id_number'] ?? null),
            'mobilePhone' => $insured['phone'],
            'email' => $insured['email'] ?? null,
        ], fn (mixed $value): bool => filled($value));
    }

    /**
     * Prime au format de l'application, telle que la plateforme l'a calculée (après réductions).
     *
     * @param  array<string, mixed>  $breakdown
     * @return array{reference: string, guarantees: list<array{code: string, label: string, amount: int}>, net: int, accessory: int, broker_accessory: int, taxes: int, fga: int, cedeao: int, cima: int, total: int}
     *
     * @throws AsaciException
     */
    public static function quotation(array $breakdown, string $reference): array
    {
        $lines = self::lines($breakdown);

        if ($lines->isEmpty()) {
            throw new AsaciException(self::NOT_PRICED);
        }

        $amount = fn (string $key): int => (int) round((float) ($lines[$key]['amount'] ?? 0));
        $guarantees = $lines->except(['PRIME_NETTE', 'TAXE', ...self::FEE_KEYS])
            // L'accessoire courtier n'est pas une garantie : il est présenté à part.
            ->reject(fn (array $line, string $key): bool => str_contains($key, 'COURTIER') || str_contains($key, 'BROKER'))
            ->map(fn (array $line, string $key): array => ['code' => $key, 'label' => Str::ucfirst(Str::lower((string) ($line['label'] ?? $key))), 'amount' => (int) round((float) ($line['amount'] ?? 0))])
            ->values();
        $net = $lines->has('PRIME_NETTE') ? $amount('PRIME_NETTE') : (int) $guarantees->sum('amount');
        $accessory = (int) round((float) ($breakdown['totalBrokerAccessoryAmount'] ?? 0));
        $sum = $net + $accessory + $amount('TAXE') + array_sum(array_map($amount, self::FEE_KEYS));

        return [
            'reference' => $reference,
            'guarantees' => $guarantees->all(),
            'net' => $net,
            'accessory' => $amount('ACCESSOIRE'),
            'broker_accessory' => $accessory,
            'taxes' => $amount('TAXE'),
            'fga' => $amount('FGA'),
            'cedeao' => $amount('CEDEAO'),
            'cima' => $amount('CIMA_CERTIFICATE'),
            'total' => (int) round((float) ($breakdown['total'] ?? $sum)),
        ];
    }

    /**
     * @param  array<string, mixed>  $breakdown
     * @return Collection<string, array<string, mixed>>
     */
    private static function lines(array $breakdown): Collection
    {
        return collect($breakdown['feeBreakdownAfterReductions'] ?? $breakdown['feeBreakdown'] ?? [])
            ->mapWithKeys(fn (array $line): array => [mb_strtoupper((string) ($line['key'] ?? '')) => $line]);
    }

    /**
     * Détail tarifé d'une proposition ; la prime est recalculée une fois si elle manque.
     *
     * @return array<string, mixed>|null null si la plateforme n'a pas répondu
     *
     * @throws AsaciException quand la plateforme refuse de tarifer
     */
    private function priced(AsaciClient $client, string $contractId): ?array
    {
        foreach ([false, true] as $recalculate) {
            try {
                if ($recalculate) {
                    $client->calculatePremium($contractId);
                }

                $detail = $client->contract($contractId);
            } catch (AsaciException $exception) {
                if ($recalculate && $exception->isRefusal()) {
                    throw self::pricingRefusal($exception);
                }

                continue;
            }

            if (self::lines((array) ($detail['breakdown'] ?? []))->isNotEmpty()) {
                return $detail;
            }
        }

        return null;
    }

    /**
     * Proposition déjà tarifée du même souscripteur, pour le même véhicule et la même période : la plateforme
     * crée parfois la proposition tout en répondant par une erreur.
     */
    private function reusableProposal(AsaciClient $client, string $subscriberId, string $vehicleId, string $effectiveDate, int $months): ?string
    {
        $candidates = collect($client->proposals())
            ->filter(fn (array $proposal): bool => ($proposal['status'] ?? null) === 'DRAFT'
                && ($proposal['subscriber']['id'] ?? null) === $subscriberId
                && substr((string) ($proposal['effectiveDate'] ?? ''), 0, 10) === $effectiveDate
                && (int) ($proposal['duration']['numberOfMonths'] ?? $months) === $months)
            ->sortByDesc(fn (array $proposal): string => (string) ($proposal['createdDate'] ?? ''))
            ->take(3);

        foreach ($candidates as $proposal) {
            try {
                if (collect($client->contractCovers((string) $proposal['id']))->contains('vehicleId', $vehicleId) && $this->priced($client, (string) $proposal['id']) !== null) {
                    return (string) $proposal['id'];
                }
            } catch (AsaciException) {
                continue;
            }
        }

        return null;
    }

    private static function pricingRefusal(AsaciException $exception): AsaciException
    {
        return str_contains($exception->getMessage(), 'payloadTons')
            ? AsaciException::refused('Plateforme ASACI : prime impossible à calculer, la charge utile du véhicule n’est pas renseignée.')
            : $exception;
    }

    /**
     * @param  array<string, mixed>  $ids
     * @param  array<string, mixed>  $details
     */
    private function keep(AsaciRequest $request, array $ids, array $details): void
    {
        $request->update(['asaci' => $ids, 'details' => $details]);
    }

    /**
     * @param  array<mixed>  $created
     *
     * @throws AsaciException
     */
    private static function id(array $created, string $what): string
    {
        return (string) ($created['id'] ?? $created['contract']['id'] ?? $created['data']['id']
            ?? throw new AsaciException("Plateforme ASACI indisponible : le {$what} n’a pas été enregistré. Réessayez dans quelques instants."));
    }
}
