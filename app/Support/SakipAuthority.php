<?php

namespace App\Support;

use App\Models\User;

/**
 * Translation of the reserved dotted authority vocabulary onto the roles and
 * permissions the seeder actually provisions.
 *
 * The evidence, target, report, and assessment-criterion policies were written
 * against names like `sakip.admin` and `sakip.data_collector`. Those names are
 * deliberately reserved and never seeded (PermissionManagementController keeps
 * them out of reach), so every check failed closed: only a Super Admin, exempt
 * through Gate::before, could pass. This class maps each reserved name to the
 * seeded role that carries the same meaning, so a policy keeps its shape while
 * its authority expressions resolve against real data.
 */
final class SakipAuthority
{
    /** Roles that mean "system administrator". */
    public const ADMIN_ROLES = ['Super Admin'];

    /** Roles that mean "executive leadership" (CONTEXT.md: Pimpinan). */
    public const EXECUTIVE_ROLES = ['Executive'];

    /** Roles that collect performance data. Both are seeded, both collect. */
    public const DATA_COLLECTOR_ROLES = ['Data Collector', 'Collector'];

    /** Roles that assess submitted performance. */
    public const ASSESSOR_ROLES = ['Assessor'];

    /** Roles that audit assessments and reports. */
    public const AUDITOR_ROLES = ['Auditor'];

    /**
     * Reserved role-family names and the seeded roles each stands for.
     *
     * @var array<string, list<string>>
     */
    private const ROLE_FAMILIES = [
        'sakip.admin' => self::ADMIN_ROLES,
        'sakip.pimpinan' => self::EXECUTIVE_ROLES,
        'sakip.data_collector' => self::DATA_COLLECTOR_ROLES,
        'sakip.assessor' => self::ASSESSOR_ROLES,
        'sakip.auditor' => self::AUDITOR_ROLES,
    ];

    /**
     * Reserved evidence capabilities and the role families that may exercise
     * them. The grouping mirrors the audiences the evidence policy already
     * documented: every SAKIP role reads evidence, only collectors and
     * leadership upload it, assessors review it, auditors trace it.
     *
     * @var array<string, list<list<string>>>
     */
    private const EVIDENCE_CAPABILITIES = [
        'sakip.evidence.view' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES, self::ASSESSOR_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.download' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES, self::ASSESSOR_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.metadata' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES, self::ASSESSOR_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.create' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES],
        'sakip.evidence.upload' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES],
        'sakip.evidence.attach' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::DATA_COLLECTOR_ROLES, self::ASSESSOR_ROLES],
        'sakip.evidence.bulk_upload' => [self::ADMIN_ROLES, self::DATA_COLLECTOR_ROLES],
        'sakip.evidence.validate' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::ASSESSOR_ROLES],
        'sakip.evidence.reject' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::ASSESSOR_ROLES],
        'sakip.evidence.bulk_validate' => [self::ADMIN_ROLES, self::ASSESSOR_ROLES],
        'sakip.evidence.audit' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.audit_trail' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.validation_history' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::ASSESSOR_ROLES, self::AUDITOR_ROLES],
        'sakip.evidence.compliance' => [self::ADMIN_ROLES, self::EXECUTIVE_ROLES, self::ASSESSOR_ROLES, self::AUDITOR_ROLES],
    ];

    /**
     * Reserved capability names whose seeded counterpart exists under a
     * different literal. Government Official holds `view-reports`, while
     * ReportPolicy probes `sakip.reports.view`; without this alias that role
     * is granted a capability its own route denies.
     *
     * @var array<string, list<string>>
     */
    private const PERMISSION_ALIASES = [
        'sakip.reports.view' => ['view-reports'],
    ];

    /**
     * Does the user hold this name, as a seeded permission or as a reserved
     * name that translates onto one of its role families?
     */
    public static function allows(User $user, string $name): bool
    {
        if ($user->hasPermission($name)) {
            return true;
        }

        foreach (self::PERMISSION_ALIASES[$name] ?? [] as $seededName) {
            if ($user->hasPermission($seededName)) {
                return true;
            }
        }

        if (isset(self::ROLE_FAMILIES[$name])) {
            return $user->hasAnyRole(self::ROLE_FAMILIES[$name]);
        }

        foreach (self::EVIDENCE_CAPABILITIES[$name] ?? [] as $roleFamily) {
            if ($user->hasAnyRole($roleFamily)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the user hold any of the names? Mirrors hasAnyPermission() for the
     * reserved vocabulary.
     *
     * @param  list<string>  $names
     */
    public static function allowsAny(User $user, array $names): bool
    {
        foreach ($names as $name) {
            if (self::allows($user, $name)) {
                return true;
            }
        }

        return false;
    }
}
