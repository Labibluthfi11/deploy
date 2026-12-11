<?php

namespace App\Providers;

use App\Contracts\FirebaseAccessTokenProvider;
use App\Models\Absensi;
use App\Models\IzinKeluar;
use App\Models\Notification;
use App\Models\ScheduledLembur;
use App\Observers\ApprovalRequestObserver;
use App\Observers\NotificationObserver;
use App\Services\Firebase\GoogleServiceAccountAccessTokenProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            FirebaseAccessTokenProvider::class,
            GoogleServiceAccountAccessTokenProvider::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Notification::observe(NotificationObserver::class);
        Absensi::observe(ApprovalRequestObserver::class);
        ScheduledLembur::observe(ApprovalRequestObserver::class);
        IzinKeluar::observe(ApprovalRequestObserver::class);

        if ($this->app->environment('production')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // Define Rate Limiter untuk API secara umum
        \Illuminate\Support\Facades\RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Rate Limiter lebih ketat untuk upload atau aksi sensitif
        \Illuminate\Support\Facades\RateLimiter::for('uploads', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });
    }
}
