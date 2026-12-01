<x-action-section>
    <x-slot name="title">
        {{ __('Signed-in browsers') }}
    </x-slot>

    <x-slot name="description">
        {{ __('See where you are signed in and sign out of the others.') }}
    </x-slot>

    <x-slot name="content">
        <p class="cb-help">
            {{ __('If you need to, sign out of every other browser on every device. The list below may not show them all. If you think your account has been used by someone else, change your password too.') }}
        </p>

        @if (count($this->sessions) > 0)
            <ul class="cb-roll">
                @foreach ($this->sessions as $session)
                    <li>
                        <div class="cb-roll__who">
                            <span class="cb-tag" aria-hidden="true">{{ $session->agent->isDesktop() ? 'PC' : 'MOB' }}</span>
                            <span>
                                <span class="cb-roll__name">{{ $session->agent->platform() ? $session->agent->platform() : __('Unknown') }} · {{ $session->agent->browser() ? $session->agent->browser() : __('Unknown') }}</span><br>
                                <span class="cb-roll__sub">
                                    {{ $session->ip_address }}
                                    @if ($session->is_current_device)
                                        · <b>{{ __('This device') }}</b>
                                    @else
                                        · {{ __('last active') }} {{ $session->last_active }}
                                    @endif
                                </span>
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="cb-roll__acts">
            <x-button type="button" wire:click="confirmLogout" wire:loading.attr="disabled">
                {{ __('Sign out other browsers') }}
            </x-button>

            <x-action-message on="loggedOut">
                {{ __('Done.') }}
            </x-action-message>
        </div>

        <x-dialog-modal wire:model.live="confirmingLogout">
            <x-slot name="title">
                {{ __('Sign out other browsers') }}
            </x-slot>

            <x-slot name="content">
                <p>{{ __('Enter your password to confirm you want to sign out of your other browsers on all of your devices.') }}</p>

                <div class="cb-field" x-data="{}" x-on:confirming-logout-other-browser-sessions.window="setTimeout(() => $refs.password.focus(), 250)">
                    <x-label for="sessions-password" value="{{ __('Password') }}" />
                    <x-input id="sessions-password" type="password"
                                autocomplete="current-password"
                                x-ref="password"
                                wire:model="password"
                                wire:keydown.enter="logoutOtherBrowserSessions" />

                    <x-input-error for="password" />
                </div>
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingLogout')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-button wire:click="logoutOtherBrowserSessions" wire:loading.attr="disabled">
                    {{ __('Sign out other browsers') }}
                </x-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
