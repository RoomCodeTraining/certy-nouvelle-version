<?php

namespace App\Services\Asaci;

use App\Models\AsaciRequest;
use App\Models\Contract;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Commissions du cabinet sur la plateforme ASACI, rattachées au producteur qui a fait l'affaire.
 */
class AsaciCommissions
{
    public const STATUS_LABELS = [
        'CALCULATED' => 'Calculée',
        'INTEGRATED' => 'Intégrée',
        'PAID' => 'Payée',
    ];

    private const NEW_BUSINESS = 'AFFAIRE_NOUVELLE';

    /** La liste complète est relue au plus toutes les 10 minutes : elle ne change qu'avec les paiements. */
    private const CACHE_MINUTES = 10;

    public function __construct(private AsaciClient $client) {}

    /**
     * Commissions acquises sur la période, visibles par l'utilisateur : les siennes, celles de son bureau pour
     * l'administrateur représentation, toutes pour l'administrateur du cabinet (y compris celles qu'aucun
     * producteur de l'application n'a faites).
     *
     * @return Collection<int, array{id: string, accrued_at: string, policy_number: ?string, subscriber: string, type: string, company: string, base_amount: int, rate: float, commission_amount: int, tax_amount: int, net_amount: int, status: string, status_label: string, user_id: ?int}>
     *
     * @throws AsaciException
     */
    public function between(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $commissions = collect(Cache::remember('asaci:commissions', now()->addMinutes(self::CACHE_MINUTES), fn (): array => $this->client->forCompany(null)->commissions()))
            ->filter(fn (mixed $item): bool => is_array($item) && filled($item['id'] ?? null) && filled($item['accrualDate'] ?? null))
            ->map(fn (array $item): array => [...$item, 'accrued_at' => CarbonImmutable::parse((string) $item['accrualDate'])])
            ->filter(fn (array $item): bool => $item['accrued_at']->betweenIncluded($from->startOfDay(), $to->endOfDay()))
            ->sortByDesc(fn (array $item): int => $item['accrued_at']->getTimestamp())
            ->values();

        $attributed = $this->attribute($commissions);
        $team = $user->visibleProducers()?->pluck('id')->all();

        return $team === null ? $attributed : $attributed->filter(fn (array $item): bool => in_array($item['user_id'], $team, true))->values();
    }

    /**
     * Producteur de chaque commission : celui de l'avenant, sinon du contrat, sinon de la police.
     *
     * @param  Collection<int, array<string, mixed>>  $commissions
     * @return Collection<int, array<string, mixed>>
     */
    private function attribute(Collection $commissions): Collection
    {
        $byEndorsement = collect();
        $byContract = collect();
        $endorsementIds = $commissions->pluck('endorsementId')->filter()->map(fn ($id): string => (string) $id)->unique();

        if ($endorsementIds->isNotEmpty()) {
            AsaciRequest::query()->where('kind', AsaciRequest::KIND_ENDORSEMENT)->whereNotNull('asaci')->get(['created_by_id', 'asaci'])
                ->each(function (AsaciRequest $request) use ($byEndorsement): void {
                    if (filled($id = $request->asaci['endorsement_id'] ?? null)) {
                        $byEndorsement[(string) $id] = $request->created_by_id;
                    }
                });
        }

        $contractIds = $commissions->pluck('contractId')->filter()->map(fn ($id): string => (string) $id)->unique()->values();
        if ($contractIds->isNotEmpty()) {
            $byContract = Contract::query()->whereIn('asaci_id', $contractIds)->whereNull('asaci_endorsement_id')->pluck('created_by_id', 'asaci_id');
        }

        $policies = $commissions->pluck('policyNumber')->filter()->map(fn ($number): string => (string) $number)->unique()->values();
        $byPolicy = $policies->isEmpty() ? collect() : Contract::query()->whereIn('policy_number', $policies)->whereNull('parent_id')->pluck('created_by_id', 'policy_number');

        return $commissions->map(function (array $item) use ($byEndorsement, $byContract, $byPolicy): array {
            $endorsementId = (string) ($item['endorsementId'] ?? '');
            $owner = match (true) {
                ($item['endorsementCode'] ?? null) !== self::NEW_BUSINESS && $byEndorsement->has($endorsementId) => $byEndorsement[$endorsementId],
                $byContract->has((string) ($item['contractId'] ?? '')) => $byContract[(string) $item['contractId']],
                $byPolicy->has((string) ($item['policyNumber'] ?? '')) => $byPolicy[(string) $item['policyNumber']],
                default => null,
            };
            $status = strtoupper((string) ($item['status'] ?? ''));

            return [
                'id' => (string) $item['id'],
                'accrued_at' => $item['accrued_at']->toDateString(),
                'policy_number' => isset($item['policyNumber']) ? (string) $item['policyNumber'] : null,
                'subscriber' => (string) ($item['subscriberName'] ?? ''),
                'type' => (string) ($item['endorsementType'] ?? $item['endorsementCode'] ?? ''),
                'company' => (string) ($item['companyLabel'] ?? $item['companyCode'] ?? ''),
                'base_amount' => (int) round((float) ($item['baseAmount'] ?? 0)),
                'rate' => (float) ($item['rate'] ?? 0),
                'commission_amount' => (int) round((float) ($item['commissionAmount'] ?? 0)),
                'tax_amount' => (int) round((float) ($item['taxAmount'] ?? 0)),
                'net_amount' => (int) round((float) ($item['netAmount'] ?? 0)),
                'status' => $status,
                'status_label' => self::STATUS_LABELS[$status] ?? ($status !== '' ? ucfirst(strtolower($status)) : '—'),
                'user_id' => $owner === null ? null : (int) $owner,
            ];
        });
    }
}
