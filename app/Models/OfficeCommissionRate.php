<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Part (en %) de la commission ASACI accordée à un bureau, fixée par l'administrateur principal.
 */
class OfficeCommissionRate extends Model
{
    protected $fillable = ['office_code', 'rate'];

    protected function casts(): array
    {
        return ['rate' => 'float'];
    }

    /** Clé d'un bureau : son code ASACI en minuscules, vide pour les utilisateurs sans bureau. */
    public static function key(?string $officeCode): string
    {
        return strtolower(trim((string) $officeCode));
    }
}
