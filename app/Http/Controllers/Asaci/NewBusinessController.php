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
use App\Services\Asaci\UnknownVehicleException;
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
    /** Session : identifiants ASACI des véhicules créés par l'utilisateur, qu'il peut supprimer. */
    private const CREATED_VEHICLES = 'asaci_created_vehicles';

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

        $quoted = $requests->quote($asaciRequest)->status === AsaciRequest::STATUS_QUOTED;

        // « Créer la proposition » ouvre les garanties et la validation ; sinon, la simulation (onglet par défaut).
        return redirect()->route('asaci-requests.show', $quoted && $request->input('next') === 'proposal' ? [$asaciRequest, 'tab' => 'cover'] : $asaciRequest);
    }

    public function findVehicle(Request $request, AsaciVehicles $vehicles): RedirectResponse
    {
        $data = $request->validate(
            ['registration' => ['required', 'string', 'max:20'], 'company_id' => $this->companyRule()],
            ['registration.required' => 'Indiquez l’immatriculation.', 'company_id.required' => 'Choisissez d’abord la compagnie.'],
        );

        return $this->identified('registration', fn (): array => $vehicles->find(Company::findOrFail($data['company_id']), $data['registration']));
    }

    public function createVehicle(CreateVehicleRequest $request, AsaciVehicles $vehicles): RedirectResponse
    {
        return $this->identified('vehicle_form', function () use ($request, $vehicles): array {
            $vehicle = $vehicles->create(Company::findOrFail($request->validated('company_id')), $request->validated());
            // Seul un véhicule créé ici, par l'utilisateur, peut être supprimé ensuite (saisie erronée).
            $request->session()->push(self::CREATED_VEHICLES, $vehicle['asaci_id']);

            return [...$vehicle, 'created' => true];
        });
    }

    /**
     * Supprime de la plateforme ASACI un véhicule créé par erreur, tant qu'aucune demande ne l'utilise.
     */
    public function destroyVehicle(Request $request, string $vehicle, AsaciClient $client): RedirectResponse
    {
        $created = (array) $request->session()->get(self::CREATED_VEHICLES, []);
        abort_unless(in_array($vehicle, $created, true), 403);

        $used = AsaciRequest::query()->where('details->vehicle->asaci_id', $vehicle)->where('status', '!=', AsaciRequest::STATUS_CANCELLED)->value('reference');

        if ($used !== null) {
            return back()->withErrors(['vehicle_delete' => "Ce véhicule est utilisé par la demande {$used} : abandonnez-la d’abord."]);
        }

        try {
            $client->deleteVehicle($vehicle);
        } catch (AsaciException $exception) {
            return back()->withErrors(['vehicle_delete' => $exception->getMessage()]);
        }

        $request->session()->put(self::CREATED_VEHICLES, array_values(array_diff($created, [$vehicle])));

        return back()->with('success', 'Véhicule supprimé de la plateforme ASACI.');
    }

    /**
     * Le véhicule reconnu revient à la page ; un refus de la plateforme s'affiche sous le champ concerné.
     * Un véhicule inconnu est signalé à part (vehicle_unknown) : la page passe alors à la saisie manuelle.
     */
    private function identified(string $field, Closure $identify): RedirectResponse
    {
        try {
            return back()->with('asaci_vehicle', $identify());
        } catch (UnknownVehicleException $exception) {
            return back()->withErrors(['vehicle_unknown' => $exception->getMessage()]);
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
