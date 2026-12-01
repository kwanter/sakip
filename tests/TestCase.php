<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Indicates whether the default seeder should run before each test.
     */
    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Spatie caches permissions in memory; clear after RefreshDatabase reseeds
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Create a user with a specific role.
     */
    protected function createUserWithRole(string $roleName)
    {
        $role = Role::firstOrCreate(
            ['name' => $roleName],
            ['guard_name' => 'web']
        );

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }
}
