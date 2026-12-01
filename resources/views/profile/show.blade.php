@php
    // EA-7 (U-01): with the central sign-in on, the password, two-step codes and sessions belong to InfoDot. Forms has no
    // password to change, no second step to set and nothing to confirm a deletion with, so those leaves are not drawn.
    $ssoOnly = \App\Support\CentralSignIn::active();
    $infodotUrl = rtrim((string) config('ecosystem.platforms.infodot.url', 'https://infodot.co.za'), '/');
@endphp
<x-app-layout title="Account">
    <div class="cb-page--narrow">
        <header class="cb-pagehead">
            <div>
                <h1 class="cb-h1">Account</h1>
                <p class="cb-sub">{{ $ssoOnly ? 'You sign in through InfoDot. This is what Dot.Forms shows of you.' : 'Your name, your sign-in and the browsers you are signed in on.' }}</p>
            </div>
        </header>

        <div class="cb-leaves">
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-information-form')
            @endif

            @if ($ssoOnly)
                <x-action-section>
                    <x-slot name="title">Signing in</x-slot>
                    <x-slot name="description">One sign-in for every Dot platform.</x-slot>
                    <x-slot name="content">
                        <p class="cb-help">
                            Your password, two-step sign-in and signed-in browsers are looked after on InfoDot, so there is nothing to set here.
                            Signing out of Dot.Forms from the account menu ends this browser's session.
                        </p>
                        <div>
                            <a class="cb-btn" href="{{ $infodotUrl }}" rel="noopener">Manage sign-in on InfoDot</a>
                        </div>
                    </x-slot>
                </x-action-section>
            @else
                @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                    @livewire('profile.update-password-form')
                @endif

                @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                    @livewire('profile.two-factor-authentication-form')
                @endif

                @livewire('profile.logout-other-browser-sessions-form')

                @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                    @livewire('profile.delete-user-form')
                @endif
            @endif
        </div>
    </div>
</x-app-layout>
