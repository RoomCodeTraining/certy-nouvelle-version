<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\AsaciPayment;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Encaissements : liens de paiement transmis aux clients, reçus, impayés ou échoués.
 * Chacun voit ceux des producteurs dont il voit le travail (voir User::visibleProducers).
 */
class PaymentController extends Controller
{
    /** Onglets : statuts regroupés. Un lien annulé compte parmi les échecs : le client n'a pas payé. */
    private const TABS = [
        'all' => null,
        'paid' => [AsaciPayment::STATUS_PAID],
        'pending' => [AsaciPayment::STATUS_PENDING],
        'failed' => [AsaciPayment::STATUS_FAILED, AsaciPayment::STATUS_CANCELLED],
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = array_key_exists((string) $request->input('tab'), self::TABS) ? (string) $request->input('tab') : 'all';
        $search = trim((string) $request->input('search'));

        $base = fn () => AsaciPayment::query()->visibleTo($user)
            ->when($search !== '', fn ($query) => $query->whereHas('request', fn ($query) => $query->where(fn ($query) => $query
                ->where('reference', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($query) => $query->where('full_name', 'like', "%{$search}%")))));

        $summary = collect(self::TABS)->map(function (?array $statuses) use ($base): array {
            $query = $base()->when($statuses !== null, fn ($query) => $query->whereIn('status', $statuses));

            return ['count' => (clone $query)->count(), 'amount' => (int) $query->sum('amount')];
        });

        $payments = $base()
            ->when(self::TABS[$tab] !== null, fn ($query) => $query->whereIn('status', self::TABS[$tab]))
            ->with(['request:id,reference,kind,endorsement_type,client_id,company_id', 'request.client:id,full_name', 'request.company:id,name', 'createdBy:id,name'])
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (AsaciPayment $payment): array => [
                'id' => $payment->id,
                'request_id' => $payment->asaci_request_id,
                'request_reference' => $payment->request?->reference,
                'label' => $payment->request?->label(),
                'client' => $payment->request?->client?->full_name,
                'company' => $payment->request?->company?->name,
                'producer' => $payment->createdBy?->name,
                'amount' => $payment->amount,
                'status' => $payment->status,
                'status_label' => AsaciPayment::STATUS_LABELS[$payment->status] ?? $payment->status,
                'asaci_status' => $payment->asaci_status,
                'reference' => $payment->reference,
                'link' => $payment->status === AsaciPayment::STATUS_PENDING ? $payment->link : null,
                'sent_at' => $payment->created_at?->toIso8601String(),
                'due_at' => $payment->due_at?->toIso8601String(),
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'closed_at' => $payment->closed_at?->toIso8601String(),
            ]);

        return Inertia::render('Finance/Payments', [
            'tab' => $tab,
            'search' => $search,
            'summary' => $summary,
            'payments' => $payments,
        ]);
    }
}
