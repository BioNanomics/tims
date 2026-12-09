<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\StorageLocation;
use App\Observers\CategoryObserver;
use App\Observers\StorageLocationObserver;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        Vite::prefetch(concurrency: 3);

        $this->forceRootUrlFromAppUrl();

        // Register model observers for cache invalidation
        Category::observe(CategoryObserver::class);
        StorageLocation::observe(StorageLocationObserver::class);

        // Configure default password validation rules
        Password::defaults(function () {
            $rule = Password::min(8)
                ->letters()           // Require at least one letter
                ->mixedCase()         // Require both uppercase and lowercase
                ->numbers()           // Require at least one number
                ->symbols();          // Require at least one special character

            // Only check for compromised passwords in production
            if (app()->environment('production')) {
                $rule->uncompromised();
            }

            return $rule;
        });
    }

    /**
     * Build every absolute URL (reset, verification and invitation links)
     * from APP_URL instead of the request's Host / X-Forwarded-* headers, so
     * a forged request can't make the app email a link to another host
     * (#230). Skipped locally, where Sail can serve on a port APP_URL lacks.
     */
    private function forceRootUrlFromAppUrl(): void
    {
        if ($this->app->environment('local')) {
            return;
        }

        $appUrl = rtrim((string) config('app.url'), '/');

        if ($appUrl === '') {
            return;
        }

        URL::forceRootUrl($appUrl);
        URL::forceScheme(parse_url($appUrl, PHP_URL_SCHEME) ?: 'https');
    }
}
