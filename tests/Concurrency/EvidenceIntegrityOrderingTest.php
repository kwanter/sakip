<?php

namespace Tests\Concurrency;

use App\Models\PerformanceData;
use App\Services\PerformanceDataUpdateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\EngineOrdering;
use Tests\Support\EngineOrderingHarness;

/**
 * AC-E17: real-engine qualification of the PUT ordering (spec sections 4.7
 * and 6.5). Run explicitly against a disposable engine database:
 *
 *   php artisan test tests/Concurrency/EvidenceIntegrityOrderingTest.php
 *
 * The file sits outside the default suites and never skips: a missing engine
 * is unverified evidence, not a pass. The participants are a real PUT through
 * the HTTP kernel in its own process and the qualifying fixture writer.
 */
class EvidenceIntegrityOrderingTest extends TestCase
{
    use EngineOrderingHarness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootEngine();
    }

    public function test_a_writer_that_locks_the_parent_first_makes_the_put_wait_then_refuse(): void
    {
        [$actor, $record, $documents, $sentinels] = $this->engineFixture();

        $writer = $this->writer();
        $writer->beginTransaction();
        $writer->table('performance_data')->where('id', $record->id)->lockForUpdate()->first();

        $put = $this->startPut($actor, $record, $this->draftInput($documents, 80.0, 'PUT lost the lock'));
        $putId = $this->awaitConnected($put);
        $barrier = $this->awaitBlockedOn($putId, EngineOrdering::connectionId($writer), $put);

        $this->assertSame('WAITING', $barrier['waiting_locks'][0]['status'] ?? null);
        $this->assertSame('performance_data', $barrier['waiting_locks'][0]['object'] ?? null);

        // From its locked read the writer stages the qualifying status write.
        $this->writeSubmittedStatus($writer, $record, $actor);
        $writer->commit();

        $response = $this->finish($put);

        $this->assertSame(403, $response['status']);
        $this->assertSame('Data terkunci; perubahan tidak diizinkan.', $response['body']['message'] ?? null);

        $row = $this->recordRow($record->id);
        $this->assertSame('submitted', $row->status);
        $this->assertSame(70.0, (float) $row->actual_value);
        $this->assertSame('Ordering fixture notes', $row->notes);
        $this->assertSame(['bukti-a.pdf', 'bukti-b.pdf'], $this->retainedEvidence($record->id));
        $this->assertSentinelsIntact($record->id, $sentinels);
        $this->assertSame(0, $this->putUpdateAudits(), 'a refused PUT writes no audit');
        $this->assertSame(1, $this->writerStatusAudits());

        $this->recordEvidence('writer_first', ['put_waited_seconds' => $barrier['seconds'], 'put_status' => $response['status'], 'waiting_locks' => $barrier['waiting_locks']]);
    }

    public function test_a_put_that_locks_first_commits_completely_before_a_later_writer_rereads(): void
    {
        [$actor, $record, $documents, $sentinels] = $this->engineFixture();

        $upload = EngineOrdering::storageRoot().'/uploads/e3.pdf';
        $uploadBytes = "%PDF-1.4 ordering upload E3\n";
        File::ensureDirectoryExists(dirname($upload));
        File::put($upload, $uploadBytes);

        // A held document row stops the PUT inside its own transaction, after
        // it locked the parent and before it locks the evidence rows.
        $holder = $this->writer();
        $holder->beginTransaction();
        $holder->table('evidence_documents')->where('id', $documents[0]->id)->lockForUpdate()->first();

        $put = $this->startPut($actor, $record, $this->draftInput($documents, 85.0, 'PUT committed first'), [['path' => $upload, 'name' => 'e3.pdf']]);
        $putId = $this->awaitConnected($put);
        $first = $this->awaitBlockedOn($putId, EngineOrdering::connectionId($holder), $put);

        $held = array_filter($this->recordLocks($putId), fn ($lock) => $lock['object'] === 'performance_data');
        $this->assertContains('GRANTED', array_column($held, 'status'), 'the PUT holds the parent lock while it waits');

        // The later review writer waits on the PUT's parent lock.
        $later = $this->startScript('lock-parent-writer.php', [$record->id, $actor->id]);
        $laterId = $this->awaitConnected($later);
        $second = $this->awaitBlockedOn($laterId, $putId, $later);

        // Releasing the document row lets the PUT finish completely first.
        $holder->commit();

        $response = $this->finish($put);
        $writer = $this->finish($later);

        $this->assertSame(200, $response['status']);
        $this->assertSame('draft', $this->headerValue($response, 'X-Performance-Data-Status'));
        $this->assertSame('none', $this->headerValue($response, 'X-Evidence-Cleanup'));

        // The later writer re-read the PUT's committed state after its own lock.
        $this->assertTrue($writer['staged']);
        $this->assertSame('draft', $writer['snapshot']['status']);
        $this->assertSame(85.0, (float) $writer['snapshot']['actual_value']);
        $this->assertSame('PUT committed first', $writer['snapshot']['notes']);
        $this->assertSame(['bukti-a.pdf', 'bukti-b.pdf', 'e3.pdf'], $writer['snapshot']['evidence']);
        $this->assertSame(1, $writer['snapshot']['update_audits']);
        $this->assertTrue($writer['snapshot']['bytes_present']);

        $row = $this->recordRow($record->id);
        $this->assertSame('submitted', $row->status);
        $this->assertSame(85.0, (float) $row->actual_value);
        $this->assertSame('PUT committed first', $row->notes);
        $this->assertSame(['bukti-a.pdf', 'bukti-b.pdf', 'e3.pdf'], $this->retainedEvidence($record->id));
        $this->assertSentinelsIntact($record->id, $sentinels);
        $uploaded = DB::table('evidence_documents')->where('file_name', 'e3.pdf')->whereNull('deleted_at')->value('file_path');
        $this->assertSame(hash('sha256', $uploadBytes), hash_file('sha256', EngineOrdering::storageRoot().'/'.$uploaded));
        $this->assertSame(1, $this->putUpdateAudits());
        $this->assertSame(1, $this->writerStatusAudits());

        $this->recordEvidence('put_first', ['put_waited_seconds' => $first['seconds'], 'later_writer_waited_seconds' => $second['seconds'], 'put_status' => $response['status'], 'later_writer_snapshot' => $writer['snapshot']]);
    }

    public function test_concurrent_puts_serialize_on_the_same_parent(): void
    {
        [$actor, $record, $documents, $sentinels] = $this->engineFixture();

        $holder = $this->writer();
        $holder->beginTransaction();
        $holder->table('evidence_documents')->where('id', $documents[0]->id)->lockForUpdate()->first();

        $first = $this->startPut($actor, $record, $this->draftInput($documents, 80.0, 'first'));
        $firstId = $this->awaitConnected($first);
        $this->awaitBlockedOn($firstId, EngineOrdering::connectionId($holder), $first);

        $second = $this->startPut($actor, $record, $this->draftInput($documents, 90.0, 'second'));
        $secondId = $this->awaitConnected($second);
        $barrier = $this->awaitBlockedOn($secondId, $firstId, $second);

        $holder->commit();

        $firstResponse = $this->finish($first);
        $secondResponse = $this->finish($second);

        $this->assertSame(200, $firstResponse['status']);
        $this->assertSame(200, $secondResponse['status']);

        $row = $this->recordRow($record->id);
        $this->assertSame('draft', $row->status);
        $this->assertSame(90.0, (float) $row->actual_value);
        $this->assertSame('second', $row->notes);

        // The second PUT's locked re-read saw the first PUT's committed write.
        $audits = DB::table('audit_logs')->where('module', 'SAKIP')->where('action', 'UPDATE')
            ->where(fn ($query) => $query->whereNull('activity')->orWhere('activity', ''))
            ->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertSame(70.0, (float) ($this->decoded($audits[0]->old_values)['actual_value'] ?? null));
        $this->assertSame(80.0, (float) $this->decoded($audits[1]->old_values)['actual_value']);
        $this->assertSame(90.0, (float) $this->decoded($audits[1]->new_values)['actual_value']);

        $this->assertSentinelsIntact($record->id, $sentinels);
        $this->assertSame(2, count($this->retainedEvidence($record->id)));
        $this->assertSame(0, $this->writerStatusAudits());

        $this->recordEvidence('put_vs_put', ['second_waited_seconds' => $barrier['seconds'], 'statuses' => [$firstResponse['status'], $secondResponse['status']]]);
    }

    public function test_a_stale_instance_is_refused_by_the_locked_reread(): void
    {
        [$actor, $record, $documents, $sentinels] = $this->engineFixture();
        $this->actingAs($actor);

        $stale = PerformanceData::query()->findOrFail($record->id);
        $this->assertSame('draft', $stale->status);

        // A competing writer locks and commits the parent without contention.
        $writer = $this->writer();
        $writer->beginTransaction();
        $this->writeSubmittedStatus($writer, $record, $actor);
        $writer->commit();

        try {
            app(PerformanceDataUpdateService::class)->update($actor, $stale->id, $this->draftInput($documents, 90.0, 'stale write'));
            $this->fail('A stale draft instance must not update a locked record.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('Data terkunci; perubahan tidak diizinkan.', $exception->getMessage());
        }

        $row = $this->recordRow($record->id);
        $this->assertSame('submitted', $row->status);
        $this->assertSame(70.0, (float) $row->actual_value);
        $this->assertSame('Ordering fixture notes', $row->notes);
        $this->assertSentinelsIntact($record->id, $sentinels);
        $this->assertSame(0, $this->putUpdateAudits());
        $this->assertSame(1, $this->writerStatusAudits());

        $this->recordEvidence('stale_instance', ['refused_with' => $exception->getMessage()]);
    }

    /** @return array<string, mixed> */
    private function decoded(mixed $json): array
    {
        $value = is_string($json) ? json_decode($json, true) : $json;

        return is_array($value) ? $value : [];
    }
}
