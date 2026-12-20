<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\OfficeCommissionRate;
use App\Models\User;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciCommissions;
use App\Services\Asaci\AsaciException;
use App\Services\Commissions\CommissionShares;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rétrocession des commissions ASACI. L'administrateur principal fixe le taux de chaque bureau et de chaque
 * utilisateur ; l'administrateur représentation voit la prime, la commission et la part de son bureau ; le
 * producteur, la commission qu'il a générée et sa part.
 */
class CommissionShareController extends Controller
{
    public function __construct(private AsaciCommissions $commissions, private CommissionShares $shares) {}

    /** Commissions du bureau (administrateur représentation) ou part du producteur. */
    public function share(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user->isRoot()) {
            return redirect()->route('commissions.rates', $request->only('month'));
        }

        $month = self::month($request);
        $office = OfficeCommissionRate::key($user->office_code);
        $officeRate = $this->shares->officeRates()->get($office);
        $props = [
            'month' => $month,
            'mode' => $user->isOfficeAdmin() ? 'office' : 'producer',
            'office' => ['name' => $this->shares->officeName($office), 'rate' => $officeRate],
            'rate' => $user->commission_share_rate === null ? null : (float) $user->commission_share_rate,
            'error' => null,
        ];

        [$commissions, $error] = $this->load($user, $month);
        $producers = $this->shares->byProducer($commissions);

        if ($props['mode'] === 'office') {
            return Inertia::render('Finance/CommissionShare', [
                ...$props,
                'error' => $error,
                'totals' => [
                    'count' => (int) $producers->sum('count'),
                    'base' => (int) $producers->sum('base'),
                    'commission' => (int) $producers->sum('commission'),
                    'office_share' => (int) $producers->sum('office_share'),
                    'allocated' => (int) $producers->sum('share'),
                ],
                'producers' => $producers->map(fn (array $row): array => collect($row)->only(['user_id', 'name', 'count', 'base', 'commission', 'rate', 'share'])->all())->values(),
                'commissions' => [],
            ]);
        }

        $own = $producers->firstWhere('user_id', $user->id);
        $effectiveRate = ($officeRate ?? 0) * ($props['rate'] ?? 0) / 100;

        return Inertia::render('Finance/CommissionShare', [
            ...$props,
            'error' => $error,
            'totals' => ['count' => $own['count'] ?? 0, 'commission' => $own['commission'] ?? 0, 'share' => $own['share'] ?? 0, 'effective_rate' => round($effectiveRate, 2)],
            'producers' => [],
            'commissions' => $commissions->where('user_id', $user->id)->map(fn (array $item): array => [
                'id' => $item['id'],
                'accrued_at' => $item['accrued_at'],
                'policy_number' => $item['policy_number'],
                'subscriber' => $item['subscriber'],
                'commission' => $item['commission_amount'],
                'share' => (int) round($item['commission_amount'] * $effectiveRate / 100),
            ])->values(),
        ]);
    }

    /** Taux de rétrocession : chaque bureau et ses utilisateurs, avec ce qu'ils ont généré sur le mois. */
    public function rates(Request $request): Response
    {
        abort_unless($request->user()->isRoot(), 403);
        $month = self::month($request);

        [$commissions, $error] = $this->load($request->user(), $month);
        $producers = $this->shares->byProducer($commissions)->keyBy('user_id');
        $officeRates = $this->shares->officeRates();
        $users = User::query()->orderBy('name')->get(['id', 'name', 'office_code', 'commission_share_rate'])
            ->groupBy(fn (User $user): string => OfficeCommissionRate::key($user->office_code));

        $offices = $users->keys()->merge($officeRates->keys())->unique()
            ->map(function (string $office) use ($users, $producers, $officeRates): array {
                $members = ($users->get($office) ?? collect())->map(function (User $user) use ($producers): array {
                    $row = $producers->get($user->id);

                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'rate' => $user->commission_share_rate === null ? null : (float) $user->commission_share_rate,
                        'count' => $row['count'] ?? 0,
                        'commission' => $row['commission'] ?? 0,
                        'share' => $row['share'] ?? 0,
                    ];
                })->values();

                return [
                    'key' => $office,
                    'name' => $this->shares->officeName($office),
                    'rate' => $officeRates->get($office),
                    'base' => (int) $producers->where('office', $office)->sum('base'),
                    'commission' => (int) $producers->where('office', $office)->sum('commission'),
                    'share' => (int) $producers->where('office', $office)->sum('office_share'),
                    'allocated_rate' => round((float) $members->sum('rate'), 2),
                    'users' => $members,
                ];
            })
            // Le bureau qui a le plus généré d'abord ; « Sans bureau » en dernier.
            ->sortBy([fn (array $a, array $b): int => ($a['key'] === '') <=> ($b['key'] === ''), fn (array $a, array $b): int => $b['commission'] <=> $a['commission']])
            ->values();

        $unattributed = $commissions->whereNull('user_id');

        return Inertia::render('Finance/CommissionRates', [
            'month' => $month,
            'error' => $error,
            'offices' => $offices,
            'totals' => [
                'commission' => (int) $commissions->sum('commission_amount'),
                'shared' => (int) $offices->sum('share'),
                'unattributed' => (int) $unattributed->sum('commission_amount'),
                'unattributed_count' => $unattributed->count(),
            ],
        ]);
    }

    public function updateOffice(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isRoot(), 403);
        $data = $request->validate([
            'office' => ['present', 'nullable', 'string', 'max:100'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], self::MESSAGES);
        $office = OfficeCommissionRate::key($data['office']);

        if ($data['rate'] === null) {
            OfficeCommissionRate::query()->where('office_code', $office)->delete();
        } else {
            OfficeCommissionRate::query()->updateOrCreate(['office_code' => $office], ['rate' => $data['rate']]);
        }

        return back()->with('success', $data['rate'] === null
            ? "Taux retiré pour {$this->shares->officeName($office)}."
            : "Taux de {$this->shares->officeName($office)} fixé à ".self::percent((float) $data['rate']).'.');
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->isRoot(), 403);
        $data = $request->validate(['rate' => ['nullable', 'numeric', 'min:0', 'max:100']], self::MESSAGES);
        $user->forceFill(['commission_share_rate' => $data['rate']])->save();

        return back()->with('success', $data['rate'] === null
            ? "Taux retiré pour {$user->name}."
            : "Taux de {$user->name} fixé à ".self::percent((float) $data['rate']).'.');
    }

    private const MESSAGES = [
        'rate.numeric' => 'Indiquez un pourcentage.',
        'rate.min' => 'Indiquez un pourcentage positif.',
        'rate.max' => 'Le taux ne peut pas dépasser 100 %.',
    ];

    /**
     * Commissions du mois visibles par l'utilisateur, et l'erreur de la plateforme s'il y en a une.
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: ?string}
     */
    private function load(User $user, string $month): array
    {
        if (! AsaciClient::isConfigured()) {
            return [collect(), 'La connexion à la plateforme ASACI n’est pas configurée.'];
        }

        $from = CarbonImmutable::parse("{$month}-01")->startOfMonth();
        try {
            return [$this->commissions->between($user, $from, $from->endOfMonth()), null];
        } catch (AsaciException $exception) {
            return [collect(), $exception->getMessage()];
        }
    }

    private static function month(Request $request): string
    {
        return preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month')) ? (string) $request->input('month') : now()->format('Y-m');
    }

    private static function percent(float $rate): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.')).' %';
    }
}
