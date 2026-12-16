<?php

namespace App\Http\Requests\Asaci;

use App\Enums\EndorsementTypeEnum;
use App\Services\Asaci\AsaciVehicles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Avenant sur un contrat rattaché à la plateforme ASACI ; les champs dépendent du type.
 */
class StoreEndorsementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function type(): ?EndorsementTypeEnum
    {
        return EndorsementTypeEnum::tryFrom((string) $this->input('type'));
    }

    public function rules(): array
    {
        $date = ['required', 'date_format:Y-m-d'];
        $reason = ['required', 'string', 'max:150'];

        return [
            'type' => ['required', Rule::enum(EndorsementTypeEnum::class)],
            ...match ($this->type()) {
                EndorsementTypeEnum::RegistrationChange => [
                    'new_registration' => ['required', 'string', 'max:20'],
                    'card' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
                    'effective_date' => [...$date, 'after_or_equal:today'],
                    'reason' => $reason,
                ],
                EndorsementTypeEnum::InsuredChange => ['reason' => $reason, ...StoreNewBusinessRequest::insuredRules()],
                EndorsementTypeEnum::Suspension, EndorsementTypeEnum::Termination => ['effective_date' => [...$date, 'after_or_equal:today'], 'reason' => $reason],
                EndorsementTypeEnum::Reinstatement => [
                    'mode' => ['required', Rule::in(['normal', 'extension', 'refund'])],
                    // Avec report de l'échéance, la plateforme refuse une reprise dans le futur.
                    'effective_date' => [...$date, ...($this->input('mode') === 'extension' ? ['before_or_equal:today'] : [])],
                ],
                EndorsementTypeEnum::Renewal => ['duration_months' => ['required', 'integer', 'between:1,12'], 'effective_date' => [...$date, 'after_or_equal:today']],
                EndorsementTypeEnum::Extension => ['duration_months' => ['required', 'integer', 'between:1,12']],
                EndorsementTypeEnum::CancellationRequest => ['reason' => $reason],
                null => [],
            },
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'Choisissez l’avenant.',
            'new_registration.required' => 'Indiquez la nouvelle immatriculation.',
            'card.required' => 'Joignez la nouvelle carte grise.',
            'card.mimes' => 'La carte grise doit être un fichier PDF, JPG ou PNG.',
            'card.max' => 'La carte grise ne doit pas dépasser 5 Mo.',
            'effective_date.required' => 'Indiquez la date d’effet.',
            'effective_date.after_or_equal' => 'La date d’effet ne peut pas être antérieure à aujourd’hui.',
            'effective_date.before_or_equal' => 'Avec report de l’échéance, la reprise ne peut pas être dans le futur.',
            'reason.required' => 'Choisissez le motif.',
            'mode.required' => 'Choisissez le mode de remise en vigueur.',
            'duration_months.required' => 'Choisissez la durée.',
            'insured.last_name.required' => 'Le nom est obligatoire.',
            'insured.phone.required' => 'Le téléphone est obligatoire.',
            'insured.phone.regex' => 'Numéro invalide : 10 chiffres minimum.',
            'insured.email.email' => 'Adresse e-mail invalide.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $contract = $this->route('contract');

            if ($this->type() === EndorsementTypeEnum::RegistrationChange && $this->filled('new_registration')
                && AsaciVehicles::registrationKey($this->input('new_registration')) === AsaciVehicles::registrationKey($contract->vehicle?->registration_number)) {
                $validator->errors()->add('new_registration', 'La nouvelle immatriculation est identique à l’actuelle.');
            }

            if ($this->type() === EndorsementTypeEnum::Renewal && $contract->end_date && $this->filled('effective_date') && $this->input('effective_date') <= $contract->end_date->toDateString()) {
                $validator->errors()->add('effective_date', 'Le renouvellement commence après l’échéance du contrat ('.$contract->end_date->format('d/m/Y').').');
            }
        }];
    }

    /**
     * Saisie conservée sur la demande, avec la situation du contrat avant l'avenant.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        $contract = $this->route('contract');

        return array_filter([
            ...$this->safe()->except(['type', 'card']),
            'effective_date' => $this->validated('effective_date') ?? today()->toDateString(),
            'new_registration' => $this->filled('new_registration') ? mb_strtoupper(trim((string) $this->input('new_registration'))) : null,
            'previous_registration' => $contract->vehicle?->registration_number,
            'previous_insured' => $contract->client?->full_name,
        ], fn (mixed $value): bool => $value !== null);
    }
}
