<x-action-section>
    <x-slot name="title">
        {{ __('Two-step sign-in') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Ask for a code from your phone as well as your password.') }}
    </x-slot>

    <x-slot name="content">
        <h3 class="cb-leaf__state">
            @if ($this->enabled)
                @if ($showingConfirmation)
                    {{ __('Finish turning on two-step sign-in.') }}
                @else
                    {{ __('Two-step sign-in is on.') }}
                @endif
            @else
                {{ __('Two-step sign-in is off.') }}
            @endif
        </h3>

        <p class="cb-help">
            {{ __('When it is on, signing in asks for a random code as well. You get the code from an authenticator app on your phone.') }}
        </p>

        @if ($this->enabled)
            @if ($showingQrCode)
                <p class="cb-help">
                    @if ($showingConfirmation)
                        {{ __('To finish, scan this QR code with your authenticator app, or type in the setup key, then enter the code it shows.') }}
                    @else
                        {{ __('Two-step sign-in is on. Scan this QR code with your authenticator app, or type in the setup key.') }}
                    @endif
                </p>

                <div class="cb-qr">
                    {!! $this->user->twoFactorQrCodeSvg() !!}
                </div>

                <p class="cb-help">
                    {{ __('Setup key') }}: <code class="cb-code">{{ decrypt($this->user->two_factor_secret) }}</code>
                </p>

                @if ($showingConfirmation)
                    <div class="cb-field">
                        <x-label for="code" value="{{ __('Code from your app') }}" />

                        <x-input id="code" type="text" name="code" inputmode="numeric" autofocus autocomplete="one-time-code"
                            wire:model="code"
                            wire:keydown.enter="confirmTwoFactorAuthentication" />

                        <x-input-error for="code" />
                    </div>
                @endif
            @endif

            @if ($showingRecoveryCodes)
                <p class="cb-help">
                    {{ __('Keep these recovery codes in a password manager. Each one signs you in once if you lose your phone.') }}
                </p>

                <ul class="cb-codes">
                    @foreach (json_decode(decrypt($this->user->two_factor_recovery_codes), true) as $code)
                        <li>{{ $code }}</li>
                    @endforeach
                </ul>
            @endif
        @endif

        <div class="cb-roll__acts">
            @if (! $this->enabled)
                <x-confirms-password wire:then="enableTwoFactorAuthentication">
                    <x-button type="button" wire:loading.attr="disabled">
                        {{ __('Turn on') }}
                    </x-button>
                </x-confirms-password>
            @else
                @if ($showingRecoveryCodes)
                    <x-confirms-password wire:then="regenerateRecoveryCodes">
                        <x-secondary-button>
                            {{ __('Make new recovery codes') }}
                        </x-secondary-button>
                    </x-confirms-password>
                @elseif ($showingConfirmation)
                    <x-confirms-password wire:then="confirmTwoFactorAuthentication">
                        <x-button type="button" wire:loading.attr="disabled">
                            {{ __('Confirm the code') }}
                        </x-button>
                    </x-confirms-password>
                @else
                    <x-confirms-password wire:then="showRecoveryCodes">
                        <x-secondary-button>
                            {{ __('Show recovery codes') }}
                        </x-secondary-button>
                    </x-confirms-password>
                @endif

                @if ($showingConfirmation)
                    <x-confirms-password wire:then="disableTwoFactorAuthentication">
                        <x-secondary-button wire:loading.attr="disabled">
                            {{ __('Cancel setup') }}
                        </x-secondary-button>
                    </x-confirms-password>
                @else
                    <x-confirms-password wire:then="disableTwoFactorAuthentication">
                        <x-danger-button wire:loading.attr="disabled">
                            {{ __('Turn off') }}
                        </x-danger-button>
                    </x-confirms-password>
                @endif
            @endif
        </div>
    </x-slot>
</x-action-section>
