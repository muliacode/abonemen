@php($household = $invite->household)

<x-layouts::auth :title="__('Join :household', ['household' => $household->name])">
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="__('Join :household', ['household' => $household->name])"
            :description="$inviter !== null
                ? __(':inviter invited you to join this Household as :role.', ['inviter' => $inviter, 'role' => $invite->role->label()])
                : __('You are invited to join this Household as :role.', ['role' => $invite->role->label()])"
        />

        <p class="text-center text-sm text-muted" data-test="invite-email">{{ __('This invitation is for :email.', ['email' => $invite->email]) }}</p>

        @if ($errors->has('invite'))
            <p role="alert" class="rounded-lg border-2 border-danger p-4 text-sm" data-test="invite-error">{{ $errors->first('invite') }}</p>
        @endif

        @if ($state === 'guest')
            <div class="flex flex-col gap-3">
                <flux:button :href="route('login')" variant="primary" class="w-full" data-test="invite-sign-in">{{ __('Log in') }}</flux:button>
                <flux:button :href="route('invites.register', $token)" class="w-full" data-test="invite-create-account">{{ __('Create account') }}</flux:button>
            </div>
        @elseif ($state === 'mismatch')
            <p class="text-center text-sm" data-test="invite-mismatch">{{ __('This invite is for another email address. Sign in with the address it was sent to.') }}</p>

            <form method="POST" action="{{ route('logout') }}" class="flex justify-center">
                @csrf
                <flux:button variant="filled" type="submit" data-test="logout-button">{{ __('Log out') }}</flux:button>
            </form>
        @elseif ($state === 'unverified')
            <p class="text-center text-sm" data-test="invite-unverified">{{ __('Verify your email address first, then come back to this link to join.') }}</p>

            <flux:button :href="route('verification.notice')" variant="primary" class="w-full">{{ __('Verify your email address') }}</flux:button>
        @elseif ($state === 'member')
            <p class="text-center text-sm" data-test="invite-already-member">{{ __('You already belong to this Household.') }}</p>

            <flux:button :href="route('dashboard', ['current_household' => $household->ulid])" variant="primary" class="w-full">{{ __('Dashboard') }}</flux:button>
        @else
            <form method="POST" action="{{ route('invites.join', $token) }}" class="flex flex-col gap-6">
                @csrf

                @if ($memberLabel !== null)
                    <p class="text-center text-sm" data-test="invite-member">{{ __('You will join as :member.', ['member' => $memberLabel]) }}</p>
                @endif

                @if ($errors->has('nickname'))
                    <x-error-summary :only="['nickname']" />

                    <flux:input
                        id="nickname"
                        name="nickname"
                        :label="__('Nickname')"
                        :description="__('Shown instead of your name, so that you can be told apart from another Member with the same name.')"
                        :value="old('nickname')"
                        type="text"
                        autofocus
                        data-test="invite-nickname"
                    />
                @endif

                <flux:button type="submit" variant="primary" class="w-full" data-test="invite-join-button">
                    {{ __('Join :household', ['household' => $household->name]) }}
                </flux:button>
            </form>
        @endif
    </div>
</x-layouts::auth>
