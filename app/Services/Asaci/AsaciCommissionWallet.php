<?php

namespace App\Services\Asaci;

/**
 * Portefeuille de commissions du cabinet sur la plateforme ASACI : solde, moyens de reversement et retraits.
 */
class AsaciCommissionWallet
{
    public const MAX_ACCOUNTS = 5;

    /** Opérateurs Mobile Money proposés. */
    public const OPERATORS = ['ORANGE' => 'Orange Money', 'MTN' => 'MTN MoMo', 'MOOV' => 'Moov Money', 'WAVE' => 'Wave'];

    public const WITHDRAWAL_LABELS = [
        'PENDING' => 'En attente',
        'PROCESSING' => 'En cours',
        'PAID' => 'Versé',
        'COMPLETED' => 'Versé',
        'SUCCESS' => 'Versé',
        'FAILED' => 'Échoué',
        'REJECTED' => 'Refusé',
        'CANCELLED' => 'Annulé',
        'CANCELED' => 'Annulé',
    ];

    public const BALANCE_UNREADABLE = 'Solde du portefeuille illisible. Réessayez dans quelques instants.';

    public function __construct(private AsaciClient $client) {}

    /**
     * Solde disponible au retrait, en F CFA.
     *
     * @throws AsaciException
     */
    public function balance(): int
    {
        $wallet = $this->client->forCompany(null)->commissionWallet();
        $wallet = (array) ($wallet['wallet'] ?? $wallet['data'] ?? $wallet);

        foreach (['balance', 'availableBalance', 'available', 'amount'] as $key) {
            if (is_numeric($wallet[$key] ?? null)) {
                return (int) floor((float) $wallet[$key]);
            }
        }

        throw new AsaciException(self::BALANCE_UNREADABLE);
    }

    /**
     * @return list<array{id: string, type: string, label: string, detail: string, holder: string}>
     *
     * @throws AsaciException
     */
    public function accounts(): array
    {
        return collect($this->client->forCompany(null)->payoutAccounts())
            ->filter(fn (mixed $account): bool => is_array($account) && filled($account['id'] ?? null))
            ->map(fn (array $account): array => self::account($account))
            ->values()
            ->all();
    }

    /**
     * Retraits, du plus récent au plus ancien.
     *
     * @param  list<array{id: string, label: string, detail: string}>  $accounts
     * @return list<array{id: string, reference: string, amount: int, status: string, status_label: string, requested_at: ?string, account: ?string}>
     *
     * @throws AsaciException
     */
    public function withdrawals(array $accounts): array
    {
        $labels = collect($accounts)->mapWithKeys(fn (array $account): array => [$account['id'] => "{$account['label']} · {$account['detail']}"]);

        return collect($this->client->forCompany(null)->withdrawals())
            ->filter(fn (mixed $withdrawal): bool => is_array($withdrawal))
            ->map(function (array $withdrawal) use ($labels): array {
                $status = strtoupper((string) ($withdrawal['status'] ?? 'PENDING'));
                $account = (array) ($withdrawal['payoutAccount'] ?? []);
                $accountId = (string) ($withdrawal['payoutAccountId'] ?? $account['id'] ?? '');

                return [
                    'id' => (string) ($withdrawal['id'] ?? $withdrawal['reference'] ?? ''),
                    'reference' => (string) ($withdrawal['reference'] ?? $withdrawal['id'] ?? '—'),
                    'amount' => (int) round((float) ($withdrawal['amount'] ?? 0)),
                    'status' => $status,
                    'status_label' => self::WITHDRAWAL_LABELS[$status] ?? ucfirst(strtolower(str_replace('_', ' ', $status))),
                    'requested_at' => $withdrawal['createdDate'] ?? $withdrawal['createdAt'] ?? $withdrawal['requestedAt'] ?? null,
                    'account' => $labels[$accountId] ?? ($account !== [] ? implode(' · ', array_filter([self::account($account)['label'], self::account($account)['detail']])) : null),
                ];
            })
            ->sortByDesc('requested_at')
            ->values()
            ->all();
    }

    /**
     * @param  array{type: string, operator?: ?string, phone_number?: ?string, bank_name?: ?string, account_number?: ?string, holder_name: string}  $input
     *
     * @throws AsaciException
     */
    public function addAccount(array $input): void
    {
        $this->client->forCompany(null)->addPayoutAccount($input['type'] === 'MOBILE_MONEY'
            ? ['type' => 'MOBILE_MONEY', 'operator' => (string) $input['operator'], 'phoneNumber' => (string) preg_replace('/\D/', '', (string) $input['phone_number']), 'holderName' => trim($input['holder_name'])]
            : ['type' => 'BANK', 'bankName' => trim((string) $input['bank_name']), 'accountNumber' => (string) preg_replace('/\s/', '', (string) $input['account_number']), 'holderName' => trim($input['holder_name'])]);
    }

    /**
     * @throws AsaciException
     */
    public function removeAccount(string $accountId): void
    {
        $this->client->forCompany(null)->deletePayoutAccount($accountId);
    }

    /**
     * Demande un retrait ; renvoie sa référence (RET-…) si la plateforme la donne.
     *
     * @throws AsaciException
     */
    public function withdraw(string $accountId, int $amount): ?string
    {
        $withdrawal = $this->client->forCompany(null)->requestWithdrawal($accountId, $amount);

        return $withdrawal['reference'] ?? $withdrawal['data']['reference'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{id: string, type: string, label: string, detail: string, holder: string}
     */
    private static function account(array $account): array
    {
        $mobile = strtoupper((string) ($account['type'] ?? '')) === 'MOBILE_MONEY';
        $number = (string) ($account['accountNumber'] ?? '');

        return [
            'id' => (string) ($account['id'] ?? ''),
            'type' => $mobile ? 'MOBILE_MONEY' : 'BANK',
            'label' => $mobile
                ? (self::OPERATORS[strtoupper((string) ($account['operator'] ?? ''))] ?? (string) ($account['operator'] ?? 'Mobile Money'))
                : (string) ($account['bankName'] ?? 'Banque'),
            // Numéro de compte masqué : seuls les 4 derniers chiffres sont utiles pour reconnaître le compte.
            'detail' => $mobile ? trim(chunk_split((string) ($account['phoneNumber'] ?? ''), 2, ' ')) : ($number !== '' ? '•••• '.substr($number, -4) : ''),
            'holder' => (string) ($account['holderName'] ?? ''),
        ];
    }
}
