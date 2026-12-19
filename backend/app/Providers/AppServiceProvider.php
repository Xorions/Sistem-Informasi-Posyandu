<?php

namespace App\Providers;

use App\Models\ParentModel;
use App\Policies\ParentPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->assertSafeProductionConfig();

        Gate::policy(ParentModel::class, ParentPolicy::class);
        Gate::policy(\App\Models\SpecialCareEnrollment::class, \App\Policies\SpecialCareEnrollmentPolicy::class);

        // Rate limiter kombinasi email + IP untuk proteksi brute force
        RateLimiter::for('login', function (Request $request) {
            $email = (string) $request->input('email');

            return Limit::perMinute(5)->by(strtolower($email).'|'.$request->ip());
        });
    }

    /**
     * Fail-fast pada boot saat APP_ENV=production jika konfigurasi keamanan tidak aman.
     */
    private function assertSafeProductionConfig(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        if ((bool) config('app.debug', false) === true) {
            throw new RuntimeException(
                'Konfigurasi tidak aman: APP_DEBUG wajib bernilai false saat APP_ENV=production.'
            );
        }

        if (trim((string) config('app.key', '')) === '') {
            throw new RuntimeException(
                'Konfigurasi tidak aman: APP_KEY wajib diisi saat APP_ENV=production.'
            );
        }
    }
}
