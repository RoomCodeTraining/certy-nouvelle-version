<?php

namespace App\Services\Asaci;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Échec d'un appel à la plateforme ASACI. Le message est destiné aux gestionnaires : il ne contient
 * aucun détail technique (consigné dans les journaux).
 */
class AsaciException extends RuntimeException
{
    /** Message unique pour toute défaillance technique (réseau, délai, erreur serveur, accès, configuration). */
    public const UNAVAILABLE = 'Plateforme ASACI indisponible. Réessayez dans quelques instants.';

    /**
     * Champs refusés par la plateforme (nom du champ ASACI => message), pour les afficher sous le formulaire.
     *
     * @var array<string, string>
     */
    public array $violations = [];

    public static function unavailable(?\Throwable $previous = null): self
    {
        return new self(self::UNAVAILABLE, previous: $previous);
    }

    /**
     * Réponse HTTP à l'origine de l'échec, s'il y en a eu une.
     */
    public function response(): ?Response
    {
        $previous = $this->getPrevious();

        return $previous instanceof RequestException ? $previous->response : null;
    }

    /**
     * Requête arrêtée par le pare-feu (Cloudflare) placé devant la plateforme : page HTML au lieu d'une réponse
     * de l'API. Les identifiants n'ont pas été lus, ils ne sont donc pas en cause.
     */
    public function isBlockedByFirewall(): bool
    {
        $response = $this->response();

        return $response?->status() === 403
            && ($response->header('cf-mitigated') !== '' || str_contains(strtolower($response->header('Content-Type')), 'text/html'));
    }

    /**
     * Accès refusé par l'API elle-même (403 hors pare-feu) : le compte connecté n'a pas le rôle requis.
     */
    public function isForbidden(): bool
    {
        return $this->response()?->status() === 403 && ! $this->isBlockedByFirewall();
    }

    /**
     * Refus métier (4xx) plutôt que défaillance technique : toute indisponibilité, même détaillée
     * (« Plateforme ASACI indisponible : la tarification n'a pas abouti… »), en est exclue.
     */
    public function isRefusal(): bool
    {
        return ! str_starts_with($this->getMessage(), 'Plateforme ASACI indisponible');
    }

    /**
     * Refus métier de la plateforme, avec le détail par champ s'il est fourni.
     *
     * @param  array<string, string>  $violations
     */
    public static function refused(string $message, array $violations = []): self
    {
        $exception = new self($message);
        $exception->violations = $violations;

        return $exception;
    }
}
