@if (app(\App\Support\PasswordResets::class)->isAdminAssisted())
    {{-- Nothing here asks for an address, sends an email or says who has an account (ADR 0025). --}}
    <x-layouts::auth :title="__('Forgot password')">
        <div class="flex flex-col gap-6">
            <x-auth-header
                :title="__('Forgot password')"
                :description="__('This server does not send password reset emails. Ask the person who runs it, the instance operator, for a reset link. Give them the email address you log in with.')"
            />

            <div class="space-x-1 rtl:space-x-reverse text-sm text-muted">
                <span>{{ __('Or, return to') }}</span>
                <flux:link :href="route('login')" wire:navigate>{{ __('log in') }}</flux:link>
            </div>
        </div>
    </x-layouts::auth>
@else
<x-layouts::auth :title="__('Forgot password')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Forgot password')" :description="__('Enter your email to receive a password reset link')" />

        <!-- Session Status -->
        <x-auth-session-status  :status="session('status')" />

        <form method="POST" action="{{ route('password.email') }}" class="flex flex-col gap-6">
            @csrf

            <x-error-summary />

            <!-- Email Address -->
            <flux:input
                id="email"
                name="email"
                :label="__('Email address')"
                type="email"
                required
                autofocus
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="email-password-reset-link-button">
                {{ __('Email password reset link') }}
            </flux:button>
        </form>

        <div class="space-x-1 rtl:space-x-reverse text-sm text-muted">
            <span>{{ __('Or, return to') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
@endif
