<?php

namespace App\Http\Requests\Asaci;

use App\Models\Client;
use App\Models\Contract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Affaire nouvelle : compagnie, période, assuré (client existant ou nouveau) et véhicule identifié par ASACI.
 */
class StoreNewBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', Rule::exists('companies', 'id')->whereNotNull('asaci_code')],
            'effective_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'duration_months' => ['required', 'integer', 'between:1,12'],
            'parent_id' => ['nullable', 'integer'],
            'client_id' => ['nullable', 'integer'],
            'replaces' => ['nullable', 'integer'],
            // Suite choisie après le véhicule : simuler les garanties, ou créer la proposition et la valider.
            'next' => ['nullable', Rule::in(['simulation', 'proposal'])],
            ...self::insuredRules(),
            'vehicle.asaci_id' => ['required', 'string', 'max:64'],
            'vehicle.registration' => ['nullable', 'string', 'max:30'],
            'vehicle.make' => ['nullable', 'string', 'max:100'],
            'vehicle.model' => ['nullable', 'string', 'max:100'],
            'vehicle.fiscal_power' => ['nullable', 'integer'],
            'vehicle.engine_capacity' => ['nullable', 'integer'],
            'vehicle.energy' => ['nullable', 'string', 'max:60'],
            'vehicle.usage' => ['nullable', 'string', 'max:150'],
            'vehicle.category_code' => ['nullable', 'string', 'max:10'],
            'vehicle.category_label' => ['nullable', 'string', 'max:150'],
        ];
    }

    /** Assuré tel que la plateforme ASACI l'attend ; commun au changement d'assuré. */
    public static function insuredRules(): array
    {
        return [
            'insured.type' => ['required', Rule::in([Client::TYPE_TAPP, Client::TYPE_TAPM])],
            'insured.last_name' => ['required', 'string', 'min:2', 'max:150'],
            'insured.first_name' => ['nullable', 'string', 'max:100'],
            'insured.phone' => ['required', 'string', 'max:32', 'regex:/^(?:\D*\d){10,}\D*$/'],
            'insured.email' => ['nullable', 'email', 'max:255'],
            'insured.id_number' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return [
            'company_id.required' => 'Choisissez la compagnie.',
            'company_id.exists' => 'Cette compagnie n’est pas ouverte sur la plateforme ASACI.',
            'effective_date.required' => 'Indiquez la date d’effet.',
            'effective_date.after_or_equal' => 'La date d’effet ne peut pas être antérieure à aujourd’hui.',
            'effective_date.before_or_equal' => 'La date d’effet ne peut pas dépasser un an.',
            'duration_months.required' => 'Choisissez la durée.',
            'insured.last_name.required' => 'Le nom est obligatoire.',
            'insured.phone.required' => 'Le téléphone est obligatoire.',
            'insured.phone.regex' => 'Numéro invalide : 10 chiffres minimum.',
            'insured.email.email' => 'Adresse e-mail invalide.',
            'vehicle.asaci_id.required' => 'Identifiez le véhicule avant de continuer.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $user = $this->user();

            if ($this->filled('client_id') && ! Client::accessibleBy($user)->whereKey($this->input('client_id'))->exists()) {
                $validator->errors()->add('client_id', 'Client introuvable.');
            }

            if ($this->filled('parent_id') && ! Contract::accessibleBy($user)->whereKey($this->input('parent_id'))->exists()) {
                $validator->errors()->add('parent_id', 'Contrat à renouveler introuvable.');
            }
        }];
    }
}
