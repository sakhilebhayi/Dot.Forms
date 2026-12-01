<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use App\Support\EssentialCron;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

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
        // EA-2 (S-21): only when the host sits behind a proxy the owner names (comma separated addresses, or "*" for the provider's
        // edge) is X-Forwarded-For believed; otherwise the connecting address is the respondent's address. Read from config (EA-5), so
        // it keeps working once the configuration is cached.
        if (filled($proxies = config('security.trusted_proxies'))) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)));
        }

        EssentialCron::listen();

        // R-50: Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        Livewire::addPersistentMiddleware([EnsureCompanyEntitled::class]);

        Gate::define('canCreateForm', fn (User $user, Team $team) => $user->can('canCreateForm', $team));
        Gate::define('canEditForm', fn (User $user, Team $team) => $user->can('canEditForm', $team));
        Gate::define('canViewSubmissions', fn (User $user, Team $team) => $user->can('canViewSubmissions', $team));
    }
}
