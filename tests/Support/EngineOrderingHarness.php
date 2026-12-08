<?php

namespace Tests\Support;

use App\Constants\SystemRoles;
use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\AssertionFailedError;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;

/**
 * Instance side of the real-engine ordering harness: the disposable engine
 * database as the application default, a second independent writer connection,
 * lock barriers read from the engine itself, and the subprocess participants.
 * A missing or unsupported engine is unverified evidence, never a skip.
 */
trait EngineOrderingHarness
{
    private const WRITER = 'ordering_writer';

    /** @var array<string, mixed> */
    private static array $evidence = [];

    private static bool $engineRecorded = false;

    protected function bootEngine(): void
    {
        $config = EngineOrdering::connection();
        config([
            'database.default' => EngineOrdering::CONNECTION,
            'database.connections.'.EngineOrdering::CONNECTION => $config,
            'database.connections.'.self::WRITER => $config,
            'filesystems.disks.local.root' => EngineOrdering::storageRoot(),
        ]);

        $this->assertSame(DatabaseTransactionsManager::class, $this->app->make('db.transactions')::class);
        $this->assertSame(0, DB::connection(EngineOrdering::CONNECTION)->transactionLevel());
        $this->assertSame(0, DB::connection(self::WRITER)->transactionLevel());

        // Every case starts from the schema the code defines, on the disposable
        // database only; plain migrate would keep rows of an earlier run.
        $this->artisan('migrate:fresh', ['--database' => EngineOrdering::CONNECTION, '--force' => true])->assertExitCode(0);

        if (! self::$engineRecorded) {
            self::$engineRecorded = true;
            self::$evidence['engine'] = 'MySQL '.$this->engineVersion();
            self::$evidence['php'] = PHP_VERSION;
        }

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function engineVersion(): string
    {
        return (string) DB::connection(EngineOrdering::CONNECTION)->selectOne('SELECT VERSION() AS version')->version;
    }

    protected function recordEvidence(string $case, array $observed): void
    {
        self::$evidence['cases'][$case] = $observed;
    }

    public static function tearDownAfterClass(): void
    {
        // A run that never reached a case leaves the previous evidence alone.
        if (isset(self::$evidence['cases'])) {
            self::$evidence['database'] = getenv('ORDERING_DB_DATABASE') ?: null;
            self::$evidence['recorded_at'] = date('c');
            file_put_contents(EngineOrdering::EVIDENCE_FILE, json_encode(self::$evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }

        EngineOrdering::forgetStorageRoot();
        self::$engineRecorded = false;
        self::$evidence = [];
    }

    /**
     * The 007 submission fixture plus two retained sentinel documents.
     *
     * @return array{0: User, 1: PerformanceData, 2: EvidenceDocument[], 3: array<string, string>}
     */
    protected function engineFixture(): array
    {
        $institution = Instansi::factory()->create();
        $actor = User::factory()->create(['instansi_id' => $institution->id]);
        $actor->assignRole(Role::firstOrCreate(['name' => SystemRoles::SUPER_ADMIN, 'guard_name' => 'web']));
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->draft()->create([
            'performance_indicator_id' => $indicator->id, 'created_by' => $actor->id,
            'submitted_by' => $actor->id, 'actual_value' => 70, 'period' => now()->format('Y-m'),
            'created_at' => now()->startOfMonth(), 'collected_at' => null,
            'data_source' => null, 'collection_method' => null, 'notes' => 'Ordering fixture notes',
        ]);
        Target::factory()->create([
            'performance_indicator_id' => $indicator->id, 'year' => (int) now()->format('Y'),
            'target_value' => 100, 'minimum_value' => 0, 'created_by' => $actor->id, 'updated_by' => $actor->id,
        ]);

        $documents = [];
        $sentinels = [];

        foreach (['a', 'b'] as $suffix) {
            $name = "bukti-{$suffix}.pdf";
            $path = 'evidence_documents/'.$record->id.'/'.$name;
            $bytes = "%PDF-1.4 ordering sentinel {$suffix}\n";
            File::ensureDirectoryExists(dirname(EngineOrdering::storageRoot().'/'.$path));
            File::put(EngineOrdering::storageRoot().'/'.$path, $bytes);
            $documents[] = EvidenceDocument::forceCreate([
                'performance_data_id' => $record->id, 'file_name' => $name, 'file_path' => $path,
                'file_type' => 'application/pdf', 'file_size' => strlen($bytes), 'uploaded_by' => $actor->id,
            ]);
            $sentinels[$name] = hash('sha256', $bytes);
        }

        return [$actor, $record, $documents, $sentinels];
    }

    protected function writer(): Connection
    {
        $writer = DB::connection(self::WRITER);
        $this->assertSame(0, $writer->transactionLevel());

        return $writer;
    }

    /**
     * The qualifying writer protocol: the status write is staged only from a
     * locked, freshly read parent, on the writer's own transaction.
     */
    protected function writeSubmittedStatus(Connection $connection, PerformanceData $record, User $actor): void
    {
        $this->assertSame('draft', $connection->table('performance_data')->where('id', $record->id)->lockForUpdate()->value('status'));
        $connection->table('performance_data')->where('id', $record->id)->update([
            'status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => $actor->id,
        ]);
        AuditLog::on($connection->getName())->create([
            'user_id' => $actor->id, 'instansi_id' => $record->instansi_id, 'action' => 'UPDATE', 'module' => 'SAKIP',
            'activity' => 'ordering_writer_status', 'description' => 'Qualifying writer status write',
        ]);
    }

    /** @return list<array{waiting: int, blocking: int}> */
    protected function lockWaits(): array
    {
        return array_map(fn ($row) => ['waiting' => (int) $row->waiting, 'blocking' => (int) $row->blocking],
            DB::connection(EngineOrdering::CONNECTION)->select(
                'SELECT waiting.PROCESSLIST_ID AS waiting, blocking.PROCESSLIST_ID AS blocking
                 FROM performance_schema.data_lock_waits AS w
                 JOIN performance_schema.threads AS waiting ON waiting.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads AS blocking ON blocking.THREAD_ID = w.BLOCKING_THREAD_ID'
            ));
    }

    /** @return list<array{object: string, mode: string, status: string}> */
    protected function recordLocks(int $connectionId): array
    {
        return array_map(fn ($row) => ['object' => $row->OBJECT_NAME, 'mode' => $row->LOCK_MODE, 'status' => $row->LOCK_STATUS],
            DB::connection(EngineOrdering::CONNECTION)->select(
                'SELECT l.OBJECT_NAME, l.LOCK_MODE, l.LOCK_STATUS
                 FROM performance_schema.data_locks AS l
                 JOIN performance_schema.threads AS t ON t.THREAD_ID = l.THREAD_ID
                 WHERE t.PROCESSLIST_ID = ? AND l.LOCK_TYPE = ?',
                [$connectionId, 'RECORD']
            ));
    }

    /**
     * The explicit barrier: the engine itself reports that one participant
     * waits for the lock another one holds.
     *
     * @return array{wait: array{waiting: int, blocking: int}, seconds: float, waiting_locks: array<int, array{object: string, mode: string, status: string}>}
     */
    protected function awaitBlockedOn(int $waiting, int $blocking, Process $candidate): array
    {
        $startedAt = microtime(true);
        $deadline = $startedAt + 20.0;

        do {
            foreach ($this->lockWaits() as $wait) {
                if ($wait['waiting'] === $waiting && $wait['blocking'] === $blocking) {
                    return ['wait' => $wait, 'seconds' => round(microtime(true) - $startedAt, 3), 'waiting_locks' => $this->recordLocks($waiting)];
                }
            }

            if (! $candidate->isRunning()) {
                $this->fail("The participant finished before it blocked on the lock.\n".$candidate->getOutput().$candidate->getErrorOutput());
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new AssertionFailedError("Lock barrier not reached: connection $waiting never blocked on $blocking.\nlock waits: ".json_encode($this->lockWaits())."\n".$candidate->getOutput().$candidate->getErrorOutput());
    }

    protected function startScript(string $script, array $arguments = []): Process
    {
        $process = new Process([PHP_BINARY, EngineOrdering::supportPath($script), ...$arguments], base_path(), EngineOrdering::processEnvironment());
        $process->setTimeout(120);
        $process->start();

        return $process;
    }

    protected function startPut(User $actor, PerformanceData $record, array $input, array $uploads = []): Process
    {
        $jobs = EngineOrdering::storageRoot().'/jobs';
        File::ensureDirectoryExists($jobs);
        $job = $jobs.'/'.bin2hex(random_bytes(6)).'.json';
        File::put($job, json_encode(['url' => route('sakip.data-collection.update', $record), 'input' => $input, 'uploads' => $uploads], JSON_THROW_ON_ERROR));

        return $this->startScript('put-once.php', [(string) $actor->id, $job]);
    }

    protected function awaitConnected(Process $process): int
    {
        $deadline = microtime(true) + 30.0;

        do {
            foreach ($this->events($process) as $event) {
                if ($event['event'] === 'connected') {
                    return (int) $event['connection_id'];
                }
            }

            if (! $process->isRunning()) {
                $this->fail("The participant exited before connecting.\n".$process->getOutput().$process->getErrorOutput());
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new AssertionFailedError("The participant did not connect in time.\n".$process->getOutput().$process->getErrorOutput());
    }

    /** @return list<array<string, mixed>> */
    protected function events(Process $process): array
    {
        $events = [];

        foreach (explode("\n", $process->getOutput()) as $line) {
            if (str_starts_with($line, '{')) {
                $events[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $events;
    }

    /** @return array<string, mixed> the last event the participant printed */
    protected function finish(Process $process): array
    {
        $process->wait();
        $events = $this->events($process);
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertNotSame([], $events, $process->getOutput().$process->getErrorOutput());

        return $events[array_key_last($events)];
    }

    /** @return array<string, mixed> */
    protected function draftInput(array $documents, float $actualValue, string $notes): array
    {
        return [
            'intent' => 'save_draft', 'actual_value' => $actualValue, 'notes' => $notes,
            'existing_files' => array_map(fn (EvidenceDocument $document) => $document->id, $documents),
            'existing_files_present' => '1',
        ];
    }

    protected function recordRow(string $recordId): object
    {
        return DB::table('performance_data')->where('id', $recordId)->first();
    }

    /** @return list<string> */
    protected function retainedEvidence(string $recordId): array
    {
        return DB::table('evidence_documents')->where('performance_data_id', $recordId)->whereNull('deleted_at')->orderBy('file_name')->pluck('file_name')->all();
    }

    protected function putUpdateAudits(): int
    {
        return DB::table('audit_logs')->where('module', 'SAKIP')->where('action', 'UPDATE')
            ->where(fn ($query) => $query->whereNull('activity')->orWhere('activity', ''))
            ->count();
    }

    protected function writerStatusAudits(): int
    {
        return DB::table('audit_logs')->where('module', 'SAKIP')->where('action', 'UPDATE')->where('activity', 'ordering_writer_status')->count();
    }

    protected function assertSentinelsIntact(string $recordId, array $sentinels): void
    {
        foreach ($sentinels as $name => $hash) {
            $document = DB::table('evidence_documents')->where('performance_data_id', $recordId)->where('file_name', $name)->whereNull('deleted_at')->first();
            $this->assertNotNull($document, "$name must still be retained.");
            $this->assertSame($hash, hash_file('sha256', EngineOrdering::storageRoot().'/'.$document->file_path), "$name bytes must be intact.");
        }
    }

    protected function headerValue(array $response, string $name): ?string
    {
        foreach ($response['headers'] as $key => $values) {
            if (strcasecmp((string) $key, $name) === 0) {
                return $values[0] ?? null;
            }
        }

        return null;
    }
}
