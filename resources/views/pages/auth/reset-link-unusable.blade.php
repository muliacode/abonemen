<x-layouts::auth :title="__('This link can\'t be used')">
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="__('This link can\'t be used')"
            :description="__('This link can\'t be used. It may have expired, been used or been replaced. Ask the instance operator for a new one.')"
        />

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-muted">
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
