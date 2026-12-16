<?php

namespace App\Http\Controllers\Asaci;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asaci\CreateVehicleRequest;
use App\Http\Requests\Asaci\StoreNewBusinessRequest;
use App\Models\AsaciRequest;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Vehicle;
use App\Services\Asaci\AsaciCatalog;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciException;
use App\Services\Asaci\AsaciRequests;
use App\Services\Asaci\AsaciVehicles;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Parcours « Nouvelle affaire » : une page de saisie, puis le suivi de la demande.
 */
class NewBusinessController extends Controller
{
    public function create(Request $request, AsaciCatalog $catalog): Response
    {
        $user = $request->user();

        return Inertia::render('Contracts/Create', [
            'platform' => fn (): array => $this->platform($catalog),
            'clients' => fn () => Client::accessibleBy($user)
                ->with('vehicles:id,client_id,registration_number')
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'phone', 'email', 'type_assure']),
            'initial' => fn (): array => $this->initial($request),
            'vehicle' => fn () => $request->session()->get('asaci_vehicle'),
            // Listes volumineuses : demandées seulement pour une saisie manuelle.
            'vehicleReferences' => Inertia::optional(fn (): ?array => $this->orNull(fn (): array => $catalog->vehicleReferences())),
        ]);
    }

    public function store(StoreNewBusinessRequest $request, AsaciRequests $requests): RedirectResponse
    {
        $asaciRequest = DB::transaction(function () use ($request): AsaciRequest {
            $user = $request->user();
            $data = $request->validated();
            $insured = $data['insured'];
            $client = $request->filled('client_id')
                ? Client::accessibleBy($user)->findOrFail($data['client_id'])
                : Client::query()->create([
                    'reference' => Client::generateUniqueReference(),
                    'organization_id' => $user->currentOrganization()->id,
                    'owner_id' => $user->id,
                    'full_name' => trim($insured['last_name'].' '.($insured['first_name'] ?? '')),
                ]);
            // Les coordonnées saisies pour ASACI complètent la fiche du client.
            $client->update(['phone' => $insured['phone'], 'email' => $insured['email'] ?? $client->email, 'type_assure' => $insured['type']]);

            return AsaciRequest::query()->create([
                'reference' => AsaciRequest::generateUniqueReference(),
                'kind' => AsaciRequest::KIND_NEW_BUSINESS,
                'status' => AsaciRequest::STATUS_DRAFT,
                'organization_id' => $client->organization_id,
                'created_by_id' => $user->id,
                'company_id' => $data['company_id'],
                'client_id' => $client->id,
                'parent_contract_id' => $data['parent_id'] ?? null,
                'details' => [
                    'effective_date' => $data['effective_date'],
                    'duration_months' => (int) $data['duration_months'],
                    'insured' => $insured,
                    'vehicle' => $data['vehicle'],
                ],
            ]);
        });

        // La saisie corrigée remplace la demande d'origine.
        if ($request->filled('replaces') && ($previous = $this->editable($request, $request->integer('replaces'))) !== null) {
            $requests->abandon($previous);
        }

        $requests->quote($asaciRequest);

        return redirect()->route('asaci-requests.show', $asaciRequest);
    }

    public function findVehicle(Request $request, AsaciVehicles $vehicles): RedirectResponse
    {
        $data = $request->validate(
            ['registration' => ['required', 'string', 'max:20'], 'company_id' => $this->companyRule()],
            ['registration.required' => 'Indiquez l’immatriculation.', 'company_id.required' => 'Choisissez d’abord la compagnie.'],
        );

        return $this->identified('registration', fn (): array => $vehicles->find(Company::findOrFail($data['company_id']), $data['registration']));
    }

    public function scanVehicle(Request $request, AsaciVehicles $vehicles): RedirectResponse
    {
        $file = ['file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'];
        $data = $request->validate(
            ['front' => ['required', ...$file], 'back' => ['nullable', ...$file], 'company_id' => $this->companyRule()],
            ['front.required' => 'Joignez le recto de la carte grise.', 'mimes' => 'Le fichier doit être une image JPG, PNG ou un PDF.', 'max' => 'Le fichier ne doit pas dépasser 10 Mo.', 'company_id.required' => 'Choisissez d’abord la compagnie.'],
        );

        return $this->identified('front', fn (): array => $vehicles->scan(Company::findOrFail($data['company_id']), $request->file('front'), $request->file('back')));
    }

    public function createVehicle(CreateVehicleRequest $request, AsaciVehicles $vehicles): RedirectResponse
    {
        return $this->identified('vehicle_form', fn (): array => $vehicles->create(Company::findOrFail($request->validated('company_id')), $request->validated()));
    }

    /**
     * Le véhicule reconnu revient à la page ; un refus de la plateforme s'affiche sous le champ concerné.
     */
    private function identified(string $field, Closure $identify): RedirectResponse
    {
        try {
            return back()->with('asaci_vehicle', $identify());
        } catch (AsaciException $exception) {
            $fields = collect($exception->violations)
                ->mapWithKeys(fn (string $message, string $platformField): array => [CreateVehicleRequest::PLATFORM_FIELDS[$platformField] ?? $field => $message])
                ->all();

            return back()->withErrors($fields ?: [$field => $exception->getMessage()]);
        }
    }

    private function companyRule(): array
    {
        return ['required', Rule::exists('companies', 'id')->whereNotNull('asaci_code')];
    }

    /**
     * Compagnies et durées ouvertes au cabinet, ou le motif qui empêche de produire.
     *
     * @return array{connected: bool, error: ?string, companies: array<int, array{id: int, name: string}>, durations: list<array{months: int, label: string}>}
     */
    private function platform(AsaciCatalog $catalog): array
    {
        $platform = ['connected' => AsaciClient::isConfigured(), 'error' => null, 'companies' => [], 'durations' => []];

        if (! $platform['connected']) {
            return $platform;
        }

        try {
            $platform['companies'] = $catalog->companies()->map->only(['id', 'name'])->all();
            $platform['durations'] = $catalog->durations();
        } catch (AsaciException $exception) {
            $platform['error'] = $exception->getMessage();
        }

        return $platform;
    }

    /**
     * Valeurs de départ : demande à corriger, client et véhicule de la fiche d'origine, ou contrat à renouveler.
     *
     * @return array{draft: ?array<string, mixed>, client_id: ?int, registration: ?string, parent: ?array<string, mixed>}
     */
    private function initial(Request $request): array
    {
        $user = $request->user();
        $parent = $request->filled('parent_id') ? Contract::accessibleBy($user)->with('vehicle:id,registration_number')->find($request->integer('parent_id')) : null;
        $draft = $request->filled('request') ? $this->editable($request, $request->integer('request')) : null;
        $parent ??= $draft?->parentContract;
        $vehicle = $parent?->vehicle ?? ($request->filled('vehicle_id') ? Vehicle::accessibleBy($user)->find($request->integer('vehicle_id')) : null);

        return [
            'draft' => $draft ? ['id' => $draft->id, 'company_id' => $draft->company_id, ...$draft->details] : null,
            'client_id' => $draft?->client_id ?? $parent?->client_id ?? $vehicle?->client_id ?? ($request->integer('client_id') ?: null),
            'registration' => $vehicle?->registration_number,
            'parent' => $parent ? [
                'id' => $parent->id,
                'reference' => $parent->reference,
                'company_id' => $parent->company_id,
                'effective_date' => max(today(), $parent->end_date?->copy()->addDay() ?? today())->toDateString(),
            ] : null,
        ];
    }

    /** Demande d'affaire nouvelle encore modifiable (pas de lien de paiement). */
    private function editable(Request $request, int $id): ?AsaciRequest
    {
        return AsaciRequest::accessibleBy($request->user())
            ->where('kind', AsaciRequest::KIND_NEW_BUSINESS)
            ->whereIn('status', [AsaciRequest::STATUS_DRAFT, AsaciRequest::STATUS_QUOTED])
            ->with('parentContract.vehicle:id,registration_number')
            ->find($id);
    }

    private function orNull(Closure $read): ?array
    {
        try {
            return $read();
        } catch (AsaciException) {
            return null;
        }
    }
}
