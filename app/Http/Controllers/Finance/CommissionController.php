<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciCommissions;
use App\Services\Asaci\AsaciException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mes commissions : commissions ASACI du mois, de la prime nette de base au net à percevoir.
 */
class CommissionController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request, AsaciCommissions $commissions): Response
    {
        $user = $request->user();
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month')) ? (string) $request->input('month') : now()->format('Y-m');
        $from = CarbonImmutable::parse("{$month}-01")->startOfMonth();
        $status = array_key_exists(strtoupper((string) $request->input('status')), AsaciCommissions::STATUS_LABELS) ? strtoupper((string) $request->input('status')) : '';
        $team = $user->visibleProducers();
        $producerId = $request->integer('user_id') ?: null;

        $props = [
            'filters' => ['month' => $month, 'status' => $status, 'user_id' => $producerId ? (string) $producerId : ''],
            'statuses' => collect(AsaciCommissions::STATUS_LABELS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values(),
            // Seuls ceux qui voient d'autres producteurs ont le filtre par producteur.
            'producers' => $team === null || $user->isOfficeAdmin()
                ? ($team ?? User::query())->orderBy('name')->get(['id', 'name'])->map(fn (User $producer): array => ['value' => (string) $producer->id, 'label' => $producer->name])
                : [],
            'error' => null,
        ];

        if (! AsaciClient::isConfigured()) {
            return Inertia::render('Finance/Commissions', [...$props, 'error' => 'La connexion à la plateforme ASACI n’est pas configurée.', ...$this->empty()]);
        }

        try {
            $all = $commissions->between($user, $from, $from->endOfMonth());
        } catch (AsaciException $exception) {
            return Inertia::render('Finance/Commissions', [...$props, 'error' => $exception->getMessage(), ...$this->empty()]);
        }

        $all = $all->when($producerId !== null, fn (Collection $items) => $items->where('user_id', $producerId)->values());
        $selected = $status === '' ? $all : $all->where('status', $status)->values();
        $names = User::query()->whereIn('id', $selected->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $page = max(1, $request->integer('page', 1));

        return Inertia::render('Finance/Commissions', [
            ...$props,
            'summary' => [
                'all' => count($all),
                ...collect(AsaciCommissions::STATUS_LABELS)->map(fn (string $label, string $value): int => $all->where('status', $value)->count()),
            ],
            'totals' => [
                'base' => (int) $selected->sum('base_amount'),
                'commission' => (int) $selected->sum('commission_amount'),
                'tax' => (int) $selected->sum('tax_amount'),
                'net' => (int) $selected->sum('net_amount'),
                'count' => $selected->count(),
            ],
            'commissions' => (new LengthAwarePaginator(
                $selected->forPage($page, self::PER_PAGE)->map(fn (array $item): array => [...$item, 'producer' => $names[$item['user_id']] ?? null])->values(),
                $selected->count(),
                self::PER_PAGE,
                $page,
                ['path' => $request->url(), 'query' => $request->query()],
            )),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function empty(): array
    {
        return [
            'summary' => ['all' => 0, ...array_fill_keys(array_keys(AsaciCommissions::STATUS_LABELS), 0)],
            'totals' => ['base' => 0, 'commission' => 0, 'tax' => 0, 'net' => 0, 'count' => 0],
            'commissions' => new LengthAwarePaginator([], 0, self::PER_PAGE),
        ];
    }
}
