<?php

namespace Tests\Unit;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\SakipAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * F-01 root cause: the evidence, target, report, and criterion policies probe
 * the reserved dotted vocabulary (sakip.admin, sakip.evidence.download, ...)
 * that RolesAndPermissionsSeeder never creates, so every non-Super-Admin
 * check failed closed. SakipAuthority translates those reserved names onto
 * the roles and permissions that do exist.
 */
class SakipAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole(Role::firstOrCreate(['name' => $roleName], ['guard_name' => 'web']));

        return $user;
    }

    public static function roleFamilyProvider(): array
    {
        return [
            'super admin maps to admin' => ['Super Admin', 'sakip.admin', true],
            'super admin is not a collector' => ['Super Admin', 'sakip.data_collector', false],
            'executive maps to pimpinan' => ['Executive', 'sakip.pimpinan', true],
            'data collector maps to its family' => ['Data Collector', 'sakip.data_collector', true],
            'collector maps to the collector family' => ['Collector', 'sakip.data_collector', true],
            'assessor maps to its family' => ['Assessor', 'sakip.assessor', true],
            'auditor maps to its family' => ['Auditor', 'sakip.auditor', true],
            'executive is not an auditor' => ['Executive', 'sakip.auditor', false],
        ];
    }

    #[Test]
    #[DataProvider('roleFamilyProvider')]
    public function reserved_role_family_names_translate_to_seeded_roles(
        string $role,
        string $reservedName,
        bool $expected,
    ): void {
        $this->assertSame($expected, SakipAuthority::allows($this->userWithRole($role), $reservedName));
    }

    #[Test]
    public function an_unknown_role_holds_no_reserved_authority(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        foreach (['sakip.admin', 'sakip.pimpinan', 'sakip.data_collector', 'sakip.assessor', 'sakip.auditor'] as $name) {
            $this->assertFalse(SakipAuthority::allows($user, $name), "{$name} must deny for a role-less user");
        }
    }

    #[Test]
    public function a_seeded_permission_still_authorizes_through_the_facade(): void
    {
        // Granted directly: the point is that a real seeded permission keeps
        // working after the translation, independent of which role carries it.
        // The row is ensured here because a suite that runs with $seed = false
        // leaves the permission table empty for the rest of the process.
        Permission::firstOrCreate(['name' => 'view-performance-data', 'guard_name' => 'web']);

        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->givePermissionTo('view-performance-data');

        $this->assertTrue(SakipAuthority::allows($user, 'view-performance-data'));
        $this->assertFalse(SakipAuthority::allows($user, 'manage-permissions'));
    }

    #[Test]
    public function allows_any_matches_a_single_translated_name(): void
    {
        $user = $this->userWithRole('Data Collector');

        $this->assertTrue(SakipAuthority::allowsAny($user, [
            'sakip.evidence.download',
            'sakip.pimpinan',
            'sakip.assessor',
        ]));
        $this->assertFalse(SakipAuthority::allowsAny($user, ['sakip.admin', 'sakip.auditor']));
    }

    #[Test]
    public function evidence_download_authority_covers_every_reader_role(): void
    {
        foreach (['Data Collector', 'Collector', 'Assessor', 'Auditor', 'Executive'] as $role) {
            $this->assertTrue(
                SakipAuthority::allows($this->userWithRole($role), 'sakip.evidence.download'),
                "{$role} must be able to download evidence of its own instansi",
            );
        }
    }

    #[Test]
    public function evidence_write_authority_stays_with_the_uploaders(): void
    {
        $this->assertTrue(SakipAuthority::allows($this->userWithRole('Data Collector'), 'sakip.evidence.upload'));
        $this->assertFalse(SakipAuthority::allows($this->userWithRole('Auditor'), 'sakip.evidence.upload'));
    }

    #[Test]
    public function evidence_validation_authority_stays_with_the_assessors(): void
    {
        $this->assertTrue(SakipAuthority::allows($this->userWithRole('Assessor'), 'sakip.evidence.validate'));
        $this->assertFalse(SakipAuthority::allows($this->userWithRole('Data Collector'), 'sakip.evidence.validate'));
    }

    #[Test]
    public function a_role_holding_the_seeded_report_permission_also_holds_the_reserved_name(): void
    {
        // Government Official is seeded with view-reports while ReportPolicy
        // probes sakip.reports.view; the alias keeps the two in agreement.
        $this->assertTrue(SakipAuthority::allows($this->userWithRole('Government Official'), 'sakip.reports.view'));
    }
}
