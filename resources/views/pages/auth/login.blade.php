<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Log in to your account')" :description="__('Enter your email and password below to log in')" />

        <!-- Session Status -->
        <x-auth-session-status  :status="session('status')" />

        <x-passkey-verify />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <x-error-summary />

            <!-- Email Address -->
            <flux:input
                id="email"
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    id="password"
                    name="password"
                    :label="__('Password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        {{ __('Forgot your password?') }}
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            <flux:checkbox name="remember" :label="__('Remember me')" :checked="old('remember')" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    {{ __('Log in') }}
                </flux:button>
            </div>
        </form>

        {{-- Only while the Instance Admin has turned OIDC on (ADR 0028). The provider's name is theirs, not translated. --}}
        @if (app(\App\Support\PlatformSettings::class)->oidcIsOn())
            <div class="flex flex-col gap-4" data-test="oidc-sign-in">
                <flux:separator :text="__('or')" />

                <flux:button id="oidc" :href="route('oidc.redirect')" class="w-full" data-test="oidc-button">
                    {{ __('Sign in with :provider', ['provider' => app(\App\Support\PlatformSettings::class)->oidc()['name']]) }}
                </flux:button>
            </div>
        @endif

        @if (app(\App\Support\PlatformSettings::class)->registrationIsOpen())
            <div class="space-x-1 text-sm rtl:space-x-reverse text-muted">
                <span>{{ __('Don\'t have an account?') }}</span>
                <flux:link
                    :href="route('register')"
                    data-test="register-link"
                    wire:navigate
                >
                    {{ __('Sign up') }}
                </flux:link>
            </div>
        @endif
    </div>
</x-layouts::auth>
