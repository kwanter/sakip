<?php

// The qualifying fixture writer of spec section 6.5, in its own OS process: it
// owns a transaction, locks the parent with FOR UPDATE, re-reads parent and
// evidence from that locked snapshot, and only then stages the status write.
// Test support: never autoloaded and never part of the suites.

use App\Models\AuditLog;
use App\Models\PerformanceData;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EngineOrdering;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(ConsoleKernel::class)->bootstrap();

config([
    'database.default' => EngineOrdering::CONNECTION,
    'database.connections.'.EngineOrdering::CONNECTION => EngineOrdering::connection(),
    'filesystems.disks.local.root' => EngineOrdering::sharedStorageRoot(),
]);

[$recordId, $actorId] = [$argv[1], $argv[2]];

$connection = DB::connection();

echo json_encode(['event' => 'connected', 'connection_id' => EngineOrdering::connectionId($connection)]), "\n";
flush();

$connection->beginTransaction();
$staged = false;

try {
    $record = (new PerformanceData)->newQuery()->lockForUpdate()->findOrFail($recordId);
    $evidence = $record->evidenceDocuments()->orderBy('file_name')->get();
    $snapshot = [
        'status' => $record->status,
        'actual_value' => (float) $record->actual_value,
        'notes' => $record->notes,
        'evidence' => $evidence->pluck('file_name')->all(),
        'update_audits' => AuditLog::query()->where('module', 'SAKIP')->where('action', 'UPDATE')->count(),
        'bytes_present' => $evidence->every(fn ($document) => Storage::disk('local')->exists($document->file_path)),
    ];

    if ($record->status === 'draft' && $evidence->isNotEmpty()) {
        $record->forceFill(['status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => $actorId])->save();
        AuditLog::create([
            'user_id' => $actorId,
            'instansi_id' => $record->instansi_id,
            'action' => 'UPDATE',
            'module' => 'SAKIP',
            'activity' => 'ordering_writer_status',
            'description' => 'Qualifying writer status write',
            'new_values' => [
                'status' => 'submitted',
                'based_on_actual_value' => $snapshot['actual_value'],
                'based_on_evidence' => $snapshot['evidence'],
            ],
        ]);
        $staged = true;
    }

    $connection->commit();
} catch (Throwable $exception) {
    $connection->rollBack();
    throw $exception;
}

echo json_encode(['event' => 'committed', 'snapshot' => $snapshot, 'staged' => $staged], JSON_THROW_ON_ERROR), "\n";
