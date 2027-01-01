<?php

use App\Support\KeyCustody;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Keys')] class extends Component {
    /**
     * Whether the master key in .env is the one this instance was made with. Never the key itself.
     */
    #[Computed]
    public function masterKeyWorks(): bool
    {
        return app(KeyCustody::class)->masterKeyWorks();
    }

    #[Computed]
    public function recoveryKeyIsSetUp(): bool
    {
        return app(KeyCustody::class)->hasRecoveryKey();
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Keys')" :description="__('The keys that protect everyone\'s data, and your responsibility for them')" />

    <x-admin-nav />

    <div class="flex max-w-2xl flex-col gap-10">
        <section aria-labelledby="keys-responsibility" class="flex flex-col gap-3">
            <h2 id="keys-responsibility" class="text-lg font-semibold">{{ __('Your responsibility') }}</h2>
            <p>{{ __('As Instance Admin you look after two keys. Abonemen cannot recover either of them for you.') }}</p>
            <ul class="list-disc ps-5">
                <li>{{ __('The master key is in your .env file as ABONEMEN_MASTER_KEY. It unlocks everyone\'s data. Keep a copy somewhere safe and apart from the database.') }}</li>
                <li>{{ __('The recovery key gets the master key back if that file is lost. Keep it safe and apart from both the server and the database backups.') }}</li>
            </ul>
            <p>{{ __('Anyone who holds a key and a copy of the database can read everything in it. The Instance Admin section never shows either key.') }}</p>
        </section>

        <section aria-labelledby="keys-status" class="flex flex-col gap-3">
            <h2 id="keys-status" class="text-lg font-semibold">{{ __('Status') }}</h2>

            <table class="w-full text-start" data-test="keys-table">
                <caption class="sr-only">{{ __('Status of the keys') }}</caption>
                <tbody>
                    <tr class="border-b border-zinc-200">
                        <th scope="row" class="w-1/3 py-3 pe-4 text-start align-top font-medium">{{ __('Master key') }}</th>
                        <td class="py-3" data-test="master-key-status">
                            @if ($this->masterKeyWorks)
                                {{ __('Set, and it is the one this instance was made with') }}
                            @else
                                <span class="inline-flex items-center gap-2 font-medium text-danger">
                                    <flux:icon name="exclamation-triangle" variant="mini" class="shrink-0" />
                                    {{ __('It does not match this instance\'s data') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                    <tr class="border-b border-zinc-200">
                        <th scope="row" class="py-3 pe-4 text-start align-top font-medium">{{ __('Recovery key') }}</th>
                        <td class="py-3" data-test="recovery-key-status">
                            @if ($this->recoveryKeyIsSetUp)
                                {{ __('Set up') }}
                            @else
                                <span class="inline-flex items-center gap-2 font-medium text-warning">
                                    <flux:icon name="exclamation-triangle" variant="mini" class="shrink-0" />
                                    {{ __('Not set up') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section aria-labelledby="keys-recovery" class="flex flex-col gap-4">
            <h2 id="keys-recovery" class="text-lg font-semibold">{{ $this->recoveryKeyIsSetUp ? __('Replace your recovery key') : __('Set up your recovery key') }}</h2>

            @unless ($this->masterKeyWorks)
                <p>{{ __('A recovery key can only be made while the master key works. Restore the master key, or get it back with "php artisan master-key:recover" and your recovery key.') }}</p>
            @else
                <livewire:recovery-key-steps />
            @endunless
        </section>

        <section aria-labelledby="keys-changing" class="flex flex-col gap-3">
            <h2 id="keys-changing" class="text-lg font-semibold">{{ __('Changing or recovering a key') }}</h2>
            <p>{{ __('The master key lives in your .env file, so it is changed on the server, not here. Make a backup of the database and of the current key first.') }}</p>

            <dl class="flex flex-col gap-3">
                <div>
                    <dt class="font-medium">{{ __('Change the master key') }}</dt>
                    <dd><code class="font-mono">php artisan master-key:rotate --backup-confirmed --write</code></dd>
                    <dd class="text-muted">{{ __('Add --dry-run to see what it would do. Nothing protected is re-encrypted, and if anything fails nothing changes and the old key keeps working.') }}</dd>
                </div>
                <div>
                    <dt class="font-medium">{{ __('Get the master key back') }}</dt>
                    <dd><code class="font-mono">php artisan master-key:recover --write</code></dd>
                    <dd class="text-muted">{{ __('It asks for your recovery key and puts the master key back in .env.') }}</dd>
                </div>
            </dl>

            <p>{{ __('The README explains each step.') }}</p>
        </section>
    </div>
</section>
