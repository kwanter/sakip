<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-05): the whole "Manajemen Kinerja"
 * sidebar block was wrapped in @can('manage-sakip'), a permission the seeder
 * never creates, so every non-Super-Admin saw only "Dashboard" while the routes
 * behind those links answered 200. The sidebar is now gated per link, on the
 * same permission the route itself checks.
 */
class SidebarNavigationVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-SIDEBAR']);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => in_array($roleName, ['Super Admin'], true) ? null : $this->instansi->id,
        ]);
        $user->assignRole(Role::firstOrCreate(['name' => $roleName], ['guard_name' => 'web']));

        return $user;
    }

    /**
     * @return list<string>
     */
    private function sidebarHrefs(User $user): array
    {
        $html = $this->actingAs($user)
            ->get(route('sakip.dashboard'))
            ->assertOk()
            ->getContent();

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        $sidebar = $document->getElementById('sidebar')
            ?? $document->getElementById('appSidebar');

        $this->assertNotNull($sidebar, 'the rendered shell has no sidebar element');

        $hrefs = [];

        foreach ($sidebar->getElementsByTagName('a') as $anchor) {
            $href = $anchor->getAttribute('href');

            if ($href === '' || $href === '#' || str_starts_with($href, 'javascript:')) {
                continue;
            }

            $hrefs[] = $href;
        }

        return array_values(array_unique($hrefs));
    }

    public static function roleProvider(): array
    {
        return [
            'super admin' => ['Super Admin'],
            'executive' => ['Executive'],
            'government official' => ['Government Official'],
            'assessor' => ['Assessor'],
            'auditor' => ['Auditor'],
            'data collector' => ['Data Collector'],
            'collector' => ['Collector'],
        ];
    }

    #[Test]
    #[DataProvider('roleProvider')]
    public function every_rendered_sidebar_link_opens_for_that_role(string $role): void
    {
        $user = $this->userWithRole($role);
        $hrefs = $this->sidebarHrefs($user);

        $this->assertNotSame([], $hrefs, "{$role} sees no sidebar link at all");

        foreach ($hrefs as $href) {
            $status = $this->actingAs($user)->get($href)->getStatusCode();

            $this->assertLessThan(
                400,
                $status,
                "{$role} is shown a sidebar link it cannot open: {$href} answered {$status}",
            );
        }
    }

    public static function expectedLinkProvider(): array
    {
        return [
            'data collector reaches data collection' => ['Data Collector', 'sakip.data-collection.index'],
            'collector reaches data collection' => ['Collector', 'sakip.data-collection.index'],
            'auditor reaches reports' => ['Auditor', 'sakip.reports.index'],
            'auditor reaches data collection' => ['Auditor', 'sakip.data-collection.index'],
            'executive reaches indicators' => ['Executive', 'sakip.indicators.index'],
            'executive reaches assessments' => ['Executive', 'sakip.assessments.index'],
            'assessor reaches assessments' => ['Assessor', 'sakip.assessments.index'],
            'government official reaches reports' => ['Government Official', 'sakip.reports.index'],
            'super admin reaches admin panel' => ['Super Admin', 'admin.dashboard'],
            'super admin reaches performance indicators' => ['Super Admin', 'sakip.indicators.index'],
        ];
    }

    #[Test]
    #[DataProvider('expectedLinkProvider')]
    public function a_role_that_may_open_a_route_is_shown_its_link(string $role, string $routeName): void
    {
        $user = $this->userWithRole($role);
        $hrefs = $this->sidebarHrefs($user);

        $this->assertContains(
            route($routeName),
            $hrefs,
            "{$role} may open {$routeName} but the sidebar does not link to it",
        );
    }

    #[Test]
    public function a_role_without_authority_is_not_shown_the_administration_block(): void
    {
        $hrefs = $this->sidebarHrefs($this->userWithRole('Data Collector'));

        $this->assertNotContains(route('admin.dashboard'), $hrefs);
        $this->assertNotContains(route('admin.users.index'), $hrefs);
        $this->assertNotContains(route('admin.permissions.index'), $hrefs);
    }

    #[Test]
    public function a_missing_audit_trail_permission_row_hides_the_link_instead_of_failing_the_page(): void
    {
        // The sidebar evaluates this gate on every page. A missing permission
        // row must fail closed; it must not turn every page into a 500.
        Permission::where('name', 'view-audit-trails')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->userWithRole('Auditor'))
            ->get(route('sakip.dashboard'))
            ->assertOk()
            ->assertDontSee(route('sakip.audit.index'));
    }
}
