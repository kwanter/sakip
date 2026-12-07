<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PermissionManagementController extends Controller
{
    /**
     * Gate names consumed by routes/middleware but not seeded (can:view-audit-logs,
     * can:debug, can:manage-system-maintenance). Reserved like the seeded vocabulary:
     * Spatie resolves gate abilities by permission NAME, so these labels are authority.
     */
    private const RESERVED_GATE_PERMISSION_NAMES = [
        'view-audit-logs',
        'debug',
        'manage-system-maintenance',
    ];

    /**
     * Authority-bearing permission names consumed by policies but never seeded
     * (review STD-01). Each literal below is read from its consuming policy:
     * SakipDashboardPolicy (branch gates), EvidenceDocumentPolicy (sakip.evidence.*),
     * ReportPolicy/PerformanceMeasurementController (sakip.reports.*),
     * TargetPolicy (sakip.targets.*), EvidenceDocument/Target admin roles
     * (sakip.admin, sakip.pimpinan, sakip.assessor, sakip.auditor,
     * sakip.data_collector), PerformanceIndicatorPolicy (space-name family),
     * UserManagementController (admin.users.*), AdminSettingsController
     * (admin.settings.manage). Minting any of them via the store endpoint
     * would hand the creator unsupervised authority.
     *
     * Exemption: `manage-high-level-settings` is deliberately NOT reserved. It
     * is a seeded permission that policies also use as a Gate ability (a
     * High-Level Settings holder may delete performance data), so reserving it
     * would break the seeder and the delegation ceiling that depends on it.
     *
     * Note on breadth: `view` is the broadest name in this set. It is reserved
     * because UserManagementController calls authorize('view'), and a held
     * permission named exactly `view` would satisfy the Spatie name-match for
     * every model. No seeded permission uses that literal today.
     */
    private const RESERVED_POLICY_PERMISSION_NAMES = [
        // SakipDashboardPolicy branch gates
        'view-executive-dashboard',
        'view-data-entry-dashboard',
        'view-assessor-dashboard',
        'view-audit-dashboard',
        // EvidenceDocumentPolicy role-family names
        'sakip.admin',
        'sakip.pimpinan',
        'sakip.assessor',
        'sakip.auditor',
        'sakip.data_collector',
        // EvidenceDocumentPolicy capability family
        'sakip.evidence.attach',
        'sakip.evidence.audit',
        'sakip.evidence.audit_trail',
        'sakip.evidence.bulk_upload',
        'sakip.evidence.bulk_validate',
        'sakip.evidence.compliance',
        'sakip.evidence.create',
        'sakip.evidence.download',
        'sakip.evidence.metadata',
        'sakip.evidence.reject',
        'sakip.evidence.upload',
        'sakip.evidence.validate',
        'sakip.evidence.validation_history',
        'sakip.evidence.view',
        // ReportPolicy capability family
        'sakip.reports.analytics',
        'sakip.reports.approve',
        'sakip.reports.audit',
        'sakip.reports.bulk_export',
        'sakip.reports.bulk_generate',
        'sakip.reports.compliance',
        'sakip.reports.create',
        'sakip.reports.customize_template',
        'sakip.reports.download',
        'sakip.reports.executive',
        'sakip.reports.export',
        'sakip.reports.generate',
        'sakip.reports.history',
        'sakip.reports.operational',
        'sakip.reports.performance',
        'sakip.reports.schedule',
        'sakip.reports.trend',
        'sakip.reports.view',
        // TargetPolicy capability family
        'sakip.targets.analytics',
        'sakip.targets.audit',
        'sakip.targets.bulk_approve',
        'sakip.targets.bulk_set',
        'sakip.targets.compare',
        'sakip.targets.compliance',
        'sakip.targets.create',
        'sakip.targets.export',
        'sakip.targets.history',
        'sakip.targets.view',
        // PerformanceIndicatorPolicy space-name family
        'view any performance indicators',
        'view performance indicators',
        'create performance indicators',
        'update performance indicators',
        'delete performance indicators',
        'restore performance indicators',
        'force delete performance indicators',
        // Admin user/settings capability family (UserManagementController,
        // AdminSettingsController)
        'admin.settings.manage',
        'admin.users.export',
        'admin.users.impersonate',
        'admin.users.import',
        'admin.users.sessions',
        // AppServiceProvider SAKIP main gates (SakipPolicy)
        'sakip.view.dashboard',
        'sakip.view.performance-indicators',
        'sakip.view.performance-data',
        'sakip.view.assessments',
        'sakip.view.reports',
        'sakip.export.data',
        // AppServiceProvider dashboard view gate (SakipDashboardPolicy)
        'sakip.dashboard.view',
        // Remaining SakipDashboardPolicy branch gates
        'sakip.dashboard.assessor',
        'sakip.dashboard.audit',
        'sakip.dashboard.executive',
        'sakip.dashboard.data_collector',
        // AppServiceProvider isSuperAdmin gate — holding this name turns the
        // Spatie name-match into a full Super Admin bypass
        'isSuperAdmin',
        // UserPolicy admin gate (viewAuditLogs/manageSettings)
        'manage-settings',
        // TelescopeServiceProvider gate
        'viewTelescope',
        // Policy ability names checked via ->can(..., Model) — a held
        // permission with any of these names satisfies the Spatie name-match
        // Gate::before for EVERY model, universal-bypassing the policies
        // (ReservedPermissionVocabularyTest keeps this list mechanically
        // complete; extend it when the scan reports a new literal).
        'assignRoles',
        'assignPermissions',
        'manageProtectedAccount',
        'viewAny',
        'create',
        'update',
        'delete',
        'restore',
        'forceDelete',
        // Policy ability names consumed by Blade @can directives and
        // authorize() calls (sakip/reports, sakip/audit, sakip/data-collection,
        // sakip/assessments views): same name-match risk as the list above
        'approve',
        'download',
        'export',
        'reject',
        'review',
        'submitForReview',
        'validate',
        'viewCompliance',
        'withdraw',
        // Policy ability names reached through authorize() calls (same
        // name-match risk): AssessmentController, PerformanceMeasurementController,
        // DataCollectionController, ReportController, UserPolicy, SakipAuditController
        'assess',
        'calculate',
        'createData',
        'generateFile',
        'generateReport',
        'grantPermissions',
        'submitForApproval',
        'updatePassword',
        'view',
        'viewStatistics',
    ];

    public function __construct()
    {
        $this->middleware('can:manage-permissions');
    }

    /**
     * Reserved permission names: the seeded vocabulary plus route gate names.
     */
    private function reservedPermissionNames(): array
    {
        return array_values(array_unique(array_merge(
            RolesAndPermissionsSeeder::permissionNames(),
            self::RESERVED_GATE_PERMISSION_NAMES,
            self::RESERVED_POLICY_PERMISSION_NAMES,
        )));
    }

    private function abortIfReservedName(string $name, string $action): void
    {
        if (in_array($name, $this->reservedPermissionNames(), true)) {
            abort(403, 'Nama permission "'.$name.'" dilindungi dan tidak dapat '.$action.'.');
        }
    }

    /**
     * Display list of permissions with search
     */
    public function index(Request $request)
    {
        $query = Permission::withCount('roles', 'users');

        if ($request->has('search')) {
            $search = $request->get('search');
            $query->where('name', 'like', "%{$search}%");
        }

        $permissions = $query->paginate(15);

        return view('admin.permissions.index', compact('permissions'));
    }

    /**
     * Show form to create new permission
     */
    public function create()
    {
        return view('admin.permissions.create');
    }

    /**
     * Store new permission
     */
    public function store(Request $request)
    {
        // Guards precede validation: a reserved-name or out-of-ceiling mint
        // attempt is 403 even when the row already exists (unique would
        // otherwise mask the denial as a 422).
        if (! $request->user()->isAdmin()) {
            $requestedName = (string) $request->input('name');
            $this->abortIfReservedName($requestedName, 'dibuat');

            // Delegation ceiling (DEC-103(d)): a non-super-admin may only
            // (re)create a name it already holds; minting never-held names
            // would hand out unsupervised authority.
            if ($requestedName !== '' && ! in_array($requestedName, $request->user()->getAllPermissions()->pluck('name')->all(), true)) {
                abort(403, 'Anda hanya dapat membuat permission yang Anda pegang.');
            }
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                'unique:permissions,name',
            ],
            'guard_name' => ['nullable', 'string', 'max:255'],
        ]);

        // The application configures only the 'web' guard; a row on any other
        // guard would vanish from every web-guard authorization check.
        $validated['guard_name'] = 'web';

        Permission::create([
            'name' => $validated['name'],
            'guard_name' => $validated['guard_name'],
        ]);

        return redirect()
            ->route('admin.permissions.index')
            ->with('success', 'Permission created successfully.');
    }

    /**
     * Display permission details with roles and users
     */
    public function show(Permission $permission)
    {
        $permission->load(['roles', 'users']);

        return view('admin.permissions.show', compact('permission'));
    }

    /**
     * Show form to edit permission
     */
    public function edit(Permission $permission)
    {
        return view('admin.permissions.edit', compact('permission'));
    }

    /**
     * Update permission
     */
    public function update(Request $request, Permission $permission)
    {
        $user = $request->user();

        // Reserved identities must survive even the Super Admin Gate bypass
        // (same rationale as the reserved role name).
        $this->abortIfReservedName($permission->name, 'diubah');

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('permissions')->ignore($permission->id),
            ],
            'guard_name' => ['nullable', 'string', 'max:255'],
        ]);

        if (! $user->isAdmin()) {
            $this->abortIfReservedName($validated['name'], 'dibuat');

            // Delegation ceiling (DEC-103(d)): renaming a row the actor does not hold would
            // re-label authority the actor never had (Spatie resolves by name).
            if (! in_array($permission->name, $user->getAllPermissions()->pluck('name')->all(), true)) {
                abort(403, 'Anda hanya dapat mengubah permission yang Anda pegang.');
            }
        }

        $permission->update([
            'name' => $validated['name'],
            // Guard identity is server-owned (see store); renames stay on 'web'.
            'guard_name' => 'web',
        ]);

        return redirect()
            ->route('admin.permissions.index')
            ->with('success', 'Permission updated successfully.');
    }

    /**
     * Delete permission
     */
    public function destroy(Request $request, Permission $permission)
    {
        $user = $request->user();

        // Reserved permissions are the gate vocabulary; their removal would
        // cascade-revoke every non-super-admin holder (onDelete FKs).
        $this->abortIfReservedName($permission->name, 'dihapus');

        // In-use integrity: never silently cascade-revoke attached grants.
        if ($permission->roles()->exists() || $permission->users()->exists()) {
            abort(403, 'Permission masih terpasang pada peran atau pengguna dan tidak dapat dihapus.');
        }

        if (! $user->isAdmin() && ! in_array($permission->name, $user->getAllPermissions()->pluck('name')->all(), true)) {
            abort(403, 'Anda hanya dapat menghapus permission yang Anda pegang.');
        }

        $permission->delete();

        return redirect()
            ->route('admin.permissions.index')
            ->with('success', 'Permission deleted successfully.');
    }
}
