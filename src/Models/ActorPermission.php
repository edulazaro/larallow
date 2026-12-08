<?php

namespace EduLazaro\Larallow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use EduLazaro\Larallow\Permission;
use InvalidArgumentException;

class ActorPermission extends Model
{
    protected $table = 'actor_permissions';

    protected $appends = ['handle', 'label'];

    protected $fillable = [
        'actor_type',
        'actor_id',
        'scope_type',
        'scope_id',
        'permission',
    ];

    /**
     * Check every grant on its way in, whichever way it is created.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (ActorPermission $grant) {
            if (!Permission::appliesTo($grant->permission, $grant->actor_type, $grant->scope_type)) {
                $scope = $grant->scope_type ?? 'global';

                throw new InvalidArgumentException(
                    "Permission '{$grant->permission}' is not allowed for actor type '{$grant->actor_type}' and scope type '{$scope}'."
                );
            }
        });
    }

    /**
     * Get the handle permission attribute.
     *
     * @return string
     */
    public function getHandleAttribute(): string
    {
        return $this->permission;
    }

    /**
     * Get the handle permission attribute.
     *
     * @return string
     */
    public function getLabelAttribute(): string
    {
        return Permission::get($this->permission)?->label ?? $this->permission;
    }

    /**
     * Get the owning actor model.
     *
     * @return MorphTo
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the scope model this permission is scoped to.
     *
     * @return MorphTo
     */
    public function scope(): MorphTo
    {
        return $this->morphTo();
    }
}
