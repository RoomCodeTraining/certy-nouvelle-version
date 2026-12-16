<?php

namespace App\Services\Asaci;

use App\Models\AsaciRequest;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Étapes d'une demande ASACI, communes à l'affaire nouvelle et aux avenants : prime, garanties, lien de
 * paiement, émission. Chaque étape verrouille la demande : une action rejouée ne la fait pas avancer deux fois.
 */
class AsaciRequests
{
    public function __construct(
        private AsaciNewBusiness $newBusiness,
        private AsaciEndorsements $endorsements,
        private AsaciContracts $contracts,
    ) {}

    /**
     * Demande la prime. En cas d'échec, la demande reste à l'étape « prime à obtenir » avec son motif.
     */
    public function quote(AsaciRequest $request): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_DRAFT], function (AsaciRequest $request): void {
            try {
                $quotation = $request->isEndorsement() ? $this->endorsements->quote($request) : $this->newBusiness->quote($request);
            } catch (AsaciException $exception) {
                $request->update(['error' => $exception->getMessage()]);

                return;
            }

            $request->update(['quotation' => $quotation, 'amount' => $quotation['total'], 'error' => null, 'status' => AsaciRequest::STATUS_QUOTED]);

            // La plateforme applique les avenants gratuits dès leur soumission.
            if ($request->isEndorsement() && $request->endorsement_type->appliesOnSubmission()) {
                $this->issue($request);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $cover
     *
     * @throws AsaciException
     */
    public function applyCover(AsaciRequest $request, array $cover, ?string $formulaLabel): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_QUOTED], function (AsaciRequest $request) use ($cover, $formulaLabel): void {
            $quotation = [...$this->newBusiness->applyCover($request, $cover), 'formula_label' => $formulaLabel];
            $request->update(['quotation' => $quotation, 'amount' => $quotation['total'], 'details' => [...$request->details, 'cover' => $cover]]);
        });
    }

    /**
     * Accepte la prime : lien de paiement s'il y a un montant à régler, émission directe sinon.
     *
     * @throws AsaciException
     */
    public function accept(AsaciRequest $request): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_QUOTED], function (AsaciRequest $request): void {
            if ((int) $request->amount === 0) {
                $this->issue($request);

                return;
            }

            $payment = $request->isEndorsement() ? $this->endorsements->paymentLink($request) : $this->newBusiness->paymentLink($request);
            $request->update(['asaci' => [...(array) $request->asaci, 'payment' => $payment], 'amount' => $payment['amount'], 'status' => AsaciRequest::STATUS_PAYMENT]);
        });
    }

    /**
     * Vérifie le paiement puis l'émission.
     *
     * @throws AsaciException
     */
    public function check(AsaciRequest $request): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_PAYMENT, AsaciRequest::STATUS_ISSUING], function (AsaciRequest $request): void {
            $paid = $request->status === AsaciRequest::STATUS_ISSUING
                || ($request->isEndorsement() ? $this->endorsements->isPaid($request) : $this->newBusiness->isPaid($request));

            if ($paid) {
                $this->issue($request);
            }
        });
    }

    /**
     * Annule le lien de paiement : la prime redevient modifiable. Refusé si le client a déjà payé.
     *
     * @throws AsaciException
     */
    public function cancelPayment(AsaciRequest $request, AsaciClient $client): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_PAYMENT], function (AsaciRequest $request) use ($client): void {
            $paid = $request->isEndorsement() ? $this->endorsements->isPaid($request) : $this->newBusiness->isPaid($request);

            if ($paid) {
                throw AsaciException::refused('Le client a déjà payé : vérifiez le paiement au lieu d’annuler le lien.');
            }

            $client->forCompany($request->company)->cancelPaymentLinks($request->isEndorsement() ? AsaciEndorsements::contractId($request) : AsaciNewBusiness::contractId($request));
            $request->update(['asaci' => collect($request->asaci)->except('payment')->all(), 'status' => AsaciRequest::STATUS_QUOTED]);
        });
    }

    /**
     * Abandonne une demande qui n'a pas de lien de paiement en cours.
     */
    public function abandon(AsaciRequest $request): AsaciRequest
    {
        return $this->locked($request, [AsaciRequest::STATUS_DRAFT, AsaciRequest::STATUS_QUOTED], fn (AsaciRequest $request) => $request->update(['status' => AsaciRequest::STATUS_CANCELLED]));
    }

    /**
     * Reprend le contrat émis ; sinon la demande reste en attente d'émission.
     */
    private function issue(AsaciRequest $request): void
    {
        try {
            $contract = $request->isEndorsement()
                ? ($this->endorsements->isIssued($request) ? $this->contracts->importEndorsement($request) : null)
                : $this->contracts->importNewBusiness($request);
        } catch (AsaciException $exception) {
            $request->update(['status' => AsaciRequest::STATUS_ISSUING, 'error' => $exception->getMessage()]);

            return;
        }

        $request->update($contract === null
            ? ['status' => AsaciRequest::STATUS_ISSUING, 'error' => null]
            : ['status' => AsaciRequest::STATUS_ISSUED, 'error' => null, 'contract_id' => $contract->id, 'issued_at' => now()]);
    }

    /**
     * @param  list<string>  $statuses  étapes où l'action est possible ; ailleurs, elle est sans effet
     * @param  Closure(AsaciRequest): void  $action
     */
    private function locked(AsaciRequest $request, array $statuses, Closure $action): AsaciRequest
    {
        return DB::transaction(function () use ($request, $statuses, $action): AsaciRequest {
            $request = AsaciRequest::query()->with(['company', 'client', 'parentContract.vehicle', 'parentContract.company'])->lockForUpdate()->findOrFail($request->id);

            if (in_array($request->status, $statuses, true)) {
                $action($request);
            }

            return $request;
        });
    }
}
