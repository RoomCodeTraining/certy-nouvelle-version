<?php

namespace App\Http\Controllers\Asaci;

use App\Enums\EndorsementTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Asaci\StoreEndorsementRequest;
use App\Models\AsaciRequest;
use App\Models\Contract;
use App\Services\Asaci\AsaciCatalog;
use App\Services\Asaci\AsaciContracts;
use App\Services\Asaci\AsaciEndorsements;
use App\Services\Asaci\AsaciException;
use App\Services\Asaci\AsaciRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Parcours « Avenant » : choix du contrat, choix de l'avenant, puis le suivi de la demande.
 */
class EndorsementController extends Controller
{
    private const STATE_LABELS = ['ACTIVE' => 'actif', 'SUSPENDED' => 'suspendu', 'EXPIRED' => 'échu', 'TERMINATED' => 'résilié', 'CANCELLED' => 'annulé'];

    /**
     * Recherche du contrat à modifier.
     */
    public function select(Request $request): Response
    {
        $search = trim((string) $request->input('search'));

        return Inertia::render('Contracts/Endorse', [
            'search' => $search,
            'results' => Contract::accessibleBy($request->user())
                ->whereNull('asaci_endorsement_id')
                ->where(fn ($query) => $query->whereNull('endorsement_type')->orWhere('endorsement_type', ''))
                ->whereNotIn('status', [Contract::STATUS_DRAFT, Contract::STATUS_CANCELLED])
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('policy_number', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%")
                    ->orWhereHas('client', fn ($query) => $query->where('full_name', 'like', "%{$search}%"))
                    ->orWhereHas('vehicle', fn ($query) => $query->where('registration_number', 'like', "%{$search}%"))))
                ->with(['client:id,full_name', 'vehicle:id,registration_number', 'company:id,name'])
                ->latest()
                ->limit(10)
                ->get(['id', 'reference', 'policy_number', 'client_id', 'vehicle_id', 'company_id', 'end_date', 'asaci_id', 'status']),
        ]);
    }

    public function create(Request $request, Contract $contract, AsaciEndorsements $endorsements, AsaciCatalog $catalog): Response
    {
        $this->authorizeContract($request, $contract);
        $contract->load(['client:id,full_name', 'vehicle:id,registration_number', 'company:id,name,asaci_code']);
        $policy = null;
        $error = null;
        $types = [];
        $durations = [];

        if ($contract->isFromAsaci()) {
            try {
                $policy = $endorsements->policy($contract);
                $durations = $catalog->durations();
                $types = collect(EndorsementTypeEnum::cases())
                    ->filter(fn (EndorsementTypeEnum $type): bool => in_array($policy['state'], $type->eligibleStates(), true))
                    ->map(fn (EndorsementTypeEnum $type): array => ['value' => $type->value, 'label' => $type->label(), 'reasons' => $catalog->reasons($type)])
                    ->values()
                    ->all();
            } catch (AsaciException $exception) {
                $error = $exception->getMessage();
            }
        }

        return Inertia::render('Contracts/Endorse', [
            'contract' => [
                ...$contract->only(['id', 'reference', 'policy_number', 'client', 'vehicle', 'company']),
                'end_date' => $policy['expiry_date'] ?? $contract->end_date?->toDateString(),
                'linked' => $contract->isFromAsaci(),
                'state' => $policy ? (self::STATE_LABELS[$policy['state']] ?? mb_strtolower($policy['state'])) : null,
            ],
            'types' => $types,
            'durations' => $durations,
            'error' => $error,
            'initialType' => (string) $request->input('type'),
            'openRequest' => AsaciRequest::query()->open()->where('kind', AsaciRequest::KIND_ENDORSEMENT)->where('parent_contract_id', $contract->id)->first(['id', 'reference']),
        ]);
    }

    public function store(StoreEndorsementRequest $request, Contract $contract, AsaciEndorsements $endorsements, AsaciRequests $requests): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        abort_unless($contract->isFromAsaci(), 409);

        if (AsaciRequest::query()->open()->where('kind', AsaciRequest::KIND_ENDORSEMENT)->where('parent_contract_id', $contract->id)->exists()) {
            return back()->withErrors(['type' => 'Un avenant est déjà en cours sur ce contrat.']);
        }

        try {
            $state = $endorsements->policy($contract)['state'];
        } catch (AsaciException $exception) {
            return back()->withErrors(['type' => $exception->getMessage()]);
        }

        if (! in_array($state, $request->type()->eligibleStates(), true)) {
            return back()->withErrors(['type' => 'Ce contrat est '.(self::STATE_LABELS[$state] ?? 'dans un autre état').' : cet avenant n’est pas possible.']);
        }

        $asaciRequest = AsaciRequest::query()->create([
            'reference' => AsaciRequest::generateUniqueReference(),
            'kind' => AsaciRequest::KIND_ENDORSEMENT,
            'endorsement_type' => $request->type(),
            'status' => AsaciRequest::STATUS_DRAFT,
            'organization_id' => $contract->organization_id,
            'created_by_id' => $request->user()->id,
            'company_id' => $contract->company_id,
            'client_id' => $contract->client_id,
            'parent_contract_id' => $contract->id,
            'details' => [...$request->details(), ...($request->hasFile('card') ? ['card_path' => $request->file('card')->store('asaci/cartes-grises', 'local')] : [])],
        ]);
        $requests->quote($asaciRequest);

        return redirect()->route('asaci-requests.show', $asaciRequest);
    }

    /**
     * Rattache un contrat antérieur à sa police ASACI, pour pouvoir le modifier.
     */
    public function attach(Request $request, Contract $contract, AsaciContracts $contracts): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        abort_if($contract->isFromAsaci(), 409);
        $data = $request->validate(['policy_number' => ['required', 'string', 'max:60']], ['policy_number.required' => 'Indiquez le numéro de police ASACI.']);

        try {
            $contracts->attach($contract->load('vehicle'), $data['policy_number']);
        } catch (AsaciException $exception) {
            return back()->withErrors(['policy_number' => $exception->getMessage()]);
        }

        return back()->with('success', 'Contrat rattaché à la plateforme ASACI.');
    }

    private function authorizeContract(Request $request, Contract $contract): void
    {
        abort_unless(Contract::accessibleBy($request->user())->whereKey($contract->id)->exists(), 403);
    }
}
