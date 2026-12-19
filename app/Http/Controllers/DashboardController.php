<?php

namespace App\Http\Controllers;

use App\Models\AsaciPayment;
use App\Models\AsaciRequest;
use App\Models\Contract;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(): Response
    {
        $user = auth()->user();
        $organization = $user->currentOrganization();

        $today = now()->startOfDay();
        $expiryThreshold = $today->copy()->addDays(7);

        $expiringQuery = Contract::accessibleBy($user)
            ->whereIn('status', [Contract::STATUS_ACTIVE, Contract::STATUS_VALIDATED])
            ->whereNotNull('end_date')
            ->whereDate('end_date', '>=', $today)
            ->whereDate('end_date', '<=', $expiryThreshold);

        $contractsExpiringSoon = (clone $expiringQuery)
            ->with([
                'client:id,full_name',
                'vehicle:id,registration_number,vehicle_brand_id,vehicle_model_id',
                'vehicle.brand:id,name',
                'vehicle.model:id,name',
            ])
            ->orderBy('end_date')
            ->limit(10)
            ->get()
            ->map(fn (Contract $c) => [
                'id' => $c->id,
                'reference' => $c->reference ?? '—',
                'end_date' => $c->end_date?->format('Y-m-d'),
                'client' => $c->client?->full_name ?? '—',
                'vehicle' => $c->vehicle
                    ? implode(', ', array_filter([
                        trim(collect([$c->vehicle->brand?->name, $c->vehicle->model?->name])->filter()->join(' ')),
                        $c->vehicle->registration_number,
                    ])) ?: '—'
                    : '—',
                'status' => $c->status,
            ]);

        $recentContracts = Contract::accessibleBy($user)
            ->with([
                'company:id,name,logo_path',
                'client:id,full_name',
                'vehicle:id,registration_number,vehicle_brand_id,vehicle_model_id',
                'vehicle.brand:id,name',
                'vehicle.model:id,name',
            ])
            ->latest()
            ->take(8)
            ->get()
            ->map(function (Contract $c) {
                // Chaque réduction s'applique à chaque garantie → prime nette = somme des montants réduits
                $primeNette = $c->getPrimeNetteForDisplay();
                $primeTtc = (int) ($c->total_amount ?? $c->prime_ttc ?? 0);

                return [
                    'id' => $c->id,
                    'reference' => $c->reference ?? '—',
                    'created_at' => $c->created_at?->format('Y-m-d'),
                    'end_date' => $c->end_date?->format('Y-m-d'),
                    'client' => $c->client?->full_name ?? '—',
                    'vehicle' => $c->vehicle
                        ? implode(', ', array_filter([
                            trim(collect([$c->vehicle->brand?->name, $c->vehicle->model?->name])->filter()->join(' ')),
                            $c->vehicle->registration_number,
                        ])) ?: '—'
                        : '—',
                    'company' => $c->company ? ['name' => $c->company->name, 'logo_url' => $c->company->logo_url] : null,
                    'prime_nette' => $primeNette > 0 ? $primeNette : null,
                    'prime_ttc' => $primeTtc > 0 ? $primeTtc : null,
                    'total_amount' => $primeTtc > 0 ? $primeTtc : null,
                    'status' => $c->status,
                ];
            });

        return Inertia::render('Dashboard', [
            'organization' => $organization,
            'recentContracts' => $recentContracts,
            'contractsExpiringSoon' => $contractsExpiringSoon,
            'todo' => $this->todo($user, (clone $expiringQuery)->count()),
            'showProductionExportHint' => $user->canViewProduction(),
        ]);
    }

    /**
     * Ce qui attend une action du courtier : propositions dont la prime est calculée, liens de paiement en attente
     * ou signalés échoués par ASAPay (le lien en cours de la demande), contrats qui arrivent à échéance.
     *
     * @return array{to_validate: int, awaiting_payment: int, failed_payment: int, expiring: int}
     */
    private function todo(User $user, int $expiring): array
    {
        $requests = AsaciRequest::accessibleBy($user);

        $awaiting = (clone $requests)->where('status', AsaciRequest::STATUS_PAYMENT)->get(['id', 'asaci']);
        $failedLinks = AsaciPayment::query()
            ->whereIn('asaci_request_id', $awaiting->pluck('id'))
            ->where('status', AsaciPayment::STATUS_FAILED)
            ->get(['asaci_request_id', 'link'])
            ->map(fn (AsaciPayment $payment) => $payment->asaci_request_id.'|'.$payment->link);
        $failed = $awaiting->filter(
            fn (AsaciRequest $request) => $failedLinks->contains($request->id.'|'.($request->asaci['payment']['link'] ?? ''))
        )->count();

        return [
            'to_validate' => (clone $requests)->where('status', AsaciRequest::STATUS_QUOTED)->count(),
            'awaiting_payment' => $awaiting->count() - $failed,
            'failed_payment' => $failed,
            'expiring' => $expiring,
        ];
    }
}
