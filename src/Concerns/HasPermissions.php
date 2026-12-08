<?php

namespace EduLazaro\Larallow\Concerns;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use EduLazaro\Larallow\Models\ActorPermission;
use Illuminate\Database\Eloquent\Model;
use EduLazaro\Larallow\Permissions;
use EduLazaro\Larallow\Permission;
use InvalidArgumentException;
use BackedEnum;

trait HasPermissions
{
    public function permissions(string|array|null $permissions = null): MorphMany|Permissions
    {
        if (is_null($permissions)) {
            return $this->morphMany(ActorPermission::class, 'actor');
        }

        return Permissions::query()->permissions($permissions)->for($this);
    }
    
    /**
     * Allow one or multiple permissions for the actor, optionally scoped by a model.
     *
     * @param string|BackedEnum|array<string|BackedEnum> $permissions The permission(s) to allow.
     * @param mixed|null $scope Polymorphic scope model instance or null.
     * @return void
     *
     * @throws InvalidArgumentException If any permission is not registered or not allowed for the actor/scope.
     */
    public function allow(string|BackedEnum|array $permissions, $scope = null): void
    {
        $permissionsArray = is_array($permissions) ? $permissions : [$permissions];

        $actorType = $this->getMorphClass();
        $scopeType = $scope?->getMorphClass();

        foreach ($permissionsArray as $permission) {
            $permissionValue = $permission instanceof BackedEnum ? $permission->value : $permission;

            if (!Permission::exists($permissionValue)) {
                throw new InvalidArgumentException("Permission '{$permissionValue}' is not registered.");
            }

            if (!Permission::appliesTo($permissionValue, $actorType, $scopeType)) {
                throw new InvalidArgumentException("Permission '{$permissionValue}' is not allowed for actor type '{$actorType}' and scope type '{$scopeType}'.");
            }

            // firstOrCreate y no create: conceder dos veces el mismo permiso deja una
            // fila, no dos. El indice unique no puede garantizarlo por si solo porque
            // scope_type y scope_id admiten nulos, y en SQL un nulo no es igual a otro
            // nulo, asi que dos concesiones globales identicas lo atraviesan.
            $this->permissions()->firstOrCreate([
                'permission' => $permissionValue,
                'scope_type' => $scopeType,
                'scope_id' => $scope?->getKey(),
            ]);
        }
    }

    public function deny(string|BackedEnum $permission, $scope = null): void
    {
        $this->permissions()
            ->where('permission', $permission instanceof BackedEnum ? $permission->value : $permission)
            ->when($scope, fn ($q) => $q->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey()))
            ->delete();
    }

    public function hasPermission(string|BackedEnum $permission, $scope = null): bool
    {
        return $this->hasPermissions($permission, $scope);
    }

    public function hasPermissions(string|BackedEnum|array $permissions, $scope = null): bool
    {
        $permissions = is_array($permissions) ? $permissions : [$permissions];

        $permissionValues = [];
        foreach ($permissions as $permission) {
            $permissionValues[] = $permission instanceof BackedEnum ? $permission->value : $permission;
        }

        $permissionValues = array_unique($permissionValues);

        $count = $this->permissions()
            ->whereIn('permission', $permissionValues)
            ->when($scope,
                fn ($q) => $q->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey()),
                fn ($q) => $q->whereNull('scope_type')->whereNull('scope_id')
            )
            ->count();

        return $count === count($permissionValues);
    }

    /**
     * Synchronize the actor's permissions for a given scope to match the provided permission handles.
     * 
     * @param string|BackedEnum|array<string|BackedEnum> $permissionHandles
     * @param Model|null $scope
     * @return void
     */
    public function syncPermissions(string|BackedEnum|array $permissionHandles, $scope = null): void
    {
        $handles = is_array($permissionHandles) ? $permissionHandles : [$permissionHandles];

        $permissionValues = [];
        foreach ($handles as $permission) {
            $permissionValues[] = $permission instanceof BackedEnum ? $permission->value : $permission;
        }

        $permissionValues = array_unique($permissionValues);

        $currentPermissions = $this->permissions()
            ->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey())
            ->pluck('permission')
            ->toArray();

        $toRemove = array_diff($currentPermissions, $permissionValues);
        $toAdd = array_diff($permissionValues, $currentPermissions);

        if (!empty($toRemove)) {
            $this->permissions()
                ->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey())
                ->whereIn('permission', $toRemove)
                ->delete();
        }

        foreach ($toAdd as $permissionHandle) {
            $this->allow($permissionHandle, $scope);
        }
    }

    /**
     * Scope to filter actors that have a specific permission either directly or through a role.
     * Automatically includes permissions that imply the requested permission.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string|BackedEnum $permission The permission to check
     * @param \Illuminate\Database\Eloquent\Model|null $scope Optional scope (Office, Group, etc.)
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithPermission($query, string|BackedEnum $permission, $scope = null)
    {
        // Get the requested permission + any permissions that imply it
        $permissionValues = Permission::getPermissionsIncluding($permission);

        $actorType = $query->getModel()->getMorphClass();
        $permissionValues = array_values(array_filter(
            $permissionValues,
            fn ($permission) => Permission::appliesTo($permission, $actorType, $scope?->getMorphClass())
        ));

        if (empty($permissionValues)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function($q) use ($permissionValues, $scope) {
            $q->whereHas('permissions', function($q2) use ($permissionValues, $scope) {
                $q2->whereIn('permission', $permissionValues);
                if ($scope) {
                    $q2->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey());
                } else {
                    $q2->whereNull('scope_type')->whereNull('scope_id');
                }
            })
            ->orWhereHas('roles', function($q2) use ($permissionValues, $scope) {
                if ($scope) {
                    $q2->where('actor_role.scope_type', $scope->getMorphClass())
                       ->where('actor_role.scope_id', $scope->getKey());
                } else {
                    $q2->whereNull('actor_role.scope_type')
                       ->whereNull('actor_role.scope_id');
                }
                $q2->whereHas('permissions', function($q3) use ($permissionValues) {
                    $q3->whereIn('permission', $permissionValues);
                });
            });
        });
    }

    /**
     * Scope to filter actors that have any of the specified permissions either directly or through a role.
     * Automatically includes permissions that imply the requested permissions.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param array<string|BackedEnum> $permissions Array of permissions to check
     * @param \Illuminate\Database\Eloquent\Model|null $scope Optional scope (Office, Group, etc.)
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAnyPermission($query, array $permissions, $scope = null)
    {
        $permissionValues = [];
        foreach ($permissions as $permission) {
            // For each permission, include it + any permissions that imply it
            $expanded = Permission::getPermissionsIncluding($permission);
            $permissionValues = array_merge($permissionValues, $expanded);
        }
        $permissionValues = array_unique($permissionValues);

        $actorType = $query->getModel()->getMorphClass();
        $permissionValues = array_values(array_filter(
            $permissionValues,
            fn ($permission) => Permission::appliesTo($permission, $actorType, $scope?->getMorphClass())
        ));

        if (empty($permissionValues)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function($q) use ($permissionValues, $scope) {
            $q->whereHas('permissions', function($q2) use ($permissionValues, $scope) {
                $q2->whereIn('permission', $permissionValues);
                if ($scope) {
                    $q2->where('scope_type', $scope->getMorphClass())->where('scope_id', $scope->getKey());
                } else {
                    $q2->whereNull('scope_type')->whereNull('scope_id');
                }
            })
            ->orWhereHas('roles', function($q2) use ($permissionValues, $scope) {
                if ($scope) {
                    $q2->where('actor_role.scope_type', $scope->getMorphClass())
                       ->where('actor_role.scope_id', $scope->getKey());
                } else {
                    $q2->whereNull('actor_role.scope_type')
                       ->whereNull('actor_role.scope_id');
                }
                $q2->whereHas('permissions', function($q3) use ($permissionValues) {
                    $q3->whereIn('permission', $permissionValues);
                });
            });
        });
    }

    /**
     * Scope to filter actors that have all of the specified permissions either directly or through roles.
     * Automatically includes permissions that imply the requested permissions.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param array<string|BackedEnum> $permissions Array of permissions to check
     * @param \Illuminate\Database\Eloquent\Model|null $scope Optional scope (Office, Group, etc.)
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithAllPermissions($query, array $permissions, $scope = null)
    {
        foreach ($permissions as $permission) {
            $query = $query->withPermission($permission, $scope);
        }

        return $query;
    }
}
