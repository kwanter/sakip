<?php

namespace Tests;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use ReflectionObject;
use ReflectionProperty;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    private static int $memoryCleanupCounter = 0;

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

    protected function tearDown(): void
    {
        parent::tearDown();

        // PHPUnit retains every executed TestCase instance in memory until the run ends;
        // unset subclass fixture properties so Eloquent models and responses can be collected.
        $current = new ReflectionObject($this);

        for ($ref = $current; $ref !== false && $ref->getName() !== self::class; $ref = $ref->getParentClass()) {
            $className = $ref->getName();
            if (! str_starts_with($className, 'Tests\\')) {
                break;
            }

            foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED | ReflectionProperty::IS_PRIVATE) as $property) {
                if ($property->isStatic()
                    || (method_exists($property, 'isReadOnly') && $property->isReadOnly())
                    || $property->getDeclaringClass()->getName() !== $className) {
                    continue;
                }

                $name = $property->getName();
                Closure::bind(function () use ($name): void {
                    unset($this->{$name});
                }, $this, $className)();
            }
        }
        unset($current);

        // Collect in batches once the suite is large enough to need it.
        if (++self::$memoryCleanupCounter % 10 === 0 && memory_get_usage(true) > 64 * 1024 * 1024) {
            gc_collect_cycles();
            gc_mem_caches();
        }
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
