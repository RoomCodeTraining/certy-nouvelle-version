<?php

namespace App\Http\Controllers\Asaci;

use App\Http\Controllers\Controller;
use App\Models\AsaciPayment;
use App\Models\AsaciRequest;
use App\Models\Organization;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciException;
use App\Services\Asaci\AsaciNewBusiness;
use App\Services\Asaci\AsaciRequests;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Suivi d'une demande ASACI, de la prime au contrat émis.
 */
class AsaciRequestController extends Controller
{
    public function __construct(private AsaciRequests $requests) {}

    public function index(Request $request): Response
    {
        $all = $request->input('view') === 'all';

        return Inertia::render('AsaciRequests/Index', [
            'view' => $all ? 'all' : 'open',
            'requests' => AsaciRequest::accessibleBy($request->user())
                ->when(! $all, fn ($query) => $query->open())
                ->with(['client:id,full_name', 'company:id,name', 'createdBy:id,name', 'parentContract.vehicle:id,registration_number'])
                ->latest()
                ->paginate(25)
                ->withQueryString()
                ->through(fn (AsaciRequest $item): array => $this->summary($item)),
        ]);
    }

    public function show(Request $request, AsaciRequest $asaciRequest, AsaciNewBusiness $newBusiness): Response
    {
        $this->authorizeRequest($request, $asaciRequest);
        $asaciRequest->load(['client:id,full_name', 'company:id,name,asaci_code', 'createdBy:id,name', 'parentContract.vehicle:id,registration_number', 'contract:id,reference,policy_number']);

        return Inertia::render('AsaciRequests/Show', [
            'request' => [
                ...$this->summary($asaciRequest),
                'error' => $asaciRequest->error,
                'details' => collect($asaciRequest->details)->except('card_path')->all(),
                'quotation' => $asaciRequest->quotation,
                'payment' => $asaciRequest->asaci['payment'] ?? null,
                // ASAPay a signalé le lien en cours comme échoué ou expiré : il faut en générer un nouveau.
                'payment_failed' => $asaciRequest->status === AsaciRequest::STATUS_PAYMENT && AsaciPayment::query()
                    ->where('asaci_request_id', $asaciRequest->id)
                    ->where('link', $asaciRequest->asaci['payment']['link'] ?? '')
                    ->where('status', AsaciPayment::STATUS_FAILED)
                    ->exists(),
                'warning' => $asaciRequest->asaci['category_warning'] ?? null,
                'parent' => $asaciRequest->parentContract?->only(['id', 'reference', 'policy_number']),
                'contract' => $asaciRequest->contract?->only(['id', 'reference', 'policy_number']),
            ],
            // Formules et garanties : lues après l'affichage, elles peuvent prendre quelques secondes.
            'options' => Inertia::defer(function () use ($asaciRequest, $newBusiness): ?array {
                if ($asaciRequest->isEndorsement() || $asaciRequest->status !== AsaciRequest::STATUS_QUOTED) {
                    return null;
                }

                try {
                    return $newBusiness->options($asaciRequest);
                } catch (AsaciException $exception) {
                    return ['error' => $exception->getMessage()];
                }
            }),
        ]);
    }

    /**
     * Devis PDF d'une affaire nouvelle tarifée, à transmettre au client : celui de la plateforme ASACI, ou à défaut le
     * nôtre (garanties, prime nette, frais, taxes et prime TTC).
     */
    public function quotePdf(Request $request, AsaciRequest $asaciRequest, AsaciNewBusiness $newBusiness): HttpResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        $quotation = (array) $asaciRequest->quotation;
        abort_if($asaciRequest->isEndorsement() || ! isset($quotation['guarantees']), 404);
        $asaciRequest->load(['client:id,full_name,phone,email', 'company:id,name,asaci_code', 'createdBy:id,name']);
        $filename = 'devis-'.$asaciRequest->reference.'.pdf';

        try {
            return response($newBusiness->proposalPdf($asaciRequest), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        } catch (AsaciException $exception) {
            Log::warning('Devis PDF ASACI indisponible, devis local transmis.', ['request' => $asaciRequest->reference, 'error' => $exception->getMessage()]);
        }

        $details = (array) $asaciRequest->details;
        $start = filled($details['effective_date'] ?? null) ? CarbonImmutable::parse($details['effective_date']) : null;
        $months = (int) ($details['duration_months'] ?? 0);
        $logo = public_path(config('app.logo', 'logo.png'));

        return Pdf::loadView('asaci.quote', [
            'request' => $asaciRequest,
            'quotation' => $quotation,
            'details' => $details,
            'organization' => Organization::query()->find($asaciRequest->organization_id)?->name,
            'start' => $start,
            'end' => $start && $months ? AsaciNewBusiness::expiryDate($start, $months) : null,
            'logo' => is_file($logo) ? 'data:'.mime_content_type($logo).';base64,'.base64_encode((string) file_get_contents($logo)) : null,
        ])->download($filename);
    }

    public function quote(Request $request, AsaciRequest $asaciRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        $this->requests->quote($asaciRequest);

        return back();
    }

    public function cover(Request $request, AsaciRequest $asaciRequest, AsaciNewBusiness $newBusiness): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        abort_if($asaciRequest->isEndorsement(), 404);

        return $this->attempt('cover', function () use ($request, $asaciRequest, $newBusiness): ?string {
            $options = $newBusiness->options($asaciRequest);
            $cover = $this->coverInput($request, $options, withRates: true);
            $this->requests->applyCover($asaciRequest, $cover, collect($options['formulas'])->firstWhere('code', $cover['formula'])['label'] ?? null);

            return 'Prime recalculée par la plateforme ASACI.';
        });
    }

    /**
     * Prime d'une autre formule ou d'autres garanties, sans toucher à la proposition.
     */
    public function simulate(Request $request, AsaciRequest $asaciRequest, AsaciNewBusiness $newBusiness): JsonResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        abort_if($asaciRequest->isEndorsement(), 404);

        if ($asaciRequest->status !== AsaciRequest::STATUS_QUOTED) {
            return response()->json(['message' => 'La simulation n’est possible que tant que la prime peut être modifiée.'], 409);
        }

        try {
            $options = $newBusiness->options($asaciRequest);
            $cover = $this->coverInput($request, $options, withRates: false);

            return response()->json([
                ...$newBusiness->simulateCover($asaciRequest, $cover),
                'formula_label' => collect($options['formulas'])->firstWhere('code', $cover['formula'])['label'] ?? null,
            ]);
        } catch (AsaciException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Formule, garanties optionnelles et, pour l'enregistrement, taux d'ajustement, bornés par ce que la compagnie propose.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function coverInput(Request $request, array $options, bool $withRates): array
    {
        $codes = fn (string $group): array => collect($options['groups'])->firstWhere('key', $group)['options'] ?? [];
        $in = fn (array $items) => Rule::in(array_column($items, 'code'));

        $data = $request->validate([
            'formula' => ['nullable', 'string', $in($options['formulas'])],
            'damage' => ['array'],
            'damage.*' => ['string', $in($codes('damage'))],
            'ipt' => ['nullable', 'string', $in($codes('ipt'))],
            'ic' => ['nullable', 'string', $in($codes('ic'))],
            'assistance' => ['nullable', 'string', $in($codes('assistance'))],
            ...($withRates ? [
                'discount_rate' => ['nullable', 'numeric', 'min:0', 'max:'.($options['max_discount'] ?? 100)],
                'accessory_rate' => ['nullable', 'numeric', 'min:0', 'max:'.($options['max_accessory'] ?? 100)],
                'bns_rate' => ['nullable', 'numeric', 'min:0', 'max:'.($options['max_bns'] ?? 100)],
            ] : []),
        ], [
            'in' => 'Ce choix n’est pas proposé pour ce véhicule.',
            'discount_rate.max' => 'Réduction limitée à :max % par la compagnie.',
            'accessory_rate.max' => 'Accessoire limité à :max % par la compagnie.',
            'bns_rate.max' => ($options['max_bns'] ?? null) === 0.0 ? 'Ce véhicule n’ouvre pas droit au BNS.' : 'BNS limité à :max % pour ce véhicule.',
            'numeric' => 'Indiquez un pourcentage.',
            'min' => 'Indiquez un pourcentage positif.',
        ]);

        return [
            'formula' => $data['formula'] ?? null,
            'damage' => array_values($data['damage'] ?? []),
            'ipt' => $data['ipt'] ?? null,
            'ic' => $data['ic'] ?? null,
            'assistance' => $data['assistance'] ?? null,
            ...($withRates ? [
                'discount_rate' => round((float) ($data['discount_rate'] ?? 0), 2),
                'accessory_rate' => round((float) ($data['accessory_rate'] ?? 0), 2),
                'bns_rate' => round((float) ($data['bns_rate'] ?? 0), 2),
            ] : []),
        ];
    }

    public function accept(Request $request, AsaciRequest $asaciRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);

        return $this->attempt('action', function () use ($asaciRequest): ?string {
            return match ($this->requests->accept($asaciRequest)->status) {
                AsaciRequest::STATUS_PAYMENT => 'Lien de paiement prêt : transmettez-le au client.',
                AsaciRequest::STATUS_ISSUED => 'Avenant émis.',
                default => null,
            };
        });
    }

    public function check(Request $request, AsaciRequest $asaciRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        $auto = $request->boolean('auto');

        return $this->attempt($auto ? 'auto' : 'action', function () use ($asaciRequest, $auto): ?string {
            return match ($this->requests->check($asaciRequest)->status) {
                AsaciRequest::STATUS_ISSUED => $asaciRequest->isEndorsement() ? 'Avenant émis.' : 'Contrat émis.',
                AsaciRequest::STATUS_PAYMENT => $auto ? null : 'Paiement pas encore reçu.',
                default => $auto ? null : 'La plateforme ASACI n’a pas encore émis le document.',
            };
        });
    }

    public function cancelPayment(Request $request, AsaciRequest $asaciRequest, AsaciClient $client): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);

        return $this->attempt('action', function () use ($asaciRequest, $client): string {
            $this->requests->cancelPayment($asaciRequest, $client);

            return 'Lien de paiement annulé.';
        });
    }

    public function abandon(Request $request, AsaciRequest $asaciRequest): RedirectResponse
    {
        $this->authorizeRequest($request, $asaciRequest);
        $this->requests->abandon($asaciRequest);

        return redirect()->route('asaci-requests.index')->with('success', 'Demande abandonnée.');
    }

    /**
     * @param  Closure(): ?string  $action  message de réussite éventuel
     *
     * @throws ValidationException
     */
    private function attempt(string $field, Closure $action): RedirectResponse
    {
        try {
            $message = $action();
        } catch (AsaciException $exception) {
            // Une vérification automatique ne dérange pas l'utilisateur : elle sera refaite.
            return $field === 'auto' ? back() : back()->withErrors([$field => $exception->getMessage()]);
        }

        return $message === null ? back() : back()->with('success', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(AsaciRequest $request): array
    {
        return [
            'id' => $request->id,
            'reference' => $request->reference,
            'kind' => $request->kind,
            'label' => $request->label(),
            'status' => $request->status,
            'status_label' => AsaciRequest::STATUS_LABELS[$request->status],
            'client' => $request->client?->full_name,
            'company' => $request->company?->name,
            'registration' => $request->details['vehicle']['registration'] ?? $request->parentContract?->vehicle?->registration_number,
            'amount' => $request->amount,
            'created_by' => $request->createdBy?->name,
            'created_at' => $request->created_at?->toDateString(),
        ];
    }

    private function authorizeRequest(Request $request, AsaciRequest $asaciRequest): void
    {
        abort_unless(AsaciRequest::accessibleBy($request->user())->whereKey($asaciRequest->id)->exists(), 403);
    }
}
