<x-layouts::auth :title="__('Choose a new password')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Choose a new password')" :description="__('Choose a password you have not used before. You log in with it afterwards.')" />

        <form method="POST" action="{{ route('reset-link.update', $token) }}" class="flex flex-col gap-6">
            @csrf

            <x-error-summary />

            <flux:input
                id="password"
                name="password"
                :label="__('New password')"
                type="password"
                required
                autofocus
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:input
                id="password_confirmation"
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:button type="submit" variant="primary" class="w-full" data-test="reset-link-button">
                {{ __('Change password') }}
            </flux:button>
        </form>
    </div>
</x-layouts::auth>
