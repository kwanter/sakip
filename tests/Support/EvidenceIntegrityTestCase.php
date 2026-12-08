<?php

namespace Tests\Support;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

abstract class EvidenceIntegrityTestCase extends TestCase
{
    private const CONNECTION = 'evidence_integrity';

    private static ?string $databasePath = null;

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$databasePath === null) {
            $path = tempnam(sys_get_temp_dir(), 'sakip-evidence-');
            $this->assertNotFalse($path, 'Could not create the isolated SQLite database.');
            self::$databasePath = $path;
        }

        config([
            'database.default' => self::CONNECTION,
            'database.connections.'.self::CONNECTION => [
                ...config('database.connections.sqlite'),
                'database' => self::$databasePath,
                'url' => null,
                'foreign_key_constraints' => true,
                // The file is a throwaway; skipping the per-commit fsync is the
                // single largest harness cost and does not change visibility.
                'synchronous' => 'OFF',
            ],
        ]);

        $connection = DB::connection(self::CONNECTION);
        $this->assertSame(DatabaseTransactionsManager::class, $this->app->make('db.transactions')::class);
        $this->assertSame(0, $connection->transactionLevel());

        if (! self::$migrated) {
            $this->artisan('migrate', ['--database' => self::CONNECTION])->assertExitCode(0);
            self::$migrated = true;
        } else {
            $schema = $connection->getSchemaBuilder();
            $schema->withoutForeignKeyConstraints(function () use ($connection, $schema): void {
                $connection->transaction(function () use ($connection, $schema): void {
                    foreach ($schema->getTableListing(schema: 'main', schemaQualified: false) as $table) {
                        if ($table !== 'migrations') {
                            $connection->table($table)->truncate();
                        }
                    }
                });
            });
        }

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null && self::$databasePath !== null) {
            DB::purge(self::CONNECTION);
        }

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$databasePath !== null) {
            unlink(self::$databasePath);
            self::$databasePath = null;
            self::$migrated = false;
        }

        parent::tearDownAfterClass();
    }
}
