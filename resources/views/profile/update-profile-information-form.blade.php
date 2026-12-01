@php($ssoOnly = \App\Support\CentralSignIn::active())
<x-form-section submit="updateProfileInformation">
    <x-slot name="title">
        {{ __('About you') }}
    </x-slot>

    <x-slot name="description">
        {{ $ssoOnly ? __('The name shown beside your work in this company. Your email is your InfoDot sign-in.') : __('Your name and the email address you sign in with.') }}
    </x-slot>

    <x-slot name="form">
        <div class="cb-field">
            <x-label for="name" value="{{ __('Name') }}" />
            <x-input id="name" type="text" wire:model="state.name" required autocomplete="name" />
            <x-input-error for="name" />
        </div>

        <div class="cb-field">
            <x-label for="email" value="{{ __('Email') }}" />
            <x-input id="email" type="email" wire:model="state.email" required autocomplete="username" :disabled="$ssoOnly" aria-describedby="{{ $ssoOnly ? 'email-managed' : '' }}" />
            @if ($ssoOnly)
                <p id="email-managed" class="cb-help cb-help--leaf">Change it on InfoDot and it follows you here at your next sign-in.</p>
            @endif
            <x-input-error for="email" />

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::emailVerification()) && ! $this->user->hasVerifiedEmail())
                <p class="cb-help cb-help--leaf">
                    {{ __('Your email address is unverified.') }}
                    <button type="button" class="cb-linkbtn" wire:click.prevent="sendEmailVerification">
                        {{ __('Send the verification email again.') }}
                    </button>
                </p>

                @if ($this->verificationLinkSent)
                    <p class="cb-saved" role="status">
                        {{ __('A new verification link has been sent to your email address.') }}
                    </p>
                @endif
            @endif
        </div>
    </x-slot>

    <x-slot name="actions">
        <x-action-message on="saved">
            {{ __('Saved.') }}
        </x-action-message>

        <x-button>
            {{ __('Save') }}
        </x-button>
    </x-slot>
</x-form-section>
