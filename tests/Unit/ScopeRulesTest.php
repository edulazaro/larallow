<?php

namespace EduLazaro\Larallow\Tests\Unit;

use EduLazaro\Larallow\Models\Role;
use EduLazaro\Larallow\Permission;
use EduLazaro\Larallow\Tests\Support\Models\Account;
use EduLazaro\Larallow\Tests\Support\Models\Client;
use EduLazaro\Larallow\Tests\Support\Models\User;
use EduLazaro\Larallow\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

/**
 * A permission registered without scope types applies everywhere. One registered for some
 * scope types applies on those and nowhere else: it cannot be granted elsewhere, directly or
 * through a role, and a grant that got in anyway does not count. A check without a scope only
 * looks at global grants.
 */
class ScopeRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Permission::$registry = [];
        Permission::$impliedPermissions = [];

        Permission::create(['manage-account' => 'Manage account'])->for(User::class)->on(Account::class);
        Permission::create(['edit-client' => 'Edit client'])->for(User::class)->on(Client::class);
        Permission::create(['view-dashboard' => 'View dashboard'])->for(User::class);
    }

    protected function role(string $handle, ?string $scopeType): Role
    {
        return Role::create(['handle' => $handle, 'scope_type' => $scopeType]);
    }

    #[Test]
    public function a_role_cannot_hold_a_permission_of_another_scope_type(): void
    {
        $role = $this->role('account-manager', (new Account)->getMorphClass());

        $role->addPermission('manage-account');
        $this->assertSame(1, $role->permissions()->count());

        $this->expectException(InvalidArgumentException::class);
        $role->permissions()->create(['permission' => 'edit-client']);
    }

    #[Test]
    public function a_grant_that_got_in_anyway_does_not_count(): void
    {
        $user = User::create();
        $account = Account::create();
        $role = $this->role('account-manager', $account->getMorphClass());
        $role->addPermission('manage-account');
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'edit-client']);
        $user->assignRole($role, $account);

        $this->assertTrue($user->permissions('manage-account')->on($account)->check());
        $this->assertFalse($user->permissions('edit-client')->on($account)->check());
        $this->assertFalse($user->hasRolePermission('edit-client', $account));
        $this->assertFalse(User::withPermission('edit-client', $account)->get()->contains($user));
    }

    #[Test]
    public function a_scoped_role_only_goes_on_its_scope_type(): void
    {
        $user = User::create();
        $role = $this->role('account-manager', (new Account)->getMorphClass());

        $user->assignRole($role, Account::create());
        $this->assertSame(1, $user->roles()->count());

        foreach ([fn () => $user->assignRole($role, Client::create()), fn () => $user->assignRole($role), fn () => $user->syncRoles([$role->id], Client::create())] as $assign) {
            try {
                $assign();
                $this->fail('The role was assigned outside its scope type.');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(1, $user->roles()->count());
    }

    #[Test]
    public function a_scoped_permission_cannot_be_granted_globally(): void
    {
        $user = User::create();

        $this->expectException(InvalidArgumentException::class);
        $user->allow('manage-account');
    }

    #[Test]
    public function a_permission_without_scope_types_applies_everywhere(): void
    {
        $user = User::create();
        $account = Account::create();
        $user->allow('view-dashboard');
        $user->allow('view-dashboard', $account);

        $this->assertTrue($user->permissions('view-dashboard')->check());
        $this->assertTrue($user->permissions('view-dashboard')->on($account)->check());
    }

    #[Test]
    public function an_unregistered_permission_still_works_on_any_scope(): void
    {
        $user = User::create();
        $account = Account::create();
        $role = $this->role('legacy', $account->getMorphClass());
        $role->addPermission('legacy-permission');
        $user->assignRole($role, $account);

        $this->assertTrue($user->permissions('legacy-permission')->on($account)->check());
        $this->assertTrue($user->hasRolePermission('legacy-permission', $account));
    }

    #[Test]
    public function a_check_without_scope_only_looks_at_global_grants(): void
    {
        $user = User::create();
        $account = Account::create();
        $user->allow('manage-account', $account);
        $role = $this->role('account-manager', $account->getMorphClass());
        $role->addPermission('manage-account');
        $user->assignRole($role, $account);

        $this->assertTrue($user->permissions('manage-account')->on($account)->check());
        $this->assertFalse($user->permissions('manage-account')->check());
        $this->assertFalse($user->hasRolePermission('manage-account'));
        $this->assertFalse($user->hasAnyRolePermission('manage-account'));
        $this->assertFalse(User::withPermission('manage-account')->get()->contains($user));
    }

    #[Test]
    public function role_permission_checks_work_on_a_scope(): void
    {
        $user = User::create();
        $account = Account::create();
        $role = $this->role('account-manager', $account->getMorphClass());
        $role->addPermission('manage-account');
        $user->assignRole($role, $account);

        $this->assertTrue($user->hasRolePermission('manage-account', $account));
        $this->assertTrue($user->hasAnyRolePermission('manage-account', $account));
        $this->assertFalse($user->hasRolePermission('manage-account', Account::create()));
    }
}
