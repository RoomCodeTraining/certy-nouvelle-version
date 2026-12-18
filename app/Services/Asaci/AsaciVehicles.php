<?php

namespace App\Services\Asaci;

use App\Models\Company;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;

/**
 * Véhicule identifié par la plateforme ASACI : par immatriculation, par lecture de la carte grise ou par saisie.
 *
 * @phpstan-type VehicleFields array{asaci_id: string, registration: string, make: string, model: string, chassis_number: ?string, fiscal_power: ?int, engine_capacity: ?int, energy: ?string, usage: ?string, category_code: ?string, category_label: ?string, first_registration_date: ?string}
 */
class AsaciVehicles
{
    public function __construct(private AsaciClient $client, private AsaciCatalog $catalog) {}

    /** Forme de comparaison : sans espaces, tirets ni points (« AB-376-EA-01 » = « AB 376 EA 01 »). */
    public static function registrationKey(?string $registration): string
    {
        return (string) preg_replace('/[\s.\-]+/u', '', mb_strtoupper((string) $registration));
    }

    /**
     * @return VehicleFields
     *
     * @throws AsaciException
     */
    public function find(Company $company, string $registration): array
    {
        try {
            return self::fields($this->client->forCompany($company)->vehicleByRegistration(self::registrationKey($registration)), 'Véhicule introuvable.');
        } catch (AsaciException $exception) {
            // Un véhicule inconnu répond 404 : ce n'est pas une panne.
            throw $exception->response()?->status() === 404
                ? AsaciException::refused('Véhicule inconnu de la plateforme ASACI : envoyez la carte grise ou saisissez-le.')
                : $exception;
        }
    }

    /**
     * @return VehicleFields
     *
     * @throws AsaciException
     */
    public function scan(Company $company, UploadedFile $front, ?UploadedFile $back = null): array
    {
        $vehicle = $this->client->forCompany($company)->scanRegistrationCard($front, $back);

        return self::fields(isset($vehicle['id']) ? $vehicle : (array) ($vehicle['vehicle'] ?? []), 'La carte grise n’a pas pu être lue entièrement. Reprenez une photo nette du recto et du verso.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return VehicleFields
     *
     * @throws AsaciException
     */
    public function create(Company $company, array $input): array
    {
        $client = $this->client->forCompany($company);
        $link = $this->catalog->brokerLink($company);

        $created = $client->createVehicle(array_filter([
            'registrationNumber' => self::registrationKey($input['registration_number']),
            'chassisNumber' => $input['chassis_number'] ?? null,
            'brandId' => $input['brand_id'],
            'modelId' => $input['model_id'] ?? null,
            'modelText' => $input['model_text'] ?? null,
            'energyId' => $input['energy_id'],
            'vehicleTypeId' => $input['vehicle_type_id'],
            'vehicleCategoryId' => $input['vehicle_category_id'],
            'usageId' => $input['usage_id'],
            'genderId' => $input['gender_id'],
            'circulationCityId' => $input['circulation_city_id'],
            'horsepower' => isset($input['horsepower']) ? (int) $input['horsepower'] : null,
            'engineDisplacementCc' => (int) $input['engine_displacement_cc'],
            'numberOfSeats' => (int) $input['number_of_seats'],
            'payloadTons' => (float) $input['payload_tons'],
            'firstRegistrationDate' => $input['first_registration_date'],
            'newValue' => (int) $input['new_value'],
            'marketValue' => isset($input['market_value']) ? (int) $input['market_value'] : null,
        ], fn (mixed $value): bool => $value !== null && $value !== ''), (string) ($link['broker']['id'] ?? $link['brokerId'] ?? ''), (string) ($link['company']['id'] ?? $link['companyId'] ?? ''));

        $vehicle = isset($created['id']) ? $created : (array) ($created['vehicle'] ?? $created['data'] ?? []);

        // Réponse incomplète : le véhicule complet est relu par son identifiant.
        if (isset($vehicle['id']) && ! isset($vehicle['registrationNumber'])) {
            $vehicle = $client->vehicle((string) $vehicle['id']);
        }

        return self::fields($vehicle, AsaciException::UNAVAILABLE);
    }

    /**
     * Catégorie prévue pour ce véhicule et ce type d'assuré : un véhicule de tourisme relève de la catégorie 01
     * pour une personne physique et 12 pour une personne morale. Null si la plateforme n'en prévoit pas.
     *
     * @return array{id: string, code: string, name: string}|null
     *
     * @throws AsaciException
     */
    public function expectedCategory(array $vehicle, bool $isBusiness): ?array
    {
        $references = $this->catalog->vehicleReferences();
        $code = collect($references['combinations'])->first(fn (array $combination): bool => $combination['usage'] === ($vehicle['usage']['usageCode'] ?? null)
            && $combination['type'] === ($vehicle['vehicleType']['typeCode'] ?? null)
            && $combination['gender'] === ($vehicle['vehicleGender']['genderCode'] ?? null)
            && in_array($combination['person_type'], [null, $isBusiness ? 'MORALE' : 'PHYSIQUE'], true))['category'] ?? null;

        return collect($references['categories'])->firstWhere('code', $code);
    }

    /**
     * Met la catégorie du véhicule en accord avec l'assuré (01 ↔ 12), avant la proposition. Les autres
     * catégories ne dépendent pas de l'assuré et restent telles quelles.
     *
     * @throws AsaciException
     */
    public function alignCategory(Company $company, string $vehicleId, bool $isBusiness): string
    {
        $client = $this->client->forCompany($company);
        $vehicle = $client->vehicle($vehicleId);
        $current = (string) ($vehicle['vehicleCategory']['categoryCode'] ?? '');

        if ($current !== ($isBusiness ? '01' : '12')) {
            return $current;
        }

        $category = $this->expectedCategory($vehicle, $isBusiness);

        if ($category === null) {
            throw AsaciException::refused('Plateforme ASACI : aucune catégorie n’est prévue pour cet assuré avec l’usage, le type et le genre de ce véhicule.');
        }

        if ($category['code'] === $current) {
            return $current;
        }

        // La plateforme attend la fiche complète : seule la catégorie change.
        $client->updateVehicle($vehicleId, array_filter([
            ...Arr::only($vehicle, [
                'registrationNumber', 'chassisNumber', 'modelText', 'horsepower', 'engineDisplacementCc', 'numberOfSeats', 'numberOfCard', 'mileage',
                'emptyWeightTons', 'payloadTons', 'grossVehicleWeightTons', 'firstRegistrationDate', 'manufactureYear', 'newValue', 'marketValue',
                'hasGps', 'hasTrailer', 'hasRoadTractor', 'baseCategory', 'hasDualControl', 'isTandem',
            ]),
            'brandId' => $vehicle['brand']['id'] ?? null,
            'modelId' => $vehicle['model']['id'] ?? null,
            'energyId' => $vehicle['energy']['id'] ?? null,
            'vehicleTypeId' => $vehicle['vehicleType']['id'] ?? null,
            'vehicleCategoryId' => $category['id'],
            'usageId' => $vehicle['usage']['id'] ?? null,
            'genderId' => $vehicle['vehicleGender']['id'] ?? null,
            'circulationCityId' => $vehicle['circulationCity']['id'] ?? null,
            'zoneId' => $vehicle['zone']['id'] ?? null,
        ], fn (mixed $value): bool => $value !== null && $value !== ''));

        if (($client->vehicle($vehicleId)['vehicleCategory']['categoryCode'] ?? null) !== $category['code']) {
            throw AsaciException::refused("Plateforme ASACI : la catégorie du véhicule n’a pas pu passer en {$category['code']}.");
        }

        return $category['code'];
    }

    /**
     * @param  array<string, mixed>  $vehicle
     * @return VehicleFields
     *
     * @throws AsaciException
     */
    public static function fields(array $vehicle, string $missing): array
    {
        if (blank($vehicle['id'] ?? null)) {
            throw new AsaciException($missing);
        }

        return [
            'asaci_id' => (string) $vehicle['id'],
            'registration' => (string) ($vehicle['registrationNumber'] ?? ''),
            'make' => (string) ($vehicle['brand']['brandLabel'] ?? $vehicle['brandText'] ?? 'Inconnue'),
            'model' => (string) ($vehicle['model']['modelLabel'] ?? $vehicle['modelText'] ?? '—'),
            'chassis_number' => $vehicle['chassisNumber'] ?? null,
            'fiscal_power' => isset($vehicle['horsepower']) ? (int) $vehicle['horsepower'] : null,
            'engine_capacity' => isset($vehicle['engineDisplacementCc']) ? (int) $vehicle['engineDisplacementCc'] : null,
            'energy' => $vehicle['energy']['energyLabel'] ?? null,
            'usage' => $vehicle['usage']['usageLabel'] ?? null,
            'category_code' => $vehicle['vehicleCategory']['categoryCode'] ?? null,
            'category_label' => $vehicle['vehicleCategory']['categoryLabel'] ?? null,
            'first_registration_date' => isset($vehicle['firstRegistrationDate']) ? substr((string) $vehicle['firstRegistrationDate'], 0, 10) : null,
        ];
    }
}
