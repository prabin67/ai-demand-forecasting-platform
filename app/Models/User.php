<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Permission as PermissionEnum;
use App\Exceptions\LastOwnerException;
use App\Services\Audit\AuditLogger;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The organization this user belongs to.
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    protected static function booted(): void
    {
        static::deleting(function (User $user) {
            if ($user->isLastOwner()) {
                throw new LastOwnerException;
            }

            // Recorded before the row goes. The description carries the email, because the user link is cleared on delete.
            if ($user->organization_id !== null) {
                AuditLogger::record(
                    'access.account_deleted',
                    "Deleted the account of {$user->email}",
                    null,
                    ['role' => $user->role?->name],
                    $user->organization_id,
                );
            }
        });
    }

    /**
     * Whether this user is the only person holding the Owner role in their organization.
     */
    public function isLastOwner(): bool
    {
        if ($this->organization_id === null || $this->role_id === null) {
            return false;
        }

        $ownerRoleId = Role::withoutGlobalScopes()
            ->where('organization_id', $this->organization_id)
            ->where('slug', 'owner')
            ->where('is_system', true)
            ->value('id');

        if ($ownerRoleId === null || $this->role_id !== $ownerRoleId) {
            return false;
        }

        return ! static::query()
            ->where('organization_id', $this->organization_id)
            ->where('role_id', $ownerRoleId)
            ->whereKeyNot($this->getKey())
            ->exists();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function hasPermission(PermissionEnum|string $permission): bool
    {
        return $this->role?->hasPermission($permission) ?? false;
    }

    /**
     * Whether this user may act on a record belonging to an organization.
     */
    public function belongsToOrganization(?int $organizationId): bool
    {
        return $organizationId !== null
            && $this->organization_id !== null
            && $this->organization_id === $organizationId;
    }
}
