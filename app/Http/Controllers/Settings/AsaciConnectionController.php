<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asaci\SaveAsaciConnectionRequest;
use App\Models\AsaciConnection;
use App\Services\Asaci\AsaciClient;
use App\Services\Asaci\AsaciException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class AsaciConnectionController extends Controller
{
    public function edit(): Response
    {
        $connection = AsaciConnection::current()?->load('connectedBy:id,name');

        return Inertia::render('Settings/AsaciConnection', [
            'connection' => $connection ? [
                ...$connection->only(['base_url', 'workspace', 'broker_code', 'api_key', 'email']),
                'mode' => $connection->usesApiKey() ? 'api_key' : 'account',
                'connected_by' => $connection->connectedBy?->name,
                'connected_at' => $connection->created_at?->toDateString(),
            ] : null,
        ]);
    }

    /**
     * La connexion est éprouvée avant d'être enregistrée : celle en vigueur n'est jamais remplacée par une
     * connexion qui ne fonctionne pas.
     */
    public function update(SaveAsaciConnectionRequest $request, AsaciClient $client): RedirectResponse
    {
        $connection = $request->connection();

        try {
            $client->using($connection)->durations();
        } catch (AsaciException $exception) {
            $message = match (true) {
                $exception->isBlockedByFirewall() => 'Le pare-feu de la plateforme ASACI bloque notre serveur : demandez à ASACI d’autoriser son adresse IP.',
                in_array($exception->response()?->status(), [401, 403], true) => 'La plateforme ASACI refuse cette connexion : vérifiez l’adresse, l’espace de travail, le code courtier et les identifiants.',
                default => $exception->getMessage(),
            };

            return back()->withErrors(['connection' => $message]);
        }

        $connection->connected_by_id = $request->user()->id;
        $connection->save();

        return back()->with('success', 'Connexion ASACI enregistrée.');
    }
}
