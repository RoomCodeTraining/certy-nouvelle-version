<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserCanManageAsaciConnection
{
    /**
     * Connexion ASACI du cabinet : root (main_office_admin) ou administrateur courtier (broker_admin).
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->canManageAsaciConnection()) {
            abort(403, 'Accès réservé à l’administrateur du cabinet.');
        }

        return $next($request);
    }
}
