<?php

namespace App\Policies;

use App\Models\PerformanceIndicator;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class PerformanceIndicatorPolicy
{
    /**
     * Perform pre-authorization checks.
     *
     * @param  string  $ability
     * @return bool|null
     */
    public function before(User $user, $ability)
    {
        Log::info("PerformanceIndicatorPolicy@before: Checking ability '{$ability}' for User ID {$user->id}");
        if (Gate::forUser($user)->allows('isSuperAdmin')) {
            Log::info("PerformanceIndicatorPolicy@before: User ID {$user->id} is Super Admin, granting access.");

            return true;
        }
        Log::info("PerformanceIndicatorPolicy@before: User ID {$user->id} is not Super Admin, proceeding to policy methods.");
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        $result = $user->hasPermission('view any performance indicators')
            || $user->hasPermission('view-performance-indicators');
        Log::info("PerformanceIndicatorPolicy@viewAny: User ID {$user->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        $result = ($user->hasPermission('view performance indicators')
            || $user->hasPermission('view-performance-indicators'))
            && $user->instansi_id === $performanceIndicator->instansi_id;
        Log::info("PerformanceIndicatorPolicy@view: User ID {$user->id}, Indicator ID {$performanceIndicator->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        $result = $user->hasPermission('create performance indicators');
        Log::info("PerformanceIndicatorPolicy@create: User ID {$user->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        $result = $user->hasPermission('update performance indicators') && $user->instansi_id === $performanceIndicator->instansi_id;
        Log::info("PerformanceIndicatorPolicy@update: User ID {$user->id}, Indicator ID {$performanceIndicator->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can submit performance data for this
     * indicator.
     *
     * SECURITY: DataCollectionController::store() authorizes 'createData' but
     * no policy defined it, so every non-Super-Admin submission was a 403
     * (masked as 500 by later errors). The tenant check is the whole rule:
     * the indicator must belong to the caller's instansi.
     */
    public function createData(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        return $user->hasPermission('enter-and-submit-data-records')
            && $user->instansi_id === $performanceIndicator->instansi_id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        $result = $user->hasPermission('delete performance indicators') && $user->instansi_id === $performanceIndicator->instansi_id;
        Log::info("PerformanceIndicatorPolicy@delete: User ID {$user->id}, Indicator ID {$performanceIndicator->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        $result = $user->hasPermission('restore performance indicators') && $user->instansi_id === $performanceIndicator->instansi_id;
        Log::info("PerformanceIndicatorPolicy@restore: User ID {$user->id}, Indicator ID {$performanceIndicator->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, PerformanceIndicator $performanceIndicator): bool
    {
        $result = $user->hasPermission('force delete performance indicators') && $user->instansi_id === $performanceIndicator->instansi_id;
        Log::info("PerformanceIndicatorPolicy@forceDelete: User ID {$user->id}, Indicator ID {$performanceIndicator->id} - Result: ".($result ? 'true' : 'false'));

        return $result;
    }
}
