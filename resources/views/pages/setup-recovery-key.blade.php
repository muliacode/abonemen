<x-layouts::auth :title="__('Back up your recovery key')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Back up your recovery key')" :description="__('One last step before you start. It cannot be skipped.')" />

        <livewire:recovery-key-steps :first-run="true" />
    </div>
</x-layouts::auth>
