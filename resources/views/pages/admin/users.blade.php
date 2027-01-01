<?php

use App\Actions\Instance\ChangeInstanceAdmin;
use App\Actions\Instance\CreateResetLink;
use App\Concerns\ProfileValidationRules;
use App\Exceptions\ResetLinkException;
use App\Models\ResetLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Users')] class extends Component {
    use ProfileValidationRules;

    public string $email = '';

    // Locked: only a search by email address may choose the User. A browser could otherwise set these and read any User by id.
    #[Locked]
    public bool $searched = false;

    #[Locked]
    public ?int $userId = null;

    public string $newName = '';

    public string $newEmail = '';

    /**
     * The password of a User the admin just created. It is shown once and never stored in readable form.
     */
    public ?string $createdPassword = null;

    /**
     * The reset link an admin just made, to hand over. It is shown once: only a hash of it is stored.
     */
    public ?string $resetLinkUrl = null;

    /**
     * Look a User up by the exact email address. A part of an address finds nobody.
     */
    public function find(): void
    {
        $this->resetErrorBag();
        $this->createdPassword = null;
        $this->resetLinkUrl = null;

        $this->userId = User::whereEmail(trim($this->email))->value('id');
        $this->searched = true;
    }

    #[Computed]
    public function user(): ?User
    {
        return $this->userId ? User::find($this->userId) : null;
    }

    /**
     * The latest reset links, for the audit record: who made each, for whom, when, and whether it was used.
     *
     * @return Collection<int, ResetLink>
     */
    #[Computed]
    public function resetLinks(): Collection
    {
        return ResetLink::with(['user', 'createdBy'])->latest('id')->limit(20)->get();
    }

    /**
     * Make a single-use link for the User found, to hand over outside the app. The admin learns no password and gets no
     * access: the link only lets its holder choose one (ADR 0025).
     */
    public function createResetLink(CreateResetLink $create): void
    {
        $this->resetErrorBag();
        $this->resetLinkUrl = null;

        if (! $this->user) {
            return;
        }

        try {
            $this->resetLinkUrl = $create->handle(auth()->user(), $this->user)->url();
        } catch (ResetLinkException $exception) {
            $this->addError('resetLink', $exception->userMessage());
        }
    }

    public function makeAdmin(ChangeInstanceAdmin $change): void
    {
        if ($this->user) {
            $change->handle($this->user, true);
        }
    }

    public function removeAdmin(ChangeInstanceAdmin $change): void
    {
        if ($this->user && ! $change->handle($this->user, false)) {
            $this->addError('admin', __('This is the last Instance Admin. Make someone else an Instance Admin first.'));
        }
    }

    /**
     * Create a verified User with a generated password, to hand over once.
     */
    public function createUser(): void
    {
        $validated = $this->validate([
            'newName' => $this->nameRules(),
            'newEmail' => $this->emailRules(),
        ]);

        $this->createdPassword = Str::password(20, symbols: false);

        $user = new User([
            'name' => $validated['newName'],
            'email' => $validated['newEmail'],
            'password' => $this->createdPassword,
            'locale' => app()->getLocale(),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->reset('newName', 'newEmail');
    }

    public function updated(string $property): void
    {
        if ($property !== 'newName' && $property !== 'newEmail') {
            return;
        }

        $this->createdPassword = null;
    }
}; ?>

<section class="w-full">
    <x-page-header :title="__('Users')" :description="__('Find a User by their exact email address, or create one')" />

    <x-admin-nav />

    <x-error-summary />

    <div class="mt-6 grid gap-10 lg:grid-cols-2">
        <div>
            <h2 class="text-lg font-semibold">{{ __('Find a User') }}</h2>

            <form wire:submit="find" class="mt-4 flex flex-col gap-4">
                <flux:input id="email" wire:model="email" :label="__('Email address')" :description="__('The whole address. A part of it finds nobody.')" type="email" required autocomplete="off" />

                <div>
                    <flux:button type="submit" variant="primary" data-test="find-user-button">{{ __('Find') }}</flux:button>
                </div>
            </form>

            @if ($searched)
                <div class="mt-6" data-test="user-result" role="status">
                    @if ($this->user)
                        <p class="font-medium">{{ $this->user->name }}</p>
                        <p class="text-muted">{{ $this->user->email }}</p>
                        <p class="mt-2" id="admin">
                            {{ $this->user->is_instance_admin ? __('This User is an Instance Admin.') : __('This User is not an Instance Admin.') }}
                        </p>

                        <div class="mt-4">
                            @if ($this->user->is_instance_admin)
                                <flux:button wire:click="removeAdmin" data-test="remove-admin-button">{{ __('Remove Instance Admin') }}</flux:button>
                            @else
                                <flux:button wire:click="makeAdmin" data-test="make-admin-button">{{ __('Make Instance Admin') }}</flux:button>
                            @endif
                        </div>

                        <div class="mt-8" data-test="reset-link-section">
                            <h3 class="font-semibold">{{ __('Forgotten password') }}</h3>
                            <p class="mt-1 text-muted">{{ __('Create a link that lets this User choose a new password. It works once and for one hour. Hand it over yourself. You do not see or set their password.') }}</p>

                            <div class="mt-3">
                                <flux:button id="resetLink" wire:click="createResetLink" data-test="create-reset-link-button">{{ __('Create a reset link') }}</flux:button>
                            </div>

                            <div role="status" data-test="reset-link">
                                @if ($resetLinkUrl)
                                    <p class="mt-4">{{ __('Copy this link and hand it over now. It is not shown again, and a newer link replaces it.') }}</p>
                                    <flux:input class="mt-2" :label="__('Reset link')" :value="$resetLinkUrl" readonly copyable data-test="reset-link-value" />
                                @endif
                            </div>
                        </div>
                    @else
                        <p>{{ __('There is no User with that email address.') }}</p>
                    @endif
                </div>
            @endif
        </div>

        <div>
            <h2 class="text-lg font-semibold">{{ __('Create a User') }}</h2>

            <form wire:submit="createUser" class="mt-4 flex flex-col gap-4">
                <flux:input id="newName" wire:model="newName" :label="__('Name')" type="text" required autocomplete="off" />
                <flux:input id="newEmail" wire:model="newEmail" :label="__('Email address')" type="email" required autocomplete="off" />

                <div>
                    <flux:button type="submit" variant="primary" data-test="create-user-button">{{ __('Create User') }}</flux:button>
                </div>

                <div role="status" data-test="created-password">
                    @if ($createdPassword)
                        <p>{{ __('The User is created. Hand over this password now; it is not shown again.') }}</p>
                        <p class="mt-2 break-all font-mono text-lg" data-test="created-password-value">{{ $createdPassword }}</p>
                    @endif
                </div>
            </form>
        </div>
    </div>

    <section class="mt-12" aria-labelledby="reset-links-heading" data-test="reset-links">
        <h2 id="reset-links-heading" class="text-lg font-semibold">{{ __('Reset links') }}</h2>
        <p class="mt-1 text-muted">{{ __('Every link made and every use, newest first. It holds no links and no passwords.') }}</p>

        @if ($this->resetLinks->isEmpty())
            <p class="mt-4">{{ __('No reset links were made yet.') }}</p>
        @else
            @php($formats = auth()->user()->formats())

            <div class="mt-4 overflow-x-auto rounded-xl border border-zinc-300 bg-surface">
                <table class="w-full text-start">
                    <caption class="sr-only">{{ __('The latest reset links, newest first') }}</caption>

                    <thead class="border-b border-zinc-300 text-sm text-muted">
                        <tr>
                            <th scope="col" class="p-4 text-start font-normal">{{ __('Made') }}</th>
                            <th scope="col" class="p-4 text-start font-normal">{{ __('Made by') }}</th>
                            <th scope="col" class="p-4 text-start font-normal">{{ __('For') }}</th>
                            <th scope="col" class="p-4 text-start font-normal">{{ __('Status') }}</th>
                        </tr>
                    </thead>

                    <tbody class="divide-y divide-zinc-300">
                        @foreach ($this->resetLinks as $link)
                            <tr wire:key="reset-link-{{ $link->id }}" data-test="reset-link-row">
                                <th scope="row" class="p-4 text-start font-medium tabular-nums">
                                    {{ $formats->date($link->created_at) }}
                                    <span class="block text-sm font-normal text-muted">{{ $formats->time($link->created_at) }}</span>
                                </th>
                                <td class="p-4">{{ $link->createdBy?->name ?? __('A removed User') }}</td>
                                <td class="p-4">{{ $link->user?->name ?? __('A removed User') }}</td>
                                <td class="p-4">
                                    {{ $link->status()->label() }}
                                    @if ($link->used_at)
                                        <span class="block text-sm text-muted">{{ $formats->date($link->used_at) }}, {{ $formats->time($link->used_at) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</section>
