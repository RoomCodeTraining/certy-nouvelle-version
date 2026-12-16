<?php

namespace App\Models;

use App\Enums\EndorsementTypeEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Demande suivie sur la plateforme ASACI, de la prime au contrat émis : affaire nouvelle ou avenant.
 *
 * brouillon (prime à obtenir) → prime reçue → lien de paiement → émission en attente → émise.
 */
class AsaciRequest extends Model
{
    public const KIND_NEW_BUSINESS = 'new_business';

    public const KIND_ENDORSEMENT = 'endorsement';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_PAYMENT = 'payment';

    public const STATUS_ISSUING = 'issuing';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Prime à obtenir',
        self::STATUS_QUOTED => 'Prime reçue',
        self::STATUS_PAYMENT => 'Paiement attendu',
        self::STATUS_ISSUING => 'Émission en cours',
        self::STATUS_ISSUED => 'Émis',
        self::STATUS_CANCELLED => 'Abandonné',
    ];

    protected $fillable = [
        'reference', 'kind', 'endorsement_type', 'status', 'organization_id', 'created_by_id', 'company_id', 'client_id',
        'parent_contract_id', 'contract_id', 'details', 'quotation', 'asaci', 'amount', 'error', 'issued_at',
    ];

    protected function casts(): array
    {
        return [
            'endorsement_type' => EndorsementTypeEnum::class,
            'details' => 'array',
            'quotation' => 'array',
            'asaci' => 'array',
            'amount' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    public static function generateUniqueReference(): string
    {
        do {
            $reference = 'DA-'.strtoupper(Str::random(8));
        } while (self::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /** Même périmètre que les contrats : demandes dont le client est accessible à l'utilisateur. */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->whereIn('client_id', Client::query()->accessibleBy($user)->select('id'));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [self::STATUS_ISSUED, self::STATUS_CANCELLED]);
    }

    public function isEndorsement(): bool
    {
        return $this->kind === self::KIND_ENDORSEMENT;
    }

    public function label(): string
    {
        return $this->isEndorsement() ? $this->endorsement_type->label() : 'Affaire nouvelle';
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function parentContract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'parent_contract_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }
}
