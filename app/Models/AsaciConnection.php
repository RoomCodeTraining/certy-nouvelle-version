<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Connexion du cabinet à la plateforme ASACI, saisie par l'administrateur (Paramètres › Connexion ASACI) :
 * clé d'API (requêtes signées) ou compte prestataire (jeton). Chaque changement est une nouvelle ligne :
 * la plus récente est en vigueur.
 */
class AsaciConnection extends Model
{
    protected $fillable = ['base_url', 'workspace', 'broker_code', 'api_key', 'api_secret', 'email', 'password'];

    protected $hidden = ['api_secret', 'password'];

    protected function casts(): array
    {
        return ['api_secret' => 'encrypted', 'password' => 'encrypted'];
    }

    public static function current(): ?self
    {
        return static::query()->latest('id')->first();
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by_id');
    }

    public function usesApiKey(): bool
    {
        return filled($this->api_key) && filled($this->api_secret);
    }

    public function isComplete(): bool
    {
        return filled($this->base_url)
            && filled($this->workspace)
            && ($this->usesApiKey() || (filled($this->email) && filled($this->password)));
    }
}
