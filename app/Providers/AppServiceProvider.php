<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\StorageLocation;
use App\Observers\CategoryObserver;
use App\Observers\StorageLocationObserver;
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
}
