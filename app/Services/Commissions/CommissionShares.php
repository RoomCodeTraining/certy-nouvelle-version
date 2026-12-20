<?php

namespace App\Services\Commissions;

use App\Models\OfficeCommissionRate;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Rétrocession des commissions ASACI : le bureau reçoit sa part (taux du bureau) de la commission de chaque affaire
 * faite par un de ses utilisateurs, et chaque utilisateur sa part (son taux) de celle du bureau. Un taux non fixé
 * vaut 0 : rien n'est dû tant que l'administrateur principal ne l'a pas fixé.
 */
class CommissionShares
{
    /**
     * Commissions rattachées à un producteur, groupées par producteur, avec les parts du bureau et du producteur.
     *
     * @param  Collection<int, array<string, mixed>>  $commissions  commissions de AsaciCommissions::between()
     * @return Collection<int, array{user_id: int, name: string, office: string, count: int, base: int, commission: int, office_rate: ?float, rate: ?float, office_share: int, share: int}>
     */
    public function byProducer(Collection $commissions): Collection
    {
        $attributed = $commissions->whereNotNull('user_id');
        $users = User::query()->whereIn('id', $attributed->pluck('user_id')->unique())->get(['id', 'name', 'office_code', 'commission_share_rate'])->keyBy('id');
        $officeRates = $this->officeRates();

        return $attributed->groupBy('user_id')
            ->map(function (Collection $items, int $userId) use ($users, $officeRates): array {
                $user = $users->get($userId);
                $office = OfficeCommissionRate::key($user?->office_code);
                $officeRate = $officeRates->get($office);
                $rate = $user?->commission_share_rate === null ? null : (float) $user->commission_share_rate;
                $commission = (int) $items->sum('commission_amount');
                $officeShare = (int) round($commission * ($officeRate ?? 0) / 100);

                return [
                    'user_id' => $userId,
                    'name' => $user?->name ?? 'Utilisateur supprimé',
                    'office' => $office,
                    'count' => $items->count(),
                    'base' => (int) $items->sum('base_amount'),
                    'commission' => $commission,
                    'office_rate' => $officeRate,
                    'rate' => $rate,
                    'office_share' => $officeShare,
                    'share' => (int) round($officeShare * ($rate ?? 0) / 100),
                ];
            })
            ->sortByDesc('commission')
            ->values();
    }

    /**
     * Taux de chaque bureau, par clé de bureau.
     *
     * @return Collection<string, float>
     */
    public function officeRates(): Collection
    {
        return OfficeCommissionRate::query()->pluck('rate', 'office_code')->map(fn ($rate): float => (float) $rate);
    }

    /** Nom affiché d'un bureau, d'après sa clé : son code ASACI. */
    public function officeName(string $office): string
    {
        return $office === '' ? 'Sans bureau' : strtoupper($office);
    }
}
