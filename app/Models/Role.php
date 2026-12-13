<?php

namespace App\Models;

use App\Enums\Permission as PermissionEnum;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use BelongsToOrganization, HasFactory;

    protected $fillable = ['name', 'slug', 'description'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions')->withTimestamps();
    }

    public function hasPermission(PermissionEnum|string $permission): bool
    {
        $name = $permission instanceof PermissionEnum ? $permission->value : $permission;

        return $this->permissions->contains('name', $name);
    }

    /**
     * Replace this role's permissions with the given set.
     */
    public function syncPermissions(array $permissions): void
    {
        $names = array_map(
            fn ($p) => $p instanceof PermissionEnum ? $p->value : $p,
            $permissions,
        );

        $ids = Permission::whereIn('name', $names)->pluck('id');

        $this->permissions()->sync($ids);
        $this->load('permissions');
    }
}
