<?php

namespace App\Http\Requests\Asaci;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Véhicule saisi à la main, quand ni l'immatriculation ni la carte grise ne l'identifient.
 */
class CreateVehicleRequest extends FormRequest
{
    /** Champs de la plateforme → champs du formulaire, pour afficher ses refus au bon endroit. */
    public const PLATFORM_FIELDS = [
        'registrationNumber' => 'registration_number',
        'chassisNumber' => 'chassis_number',
        'brandId' => 'brand_id',
        'modelId' => 'model_id',
        'energyId' => 'energy_id',
        'vehicleTypeId' => 'vehicle_type_id',
        'vehicleCategoryId' => 'vehicle_category_id',
        'usageId' => 'usage_id',
        'genderId' => 'gender_id',
        'circulationCityId' => 'circulation_city_id',
        'horsepower' => 'horsepower',
        'numberOfSeats' => 'number_of_seats',
        'payloadTons' => 'payload_tons',
        'firstRegistrationDate' => 'first_registration_date',
        'newValue' => 'new_value',
        'marketValue' => 'market_value',
        'engineDisplacementCc' => 'engine_displacement_cc',
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'registration_number' => mb_strtoupper(trim((string) $this->input('registration_number'))),
            'chassis_number' => filled($this->input('chassis_number')) ? mb_strtoupper(trim((string) $this->input('chassis_number'))) : null,
        ]);
    }

    public function rules(): array
    {
        $id = ['required', 'string', 'max:64'];

        return [
            'company_id' => ['required', Rule::exists('companies', 'id')->whereNotNull('asaci_code')],
            'registration_number' => ['required', 'string', 'max:20'],
            'chassis_number' => ['nullable', 'string', 'regex:/^[A-HJ-NPR-Z0-9]{10,17}$/'],
            'brand_id' => $id,
            'model_id' => ['nullable', 'string', 'max:64'],
            'model_text' => ['nullable', 'string', 'max:60', 'required_without:model_id'],
            'energy_id' => $id,
            'usage_id' => $id,
            'vehicle_type_id' => $id,
            'gender_id' => $id,
            'vehicle_category_id' => $id,
            'circulation_city_id' => $id,
            'horsepower' => ['nullable', 'integer', 'between:1,99'],
            'engine_displacement_cc' => ['required', 'integer', 'between:1,100000'],
            'number_of_seats' => ['required', 'integer', 'between:1,100'],
            'payload_tons' => ['required', 'numeric', 'between:0,100'],
            'first_registration_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'new_value' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'market_value' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Ce champ est obligatoire.',
            'company_id.required' => 'Choisissez d’abord la compagnie.',
            'model_text.required_without' => 'Choisissez ou saisissez le modèle.',
            'chassis_number.regex' => '10 à 17 lettres ou chiffres, sans I, O ni Q.',
            'vehicle_category_id.required' => 'Aucune catégorie pour cet usage, ce type et ce genre.',
            'engine_displacement_cc.between' => 'Indiquez une cylindrée comprise entre 1 et 100 000 cm³.',
            'between' => 'Valeur comprise entre :min et :max.',
            'integer' => 'Indiquez un nombre entier.',
            'first_registration_date.before_or_equal' => 'Cette date ne peut pas être dans le futur.',
        ];
    }
}
