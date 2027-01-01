<?php

use App\Exceptions\ProtectionException;
use App\Support\KeyCustody;
use App\Support\KeyRing;
use App\Support\PendingRecoveryKey;
use App\Support\RecoveryKey;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Makes a recovery key, shows it once and asks for three of its groups back before it is kept (ADR 0030).
 *
 * The key is not a property of this component, so it never travels in a page snapshot: it waits in the session of the
 * Instance Admin who is making it, and is forgotten as soon as it is confirmed or thrown away.
 */
new class extends Component {
    /**
     * Whether this is a new install's forced step rather than the Keys page. Locked: the browser must not change it.
     */
    #[Locked]
    public bool $firstRun = false;

    /**
     * Whether the key has been saved and its groups are being asked for.
     */
    #[Locked]
    public bool $confirming = false;

    #[Locked]
    public bool $done = false;

    /**
     * The groups typed back, by their place in the key.
     *
     * @var array<int, string>
     */
    public array $groups = [];

    public function mount(bool $firstRun = false): void
    {
        $this->firstRun = $firstRun;
    }

    #[Computed]
    public function pending(): ?RecoveryKey
    {
        return app(PendingRecoveryKey::class)->key();
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function positions(): array
    {
        return app(PendingRecoveryKey::class)->positions();
    }

    #[Computed]
    public function isSetUp(): bool
    {
        return app(KeyCustody::class)->hasRecoveryKey();
    }

    #[Computed]
    public function masterKeyWorks(): bool
    {
        return app(KeyCustody::class)->masterKeyWorks();
    }

    public function start(): void
    {
        $this->authorizeAdmin();

        $this->reset('groups', 'confirming');
        $this->resetErrorBag();

        if (! $this->masterKeyWorks) {
            $this->addError('recovery', ProtectionException::wrongMasterKey()->getMessage());

            return;
        }

        app(PendingRecoveryKey::class)->start();

        unset($this->pending, $this->positions);
    }

    /**
     * The key is saved: ask for three of its groups.
     */
    public function saved(): void
    {
        $this->authorizeAdmin();

        $this->confirming = $this->pending !== null;
    }

    public function back(): void
    {
        $this->authorizeAdmin();

        $this->confirming = false;
        $this->resetErrorBag();
    }

    /**
     * Throw the key away, so that the next one is a different key.
     */
    public function discard(): void
    {
        $this->authorizeAdmin();

        app(PendingRecoveryKey::class)->forget();

        $this->reset('groups', 'confirming');
        $this->resetErrorBag();

        unset($this->pending, $this->positions);
    }

    public function confirm(): void
    {
        $this->authorizeAdmin();

        $key = $this->pending;

        if ($key === null) {
            $this->reset('groups', 'confirming');

            return;
        }

        $this->resetErrorBag();

        foreach ($this->positions as $position) {
            if (! $key->hasGroup($position, (string) ($this->groups[$position] ?? ''))) {
                $this->addError("groups.{$position}", __('That is not group :number of your recovery key. Check your copy and try again.', ['number' => $position]));
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        app(KeyCustody::class)->storeRecoveryKey($key, app(KeyRing::class)->masterKey());
        app(PendingRecoveryKey::class)->forget();

        $this->reset('groups', 'confirming');
        $this->done = true;

        unset($this->pending, $this->positions, $this->isSetUp);
    }

    /**
     * Only an Instance Admin makes recovery keys. The routes already say so; this holds on its own.
     */
    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->is_instance_admin === true, 404);
    }
}; ?>

<div class="flex max-w-2xl flex-col gap-6" data-test="recovery-key-steps">
    @if ($done)
        <div class="flex flex-col gap-4" data-test="recovery-key-done">
            <p class="flex items-center gap-2 text-lg font-semibold text-success" role="status">
                <flux:icon name="check-circle" variant="mini" class="shrink-0" />
                {{ __('Your recovery key is set up.') }}
            </p>
            <p>{{ __('Keep it safe and apart from this server. If you make a new one later, this one stops working.') }}</p>

            @if ($firstRun)
                <div>
                    <flux:button variant="primary" :href="auth()->user()->homeUrl()" data-test="recovery-key-continue">{{ __('Continue') }}</flux:button>
                </div>
            @endif
        </div>
    @elseif ($this->pending === null)
        <div class="flex flex-col gap-4">
            <x-error-summary :only="['recovery']" />

            <div class="flex flex-col gap-3">
                <p>{{ __('Abonemen keeps names, email addresses and subscriptions encrypted. The master key in your .env file unlocks all of it. If that file is lost and no other copy of the key exists, nobody can read the data again, not even you.') }}</p>
                <p>{{ __('The recovery key is your safety net. With it and a copy of the database you can get the master key back. You are responsible for both keys: Abonemen cannot recover either of them for you.') }}</p>

                <ul class="list-disc ps-5">
                    <li>{{ __('Save it somewhere safe and apart from this server, such as a password manager, or on paper at home.') }}</li>
                    <li>{{ __('Do not keep it next to your database backups. Anyone who holds the recovery key and a backup can read everything in it.') }}</li>
                    <li>{{ __('It is shown once, and Abonemen does not keep a copy.') }}</li>
                </ul>
            </div>

            @if (! $firstRun && $this->isSetUp)
                <p>{{ __('A new recovery key replaces the current one: the current one stops working as soon as you confirm the new one.') }}</p>
            @endif

            <div>
                <flux:button variant="primary" wire:click="start" data-test="recovery-key-start">
                    {{ $this->isSetUp && ! $firstRun ? __('Make a new recovery key') : __('Make my recovery key') }}
                </flux:button>
            </div>
        </div>
    @elseif (! $confirming)
        <div class="flex flex-col gap-5">
            <div>
                <h2 class="text-lg font-semibold">{{ __('Your recovery key') }}</h2>
                <p class="mt-1 text-muted">{{ __('Save it now, in full. It is shown only once.') }}</p>
            </div>

            <ol class="grid grid-cols-2 gap-3 rounded-lg border-2 border-accent p-4 font-mono text-xl tabular-nums sm:grid-cols-4" data-test="recovery-key-groups" translate="no">
                @foreach ($this->pending->groups() as $index => $group)
                    <li class="flex items-baseline gap-2">
                        <span class="w-5 text-end text-sm text-muted" aria-hidden="true">{{ $index + 1 }}</span>
                        <span>{{ $group }}</span>
                    </li>
                @endforeach
            </ol>

            <p class="text-muted">{{ __('The last group only checks the others. Letters are capitals, and there is no zero, letter O, one or letter I.') }}</p>

            <div class="flex flex-wrap items-center gap-3">
                <flux:button :href="route('recovery-key.download')" icon="arrow-down-tray" data-test="recovery-key-download">{{ __('Download as a text file') }}</flux:button>
                <flux:button variant="primary" wire:click="saved" data-test="recovery-key-saved">{{ __('I have saved it') }}</flux:button>
            </div>

            <div>
                <flux:button variant="subtle" wire:click="discard">{{ __('Make a different key') }}</flux:button>
            </div>
        </div>
    @else
        <form wire:submit="confirm" class="flex flex-col gap-5">
            <div>
                <h2 class="text-lg font-semibold">{{ __('Check your copy') }}</h2>
                <p class="mt-1 text-muted">{{ __('Type these groups from the copy you saved, not from this screen. It shows that you can read it back.') }}</p>
            </div>

            <x-error-summary :only="array_map(fn ($position) => 'groups.'.$position, $this->positions)" />

            @foreach ($this->positions as $position)
                <flux:input
                    id="groups.{{ $position }}"
                    wire:model="groups.{{ $position }}"
                    :label="__('Group :number', ['number' => $position])"
                    type="text"
                    required
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    class:input="font-mono uppercase"
                />
            @endforeach

            <div class="flex flex-wrap items-center gap-3">
                <flux:button variant="primary" type="submit" data-test="recovery-key-confirm">{{ __('Confirm') }}</flux:button>
                <flux:button type="button" wire:click="back">{{ __('Show the key again') }}</flux:button>
            </div>
        </form>
    @endif
</div>
