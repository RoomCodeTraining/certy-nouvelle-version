<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lien de paiement ASAPay transmis au client pour une demande ASACI, et son issue.
 */
class AsaciPayment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Impayé',
        self::STATUS_PAID => 'Reçu',
        self::STATUS_FAILED => 'Échoué',
        self::STATUS_CANCELLED => 'Lien annulé',
    ];

    /** Statuts ASAPay d'un paiement qui n'aboutira pas : le client doit recevoir un nouveau lien. */
    public const ASACI_FAILURES = ['FAILED', 'EXPIRED', 'CANCELLED', 'CANCELED', 'REJECTED', 'ERROR', 'ABANDONED'];

    protected $fillable = [
        'asaci_request_id', 'created_by_id', 'status', 'asaci_status', 'reference', 'link', 'amount', 'due_at', 'paid_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Paiements des producteurs que l'utilisateur voit (voir User::visibleProducers). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $team = $user->visibleProducers();

        return $team === null ? $query : $query->whereIn('created_by_id', $team->select('id'));
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AsaciRequest::class, 'asaci_request_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
