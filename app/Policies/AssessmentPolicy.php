<?php

namespace App\Policies;

use App\Models\Assessment;
use App\Models\PerformanceData;
use App\Models\Scopes\InstansiScope;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssessmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user)
    {
        return $user->can('view-assessment-reports')
            || $user->can('view-assessments')
            || $user->can('submit-evaluation-findings')
            || $user->can('review-all-system-data');
    }

    public function view(User $user, Assessment $assessment)
    {
        if (! $this->sameTenant($user, $this->tenantId($assessment))) {
            return false;
        }

        if ($user->can('view-assessment-reports')
            || $user->can('view-assessments')
            || $user->can('review-all-system-data')) {
            return true;
        }

        return $user->can('submit-evaluation-findings')
            && $assessment->assessed_by === $user->id;
    }

    public function create(User $user)
    {
        return $user->can('submit-evaluation-findings');
    }

    public function update(User $user, Assessment $assessment)
    {
        if (! $this->sameTenant($user, $this->tenantId($assessment))) {
            return false;
        }

        return $user->can('submit-evaluation-findings')
            && $assessment->assessed_by === $user->id
            && $assessment->status === 'pending';
    }

    public function delete(User $user, Assessment $assessment)
    {
        return $user->can('manage-high-level-settings')
            && $this->sameTenant($user, $this->tenantId($assessment))
            && $assessment->status !== 'approved';
    }

    public function submitForReview(User $user, Assessment $assessment)
    {
        if (! $this->sameTenant($user, $this->tenantId($assessment))) {
            return false;
        }

        return $user->can('submit-evaluation-findings')
            && $assessment->assessed_by === $user->id
            && $assessment->status === 'pending';
    }

    public function review(User $user, Assessment $assessment)
    {
        if (! $this->sameTenant($user, $this->tenantId($assessment))) {
            return false;
        }

        return $user->can('review-all-system-data')
            && $assessment->status === 'in_review';
    }

    public function assess(User $user, PerformanceData $performanceData)
    {
        if (! $this->sameTenant($user, $performanceData->instansi_id)) {
            return false;
        }

        return $user->can('submit-evaluation-findings');
    }

    private function tenantId(Assessment $assessment): ?string
    {
        if (isset($assessment->instansi_id) && $assessment->instansi_id) {
            return $assessment->instansi_id;
        }

        if ($assessment->relationLoaded('performanceData')) {
            return $assessment->performanceData?->instansi_id;
        }

        if (! $assessment->performance_data_id) {
            return null;
        }

        return PerformanceData::withTrashed()
            ->withoutGlobalScope(InstansiScope::class)
            ->whereKey($assessment->performance_data_id)
            ->value('instansi_id');
    }

    private function sameTenant(User $user, ?string $instansiId): bool
    {
        if ($user->hasRole('Super Admin')) {
            return true;
        }

        if ($user->instansi_id === null) {
            return $user->hasAnyRole(['Executive', 'Auditor']);
        }

        return $instansiId !== null && $user->instansi_id === $instansiId;
    }
}
