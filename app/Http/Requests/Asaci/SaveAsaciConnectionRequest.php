<?php

namespace App\Http\Requests\Asaci;

use App\Models\AsaciConnection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Accès du cabinet à la plateforme ASACI. Un secret laissé vide reprend celui de la connexion en vigueur.
 */
class SaveAsaciConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->canManageAsaciConnection();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'base_url' => rtrim(trim((string) $this->input('base_url')), '/'),
            ...collect(['workspace', 'broker_code', 'api_key', 'email'])
                ->mapWithKeys(fn (string $field): array => [$field => filled($this->input($field)) ? trim((string) $this->input($field)) : null])
                ->all(),
        ]);
    }

    public function rules(): array
    {
        $current = AsaciConnection::current();
        $usesApiKey = $this->input('mode') === 'api_key';

        return [
            'mode' => ['required', Rule::in(['api_key', 'account'])],
            'base_url' => ['required', 'string', 'max:255', 'url:https'],
            'workspace' => ['required', 'string', 'max:100'],
            'broker_code' => [Rule::requiredIf($usesApiKey), 'nullable', 'string', 'max:100'],
            'api_key' => [Rule::requiredIf($usesApiKey), 'nullable', 'string', 'max:255'],
            'api_secret' => [Rule::requiredIf($usesApiKey && blank($current?->api_secret)), 'nullable', 'string', 'max:500'],
            'email' => [Rule::requiredIf(! $usesApiKey), 'nullable', 'email', 'max:255'],
            'password' => [Rule::requiredIf(! $usesApiKey && blank($current?->password)), 'nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Ce champ est obligatoire.',
            'base_url.url' => 'Indiquez une adresse https valide.',
            'email.email' => 'Adresse e-mail invalide.',
        ];
    }

    /** Connexion à éprouver, pas encore enregistrée : seuls les identifiants du mode choisi sont gardés. */
    public function connection(): AsaciConnection
    {
        $current = AsaciConnection::current();
        $data = $this->validated();
        $usesApiKey = $data['mode'] === 'api_key';

        return new AsaciConnection([
            'base_url' => $data['base_url'],
            'workspace' => $data['workspace'],
            'broker_code' => $data['broker_code'] ?? null,
            'api_key' => $usesApiKey ? $data['api_key'] : null,
            'api_secret' => $usesApiKey ? ($data['api_secret'] ?? $current?->api_secret) : null,
            'email' => $usesApiKey ? null : $data['email'],
            'password' => $usesApiKey ? null : ($data['password'] ?? $current?->password),
        ]);
    }
}
