<?php

namespace App\Services;

use App\Models\Contract;
use App\Services\PolicyNumberService;
use App\Services\ContractPremiumGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExternalService
{
    /** Timeout en secondes pour tous les appels HTTP (objectif < 5s par requête). */
    private const HTTP_TIMEOUT = 15;

    public $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim(config('app.asaci_core_url', ''), '/');
    }

    /**
     * Code nature attestation pour l'API ASACI : VERT pour Deux roues, JAUN pour les autres (VP, TPC, TPM).
     */
    private function codeNatureAttestationForContract(Contract $contract): string
    {
        $type = $contract->contract_type ?? '';
        if (str_starts_with((string) $type, 'TWO') || $type === 'TWO_WHEELER') {
            return 'VERT';
        }

        return config('app.asaci_code_nature_attestation', 'JAUN');
    }

    /**
     * Formate les erreurs de la réponse API productions (ex. 422 Validation) pour affichage flash.
     * Extrait les champs "detail" (ou "title") de chaque entrée dans data.errors.
     */
    private function formatProductionApiErrors(array $data): string
    {
        $errors = $data['errors'] ?? [];
        if (! is_array($errors) || count($errors) === 0) {
            return '';
        }
        $messages = [];
        foreach ($errors as $err) {
            if (! is_array($err)) {
                continue;
            }
            $msg = $err['detail'] ?? $err['title'] ?? null;
            if (is_string($msg) && trim($msg) !== '') {
                $messages[] = trim($msg);
            }
        }

        return implode(' ', $messages);
    }

    /**
     * Couleur attestation pour le payload API v1 : cima-verte (Deux roues) ou cima-jaune.
     */
    private function couleurAttestationForContract(Contract $contract): string
    {
        $type = $contract->contract_type ?? '';
        if (str_starts_with((string) $type, 'TWO') || $type === 'TWO_WHEELER') {
            return 'cima-verte';
        }
        return 'cima-jaune';
    }

    /**
     * Génère une attestation digitale via l'API ASACI Core (POST /api/v1/productions).
     * Utilise ASACI_CORE_URL + Bearer token externe (external_token du user).
     *
     * @param  string  $token  Token externe ASACI (Bearer)
     * @param  \App\Models\User|null  $user  Utilisateur qui génère l'attestation (office_code pris sur son profil)
     * @return array{success: bool, numero_attestation?: string, lien_pdf?: string, errors?: array}
     */
    public function createProduction(Contract $contract, string $token, ?\App\Models\User $user = null): array
    {
        $relationsToLoad = [
            'client',
            'vehicle.brand',
            'vehicle.model',
            'vehicle.energySource',
            'vehicle.vehicleUsage',
            'vehicle.vehicleType',
            'vehicle.vehicleGender',
            'vehicle.vehicleCategory',
            'company',
        ];
        if ($contract->is_double_cabine) {
            $relationsToLoad = array_merge($relationsToLoad, [
                'secondVehicle.brand',
                'secondVehicle.model',
                'secondVehicle.energySource',
                'secondVehicle.vehicleUsage',
                'secondVehicle.vehicleType',
                'secondVehicle.vehicleGender',
                'secondVehicle.vehicleCategory',
            ]);
        }
        $contract->load($relationsToLoad);

        $vehicle = $contract->vehicle;
        $client = $contract->client;
        $company = $contract->company;

        $organizationCode = $company && $company->code ? $company->code : 'ASACI_LUNAR';

        $numeroPolice = $contract->policy_number;
        if ($numeroPolice === null || $numeroPolice === '') {
            $numeroPolice = app(PolicyNumberService::class)->generate($company->code ?? null);
            $contract->update(['policy_number' => $numeroPolice]);
        }

        $typeSouscripteur = ($client->type ?? 'TAPP') === 'TAPM' ? 'TSPM' : 'TSPP';
        // RC déclarée = RC de la grille ; ASACI rejette si TTC <= RC : on bloque avant l'appel.
        $premiumGuard = app(ContractPremiumGuard::class);
        $premiumViolation = $premiumGuard->violation($contract);
        if ($premiumViolation !== null) {
            return [
                'success' => false,
                'errors' => [['title' => $premiumViolation, 'detail' => []]],
            ];
        }
        $primeTtc = $premiumGuard->declaredTtcAmount($contract);
        $primeRc = $premiumGuard->declaredRcAmount($contract);
        $primeNet = (int) ($contract->base_amount ?? 0) + $primeRc + (int) ($contract->defence_appeal_amount ?? 0) + (int) ($contract->person_transport_amount ?? 0) + (int) ($contract->accessory_amount ?? 0);

        $couleur = $this->couleurAttestationForContract($contract);
        $commonFields = [
            'TYPE_DE_SOUSCRIPTEUR' => $typeSouscripteur,
            'NOM_DU_SOUSCRIPTEUR' => $client ? ($client->full_name ?? '') : '',
            'ADRESSE_EMAIL_DU_SOUSCRIPTEUR' => $client ? ($client->email ?? '') : '',
            'NUMERO_DE_TELEPHONE_DU_SOUSCRIPTEUR' => $client ? ($client->phone ?? '') : '',
            'BOITE_POSTALE_DU_SOUSCRIPTEUR' => $client ? ($client->postal_address ?? $client->address ?? '') : '',
            'NOM_DE_L_ASSURE' => $client ? ($client->full_name ?? '') : '',
            'ADRESSE_EMAIL_DE_L_ASSURE' => $client ? ($client->email ?? '') : '',
            'TELEPHONE_MOBILE_DE_L_ASSURE' => $client ? ($client->phone ?? '') : '',
            'BOITE_POSTALE_DE_L_ASSURE' => $client ? ($client->postal_address ?? $client->address ?? '') : '',
            'PRIME_RC' => $primeRc,
            'PRIME_NET' => $primeNet,
            'PRIME_TTC' => $primeTtc,
            'NUMERO_DE_POLICE' => $numeroPolice,
            'DATE_D_EFFET_DU_CONTRAT' => $contract->start_date ? $contract->start_date->format('Y-m-d') : '',
            'DATE_D_ECHEANCE_DU_CONTRAT' => $contract->end_date ? $contract->end_date->format('Y-m-d') : '',
        ];

        $productions = [
            array_merge($commonFields, [
                'COULEUR_D_ATTESTATION_A_EDITER' => $couleur,
                'IMMATRICULATION_DU_VEHICULE' => $vehicle ? ($vehicle->registration_number ?? '') : '',
                'NUMERO_DE_CHASSIS_DU_VEHICULE' => $vehicle ? ($vehicle->chassis_number ?? '') : '',
                'GENRE_DU_VEHICULE' => $vehicle && $vehicle->vehicleGender && $vehicle->vehicleGender->code ? $vehicle->vehicleGender->code : 'GV01',
                'MARQUE_DU_VEHICULE' => $vehicle && $vehicle->brand ? substr(str_replace(' ', '', $vehicle->brand->name ?? ''), 0, 50) : '',
                'MODELE_DU_VEHICULE' => $vehicle && $vehicle->model ? substr(str_replace(' ', '', $vehicle->model->name ?? ''), 0, 50) : '',
                'CATEGORIE_DU_VEHICULE' => $vehicle && $vehicle->vehicleCategory && $vehicle->vehicleCategory->code ? $vehicle->vehicleCategory->code : '01',
                'TYPE_DU_VEHICULE' => $vehicle && $vehicle->vehicleType && $vehicle->vehicleType->code ? $vehicle->vehicleType->code : 'TV06',
                'ENERGIE_DU_VEHICULE' => $vehicle && $vehicle->energySource && $vehicle->energySource->code ? $vehicle->energySource->code : 'SEES',
                'NOMBRE_DE_PLACE_DU_VEHICULE' => (string) ($vehicle->seat_count ?? 5),
                'USAGE_DU_VEHICULE' => $vehicle && $vehicle->vehicleUsage && $vehicle->vehicleUsage->code ? $vehicle->vehicleUsage->code : 'UV05',
                'FISCAL_POWER' => (int) ($vehicle->fiscal_power ?? 0),
                'CYLENDER' => (string) ($vehicle->engine_capacity ?? ''),
            ]),
        ];

        // Double cabine : ajouter une seconde production pour le véhicule cabine
        if ($contract->is_double_cabine && $contract->secondVehicle) {
            $sv = $contract->secondVehicle;
            $productions[] = array_merge($commonFields, [
                'COULEUR_D_ATTESTATION_A_EDITER' => $couleur,
                'IMMATRICULATION_DU_VEHICULE' => $sv->registration_number ?? '',
                'NUMERO_DE_CHASSIS_DU_VEHICULE' => $sv->chassis_number ?? '',
                'GENRE_DU_VEHICULE' => $sv->vehicleGender?->code ?? 'GV01',
                'MARQUE_DU_VEHICULE' => $sv->brand ? substr(str_replace(' ', '', $sv->brand->name ?? ''), 0, 50) : '',
                'MODELE_DU_VEHICULE' => $sv->model ? substr(str_replace(' ', '', $sv->model->name ?? ''), 0, 50) : '',
                'CATEGORIE_DU_VEHICULE' => $sv->vehicleCategory?->code ?? '01',
                'TYPE_DU_VEHICULE' => $sv->vehicleType?->code ?? 'TV06',
                'ENERGIE_DU_VEHICULE' => $sv->energySource?->code ?? 'SEES',
                'NOMBRE_DE_PLACE_DU_VEHICULE' => (string) ($sv->seat_count ?? 5),
                'USAGE_DU_VEHICULE' => $sv->vehicleUsage?->code ?? 'UV05',
                'FISCAL_POWER' => (int) ($sv->fiscal_power ?? 0),
                'CYLENDER' => (string) ($sv->engine_capacity ?? ''),
            ]);
        }

        $officeCode = $user?->office_code
            ?: config('app.asaci_office_code', '')
            ?: $organizationCode;

        $payload = [
            'organization_code' => $organizationCode,
            'office_code' => $officeCode,
            'certificate_type' => 'cima',
            'productions' => $productions,
        ];

        $url = $this->baseUrl.'/productions';
        if ($this->baseUrl === '') {
            return [
                'success' => false,
                'errors' => [['title' => 'Configuration manquante : ASACI_CORE_URL.', 'detail' => []]],
            ];
        }

        $response = Http::timeout(self::HTTP_TIMEOUT)
            ->withHeaders([
                'Authorization' => 'Bearer '.$token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ])
            ->post($url, $payload);

        $rawBody = $response->body();
        $data = is_array($response->json()) ? $response->json() : [];

        $apiErrorMessage = $this->formatProductionApiErrors($data);

        if ($response->failed()) {
            Log::warning('ExternalService createProduction failed', [
                'payload' => $payload,
                'status' => $response->status(),
                'body' => $rawBody,
                'contract_id' => $contract->id,
            ]);
            return [
                'success' => false,
                'errors' => [[
                    'title' => $apiErrorMessage ?: ($data['message'] ?? 'Erreur lors de la génération de l\'attestation.'),
                    'detail' => $rawBody,
                ]],
            ];
        }

        if ($response->status() !== 201) {
            Log::warning('ExternalService createProduction status non 201', [
                'payload' => $payload,
                'status' => $response->status(),
                'raw_response' => $rawBody,
                'data' => $data,
                'contract_id' => $contract->id,
            ]);
            return [
                'success' => false,
                'errors' => [[
                    'title' => $apiErrorMessage ?: ($data['message'] ?? 'La plateforme a refusé la demande d\'attestation.'),
                    'detail' => $data,
                ]],
            ];
        }

        $responseData = $data['data'] ?? [];
        $certificates = $responseData['certificates'] ?? [];
        $firstCert = is_array($certificates) && isset($certificates[0]) ? $certificates[0] : null;
        $secondCert = is_array($certificates) && isset($certificates[1]) ? $certificates[1] : null;
        $numeroAttestation = $firstCert['reference'] ?? $responseData['reference'] ?? null;
        $lienPdf = $firstCert['download_link'] ?? $responseData['download_link'] ?? null;

        if (! $numeroAttestation || ! $lienPdf) {
            Log::warning('ExternalService createProduction: réponse sans numéro ou lien attestation', [
                'data' => $responseData,
                'contract_id' => $contract->id,
            ]);
            return [
                'success' => false,
                'errors' => [['title' => 'Réponse invalide : numéro ou lien d\'attestation manquant.', 'detail' => $responseData]],
            ];
        }

        $result = [
            'success' => true,
            'numero_attestation' => $numeroAttestation,
            'lien_pdf' => $lienPdf,
        ];

        if ($contract->is_double_cabine && $secondCert) {
            $result['second_numero_attestation'] = $secondCert['reference'] ?? null;
            $result['second_lien_pdf'] = $secondCert['download_link'] ?? null;
        }

        return $result;
    }

    /**
     * Auth the user
     *
     * @param  string  $email
     * @param  string  $password
     * @return array
     */
    public function auth($email, $password)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->post($this->baseUrl.'/auth/tokens', [
            'email' => $email,
            'password' => $password,
        ]);

        if (! $response->successful()) {
            Log::debug('ExternalService auth/tokens', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        }

        return $response->json();
    }

    public function getUser($token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/auth/user');

        if (! $response->successful()) {
            Log::warning('ExternalService auth/user échec', [
                'status' => $response->status(),
                'body' => $response->body(),
                'url' => $this->baseUrl.'/auth/user',
            ]);
        } else {
            Log::debug('ExternalService auth/user succès', ['body' => $response->json()]);
        }

        return $response->json();
    }

    public function relationnship($token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/auth/relationnship');

        return $response->json();
    }

    public function storeUser(array $data, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/users', $data);

        if ($response->failed()) {
            $body = $response->json();
            Log::warning('ExternalService::storeUser API error', [
                'status' => $response->status(),
                'request_payload' => array_diff_key($data, array_flip(['password'])),
                'response_body' => $body,
                'response_raw' => $response->body(),
            ]);
        }

        return $response->json();
    }

    public function getOffices(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/offices?per_page=10');

        return $response->json();
    }

    public function desactivateOffice(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/offices/'.$id.'/disable');

        return $response->json();
    }

    public function activateOffice(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/offices/'.$id.'/enable');

        return $response->json();
    }

    public function storeOffice(array $data, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/offices', $data);

        return $response->json();
    }

    public function getOfficeTypes(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/office-types');

        return $response->json();
    }

    public function getUsers(string $token, Request $request)
    {
        $queryParams = [];

        if ($request->has('per_page')) {
            $queryParams['per_page'] = $request->per_page;
        }
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/users?'.http_build_query($queryParams));

        return $response->json();
    }

    public function desactivateUser(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/users/'.$id.'/disable');

        return $response->json();
    }

    public function activateUser(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/users/'.$id.'/enable');

        return $response->json();
    }

    /**
     * Construit la plage printed_at pour l'API avec dates inclusives.
     * L'API semble utiliser : date_from incluse, date_to exclue (>= from, < to).
     * On ajoute 1 jour à date_to pour inclure la date de fin, sans modifier date_from.
     */
    public function buildPrintedAtInclusive(string $dateFrom, string $dateTo): string
    {
        $to = Carbon::parse($dateTo)->addDay()->format('Y-m-d');

        return $dateFrom . ',' . $to;
    }

    public function getCertificates(string $token, Request $request)
    {
        $queryParams = [];
        $queryParams['per_page'] = $request->integer('per_page', 10);

        if ($request->has('printed_at') && $request->printed_at !== null && $request->printed_at !== '') {
            $queryParams['printed_at'] = $request->printed_at;
        } elseif ($request->filled('date_from') && $request->filled('date_to')) {
            $queryParams['printed_at'] = $this->buildPrintedAtInclusive($request->date_from, $request->date_to);
        }

        if ($request->filled('cursor')) {
            $queryParams['cursor'] = $request->cursor;
        }

        if ($request->filled('search')) {
            $queryParams['search'] = $request->search;
        }

        $url = $this->baseUrl.'/certificates';
        if (! empty($queryParams)) {
            $url .= '?'.http_build_query($queryParams);
        }

        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($url);

        if ($response->failed()) {
            return [
                'errors' => [
                    [
                        'status' => $response->status(),
                        'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                        'detail' => $response->json()['errors'] ?? null,
                    ],
                ],
            ];
        }

        return $response->json();
    }

    /**
     * Récupère toutes les attestations pour un export (boucle sur la pagination cursor).
     *
     * @param  array{printed_at?: string, search?: string, per_page?: int}  $filters
     * @return array{data?: array<int, array>, errors?: array}
     */
    public function getCertificatesExport(string $token, array $filters = []): array
    {
        $baseParams = [];
        $baseParams['per_page'] = $filters['per_page'] ?? 1000;
        if (! empty($filters['printed_at'])) {
            $baseParams['printed_at'] = $filters['printed_at'];
        }
        if (! empty($filters['search'])) {
            $baseParams['search'] = $filters['search'];
        }

        $all = [];
        $nextCursor = isset($filters['cursor']) && $filters['cursor'] !== '' ? $filters['cursor'] : null;
        $nextUrl = null;
        $perPage = (int) $baseParams['per_page'];

        do {
            if ($nextUrl !== null) {
                $url = $nextUrl;
                $nextUrl = null;
            } else {
                $queryParams = $baseParams;
                if ($nextCursor !== null && $nextCursor !== '') {
                    $queryParams['cursor'] = $nextCursor;
                }
                $url = $this->baseUrl.'/certificates';
                if (! empty($queryParams)) {
                    $url .= '?'.http_build_query($queryParams);
                }
            }

            $response = Http::timeout(30)->withHeaders([
                'Authorization' => 'Bearer '.$token,
            ])->get($url);

            if ($response->failed()) {
                return [
                    'errors' => [
                        [
                            'status' => $response->status(),
                            'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                            'detail' => $response->json()['errors'] ?? null,
                        ],
                    ],
                ];
            }

            $data = $response->json();
            $chunk = isset($data['data']) && is_array($data['data']) ? $data['data'] : [];
            $all = array_merge($all, $chunk);

            $links = $data['links'] ?? [];
            $meta = $data['meta'] ?? [];

            $nextUrl = $links['next'] ?? null;
            $nextUrl = (is_string($nextUrl) && $nextUrl !== '') ? $nextUrl : null;

            $nextCursor = $meta['next_cursor'] ?? null;
            $nextCursor = ($nextCursor !== null && $nextCursor !== '') ? $nextCursor : null;

            $expectedTotal = isset($meta['total']) ? (int) $meta['total'] : null;
            if ($expectedTotal !== null && count($all) < $expectedTotal && $nextCursor === null && $nextUrl === null && count($chunk) >= $perPage) {
                Log::warning('ExternalService getCertificatesExport: pagination may be incomplete', [
                    'collected' => count($all),
                    'expected_total' => $expectedTotal,
                    'last_chunk_size' => count($chunk),
                ]);
            }
        } while ($nextCursor !== null || $nextUrl !== null);

        return ['data' => $all];
    }

    public function showCertificate(string $reference, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/certificates/'.$reference);

        if ($response->failed()) {
            return [
                'errors' => [
                    [
                        'status' => $response->status(),
                        'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                        'detail' => $response->json()['errors'] ?? null,
                    ],
                ],
            ];
        }

        return $response->json();
    }

    /**
     * Récupère le détail d'un certificat (GET /api/v1/certificates/{reference}).
     * La réponse contient notamment printed_certificate (URL du PDF ou contenu base64) pour afficher l'attestation.
     *
     * @param  string  $reference  Ex. ATD-B0E76B5C26
     * @return array{data?: array{printed_certificate?: string, reference?: string, ...}, errors?: array}
     */
    public function getCertificate(string $reference, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/certificates/'.$reference);



        if ($response->failed()) {
            return [
                'errors' => [
                    [
                        'status' => $response->status(),
                        'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                        'detail' => $response->json()['errors'] ?? null,
                    ],
                ],
            ];
        }

        return $response->json();
    }

    /**
     * Récupère le PDF d'affichage d'une attestation via GET /certificates/{reference} puis printed_certificate.
     * printed_certificate peut être : une URL du PDF (on la récupère avec le token), ou du base64.
     *
     * @param  string  $reference  Ex. ATD-B0E76B5C26
     * @param  string  $token
     * @return array{body: string, content_type: string}|array{errors: array}
     */
    public function getCertificatePrintedPdf(string $reference, string $token): array
    {
        $cert = $this->getCertificate($reference, $token);
        if (isset($cert['errors'])) {
            // Détail certificat en erreur : tenter quand même l'endpoint download
            $download = $this->downloadCertificate($reference, $token);
            if (! is_array($download) || ! isset($download['errors'])) {
                return [
                    'body' => $download->body(),
                    'content_type' => $download->headers()->get('Content-Type') ?? 'application/pdf',
                ];
            }
            return $cert;
        }

        $data = $cert['data'] ?? $cert;
        // Chercher printed_certificate au premier niveau ou dans data.attributes (JSON:API)
        $printed = $data['printed_certificate'] ?? $data['attributes']['printed_certificate'] ?? null;

        // printed_certificate peut être un objet { url, content, data, ... }
        if (is_array($printed)) {
            $printed = $printed['url'] ?? $printed['content'] ?? $printed['data'] ?? $printed['base64'] ?? null;
        }
        if (empty($printed) || ! is_string($printed)) {
            $download = $this->downloadCertificate($reference, $token);
            if (! is_array($download) || ! isset($download['errors'])) {
                return [
                    'body' => $download->body(),
                    'content_type' => $download->headers()->get('Content-Type') ?? 'application/pdf',
                ];
            }
            return [
                'errors' => [['title' => 'Attestation sans printed_certificate et téléchargement indisponible.', 'detail' => null]],
            ];
        }

        $printed = trim($printed);

        // URL du PDF (ex. renvoyée par l'API)
        if (str_starts_with($printed, 'http://') || str_starts_with($printed, 'https://')) {
            $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
                'Authorization' => 'Bearer '.$token,
            ])->get($printed);

            if ($response->failed()) {
                return [
                    'errors' => [
                        [
                            'title' => $response->json()['message'] ?? 'Impossible de récupérer le PDF imprimé.',
                            'detail' => null,
                        ],
                    ],
                ];
            }

            return [
                'body' => $response->body(),
                'content_type' => $response->header('Content-Type') ?: 'application/pdf',
            ];
        }

        // Contenu base64 : data URL (data:application/pdf;base64,... ou data:image/jpeg;base64,... etc.)
        $contentType = 'application/pdf';
        $base64 = $printed;
        if (preg_match('#^data:([^;]+);base64,(.+)$#s', $printed, $m)) {
            $contentType = trim($m[1]);
            $base64 = $m[2];
        }
        $base64 = preg_replace('#\s+#', '', $base64);
        $decoded = base64_decode($base64, true);
        if ($decoded === false || $decoded === '') {
            // Fallback : utiliser l'endpoint download pour récupérer le PDF
            $download = $this->downloadCertificate($reference, $token);
            if (is_array($download) && isset($download['errors'])) {
                return [
                    'errors' => [['title' => 'printed_certificate invalide et téléchargement indisponible.', 'detail' => null]],
                ];
            }

            return [
                'body' => $download->body(),
                'content_type' => $download->headers()->get('Content-Type') ?? 'application/pdf',
            ];
        }

        return [
            'body' => $decoded,
            'content_type' => $contentType,
        ];
    }

    /**
     * Type réel du document (magic bytes). Les attestations CIMA sont souvent un JPEG
     * déclaré en application/pdf, ce qui fait échouer le viewer Chrome.
     */
    public static function detectDocumentContentType(string $body, ?string $declared = null): string
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        if (str_starts_with($body, '%PDF')) {
            return 'application/pdf';
        }
        if (str_starts_with($body, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($body, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($body, 'GIF87a') || str_starts_with($body, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        $declared = strtolower(trim(explode(';', (string) $declared)[0]));
        if (str_starts_with($declared, 'image/')) {
            return $declared;
        }

        // Ne jamais faire confiance à application/pdf sans magic bytes %PDF :
        // Chrome affiche alors « Échec de chargement du document PDF ».
        return 'application/octet-stream';
    }

    /**
     * Récupère le PDF d'une attestation CEDEAO via l'API EATCI BNICB.
     * GET {eatci_cedeao_api_url}/api/v1/certificates/related/{reference}
     *
     * @param  string  $reference  Référence du certificat (ex. ATD-8A3272B348)
     * @return array{ok: true, response: \Illuminate\Http\Client\Response}|array{ok: false, message: string}|null  null si config absente
     */
    public function getCertificateRelatedCedeao(string $reference): ?array
    {
        $baseUrl = config('app.eatci_cedeao_api_url', '');
        if ($baseUrl === '') {
            return null;
        }

        $url = $baseUrl.'/api/v1/certificates/related/'.ltrim($reference, '/');
        $response = Http::timeout(self::HTTP_TIMEOUT)->get($url);

        if ($response->failed()) {
            $message = 'Service indisponible.';
            $json = $response->json();
            if (is_array($json) && ! empty($json['errors']) && is_array($json['errors'])) {
                $first = $json['errors'][0];
                $message = $first['detail'] ?? $first['title'] ?? $message;
            }
            Log::debug('EATCI CEDEAO getCertificateRelated failed', [
                'reference' => $reference,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return ['ok' => false, 'message' => $message];
        }

        return ['ok' => true, 'response' => $response];
    }

    /**
     * Carte brune CEDEAO liée à une attestation (service EATCI BNICB) : soit un lien direct, soit le fichier
     * (PDF, ou image quand le service renvoie le certificat imprimé en base64). Sinon, le message à afficher.
     *
     * @return array{url: ?string, body: ?string, type: ?string, extension: ?string, message: ?string}
     */
    public function cedeaoCard(string $reference): array
    {
        $failure = fn (string $message): array => ['url' => null, 'body' => null, 'type' => null, 'extension' => null, 'message' => $message];
        $cedeao = $this->getCertificateRelatedCedeao($reference);
        if ($cedeao === null) {
            return $failure('Carte brune CEDEAO indisponible : le service CEDEAO n’est pas configuré.');
        }
        if (($cedeao['ok'] ?? false) !== true) {
            return $failure($cedeao['message'] ?? 'Carte brune CEDEAO indisponible pour cette attestation.');
        }

        $response = $cedeao['response'];
        $type = (string) $response->header('Content-Type', '');
        if (! str_contains($type, 'json')) {
            if ($response->body() === '') {
                return $failure('Carte brune CEDEAO pas encore disponible pour cette attestation.');
            }
            $type = $type !== '' ? strtok($type, ';') : 'application/pdf';

            return ['url' => null, 'body' => $response->body(), 'type' => $type, 'extension' => str_starts_with($type, 'image/') ? substr($type, 6) : 'pdf', 'message' => null];
        }

        $body = $response->json();
        if (! is_array($body)) {
            return $failure('Réponse invalide du service CEDEAO.');
        }
        $data = $body['data'] ?? $body;
        $certificate = $data['certificate'] ?? [];
        $url = $data['download_link'] ?? $data['download_url'] ?? $certificate['download_link'] ?? $certificate['download_url']
            ?? $body['download_link'] ?? $body['download_url'] ?? null;
        if (is_string($url) && str_starts_with($url, 'http')) {
            return ['url' => $url, 'body' => null, 'type' => null, 'extension' => null, 'message' => null];
        }

        $printed = $data['printed_certificate'] ?? $body['printed_certificate'] ?? $data['data']['printed_certificate'] ?? null;
        if (is_string($printed) && $printed !== '') {
            $binary = base64_decode(preg_match('#^data:image/[^;]+;base64,(.+)$#s', $printed, $m) ? $m[1] : $printed, true);
            if ($binary !== false && $binary !== '') {
                $png = str_starts_with($printed, 'data:image/png') || str_starts_with($printed, 'iVBOR');

                return ['url' => null, 'body' => $binary, 'type' => $png ? 'image/png' : 'image/jpeg', 'extension' => $png ? 'png' : 'jpg', 'message' => null];
            }
        }

        return $failure('Carte brune CEDEAO pas encore disponible pour cette attestation.');
    }

    /**
     * Retourne l'URL directe de téléchargement EATCI pour une attestation CEDEAO, si l'API la fournit.
     * En cas d'échec (ex. 404), retourne le message d'erreur pour l'afficher à l'utilisateur.
     *
     * @return array{url: string|null, message: string|null}
     */
    public function getCertificateDownloadUrlCedeao(string $reference): array
    {
        $cedeao = $this->getCertificateRelatedCedeao($reference);
        if ($cedeao === null) {
            return ['url' => null, 'message' => 'Téléchargement indisponible (service non configuré).'];
        }
        if (($cedeao['ok'] ?? false) !== true) {
            return ['url' => null, 'message' => $cedeao['message'] ?? 'Téléchargement indisponible pour cette attestation.'];
        }

        $res = $cedeao['response'];
        $contentType = $res->header('Content-Type', '');
        if (! str_contains($contentType, 'application/json')) {
            return ['url' => null, 'message' => null];
        }

        $body = $res->json();
        if (! is_array($body)) {
            return ['url' => null, 'message' => null];
        }

        $data = $body['data'] ?? $body;
        $cert = $data['certificate'] ?? [];
        $directUrl = $data['download_link'] ?? $data['download_url'] ?? $data['pdf_url']
            ?? $cert['download_link'] ?? $cert['download_url'] ?? $cert['pdf_url']
            ?? $body['download_link'] ?? $body['download_url'] ?? null;
        if ($directUrl && is_string($directUrl) && str_starts_with($directUrl, 'http')) {
            return ['url' => $directUrl, 'message' => null];
        }

        // Construire l'URL si on a une signature dans la réponse
        $baseUrl = rtrim(config('app.eatci_cedeao_api_url', ''), '/');
        if ($baseUrl !== '') {
            $signature = $data['signature'] ?? $data['download_signature'] ?? $cert['signature'] ?? $cert['download_signature'] ?? $body['signature'] ?? null;
            if ($signature && is_string($signature)) {
                return ['url' => $baseUrl.'/api/v1/certificates/'.ltrim($reference, '/').'/download?signature='.rawurlencode($signature), 'message' => null];
            }
        }

        return ['url' => null, 'message' => null];
    }

    /**
     * Télécharge le PDF d'un certificat depuis l'API externe (GET /certificates/{reference}/download).
     *
     * @param  string  $reference
     * @param  string  $token
     * @return array|\Illuminate\Http\Response
     */
    public function downloadCertificate(string $reference, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/certificates/'.$reference.'/download');

        if ($response->failed()) {
            return [
                'errors' => [
                    [
                        'status' => $response->status(),
                        'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                        'detail' => $response->json()['errors'] ?? null,
                    ],
                ],
            ];
        }

        return $response;
    }

    public function getTransactions(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/transactions?per_page=100');

        return $response->json();
    }

    public function cancelTransaction(string $reference, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/transactions/'.$reference.'/cancel');

        return $response->json();
    }

    public function getStockUsage(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/transactions/statistics/usage');

        return $response->json();
    }

    public function getOfficesDashboard(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/dashboard/offices');

        return $response->json();
    }

    public function getRelationships(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/relationships');


        return $response->json();
    }

    public function getCertificatesTypes(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/certificate-types');

        return $response->json();
    }

    public function getCertificatesStatistics(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/certificates/statistics/usage');

        if ($response->failed()) {
            return [
                'errors' => [
                    [
                        'status' => $response->status(),
                        'title' => $response->json()['message'] ?? 'Oops. Something went wrong. Please try again or contact support',
                        'detail' => $response->json()['errors'] ?? null,
                    ],
                ],
            ];
        }

        return $response->json();
    }

    public function storeTransaction(array $data, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->post($this->baseUrl.'/transactions', $data);

        return $response->json();
    }

    public function getStatistics(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/users/statistic');

        return $response->json();
    }

    public function getProductions(string $token, Request $request)
    {
        $queryParams = [];

        if ($request->has('per_page')) {
            $queryParams['per_page'] = $request->per_page;
        }

        if ($request->has('from') && $request->from !== null && $request->from !== '') {
            $queryParams['from'] = $request->from;
        }

        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/productions?'.http_build_query($queryParams));

        return $response->json();
    }

    public function showOffice(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/offices/'.$id);

        return $response->json();
    }

    public function showUser(string $id, string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/users/'.$id);

        return $response->json();
    }

    public function updateUser(string $id, string $token, array $data)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post($this->baseUrl.'/users/'.$id, $data);

        return $response->json();
    }

    public function updateOffice(string $id, string $token, array $data)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->put($this->baseUrl.'/offices/'.$id, $data);

        return $response->json();
    }

    public function getRoles(string $token)
    {
        $response = Http::timeout(self::HTTP_TIMEOUT)->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->get($this->baseUrl.'/roles');


        return $response->json();
    }
}
