<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Configuration shared by the ordering qualification test and its subprocess
 * scripts (spec-evidence-integrity-locking sections 4.7 and 6.5). Everything
 * comes from ORDERING_DB_* variables; nothing else is read.
 */
final class EngineOrdering
{
    public const CONNECTION = 'ordering';

    public const EVIDENCE_FILE = '/tmp/sakip-009-ordering-evidence.json';

    private static ?string $storageRoot = null;

    /**
     * @return array<string, mixed>
     */
    public static function connection(): array
    {
        $driver = getenv('ORDERING_DB_DRIVER') ?: '';
        $database = getenv('ORDERING_DB_DATABASE') ?: '';

        if ($driver !== 'mysql') {
            throw new RuntimeException('ORDERING_DB_DRIVER must be mysql: any other engine leaves the ordering evidence unverified.');
        }

        if (! preg_match('/^sakip_ordering_[a-z0-9_]+$/', $database)) {
            throw new RuntimeException('The ordering harness only runs on a disposable sakip_ordering_* database.');
        }

        return [
            'driver' => 'mysql',
            'url' => null,
            'host' => getenv('ORDERING_DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('ORDERING_DB_PORT') ?: 3306),
            'database' => $database,
            'username' => getenv('ORDERING_DB_USERNAME') ?: 'root',
            'password' => getenv('ORDERING_DB_PASSWORD') ?: '',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => [],
        ];
    }

    /**
     * One unique storage root per test class, shared with the subprocesses.
     */
    public static function storageRoot(): string
    {
        if (self::$storageRoot === null) {
            self::$storageRoot = sys_get_temp_dir().'/sakip-ordering-'.bin2hex(random_bytes(4));
        }

        File::ensureDirectoryExists(self::$storageRoot);

        return self::$storageRoot;
    }

    public static function forgetStorageRoot(): void
    {
        if (self::$storageRoot !== null) {
            File::deleteDirectory(self::$storageRoot);
            self::$storageRoot = null;
        }
    }

    /**
     * The storage root shared with this process, set only for the subprocess
     * participants; the test process itself never reads it.
     */
    public static function sharedStorageRoot(): string
    {
        $root = getenv('ORDERING_STORAGE_ROOT') ?: '';

        if ($root === '') {
            throw new RuntimeException('ORDERING_STORAGE_ROOT is not set: the participant cannot see the fixture bytes.');
        }

        File::ensureDirectoryExists($root);

        return $root;
    }

    public static function supportPath(string $script): string
    {
        return __DIR__.'/../Concurrency/Support/'.$script;
    }

    /**
     * The engine session id, as the lock views name it.
     */
    public static function connectionId(Connection $connection): int
    {
        return (int) $connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
    }

    /**
     * @return array<string, string>
     */
    public static function processEnvironment(): array
    {
        $environment = [];

        foreach (getenv() as $name => $value) {
            $environment[(string) $name] = (string) $value;
        }

        return [
            ...$environment,
            'APP_ENV' => 'testing',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array',
            'TELESCOPE_ENABLED' => 'false',
            'PULSE_ENABLED' => 'false',
            'NIGHTWATCH_ENABLED' => 'false',
            // The subprocess participants share the test's storage root.
            'ORDERING_STORAGE_ROOT' => self::storageRoot(),
        ];
    }
}
