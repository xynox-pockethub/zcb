<?php
// app/Providers/AppServiceProvider.php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // ── Force HTTPS in production ─────────────────────────
        if (app()->isProduction()) {
            URL::forceScheme('https');
        }

        // ── Strict model behavior in non-production ───────────
        // Throws exceptions for lazy loading, missing fillable, etc.
        if (!app()->isProduction()) {
            Model::shouldBeStrict();
        }

        // ── Prevent N+1 in production (log instead of throw) ──
        if (app()->isProduction()) {
            Model::handleLazyLoadingViolationUsing(function ($model, $relation) {
                \Illuminate\Support\Facades\Log::warning(
                    "Lazy loading violation: {$relation} on " . get_class($model)
                );
            });
        }
    }
}