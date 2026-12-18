<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    protected $guarded=[];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
            'external_token_expires_at' => 'datetime',
            'is_root' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /** Rôles ASACI de l'administrateur du cabinet. ASACI a remplacé main_office_admin par broker_admin. */
    public const ROOT_ROLES = ['main_office_admin', 'broker_admin'];

    /**
     * Profil root = accès global (toutes les données en base, aucune restriction org/owner).
     * Défini par le flag is_root ou par un des rôles ASACI de ROOT_ROLES (insensible à la casse).
     */
    public function isRoot(): bool
    {
        if (! empty($this->is_root)) {
            return true;
        }

        $code = is_string($this->user_role_code) ? strtolower(trim($this->user_role_code)) : '';
        $name = is_string($this->user_role_name) ? strtolower(trim($this->user_role_name)) : '';

        return in_array($code, self::ROOT_ROLES, true)
            || in_array($name, self::ROOT_ROLES, true)
            || str_contains($code, 'main_office_admin')
            || str_contains($name, 'main_office_admin');
    }

    /**
     * office_admin = Administrateur Représentation (ASACI).
     * Peut gérer la liste des utilisateurs (créer, modifier, activer/désactiver).
     */
    public function isOfficeAdmin(): bool
    {
        $code = is_string($this->user_role_code) ? strtolower(trim($this->user_role_code)) : '';
        $name = is_string($this->user_role_name) ? strtolower(trim($this->user_role_name)) : '';

        return $code === 'office_admin'
            || $name === 'office_admin'
            || str_contains($code, 'office_admin')
            || str_contains($name, 'office_admin');
    }

    /**
     * Rapport de production : tout le cabinet pour l'administrateur du cabinet,
     * les collaborateurs de son bureau pour l'administrateur représentation.
     */
    public function canViewProduction(): bool
    {
        return $this->isRoot() || $this->isOfficeAdmin();
    }

    /**
     * Producteurs dont l'utilisateur voit le travail (production, encaissements, commissions) : tout le cabinet
     * pour l'administrateur du cabinet, son bureau pour l'administrateur représentation, lui seul sinon.
     * Null pour l'administrateur du cabinet : aucune restriction.
     *
     * @return Builder<User>|null
     */
    public function visibleProducers(): ?Builder
    {
        if ($this->isRoot()) {
            return null;
        }

        $office = strtolower(trim((string) $this->office_code));

        return $this->isOfficeAdmin() && $office !== ''
            ? self::query()->whereRaw('LOWER(TRIM(office_code)) = ?', [$office])
            : self::query()->whereKey($this->id);
    }

    /**
     * Saisit l'accès ASACI du cabinet : réservé à l'administrateur du cabinet (root).
     */
    public function canManageAsaciConnection(): bool
    {
        return $this->isRoot();
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function hasCompletedOnboarding(): bool
    {
        return $this->onboarding_completed_at !== null;
    }

    public function currentOrganization(): ?Organization
    {
        return $this->organizations->first();
    }

    public function isAdminOf(Organization $organization): bool
    {
        $pivot = $this->organizations()->where('organization_id', $organization->id)->first()?->pivot;

        return $pivot && $pivot->role === 'admin';
    }
}
