<?php

namespace App\Http\Controllers;

use App\Exceptions\AsaciGatewayException;
use App\Models\Contract;
use App\Services\AsaciGatewayService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Parcours de souscription ASACI (gateway eAttestation CI v3) depuis la fiche contrat.
 */
class ContractGatewayController extends Controller
{
    public function __construct(
        protected AsaciGatewayService $gateway
    ) {}

    /** Étape 1 : complète les données de tarification marché puis crée la demande (lien magique). */
    public function start(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);

        if (! in_array($contract->status, [Contract::STATUS_VALIDATED, Contract::STATUS_ACTIVE], true)) {
            return $this->back($contract, 'error', 'Seul un contrat validé peut être transmis à la plateforme ASACI.');
        }

        $data = $request->validate([
            'socio_professional_category' => ['nullable', 'string', Rule::in(array_keys(Contract::SOCIO_PROFESSIONAL_CATEGORIES))],
            'claim_free_years' => ['nullable', 'integer', 'min:0', 'max:99'],
            'gross_vehicle_weight' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'second_gross_vehicle_weight' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [], [
            'socio_professional_category' => 'catégorie socio-professionnelle',
            'claim_free_years' => 'nombre d\'années sans sinistre',
            'gross_vehicle_weight' => 'PTAC',
            'second_gross_vehicle_weight' => 'PTAC du véhicule 2',
        ]);

        $contract->forceFill([
            'socio_professional_category' => $data['socio_professional_category'] ?? null,
            'claim_free_years' => $data['claim_free_years'] ?? null,
        ])->saveQuietly();
        if (! empty($data['gross_vehicle_weight']) && $contract->vehicle) {
            $contract->vehicle->update(['gross_vehicle_weight' => $data['gross_vehicle_weight']]);
        }
        if (! empty($data['second_gross_vehicle_weight']) && $contract->is_double_cabine && $contract->secondVehicle) {
            $contract->secondVehicle->update(['gross_vehicle_weight' => $data['second_gross_vehicle_weight']]);
        }

        return $this->run($contract, fn () => $this->gateway->createSubscription($contract->fresh(), $request->user()),
            'Demande créée : l\'assuré a reçu le lien pour déposer ses pièces (valable 24 h).');
    }

    /**
     * Polling de la fiche contrat : statut, paiement et attestations (resynchronisés auprès de la gateway si besoin).
     */
    public function status(Request $request, Contract $contract): JsonResponse
    {
        $this->authorizeContract($request, $contract);

        $error = $this->gateway->pollRefresh($contract);
        $contract->refresh();

        return response()->json([
            'gateway' => $this->gateway->present($contract, $request->user()),
            'sync_error' => $error,
        ]);
    }

    public function refresh(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);

        return $this->run($contract, fn () => $this->gateway->refresh($contract), 'Statut ASACI mis à jour.');
    }

    public function regenerateLink(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);

        return $this->run($contract, fn () => $this->gateway->regenerateLink($contract), 'Nouveau lien envoyé à l\'assuré (valable 24 h).');
    }

    /** Annule la demande en cours pour en générer une nouvelle (nouveau lien, données à jour). */
    public function cancel(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']], [], ['reason' => 'motif']);

        return $this->run($contract, fn () => $this->gateway->cancelSubscription($contract, $request->user(), $data['reason'] ?? null),
            'Demande ASACI annulée : l\'ancien lien n\'est plus suivi. Vous pouvez générer un nouveau lien.');
    }

    public function premium(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);

        return $this->run($contract, fn () => $this->gateway->requestPremium($contract), 'Prime validée par ASACI : le paiement peut être ouvert.');
    }

    public function payment(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);

        return $this->run($contract, fn () => $this->gateway->openPayment($contract), 'Lien de paiement ASAPay disponible.');
    }

    private function run(Contract $contract, callable $step, string $success): RedirectResponse
    {
        try {
            $step();
        } catch (AsaciGatewayException $e) {
            return $this->back($contract, 'error', $e->getMessage());
        } catch (ConnectionException $e) {
            report($e);

            return $this->back($contract, 'error', 'Plateforme ASACI injoignable. Réessayez dans quelques instants.');
        }

        return $this->back($contract, 'success', $success);
    }

    private function back(Contract $contract, string $type, string $message): RedirectResponse
    {
        return redirect()->route('contracts.show', $contract)->with($type, $message);
    }

    private function authorizeContract(Request $request, Contract $contract): void
    {
        if (! Contract::accessibleBy($request->user())->where('id', $contract->id)->exists()) {
            abort(403);
        }
    }
}
