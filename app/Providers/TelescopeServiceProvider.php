<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (! class_exists(Telescope::class)) {
            return;
        }

        // Completely disable Telescope in production or when disabled via config
        // to avoid accumulating static filter closures across application boots.
        if ($this->app->environment('production') || ! (bool) $this->app->make('config')->get('telescope.enabled', false)) {
            Telescope::stopRecording();

            return;
        }

        $this->hideSensitiveRequestDetails();

        $isLocal = $this->app->environment('local');

        Telescope::filter(static function (IncomingEntry $entry) use ($isLocal) {
            return $isLocal ||
                $entry->isReportableException() ||
                $entry->isFailedRequest() ||
                $entry->isFailedJob() ||
                $entry->isScheduledTask() ||
                $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        if (! class_exists(Telescope::class)) {
            return;
        }

        if ($this->app->environment('local')) {
            return;
        }

        // Hide sensitive request parameters
        Telescope::hideRequestParameters([
            '_token',
            'password',
            'password_confirmation',
            'api_key',
            'secret',
            'token',
        ]);

        // Hide sensitive headers
        Telescope::hideRequestHeaders([
            'cookie',
            'x-csrf-token',
            'x-xsrf-token',
            'authorization',
            'php-auth-pw',
        ]);
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function ($user) {
            // Only allow Super Admin role to access Telescope
            // Add specific admin emails as a secondary check
            return $user->hasRole('Super Admin') ||
                in_array($user->email, [
                    // Add specific admin emails here in non-production environments
                    // DO NOT commit actual admin emails to version control
                ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (class_exists(TelescopeApplicationServiceProvider::class)) {
            $this->gate();
        }
    }
}
