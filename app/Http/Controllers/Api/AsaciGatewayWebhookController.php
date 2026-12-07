<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AsaciGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhooks de la gateway ASACI : changement de statut d'une demande de souscription.
 * Signature : X-Gateway-Signature = hex(HMAC-SHA256("{X-Gateway-Timestamp}.{corps brut}", secret)).
 * Réponse 2xx en moins de 10 s attendue (5 tentatives côté ASACI).
 */
class AsaciGatewayWebhookController extends Controller
{
    public function __invoke(Request $request, AsaciGatewayService $gateway): JsonResponse
    {
        $valid = AsaciGatewayService::verifySignature(
            $request->getContent(),
            $request->header('X-Gateway-Timestamp'),
            $request->header('X-Gateway-Signature'),
            (string) config('services.asaci_gateway.webhook_secret', '')
        );

        if (! $valid) {
            Log::warning('AsaciGateway webhook: signature invalide', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid payload'], 422);
        }

        $contract = $gateway->applyWebhook($payload);
        if (! $contract) {
            Log::info('AsaciGateway webhook: demande inconnue', ['request_id' => $payload['request_id'] ?? null]);
        }

        // Toujours 200 sur une signature valide : une demande inconnue ne doit pas déclencher de nouvelles tentatives.
        return response()->json(['received' => true]);
    }
}
