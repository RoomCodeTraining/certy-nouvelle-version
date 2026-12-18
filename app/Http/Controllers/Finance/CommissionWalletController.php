<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciCommissionWallet;
use App\Services\Asaci\AsaciException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Retrait des commissions : solde du portefeuille ASACI du cabinet, moyens de reversement et retraits.
 * Réservé à l'administrateur principal, qui correspond au BROKER_ADMIN de la plateforme.
 */
class CommissionWalletController extends Controller
{
    private const FORBIDDEN = 'Le compte ASACI connecté n’a pas accès au portefeuille de commissions : la connexion ASACI doit utiliser le compte administrateur du courtier (BROKER_ADMIN).';

    /** Champs de la plateforme => champs du formulaire, pour afficher ses refus au bon endroit. */
    private const ACCOUNT_FIELDS = ['operator' => 'operator', 'phoneNumber' => 'phone_number', 'bankName' => 'bank_name', 'accountNumber' => 'account_number', 'holderName' => 'holder_name'];

    public function index(Request $request, AsaciCommissionWallet $wallet): Response
    {
        $this->authorizeWallet($request);
        $props = ['balance' => null, 'accounts' => [], 'withdrawals' => [], 'error' => null];

        if (! AsaciClient::isConfigured()) {
            $props['error'] = 'La connexion à la plateforme ASACI n’est pas configurée.';
        } else {
            try {
                $props['balance'] = $wallet->balance();
                $props['accounts'] = $wallet->accounts();
                $props['withdrawals'] = $wallet->withdrawals($props['accounts']);
            } catch (AsaciException $exception) {
                $props['error'] = self::message($exception);
            }
        }

        return Inertia::render('Finance/CommissionWallet', [
            ...$props,
            'operators' => collect(AsaciCommissionWallet::OPERATORS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values(),
            'max_accounts' => AsaciCommissionWallet::MAX_ACCOUNTS,
        ]);
    }

    public function storeAccount(Request $request, AsaciCommissionWallet $wallet): RedirectResponse
    {
        $this->authorizeWallet($request);
        $mobile = $request->input('type') === 'MOBILE_MONEY';
        $data = $request->validate([
            'type' => ['required', Rule::in(['MOBILE_MONEY', 'BANK'])],
            'operator' => [Rule::requiredIf($mobile), 'nullable', Rule::in(array_keys(AsaciCommissionWallet::OPERATORS))],
            'phone_number' => [Rule::requiredIf($mobile), 'nullable', 'string', 'regex:/^(?:\D*\d){10}\D*$/'],
            'bank_name' => [Rule::requiredIf(! $mobile), 'nullable', 'string', 'max:100'],
            'account_number' => [Rule::requiredIf(! $mobile), 'nullable', 'string', 'min:5', 'max:40'],
            'holder_name' => ['required', 'string', 'min:2', 'max:150'],
        ], [
            'required' => 'Ce champ est obligatoire.',
            'phone_number.regex' => 'Numéro à 10 chiffres.',
        ]);

        try {
            $wallet->addAccount($data);
        } catch (AsaciException $exception) {
            $fields = collect($exception->violations)
                ->mapWithKeys(fn (string $message, string $field): array => [self::ACCOUNT_FIELDS[$field] ?? 'account' => $message])
                ->all();

            return back()->withErrors($fields ?: ['account' => self::message($exception)]);
        }

        return back()->with('success', 'Moyen de reversement ajouté.');
    }

    public function destroyAccount(Request $request, string $account, AsaciCommissionWallet $wallet): RedirectResponse
    {
        $this->authorizeWallet($request);

        try {
            $wallet->removeAccount($account);
        } catch (AsaciException $exception) {
            return back()->withErrors(['account_delete' => self::message($exception)]);
        }

        return back()->with('success', 'Moyen de reversement retiré.');
    }

    public function storeWithdrawal(Request $request, AsaciCommissionWallet $wallet): RedirectResponse
    {
        $this->authorizeWallet($request);
        $data = $request->validate([
            'payout_account_id' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'integer', 'min:1'],
        ], [
            'payout_account_id.required' => 'Choisissez le moyen de reversement.',
            'amount.required' => 'Indiquez le montant.',
            'amount.integer' => 'Montant entier, sans décimales.',
            'amount.min' => 'Le montant doit être supérieur à zéro.',
        ]);
        $amount = (int) $data['amount'];

        try {
            // Le solde a pu baisser depuis l'affichage : il est relu avant de demander le retrait.
            $balance = $wallet->balance();

            if ($amount > $balance) {
                return back()->withErrors(['amount' => 'Le montant dépasse le solde disponible ('.number_format($balance, 0, ',', ' ').' F CFA).']);
            }

            $reference = $wallet->withdraw((string) $data['payout_account_id'], $amount);
        } catch (AsaciException $exception) {
            return back()->withErrors(['withdrawal' => self::message($exception)]);
        }

        $amountLabel = number_format($amount, 0, ',', ' ').' F CFA';

        return back()->with('success', $reference ? "Retrait {$reference} de {$amountLabel} demandé." : "Retrait de {$amountLabel} demandé.");
    }

    private function authorizeWallet(Request $request): void
    {
        abort_unless($request->user()->isRoot(), 403);
    }

    private static function message(AsaciException $exception): string
    {
        return $exception->isForbidden() ? self::FORBIDDEN : $exception->getMessage();
    }
}
