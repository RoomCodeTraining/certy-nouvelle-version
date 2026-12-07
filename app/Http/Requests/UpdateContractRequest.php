<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'exists:clients,id'],
            'vehicle_id' => ['required', 'exists:vehicles,id'],
            'is_double_cabine' => ['nullable', 'boolean'],
            'second_vehicle_id' => $this->boolean('is_double_cabine')
                ? ['required', 'exists:vehicles,id', 'different:vehicle_id']
                : ['nullable', 'exists:vehicles,id'],
            'company_id' => ['required', 'exists:companies,id'],
            'contract_type' => ['required', 'string', 'in:VP,TPC,TPM,TWO_WHEELER'],
            'status' => ['nullable', 'string', 'in:draft,validated,active,cancelled,expired'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'reduction_amount' => ['nullable', 'integer', 'min:0'],
            'reduction_bns' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reduction_on_commission' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reduction_on_profession_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reduction_on_profession_amount' => ['nullable', 'integer', 'min:0'],
            'socio_professional_category' => ['nullable', 'string', Rule::in(array_keys(\App\Models\Contract::SOCIO_PROFESSIONAL_CATEGORIES))],
            'claim_free_years' => ['nullable', 'integer', 'min:0', 'max:99'],
            'company_accessory' => ['nullable', 'integer', 'min:0'],
            'agency_accessory' => ['nullable', 'integer', 'min:0'],
            'commission_amount' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
