<?php

namespace App\Providers;

use App\Policies\FamilyPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Gate::define('family-view', [FamilyPolicy::class, 'view']);
        Gate::define('family-edit', [FamilyPolicy::class, 'edit']);
        Gate::define('family-admin', [FamilyPolicy::class, 'administer']);
    }
}
