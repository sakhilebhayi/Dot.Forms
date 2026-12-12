<?php

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\FormsRecords;
use App\Services\InfoDot\FormsSummary;
use App\Services\InfoDot\FormsWorkReceiver;
use App\Support\EssentialCron;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Contracts\WorkReceiver;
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
        // Actionable workflows W2: InfoDot process steps done here become forms (work contract 0.4.2).
        $this->app->bind(WorkReceiver::class, FormsWorkReceiver::class);
        // Dot Connect: InfoDot lists this business's forms when a process is linked to one (knowledge to execution, Phase 3).
        $this->app->bind(RecordsProvider::class, FormsRecords::class);
        $this->app->bind(SummaryProvider::class, FormsSummary::class);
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
        // R-81: and, ahead of it, the follow of the person's companies (Livewire keeps the page's own order, where
        // FollowBusinessContext is before the check). A public form's updates carry neither: its route has neither.
        Livewire::addPersistentMiddleware([FollowBusinessContext::class, EnsureCompanyEntitled::class]);

        Gate::define('canCreateForm', fn (User $user, Team $team) => $user->can('canCreateForm', $team));
        Gate::define('canEditForm', fn (User $user, Team $team) => $user->can('canEditForm', $team));
        Gate::define('canViewSubmissions', fn (User $user, Team $team) => $user->can('canViewSubmissions', $team));
    }
}
