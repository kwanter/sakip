<?php

namespace App\Providers;

use App\Models\Assessment;
use App\Models\AssessmentCriterion;
use App\Models\AuditLog;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\Kegiatan;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Program;
use App\Models\Report;
// SAKIP Models
use App\Models\SasaranStrategis;
use App\Models\Target;
// SAKIP Policies
use App\Models\User;
use App\Policies\AssessmentCriterionPolicy;
use App\Policies\AssessmentPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\EvidenceDocumentPolicy;
use App\Policies\InstansiPolicy;
use App\Policies\KegiatanPolicy;
use App\Policies\PerformanceDataPolicy;
use App\Policies\PerformanceIndicatorPolicy;
use App\Policies\ProgramPolicy;
use App\Policies\ReportPolicy;
use App\Policies\SakipDashboardPolicy;
use App\Policies\SakipPolicy;
use App\Policies\SasaranStrategisPolicy;
use App\Policies\TargetPolicy;
use App\View\Composers\SidebarQueueBadgeComposer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register CSP nonce as a singleton for security headers
        $this->app->singleton('csp-nonce', function () {
            return bin2hex(random_bytes(16));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SECURITY: one password policy for the whole application. Without a
        // default, every call site invented its own rule (the admin user forms
        // accepted 8 characters while the FormRequests demanded 12), so the
        // weakest rule was the one that actually ran.
        Password::defaults(function () {
            $rule = Password::min(12)->letters()->mixedCase()->numbers()->symbols();

            // The breach check calls an external service; keep it out of
            // tests and local work, where it would be flaky or offline.
            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });

        // SECURITY: Validate APP_KEY in production
        if (app()->environment('production')) {
            $appKey = config('app.key');
            if (empty($appKey) || strlen($appKey) < 32) {
                throw new \Exception(
                    'Invalid APP_KEY. A proper encryption key is required for production. '.
                        'Run: php artisan key:generate',
                );
            }
        }

        Gate::policy(Program::class, ProgramPolicy::class);
        Gate::policy(Kegiatan::class, KegiatanPolicy::class);
        Gate::policy(Instansi::class, InstansiPolicy::class);
        Gate::policy(
            SasaranStrategis::class,
            SasaranStrategisPolicy::class,
        );

        Gate::policy(
            PerformanceIndicator::class,
            PerformanceIndicatorPolicy::class,
        );

        // Register SAKIP policies (flat models; auto-discovery covers the rest)
        Gate::policy(PerformanceData::class, PerformanceDataPolicy::class);
        Gate::policy(Assessment::class, AssessmentPolicy::class);
        Gate::policy(Report::class, ReportPolicy::class);
        Gate::policy(EvidenceDocument::class, EvidenceDocumentPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(
            AssessmentCriterion::class,
            AssessmentCriterionPolicy::class,
        );

        // Explicitly register Target policy to override auto-discovery
        Gate::policy(
            Target::class,
            TargetPolicy::class,
        );

        // Super Admin bypass: Allow Super Admin to bypass all authorization checks
        Gate::before(function ($user, $ability) {
            return $user->hasRole('Super Admin') ? true : null;
        });

        // Gate abilities for admin middleware
        Gate::define('admin.dashboard', function (User $user) {
            return $user->isAdmin() || $user->hasPermission('admin.dashboard');
        });
        Gate::define('admin.settings', function (User $user) {
            return $user->isAdmin() || $user->hasPermission('admin.settings');
        });

        // SAKIP Dashboard Gates
        Gate::define('sakip.dashboard.view', [
            SakipDashboardPolicy::class,
            'viewDashboard',
        ]);
        Gate::define('sakip.dashboard.executive', [
            SakipDashboardPolicy::class,
            'viewExecutiveDashboard',
        ]);
        Gate::define('sakip.dashboard.data_collector', [
            SakipDashboardPolicy::class,
            'viewDataCollectorDashboard',
        ]);
        Gate::define('sakip.dashboard.assessor', [
            SakipDashboardPolicy::class,
            'viewAssessorDashboard',
        ]);
        Gate::define('sakip.dashboard.audit', [
            SakipDashboardPolicy::class,
            'viewAuditDashboard',
        ]);

        // SAKIP Main Gates
        Gate::define('sakip.view.dashboard', [
            SakipPolicy::class,
            'viewDashboard',
        ]);
        Gate::define('sakip.view.performance-indicators', [
            SakipPolicy::class,
            'viewPerformanceIndicators',
        ]);
        Gate::define('sakip.view.performance-data', [
            SakipPolicy::class,
            'viewPerformanceData',
        ]);
        Gate::define('sakip.view.assessments', [
            SakipPolicy::class,
            'viewAssessments',
        ]);
        Gate::define('sakip.view.reports', [
            SakipPolicy::class,
            'viewReports',
        ]);
        Gate::define('sakip.export.data', [
            SakipPolicy::class,
            'exportData',
        ]);

        Gate::define('isSuperAdmin', function ($user) {
            return $user->hasRole('Super Admin');
        });

        // Blade directives for roles and permissions
        Blade::if('role', function ($role) {
            $user = Auth::user();

            return $user && $user->hasRole($role);
        });

        Blade::if('anyrole', function (...$roles) {
            $user = Auth::user();

            return $user && $user->hasAnyRole($roles);
        });

        Blade::if('permission', function ($permission) {
            $user = Auth::user();

            return $user && $user->hasPermission($permission);
        });

        // NEW: Blade directive for CSP nonce
        // Usage in Blade templates: @cspnonce
        // Renders: nonce="random_value"
        Blade::directive('cspnonce', function () {
            return "<?php echo 'nonce=\"' . (app('csp-nonce') ?? '') . '\"'; ?>";
        });

        // NEW: Share csp_nonce helper with all views
        // Usage: {{ csp_nonce() }}
        View::composer('*', function ($view) {
            $view->with('csp_nonce_value', app('csp-nonce') ?? '');
        });

        // Sidebar queue badge for every page that renders layouts.modern (Spec §4.5, seam S4).
        View::composer('layouts.modern', SidebarQueueBadgeComposer::class);

        // Slow query logging (threshold: 150ms)
        DB::listen(function ($query) {
            $thresholdMs = 150;
            // $query->time is in milliseconds for Laravel 10+; guard if null
            $duration = method_exists($query, 'time') ? $query->time ?? 0 : 0;
            if ($duration >= $thresholdMs) {
                Log::channel('daily')->warning('Slow query detected', [
                    'sql' => $query->sql,
                    'bindings' => $query->bindings,
                    'time_ms' => $duration,
                    'connection' => property_exists($query, 'connectionName')
                        ? $query->connectionName
                        : null,
                ]);
            }
        });
    }
}
