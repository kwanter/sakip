<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * RISK-001 (ego-browser QA 2026-12-04, F-02 follow-up): locking submitted
 * records removed the collector's only way back before validation. The owner
 * may withdraw a submitted record to draft. The owner and status rule must
 * hold outside Gate, so Super Admin, exempt through Gate::before, cannot
 * withdraw someone else's record.
 */
class PerformanceDataWithdrawTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansi;

    private User $owner;

    private User $reviewer;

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
            'submit-evaluation-findings',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-WITHDRAW']);
        $this->owner = $this->makeCollector();
        $this->reviewer = $this->makeCollector();
        $this->reviewer->givePermissionTo('submit-evaluation-findings');
        $this->reviewer->givePermissionTo('view-performance-data');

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

    private function makeCollector(): User
    {
        $collector = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $collector->givePermissionTo([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
        ]);

        return $collector;
    }

    private function makeRecord(string $status, ?User $owner = null): PerformanceData
    {
        $owner ??= $this->owner;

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
            'created_by' => $owner->id,
            'submitted_by' => $owner->id,
        ]);
    }

    #[Test]
    public function the_owner_withdraws_a_submitted_record_back_to_draft_and_it_is_audited(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertRedirect();

        $record->refresh();

        $this->assertSame('draft', $record->status);
        $this->assertTrue($record->isEditable());

        $log = AuditLog::where('action', 'WITHDRAW')->where('user_id', $this->owner->id)->first();

        $this->assertNotNull($log, 'the withdrawal must be written to the audit trail');
        $this->assertSame('SAKIP', $log->module);
        $this->assertSame($this->instansi->id, $log->instansi_id);
        $this->assertSame('submitted', $log->old_values['status']);
        $this->assertSame('draft', $log->new_values['status']);
    }

    #[Test]
    public function the_audit_trail_records_exactly_one_withdrawal_per_request(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertRedirect();

        $this->assertSame(1, AuditLog::where('action', 'WITHDRAW')->count());
    }

    #[Test]
    public function another_collector_of_the_same_instansi_cannot_withdraw(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->reviewer)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertForbidden();

        $this->assertSame('submitted', $record->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'WITHDRAW')->count());
    }

    #[Test]
    public function a_super_admin_who_is_not_the_owner_cannot_withdraw(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->superAdmin)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertForbidden();

        $this->assertSame('submitted', $record->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'WITHDRAW')->count());
    }

    public static function notSubmittedProvider(): array
    {
        return [
            'draft cannot be withdrawn' => ['draft'],
            'rejected cannot be withdrawn' => ['rejected'],
            'validated cannot be withdrawn' => ['validated'],
            'approved cannot be withdrawn' => ['approved'],
        ];
    }

    #[Test]
    #[DataProvider('notSubmittedProvider')]
    public function the_owner_cannot_withdraw_a_record_that_is_not_submitted(string $status): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertForbidden();

        $this->assertSame($status, $record->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'WITHDRAW')->count());
    }

    #[Test]
    public function a_submitted_record_can_be_withdrawn_and_submitted_again(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertRedirect();

        $record->refresh();
        $record->submit();
        $record->refresh();

        $this->assertSame('submitted', $record->status);
        $this->assertSame($this->owner->id, $record->submitted_by);
    }

    #[Test]
    public function a_validation_that_lands_before_the_write_keeps_its_outcome(): void
    {
        $record = $this->makeRecord('submitted');

        // The validator wins the race while the owner's request sits between
        // its authorization check and its write.
        PerformanceData::withoutGlobalScopes()->whereKey($record->getKey())->update(['status' => 'validated']);

        $this->actingAs($this->owner);

        $this->assertFalse($record->withdraw());
        $this->assertSame('validated', $record->fresh()->status);
        $this->assertSame(0, AuditLog::where('action', 'WITHDRAW')->count());
    }

    #[Test]
    public function a_soft_deleted_submitted_record_is_not_withdrawn_by_a_stale_instance(): void
    {
        $record = $this->makeRecord('submitted');

        PerformanceData::withoutGlobalScopes()->whereKey($record->getKey())->update(['deleted_at' => now()]);
        $this->actingAs($this->owner);

        $this->assertFalse($record->withdraw());

        $row = PerformanceData::withoutGlobalScopes()->whereKey($record->getKey())->first();
        $this->assertSame('submitted', $row->status);
        $this->assertNotNull($row->deleted_at);
    }

    #[Test]
    public function the_submitter_withdraws_even_when_someone_else_created_the_record(): void
    {
        $record = $this->makeRecord('submitted');
        PerformanceData::withoutGlobalScopes()->whereKey($record->getKey())->update(['created_by' => $this->reviewer->id]);

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertRedirect();

        $this->assertSame('draft', $record->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'WITHDRAW')->count());
    }

    #[Test]
    public function withdrawing_keeps_the_last_submission_trail(): void
    {
        $record = $this->makeRecord('submitted');
        $submittedAt = now()->subDay();
        PerformanceData::withoutGlobalScopes()->whereKey($record->getKey())->update(['submitted_at' => $submittedAt]);

        $this->actingAs($this->owner)
            ->post(route('sakip.data-collection.withdraw', $record))
            ->assertRedirect();

        $record->refresh();
        $this->assertSame($submittedAt->format('Y-m-d H:i:s'), $record->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->owner->id, $record->submitted_by);
    }

    #[Test]
    public function the_detail_page_offers_the_withdraw_action_only_to_the_owner_of_a_submitted_record(): void
    {
        $record = $this->makeRecord('submitted');
        $withdrawUrl = route('sakip.data-collection.withdraw', $record);

        $this->actingAs($this->owner)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertSee($withdrawUrl, false);

        $this->actingAs($this->reviewer)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee($withdrawUrl, false);

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee($withdrawUrl, false);
    }

    #[Test]
    public function the_detail_page_offers_no_withdraw_action_for_a_draft_record(): void
    {
        $record = $this->makeRecord('draft');

        $this->actingAs($this->owner)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee(route('sakip.data-collection.withdraw', $record), false);
    }
}
