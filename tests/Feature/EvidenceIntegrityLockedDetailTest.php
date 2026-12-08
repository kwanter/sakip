<?php

namespace Tests\Feature;

use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EvidenceIntegrityTestCase;

/**
 * Ticket-010 pins the authorized read-only detail presentation at S5.
 */
class EvidenceIntegrityLockedDetailTest extends EvidenceIntegrityTestCase
{
    private Instansi $instansi;

    private User $collector;

    private User $superAdmin;

    private PerformanceIndicator $indicator;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-PRESENTATION']);

        $this->collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->collector->assignRole(Role::firstOrCreate(['name' => 'Data Collector'], ['guard_name' => 'web']));
        $this->collector->givePermissionTo([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
        ]);

        $this->superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => null,
        ]);
        $this->superAdmin->assignRole(Role::firstOrCreate(['name' => 'Super Admin'], ['guard_name' => 'web']));

        $this->indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'frequency' => 'monthly',
        ]);
    }

    private function makeRecord(string $status): PerformanceData
    {
        Target::factory()->create([
            'performance_indicator_id' => $this->indicator->id,
            'year' => (int) date('Y'),
            'target_value' => 100,
        ]);

        return PerformanceData::factory()->create([
            'performance_indicator_id' => $this->indicator->id,
            'instansi_id' => $this->instansi->id,
            'period' => date('Y').'-02-01',
            'actual_value' => 55,
            'status' => $status,
            'created_by' => $this->collector->id,
            'submitted_by' => $this->collector->id,
        ]);
    }

    private function reader(string $actor): User
    {
        return $actor === 'super-admin' ? $this->superAdmin : $this->collector;
    }

    public static function lockedReaderProvider(): array
    {
        return [
            'collector submitted' => ['submitted', 'collector'],
            'collector validated' => ['validated', 'collector'],
            'collector approved' => ['approved', 'collector'],
            'super admin submitted' => ['submitted', 'super-admin'],
            'super admin validated' => ['validated', 'super-admin'],
            'super admin approved' => ['approved', 'super-admin'],
        ];
    }

    #[Test]
    #[DataProvider('lockedReaderProvider')]
    public function an_authorized_locked_detail_uses_status_neutral_lock_copy(string $status, string $actor): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->reader($actor))
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertSee('Data terkunci; perubahan tidak diizinkan.');
    }

    #[Test]
    #[DataProvider('lockedReaderProvider')]
    public function an_authorized_locked_detail_hides_ordinary_mutation_controls(string $status, string $actor): void
    {
        $record = $this->makeRecord($status);

        $response = $this->actingAs($this->reader($actor))
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk();

        $controls = [
            'edit' => 'href="'.route('sakip.data-collection.edit', $record).'"',
            'delete' => 'action="'.route('sakip.data-collection.destroy', $record).'"',
            'validate' => 'action="'.route('sakip.data-collection.validate-record', $record).'"',
            'reject' => 'action="'.route('sakip.data-collection.reject', $record).'"',
        ];
        $content = (string) $response->getContent();
        $visibleControls = array_keys(array_filter(
            $controls,
            static fn (string $markup): bool => str_contains($content, $markup),
        ));

        $this->assertSame([], $visibleControls, 'Locked details must not expose ordinary mutation controls.');
    }

    public static function authorizedReaderProvider(): array
    {
        return [
            'collector' => ['collector'],
            'super admin' => ['super-admin'],
        ];
    }

    #[Test]
    #[DataProvider('authorizedReaderProvider')]
    public function an_authorized_locked_detail_keeps_evidence_names_and_download_links(string $actor): void
    {
        $record = $this->makeRecord('validated');
        $evidence = EvidenceDocument::create([
            'performance_data_id' => $record->id,
            'file_name' => 'annual-performance-evidence.pdf',
            'file_path' => 'evidence_documents/annual-performance-evidence.pdf',
            'file_type' => 'application/pdf',
            'file_size' => 1024,
        ]);
        $downloadUrl = route('sakip.evidence.download', $evidence);

        $this->actingAs($this->reader($actor))
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertSee('annual-performance-evidence.pdf')
            ->assertSee($downloadUrl, false);
    }
}
