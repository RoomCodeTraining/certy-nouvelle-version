<?php

namespace App\Services\Asaci;

use App\Models\AsaciConnection;
use App\Models\Company;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Client HTTP de l’API de la plateforme ASACI (API « provider » de la plateforme Horizon).
 *
 * La connexion (adresse, espace de travail, identifiants) est celle que l'administrateur a saisie dans les
 * paramètres ({@see AsaciConnection}) : tous les collaborateurs produisent avec elle.
 *
 * Authentification, selon cette connexion :
 * - clé d'API (production) : chaque requête est signée (voir signed()) ;
 * - compte prestataire (recette) : jeton Bearer mis en cache jusqu'à une minute avant son expiration
 *   et renouvelé automatiquement sur une réponse 401.
 * Une réponse 401 est retentée une fois (jeton renouvelé, ou signature recalculée) : la production
 * refuse par intermittence une requête correctement signée, et un 401 garantit que rien n'a été exécuté.
 * Seules les lectures (GET) sont rejouées en cas d'erreur réseau ou serveur.
 *
 * La compagnie visée (en-tête X-Company-Code) suit l'opération : voir forCompany().
 */
class AsaciClient
{
    private const TOKEN_CACHE_PREFIX = 'asaci.access_token.';

    private const PAGE_SIZE = 100;

    /** Garde-fou contre une pagination qui ne se terminerait pas (10 000 éléments). */
    private const MAX_PAGES = 100;

    /** Code ASACI de la compagnie visée par les appels (en-tête X-Company-Code), s'il y en a une. */
    private ?string $companyCode = null;

    /** Connexion à éprouver avant son enregistrement ; sinon, celle en vigueur. */
    private ?AsaciConnection $connection = null;

    /**
     * Client qui appelle la plateforme avec la connexion donnée, même pas encore enregistrée.
     */
    public function using(AsaciConnection $connection): static
    {
        $client = clone $this;
        $client->connection = $connection;

        return $client;
    }

    /**
     * Client dont les appels visent la compagnie donnée : sa tarification, ses garanties, ses barèmes.
     * Sans compagnie (synchronisation, référentiels communs), l'en-tête n'est pas envoyé.
     */
    public function forCompany(?Company $company): static
    {
        $client = clone $this;
        $client->companyCode = filled($company?->asaci_code) ? $company->asaci_code : null;

        return $client;
    }

    public function companyCode(): ?string
    {
        return $this->companyCode;
    }

    /**
     * Connexion saisie : clé d'API, sinon compte prestataire (et espace de travail dans les deux cas).
     */
    public static function isConfigured(): bool
    {
        return (bool) AsaciConnection::current()?->isComplete();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contracts(): array
    {
        return $this->all('/api/v1/provider/contracts');
    }

    /**
     * @return array{contract: array<string, mixed>, breakdown: array<string, mixed>|null}
     */
    public function contract(string $contractId): array
    {
        return $this->get("/api/v1/provider/contracts/{$contractId}");
    }

    /**
     * Véhicules du contrat et leur couverture. La recette les liste ; la production répond par la prime totale
     * du contrat, sans véhicule : ils viennent alors de la liste des véhicules, qui ne donne pas la formule.
     *
     * @return list<array{vehicleId: string, vehicleStatus?: string, vehicle?: array<string, mixed>, cover?: array{contractVehicleId?: string, formulaCode?: string, formulaUnknown?: true}}>
     */
    public function contractCovers(string $contractId): array
    {
        $covers = $this->get("/api/v1/provider/contracts/{$contractId}/covers");

        if (array_is_list($covers)) {
            return $covers;
        }

        return collect($this->all("/api/v1/contracts/{$contractId}/vehicles"))
            ->reject(fn (array $item): bool => (bool) ($item['isWithdrawn'] ?? false))
            ->map(fn (array $item): array => [
                'vehicleId' => (string) $item['vehicleId'],
                'vehicleStatus' => (string) ($item['vehicleStatus'] ?? ''),
                'vehicle' => (array) ($item['vehicle'] ?? []),
                'cover' => ['contractVehicleId' => (string) $item['id'], 'formulaUnknown' => true],
            ])
            ->values()
            ->all();
    }

    /**
     * Supprime un véhicule de la plateforme (refusé s'il figure sur une proposition ou un contrat).
     *
     * @throws AsaciException
     */
    public function deleteVehicle(string $vehicleId): void
    {
        $this->send("/api/v1/provider/vehicles/{$vehicleId}", fn (PendingRequest $request, string $path): Response => $request->delete($path));
    }

    /**
     * @return array<string, mixed>
     */
    public function vehicle(string $vehicleId): array
    {
        return $this->get("/api/v1/provider/vehicles/{$vehicleId}");
    }

    /**
     * Documents du dossier d'un contrat (liens signés, valables quelques heures).
     *
     * @return list<array{id: string, name: string, file: string, businessStatus?: string|null}>
     */
    public function contractDocuments(string $contractId): array
    {
        return $this->get("/api/v1/provider/contracts/{$contractId}/documents");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contractAttestations(string $contractId): array
    {
        return $this->get("/api/v1/provider/attestations/contract/{$contractId}");
    }

    /**
     * Télécharge un fichier depuis un lien fourni par la plateforme ASACI (lien signé, sans jeton).
     *
     * @throws AsaciException
     */
    public function download(string $url): Response
    {
        if (! str_starts_with($url, 'https://')) {
            throw AsaciException::unavailable();
        }

        try {
            return Http::connectTimeout(5)
                ->timeout(config('services.asaci_platform.timeout'))
                ->retry([200, 800], throw: true, when: fn (Throwable $exception): bool => self::isTransient($exception))
                ->get($url);
        } catch (Throwable $exception) {
            throw $this->failure('le téléchargement du document', $exception);
        }
    }

    /**
     * Partenariats courtier–compagnie autorisés à créer une proposition.
     *
     * @return list<array<string, mixed>>
     */
    public function brokerLinks(): array
    {
        return $this->all('/api/v1/provider/lnk-broker-companies');
    }

    /**
     * Référentiel véhicule de la plateforme : brands, models, energies, types, categories, genders,
     * usages, circulation-cities ou combinations (combinaisons usage/type/genre/catégorie autorisées).
     *
     * @return list<array<string, mixed>>
     */
    public function vehicleReference(string $name): array
    {
        return $this->all('/api/v1/provider/vehicles/'.$name);
    }

    /**
     * Crée un véhicule par saisie (sans carte grise), pour le compte du courtier et de la compagnie.
     * Toujours sur /api/v1/vehicles : la production refuse la création sur la route « provider » (405),
     * clé d'API comprise.
     *
     * @param  array<string, mixed>  $vehicle
     * @return array<mixed>
     */
    public function createVehicle(array $vehicle, string $brokerId, string $companyId): array
    {
        return $this->send('/api/v1/vehicles', fn (PendingRequest $request, string $path): Response => $request
            ->withHeaders(['X-Broker-Id' => $brokerId, 'X-Company-Id' => $companyId])
            ->post($path, $vehicle));
    }

    /**
     * Complète un véhicule existant ; refusé par la plateforme s'il est déjà rattaché à un contrat actif.
     *
     * @param  array<string, mixed>  $vehicle
     * @return array<mixed>
     */
    public function updateVehicle(string $vehicleId, array $vehicle): array
    {
        return $this->send("/api/v1/provider/vehicles/{$vehicleId}", fn (PendingRequest $request, string $path): Response => $request->put($path, $vehicle));
    }

    /**
     * Véhicule déjà connu de la plateforme ASACI, par immatriculation (saisie sans espaces ni tirets).
     *
     * @return array<string, mixed>
     */
    public function vehicleByRegistration(string $registration): array
    {
        return $this->get('/api/v1/provider/vehicles/registration-number/'.rawurlencode($registration));
    }

    /**
     * @param  array<string, mixed>  $person
     * @return array<string, mixed>
     */
    public function createSubscriber(array $person): array
    {
        return $this->send('/api/v1/provider/subscribers', fn (PendingRequest $request, string $path): Response => $request->post($path, $person));
    }

    /**
     * Crée la proposition (contrat DRAFT), la tarifie et ouvre l'avenant affaire nouvelle.
     *
     * @param  array{companyBrokerId: string, subscriberId: string, insuredId: string, durationCode: string, effectiveDate: string, vehicleIds: list<string>}  $proposal
     * @return array<string, mixed>
     */
    public function createProposal(array $proposal): array
    {
        return $this->send('/api/v1/provider/contracts', fn (PendingRequest $request, string $path): Response => $request->timeout(60)->post($path, $proposal));
    }

    /**
     * Durées de contrat actives (code « 12_MOIS », nombre de mois, libellé).
     *
     * @return list<array<string, mixed>>
     */
    public function durations(): array
    {
        $durations = $this->get('/api/v1/provider/durations');

        return array_is_list($durations) ? $durations : (array) ($durations['content'] ?? []);
    }

    /**
     * Motifs du référentiel de la plateforme pour un type d'avenant (« Véhicule immobilisé »…).
     *
     * @return list<array<string, mixed>>
     */
    public function reasons(string $endorsementCode): array
    {
        $reasons = $this->get("/api/v1/provider/reasons/type/{$endorsementCode}");

        return array_is_list($reasons) ? $reasons : (array) ($reasons['content'] ?? []);
    }

    /**
     * Types d'avenants actifs (identifiant à transmettre à la création d'un avenant).
     *
     * @return list<array<string, mixed>>
     */
    public function endorsementTypes(): array
    {
        $types = $this->get('/api/v1/provider/endorsement-types');

        return array_is_list($types) ? $types : (array) ($types['content'] ?? []);
    }

    /**
     * Crée et cote un avenant sur un contrat émis.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createEndorsement(string $contractId, array $payload): array
    {
        return $this->send("/api/v1/provider/endorsements/{$contractId}", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->patch($path, $payload));
    }

    /**
     * @return array<string, mixed>
     */
    public function endorsement(string $endorsementId): array
    {
        return $this->get("/api/v1/provider/endorsements/{$endorsementId}");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contractEndorsements(string $contractId): array
    {
        return $this->get("/api/v1/provider/contracts/{$contractId}/endorsements");
    }

    /**
     * @return array<mixed>
     */
    public function initiateEndorsementPayment(string $endorsementId): array
    {
        return $this->send("/api/v1/provider/endorsements/{$endorsementId}/payment/init", fn (PendingRequest $request, string $path): Response => $request->post($path));
    }

    /**
     * Annule les liens de paiement en attente d'un contrat (le chemin de la plateforme est sous
     * « endorsements », mais il attend bien l'identifiant du contrat).
     *
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function cancelPaymentLinks(string $contractId): array
    {
        return $this->send("/api/v1/provider/endorsements/{$contractId}/payment/cancel", fn (PendingRequest $request, string $path): Response => $request->post($path));
    }

    /**
     * Documents d'un avenant émis (avenant, attestation mise à jour…), liens signés.
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function endorsementDocuments(string $endorsementId): array
    {
        return $this->get("/api/v1/provider/endorsements/{$endorsementId}/documents");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function endorsementPayments(string $endorsementId): array
    {
        return $this->get("/api/v1/provider/endorsements/{$endorsementId}/payments");
    }

    public function isEndorsementPaid(string $endorsementId): bool
    {
        return (bool) ($this->get("/api/v1/provider/endorsements/{$endorsementId}/payments/status")['status'] ?? false);
    }

    /**
     * Dépose un justificatif (carte grise, permis…) dans le dossier du contrat.
     *
     * @return array<mixed>
     */
    public function uploadContractDocument(string $contractId, string $contents, string $fileName, string $documentType): array
    {
        return $this->send("/api/v1/provider/contracts/{$contractId}/documents", fn (PendingRequest $request, string $path): Response => $request->timeout(60)
            ->attach('file', $contents, $fileName)
            ->post($path, ['documentType' => $documentType]));
    }

    /**
     * Commissions du courtier : prime nette de base, taux, commission, taxe et net, avec leur statut
     * (CALCULATED, INTEGRATED, PAID).
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function commissions(): array
    {
        return $this->all('/api/v1/provider/commissions');
    }

    /**
     * Portefeuille de commissions du courtier : solde (net des commissions non payées moins les retraits non échoués).
     * Réservé aux comptes BROKER_ADMIN et BROKER_USER.
     *
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    public function commissionWallet(): array
    {
        return $this->get('/api/v1/provider/commission-wallet');
    }

    /**
     * Moyens de reversement des commissions (5 au plus).
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function payoutAccounts(): array
    {
        return $this->all('/api/v1/provider/commission-wallet/accounts');
    }

    /**
     * Ajoute un moyen de reversement : Mobile Money (operator, phoneNumber) ou banque (bankName, accountNumber).
     * BROKER_ADMIN seulement.
     *
     * @param  array<string, string>  $account
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function addPayoutAccount(array $account): array
    {
        return $this->send('/api/v1/provider/commission-wallet/accounts', fn (PendingRequest $request, string $path): Response => $request->post($path, $account));
    }

    /**
     * @throws AsaciException
     */
    public function deletePayoutAccount(string $accountId): void
    {
        $this->send("/api/v1/provider/commission-wallet/accounts/{$accountId}", fn (PendingRequest $request, string $path): Response => $request->delete($path));
    }

    /**
     * Retraits de commissions demandés.
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    public function withdrawals(): array
    {
        return $this->all('/api/v1/provider/commission-wallet/withdrawals');
    }

    /**
     * Demande un retrait (créé en PENDING, référence RET-…) : montant entier, au plus égal au solde. BROKER_ADMIN seulement.
     *
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function requestWithdrawal(string $payoutAccountId, int $amount): array
    {
        return $this->send('/api/v1/provider/commission-wallet/withdrawals', fn (PendingRequest $request, string $path): Response => $request->post($path, ['payoutAccountId' => $payoutAccountId, 'amount' => $amount]));
    }

    /**
     * Propositions (contrats DRAFT) du compte.
     *
     * @return list<array<string, mixed>>
     */
    public function proposals(): array
    {
        return $this->all('/api/v1/provider/contracts/proposals');
    }

    /**
     * (Re)calcule la prime d'une proposition.
     *
     * @return array<mixed>
     */
    public function calculatePremium(string $contractId): array
    {
        return $this->send("/api/v1/provider/contracts/tarification/{$contractId}/calculate", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->post($path));
    }

    /**
     * Réduction commerciale (en %) sur la prime d'une proposition ; 0 la retire.
     *
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function setCommercialDiscountRate(string $contractId, float $rate): array
    {
        // Pourcentage entier envoyé tel quel (« 15 » et non « 15.0 »), comme dans la documentation.
        $payload = ['commercialDiscountRate' => floor($rate) === $rate ? (int) $rate : $rate];

        return $this->send("/api/v1/provider/contracts/tarification/{$contractId}/commercial-discount-rate", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->patch($path, $payload));
    }

    /**
     * Taux BNS maximal (bonus pour non-sinistre, en %) de la proposition, selon ses véhicules : 0 quand aucun n'y a
     * droit (catégorie 05 par exemple) ; null si la plateforme n'en donne pas.
     *
     * @throws AsaciException
     */
    public function bnsMaxRate(string $contractId): ?float
    {
        $answer = $this->get("/api/v1/provider/contracts/tarification/{$contractId}/bns-reductions/max-rates");
        $maxRate = $answer['maxRate'] ?? $answer['data']['maxRate'] ?? null;

        return is_numeric($maxRate) ? (float) $maxRate : null;
    }

    /**
     * Taux BNS (en %, sur la responsabilité civile) de la proposition ; 0 le retire (la plateforme attend null).
     *
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function setBnsRate(string $contractId, float $rate): array
    {
        $payload = ['bnsRate' => $rate > 0 ? (floor($rate) === $rate ? (int) $rate : $rate) : null];

        return $this->send("/api/v1/provider/contracts/tarification/{$contractId}/bns-rate", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->patch($path, $payload));
    }

    /**
     * Accessoire courtier (en %, sur la RC nette, ajouté à la prime TTC) d'une proposition ; 0 le retire.
     *
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function setBrokerAccessoryRate(string $contractId, float $rate): array
    {
        $payload = ['brokerAccessoryRate' => floor($rate) === $rate ? (int) $rate : $rate];

        return $this->send("/api/v1/provider/contracts/tarification/{$contractId}/broker-accessory-rate", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->patch($path, $payload));
    }

    /**
     * Catalogue des formules de garanties (TIERS_SIMPLE, TOUS_RISQUES…) et des garanties optionnelles.
     *
     * @return array{formulas?: list<array<string, mixed>>, optionalGuarantees?: array<string, mixed>}
     *
     * @throws AsaciException
     */
    public function coverCatalog(): array
    {
        return $this->get('/api/v1/provider/contracts/cover/catalog');
    }

    /**
     * Enregistre la couverture d'un véhicule ; la plateforme recalcule la proposition. Possible seulement
     * en DRAFT et sans lien de paiement en cours.
     *
     * @param  array<string, mixed>  $cover
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function saveCover(string $contractId, string $vehicleId, array $cover): array
    {
        return $this->send("/api/v1/provider/contracts/{$contractId}/vehicles/{$vehicleId}/cover", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->put($path, $cover));
    }

    /**
     * Prime de la proposition avec la couverture donnée, calculée par la plateforme sans rien enregistrer.
     *
     * @param  array<string, mixed>  $cover
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    public function simulateCover(string $contractId, string $vehicleId, array $cover): array
    {
        return $this->send("/api/v1/provider/contracts/{$contractId}/vehicles/{$vehicleId}/cover/simulate", fn (PendingRequest $request, string $path): Response => $request->timeout(60)->post($path, $cover));
    }

    /**
     * Devis PDF officiel de la plateforme pour une simulation (client, période, réduction, véhicules et couverture).
     *
     * @param  array<string, mixed>  $proposal
     *
     * @throws AsaciException
     */
    public function proposalPdf(array $proposal): string
    {
        $path = '/api/v1/provider/pricing/proposal/pdf';

        try {
            // Calcul seul, rien n'est créé : il peut être retenté comme une lecture.
            $response = $this->retriedOnce(fn (): Response => $this->request()->timeout(60)
                ->withHeaders(['Accept' => 'application/pdf, application/json'])
                ->post($path, $proposal));

            if ($response->clientError() && ! in_array($response->status(), [401, 403], true)) {
                throw self::refusal($response);
            }

            $pdf = $response->throw()->body();
        } catch (AsaciException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->failure("POST {$path}", $exception);
        }

        return str_starts_with($pdf, '%PDF') ? $pdf : throw AsaciException::unavailable();
    }

    /**
     * Génère le lien de paiement ASAPay de la proposition.
     *
     * @return array<mixed>
     */
    public function initiatePayment(string $contractId): array
    {
        return $this->send("/api/v1/provider/contracts/{$contractId}/pay", fn (PendingRequest $request, string $path): Response => $request->post($path));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contractPayments(string $contractId): array
    {
        return $this->get("/api/v1/provider/contracts/{$contractId}/payments");
    }

    public function isContractPaid(string $contractId): bool
    {
        return (bool) ($this->get("/api/v1/provider/contracts/{$contractId}/payments/status")['status'] ?? false);
    }

    /**
     * Liste complète d'une ressource paginée (pages numérotées à partir de 0, 20 éléments par défaut).
     *
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    private function all(string $path): array
    {
        $items = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $chunk = $this->get($path.(str_contains($path, '?') ? '&' : '?').http_build_query(['page' => $page, 'size' => self::PAGE_SIZE]));
            $chunk = array_is_list($chunk) ? $chunk : (array) ($chunk['content'] ?? []);
            array_push($items, ...$chunk);

            if (count($chunk) < self::PAGE_SIZE) {
                break;
            }
        }

        return $items;
    }

    /**
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    private function get(string $path): array
    {
        try {
            $response = $this->retriedOnce(fn (): Response => $this->request()->get($path));

            if ($response->clientError() && ! in_array($response->status(), [401, 403, 404], true)) {
                throw self::refusal($response);
            }

            return (array) $response->throw()->json();
        } catch (AsaciException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->failure("GET {$path}", $exception);
        }
    }

    /**
     * Écriture : jamais rejouée automatiquement (pas de clé d'idempotence sur la plateforme ASACI),
     * sauf un nouvel essai sur une réponse 401 (rien n'a été créé) : voir retriedOnce().
     *
     * @param  callable(PendingRequest, string): Response  $call
     * @return array<mixed>
     *
     * @throws AsaciException
     */
    private function send(string $path, callable $call): array
    {
        $attempt = fn (): Response => $call($this->authenticated(), $path);

        try {
            $response = $this->retriedOnce($attempt);

            if ($response->clientError() && $response->status() !== 401 && $response->status() !== 403) {
                throw self::refusal($response);
            }

            return (array) $response->throw()->json();
        } catch (AsaciException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->failure("POST {$path}", $exception);
        }
    }

    /**
     * Une réponse 401 est retentée une fois : avec un jeton renouvelé (compte prestataire) ou une nouvelle
     * signature (clé d'API ; la production en refuse par intermittence une sur deux). Le 401 garantit que
     * la plateforme n'a rien exécuté : même une écriture peut être retentée.
     *
     * @param  callable(): Response  $attempt
     */
    private function retriedOnce(callable $attempt): Response
    {
        $response = $attempt();

        if ($response->status() !== 401) {
            return $response;
        }

        $connection = $this->connection();

        if (! $connection->usesApiKey() && $connection->exists) {
            Cache::forget(self::TOKEN_CACHE_PREFIX.$connection->id);
        }

        return $attempt();
    }

    /**
     * Refus métier de la plateforme (4xx) : son message est destiné à l'utilisateur ; les erreurs de
     * validation (« violations ») sont conservées champ par champ.
     */
    private static function refusal(Response $response): AsaciException
    {
        $violations = collect((array) $response->json('violations'))
            ->filter(fn (mixed $violation): bool => is_array($violation) && filled($violation['field'] ?? null) && filled($violation['message'] ?? null))
            ->mapWithKeys(fn (array $violation): array => [(string) $violation['field'] => (string) $violation['message']])
            ->all();

        $message = $violations !== [] ? reset($violations) : ($response->json('message') ?? $response->json('detail') ?? $response->json('title'));

        return AsaciException::refused(
            is_string($message) && $message !== '' && mb_strlen($message) <= 300
                ? 'Plateforme ASACI : '.$message
                : 'La plateforme ASACI a refusé la demande. Vérifiez les informations saisies.',
            $violations,
        );
    }

    private function request(): PendingRequest
    {
        return $this->authenticated()
            ->retry([200, 800], throw: false, when: fn (Throwable $exception): bool => self::isTransient($exception));
    }

    /**
     * @throws AsaciException
     */
    private function authenticated(): PendingRequest
    {
        $connection = $this->connection();

        return $connection->usesApiKey()
            ? $this->signed($this->baseRequest($connection), $connection)
            : $this->baseRequest($connection)->withToken($this->accessToken($connection));
    }

    /**
     * @throws AsaciException
     */
    private function connection(): AsaciConnection
    {
        $connection = $this->connection ?? AsaciConnection::current();

        if (! $connection?->isComplete()) {
            Log::error('Plateforme ASACI : connexion non configurée (à saisir dans Paramètres › Connexion ASACI).');

            throw AsaciException::unavailable();
        }

        return $connection;
    }

    private function baseRequest(AsaciConnection $connection): PendingRequest
    {
        return Http::baseUrl($connection->base_url)
            ->acceptJson()
            // Le pare-feu (Cloudflare) de la production bloque l'agent par défaut « GuzzleHttp/7 » (403).
            ->withUserAgent((string) (config('services.asaci_platform.user_agent') ?? config('app.name')))
            ->withHeaders(array_filter([
                'X-Workspace' => $connection->workspace,
                'X-Company-Code' => $this->companyCode,
                'X-Broker-Code' => $connection->broker_code,
            ], filled(...)))
            // Même pare-feu : il accepte l'adresse IPv4 de notre serveur, mais bloque son adresse IPv6 (403).
            ->withOptions(['force_ip_resolve' => 'v4'])
            ->connectTimeout(5)
            ->timeout(config('services.asaci_platform.timeout'));
    }

    /**
     * Signature par clé d'API, calculée sur la requête telle qu'elle part (donc à chaque nouvel essai) :
     * HMAC-SHA256, avec le secret, de « clé + horodatage + nonce + MÉTHODE + chemin?query + SHA-256 du corps ».
     */
    private function signed(PendingRequest $request, AsaciConnection $connection): PendingRequest
    {
        $apiKey = (string) $connection->api_key;
        $secret = (string) $connection->api_secret;

        return $request->withRequestMiddleware(function (RequestInterface $request) use ($apiKey, $secret): RequestInterface {
            $timestamp = (string) now()->getTimestamp();
            $nonce = bin2hex(random_bytes(16));
            $uri = $request->getUri();
            $pathWithQuery = $uri->getPath().($uri->getQuery() !== '' ? '?'.$uri->getQuery() : '');

            $body = $request->getBody();
            $contents = (string) $body;

            if ($body->isSeekable()) {
                $body->rewind();
            }

            $signature = hash_hmac('sha256', $apiKey.$timestamp.$nonce.strtoupper($request->getMethod()).$pathWithQuery.hash('sha256', $contents), $secret);

            return $request
                ->withoutHeader('Authorization')
                ->withHeader('X-Api-Key', $apiKey)
                ->withHeader('X-Timestamp', $timestamp)
                ->withHeader('X-Nonce', $nonce)
                ->withHeader('X-Signature', $signature);
        });
    }

    /**
     * Jeton du compte prestataire, mis en cache par connexion : en changer en obtient un nouveau.
     * Une connexion à l'essai (pas encore enregistrée) n'en met aucun en cache.
     *
     * @throws AsaciException
     */
    private function accessToken(AsaciConnection $connection): string
    {
        $cacheKey = $connection->exists ? self::TOKEN_CACHE_PREFIX.$connection->id : null;
        $cached = $cacheKey ? Cache::get($cacheKey) : null;

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $payload = $this->baseRequest($connection)
                ->post('/api/v1/provider/token', [
                    'email' => $connection->email,
                    'password' => $connection->password,
                ])
                ->throw()
                ->json();
        } catch (Throwable $exception) {
            throw $this->failure('l’authentification', $exception);
        }

        $token = (string) ($payload['access_token'] ?? '');

        if ($token === '') {
            throw AsaciException::unavailable();
        }

        if ($cacheKey) {
            Cache::put($cacheKey, $token, now()->addSeconds(max(60, (int) ($payload['expires_in'] ?? 300) - 60)));
        }

        return $token;
    }

    private static function isTransient(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException && ($exception->response->serverError() || $exception->response->status() === 429));
    }

    /**
     * Toute défaillance technique devient « Plateforme ASACI indisponible » ; le détail part dans les journaux.
     * Pour une réponse HTTP, le type, l'en-tête Cloudflare et un extrait du corps distinguent un refus du
     * pare-feu (page HTML « Just a moment… », cf-mitigated) d'un refus de la plateforme (problem+json).
     */
    private function failure(string $operation, Throwable $exception): AsaciException
    {
        $response = $exception instanceof RequestException ? $exception->response : null;

        Log::warning("Plateforme ASACI : échec de {$operation}", array_filter([
            'status' => $response?->status(),
            'error' => $exception::class,
            'content_type' => $response?->header('Content-Type'),
            'cf_mitigated' => $response?->header('cf-mitigated'),
            'cf_ray' => $response?->header('CF-Ray'),
            'body' => $response ? mb_substr((string) preg_replace('/\s+/', ' ', $response->body()), 0, 300) : null,
        ], fn (mixed $value): bool => $value !== null && $value !== ''));

        return AsaciException::unavailable($exception);
    }
}
