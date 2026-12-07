<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use App\Policies\PerformanceDataPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-02): a submitted record could still
 * be edited through the update endpoint because PerformanceDataPolicy::update()
 * checked role and tenant only. CONTEXT.md "Status Dapat Edit" restricts edits
 * to draft and rejected; the guard must hold for Super Admin too, so it sits
 * outside Gate (spec-evidence-integrity-locking §4.2 step 4). The edit form
 * follows §4.6: a locked record redirects to its read-only detail page for
 * every actor, and the detail page omits the edit and delete actions by
 * status (spec §4.6).
 */
class PerformanceDataLockTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansi;

    private User $collector;

    private User $superAdmin;

    private User $deleteManager;

    private PerformanceIndicator $indicator;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'view-performance-data',
            'view-data-collection-forms',
            'enter-and-submit-data-records',
            'edit-own-data-submissions',
            'manage-high-level-settings',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-LOCK']);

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

        $this->deleteManager = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->deleteManager->givePermissionTo('manage-high-level-settings');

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

    public static function editableStatusProvider(): array
    {
        return [
            'draft stays editable' => ['draft'],
            'rejected stays editable' => ['rejected'],
        ];
    }

    public static function lockedStatusProvider(): array
    {
        return [
            'submitted is locked' => ['submitted'],
            'validated is locked' => ['validated'],
            'approved is locked' => ['approved'],
        ];
    }

    public static function lockedDeleteProvider(): array
    {
        return [
            'super admin cannot delete submitted record' => ['submitted', 'super-admin'],
            'permission holder cannot delete submitted record' => ['submitted', 'permission-holder'],
            'super admin cannot delete validated record' => ['validated', 'super-admin'],
            'permission holder cannot delete validated record' => ['validated', 'permission-holder'],
            'super admin cannot delete approved record' => ['approved', 'super-admin'],
            'permission holder cannot delete approved record' => ['approved', 'permission-holder'],
        ];
    }

    #[Test]
    #[DataProvider('editableStatusProvider')]
    public function a_collector_can_still_update_an_editable_record(string $status): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->collector)
            ->put(route('sakip.data-collection.update', $record), [
                'actual_value' => 66,
                'notes' => 'Koreksi',
            ])
            ->assertOk();

        $this->assertSame(66.0, (float) $record->fresh()->actual_value);
    }

    #[Test]
    #[DataProvider('lockedStatusProvider')]
    public function a_collector_cannot_update_a_locked_record(string $status): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->collector)
            ->put(route('sakip.data-collection.update', $record), [
                'actual_value' => 99,
                'notes' => 'Harusnya ditolak',
            ])
            ->assertForbidden();

        $this->assertSame(55.0, (float) $record->fresh()->actual_value);
    }

    #[Test]
    #[DataProvider('lockedStatusProvider')]
    public function a_super_admin_cannot_update_a_locked_record(string $status): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->superAdmin)
            ->put(route('sakip.data-collection.update', $record), [
                'actual_value' => 99,
                'notes' => 'Bypass attempt',
            ])
            ->assertForbidden();

        $this->assertSame(55.0, (float) $record->fresh()->actual_value);
    }

    #[Test]
    public function the_edit_form_redirects_to_the_read_only_detail_page_for_a_locked_record(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->collector)
            ->get(route('sakip.data-collection.edit', $record))
            ->assertRedirect(route('sakip.data-collection.show', $record));
    }

    #[Test]
    #[DataProvider('lockedStatusProvider')]
    public function a_super_admin_is_also_redirected_from_the_edit_form_of_a_locked_record(string $status): void
    {
        $record = $this->makeRecord($status);

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.edit', $record))
            ->assertRedirect(route('sakip.data-collection.show', $record));
    }

    #[Test]
    public function the_detail_page_omits_the_edit_action_for_a_locked_record_even_for_super_admin(): void
    {
        $record = $this->makeRecord('submitted');

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertSee('Data berstatus diajukan, tervalidasi, atau disetujui tidak dapat diubah.')
            ->assertDontSee(route('sakip.data-collection.edit', $record), false);
    }

    #[Test]
    public function the_detail_page_keeps_the_edit_action_for_an_editable_record_for_super_admin(): void
    {
        $record = $this->makeRecord('draft');

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee('Data berstatus diajukan, tervalidasi, atau disetujui tidak dapat diubah.')
            ->assertSee(route('sakip.data-collection.edit', $record), false);
    }

    #[Test]
    #[DataProvider('lockedStatusProvider')]
    public function the_detail_page_omits_the_delete_action_for_a_locked_record_even_for_super_admin(string $status): void
    {
        $record = $this->makeRecord($status);

        // The destroy URL is a prefix of the validate and reject URLs, so the
        // closing quote is what makes this assertion specific to the form.
        $deleteFormAction = 'action="'.route('sakip.data-collection.destroy', $record).'"';

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee($deleteFormAction, false);
    }

    #[Test]
    public function the_detail_page_keeps_the_delete_action_for_an_editable_record_for_super_admin(): void
    {
        $record = $this->makeRecord('draft');

        $this->actingAs($this->superAdmin)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertSee('action="'.route('sakip.data-collection.destroy', $record).'"', false);
    }

    /**
     * TASK-101 named three actors; only Super Admin was asserted.
     *
     * @return array<string, array{string, string}>
     */
    public static function lockRenderActorProvider(): array
    {
        return [
            'owner sees no delete on submitted' => ['submitted', 'owner'],
            'owner sees no delete on validated' => ['validated', 'owner'],
            'owner sees no delete on approved' => ['approved', 'owner'],
            'super admin sees no delete on submitted' => ['submitted', 'super-admin'],
            'super admin sees no delete on validated' => ['validated', 'super-admin'],
            'super admin sees no delete on approved' => ['approved', 'super-admin'],
            'permission holder sees no delete on submitted' => ['submitted', 'permission-holder'],
            'permission holder sees no delete on validated' => ['validated', 'permission-holder'],
            'permission holder sees no delete on approved' => ['approved', 'permission-holder'],
        ];
    }

    #[Test]
    #[DataProvider('lockRenderActorProvider')]
    public function the_detail_page_omits_the_delete_action_for_every_actor(string $status, string $actor): void
    {
        $record = $this->makeRecord($status);

        $user = match ($actor) {
            'owner' => $this->collector,
            'super-admin' => $this->superAdmin,
            'permission-holder' => $this->deleteManager,
        };

        // The holder needs read access to reach the page at all; otherwise the
        // 403 comes from view(), not from the delete lock this test proves.
        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'view-performance-data', 'guard_name' => 'web']));

        $this->actingAs($user)
            ->get(route('sakip.data-collection.show', $record))
            ->assertOk()
            ->assertDontSee('action="'.route('sakip.data-collection.destroy', $record).'"', false);
    }

    #[Test]
    public function the_detail_page_keeps_the_delete_action_for_a_draft_for_all_authorized_actors(): void
    {
        $record = $this->makeRecord('draft');
        $deleteFormAction = 'action="'.route('sakip.data-collection.destroy', $record).'"';

        $this->deleteManager->givePermissionTo(
            Permission::firstOrCreate(['name' => 'view-performance-data', 'guard_name' => 'web']),
        );

        foreach ([$this->superAdmin, $this->deleteManager] as $actor) {
            $this->actingAs($actor)
                ->get(route('sakip.data-collection.show', $record))
                ->assertOk()
                ->assertSee($deleteFormAction, false);
        }
    }

    #[Test]
    #[DataProvider('lockedStatusProvider')]
    public function the_delete_policy_refuses_a_locked_record_for_every_actor(string $status): void
    {
        // The controller guard aborts before authorize(), so this branch is only
        // reachable by calling the policy directly. Without this test the
        // `return false;` status guard is dead code to the coverage report
        // (Clover count=0), which is how a -1.66 pp regression slipped through.
        $record = $this->makeRecord($status);
        $policy = new PerformanceDataPolicy;

        $this->assertFalse($policy->delete($this->superAdmin, $record));
        $this->assertFalse($policy->delete($this->deleteManager, $record));
    }

    #[Test]
    public function the_delete_policy_allows_a_draft_for_an_authorized_actor_only(): void
    {
        $record = $this->makeRecord('draft');
        $policy = new PerformanceDataPolicy;

        $this->assertTrue($policy->delete($this->deleteManager, $record));

        $outsider = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);

        $this->assertFalse($policy->delete($outsider, $record));
    }

    #[Test]
    public function a_draft_record_is_deleted_by_a_permitted_user(): void
    {
        // Every other destroy case in this suite is a refusal. Without a positive
        // case, destroy() could regress to a permanent 403 and stay green.
        Storage::fake('local');
        Storage::fake('public');

        $record = $this->makeRecord('draft');

        $this->actingAs($this->deleteManager)
            ->delete(route('sakip.data-collection.destroy', $record))
            ->assertRedirect(route('sakip.data-collection.index'));

        $this->assertSoftDeleted('performance_data', ['id' => $record->id]);
        $this->assertSame(
            1,
            AuditLog::withoutGlobalScopes()->where('action', 'DELETE')->count(),
            'a successful delete must leave exactly one DELETE audit row',
        );
    }

    #[Test]
    #[DataProvider('lockedDeleteProvider')]
    public function locked_records_cannot_be_deleted_without_removing_evidence_or_logging(string $status, string $actor): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $record = $this->makeRecord($status);
        $path = 'evidence_documents/'.$record->id.'.txt';
        $bytes = 'evidence remains unchanged';
        Storage::disk('local')->put($path, $bytes);
        $evidence = EvidenceDocument::create([
            'performance_data_id' => $record->id,
            'file_name' => 'evidence.txt',
            'file_path' => $path,
            'file_type' => 'text/plain',
            'file_size' => strlen($bytes),
        ]);

        $this->actingAs($actor === 'super-admin' ? $this->superAdmin : $this->deleteManager)
            ->delete(route('sakip.data-collection.destroy', $record))
            ->assertForbidden();

        $this->assertDatabaseHas('performance_data', [
            'id' => $record->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('evidence_documents', [
            'id' => $evidence->id,
            'deleted_at' => null,
        ]);
        // Storage::disk() is annotated as the Filesystem contract, which does not
        // declare assertExists(); the concrete FilesystemAdapter does.
        $this->assertTrue(Storage::disk('local')->exists($path), 'evidence bytes must survive a refused delete');
        $this->assertSame($bytes, Storage::disk('local')->get($path));
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('action', 'DELETE')->count());
    }
}
