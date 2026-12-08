<?php

namespace EduLazaro\Larallow\Models;

use EduLazaro\Larallow\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolePermission extends Model
{
    protected $table = 'role_permissions';

    protected $fillable = ['role_id', 'permission'];

    /**
     * Check every row on its way in, whichever way it is created.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (RolePermission $rolePermission) {
            $role = $rolePermission->role ?? Role::find($rolePermission->role_id);

            $role?->ensureCanHold($rolePermission->permission);
        });
    }

    /**
     * Get the role that owns this permission.
     *
     * @return BelongsTo
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
