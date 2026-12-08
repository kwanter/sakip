<?php

// One real PUT through the HTTP kernel in its own OS process, so the request
// owns an independent database connection. Test support: never autoloaded and
// never part of the suites. Prints one JSON event per line on stdout.

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\EngineOrdering;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$application = require dirname(__DIR__, 3).'/bootstrap/app.php';
$application->make(ConsoleKernel::class)->bootstrap();

config([
    'database.default' => EngineOrdering::CONNECTION,
    'database.connections.'.EngineOrdering::CONNECTION => EngineOrdering::connection(),
    'filesystems.disks.local.root' => EngineOrdering::sharedStorageRoot(),
]);

$user = User::query()->findOrFail($argv[1]);
// setUser keeps the guard on this user without a session or a Login event.
Auth::guard('web')->setUser($user);

$job = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
$files = [];

foreach ($job['uploads'] ?? [] as $upload) {
    $files['evidence_files'][] = new UploadedFile($upload['path'], $upload['name'], 'application/pdf', null, true);
}

echo json_encode(['event' => 'connected', 'connection_id' => EngineOrdering::connectionId(DB::connection())]), "\n";
flush();

$request = Request::create($job['url'], 'PUT', $job['input'] ?? [], [], $files, ['HTTP_ACCEPT' => 'application/json']);
$response = $application->make(HttpKernel::class)->handle($request);

echo json_encode([
    'event' => 'response',
    'status' => $response->getStatusCode(),
    'headers' => $response->headers->all(),
    'body' => json_decode($response->getContent(), true),
    'raw' => json_decode($response->getContent()) === null ? $response->getContent() : null,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";

$application->make(HttpKernel::class)->terminate($request, $response);
