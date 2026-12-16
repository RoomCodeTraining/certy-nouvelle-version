<?php

namespace App\Console\Commands;

use App\Models\AsaciRequest;
use App\Services\Asaci\AsaciException;
use App\Services\Asaci\AsaciRequests;
use Illuminate\Console\Command;

/**
 * Vérifie les demandes en attente de paiement ou d'émission, pour que les contrats payés arrivent dans
 * l'application même si personne n'a la page ouverte.
 */
class CheckAsaciRequestsCommand extends Command
{
    protected $signature = 'asaci:check-requests';

    protected $description = 'Vérifie le paiement et l’émission des demandes ASACI en attente';

    public function handle(AsaciRequests $requests): int
    {
        AsaciRequest::query()
            ->whereIn('status', [AsaciRequest::STATUS_PAYMENT, AsaciRequest::STATUS_ISSUING])
            ->where('created_at', '>=', now()->subDays(60))
            ->eachById(function (AsaciRequest $request) use ($requests): void {
                try {
                    $requests->check($request);
                } catch (AsaciException $exception) {
                    $this->warn("{$request->reference} : {$exception->getMessage()}");
                }
            });

        return self::SUCCESS;
    }
}
