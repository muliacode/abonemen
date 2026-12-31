<?php

use App\Actions\Households\CreatedInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\ReplaceInviteLink;
use App\Actions\Households\RevokeInvite;
use App\Data\InviteRow;
use App\Enums\HouseholdRole;
use App\Exceptions\InviteException;
use App\Models\Household;
use App\Models\Invite;
use App\Models\Member;
use App\Rules\MemberRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Household $household;

    public string $email = '';

    public string $role = 'editor';

    /**
     * The Member the person becomes: empty for a new one.
     */
    public string $memberId = '';

    /**
     * The link of the Invite just made, shown until the Owner moves on. Only a hash of it is stored, so it cannot be
     * shown again.
     */
    #[Locked]
    public ?string $link = null;

    #[Locked]
    public ?string $linkFor = null;

    /**
     * The confirmation shown above the link until the Owner does something else.
     */
    public ?string $status = null;

    public function mount(Household $household): void
    {
        Gate::authorize('manageMembers', $household);

        $this->household = $household;
    }

    public function invite(CreateInvite $createInvite): void
    {
        Gate::authorize('manageMembers', $this->household);

        $validated = $this->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => MemberRules::role(),
            'memberId' => ['nullable', 'integer'],
        ]);

        $member = null;

        if (filled($validated['memberId'])) {
            $member = $this->household->members()->find((int) $validated['memberId']);

            if ($member === null) {
                $this->addError('memberId', InviteException::memberUnknown()->userMessage());

                return;
            }
        }

        try {
            $created = $createInvite->handle($this->household, auth()->user(), $validated['email'], HouseholdRole::from($validated['role']), $member);
        } catch (InviteException $exception) {
            $this->addError($exception->field(), $exception->userMessage());

            return;
        }

        $this->reset('email', 'memberId');
        $this->show($created);
    }

    public function newLink(int $id, ReplaceInviteLink $replaceInviteLink): void
    {
        Gate::authorize('manageMembers', $this->household);

        $invite = $this->household->invites()->pending()->findOrFail($id);

        try {
            $this->show($replaceInviteLink->handle($invite));
        } catch (InviteException $exception) {
            $this->addError('invites', $exception->userMessage());
        }
    }

    public function revoke(int $id, RevokeInvite $revokeInvite): void
    {
        Gate::authorize('manageMembers', $this->household);

        $invite = $this->household->invites()->findOrFail($id);

        $revokeInvite->handle($invite);

        $this->clearLink();
        $this->status = __('Invite for :email revoked.', ['email' => $invite->email]);
        $this->forgetLists();
    }

    public function dismissLink(): void
    {
        $this->clearLink();
        $this->status = null;
    }

    /**
     * A Member was added, changed or removed elsewhere on the page, which changes who can be invited and which
     * Invites are still waiting.
     */
    #[On('member-saved')]
    public function refresh(): void
    {
        $this->forgetLists();
    }

    public function updated(): void
    {
        $this->status = null;
    }

    /**
     * @return Collection<int, InviteRow>
     */
    #[Computed]
    public function pending(): Collection
    {
        return $this->household->invites()->pending()->with(['member', 'household'])->latest('id')->get()
            ->map(fn (Invite $invite) => new InviteRow(
                id: $invite->id,
                email: $invite->email,
                roleLabel: $invite->role->label(),
                roleDescription: $invite->role->description(),
                memberLabel: $invite->member?->label(),
                lastDay: $invite->lastDay(),
            ));
    }

    /**
     * The Members nobody signs in as and nobody is already inviting, by label.
     *
     * @return Collection<int, Member>
     */
    #[Computed]
    public function unlinkedMembers(): Collection
    {
        $targeted = $this->household->invites()->pending()->whereNotNull('member_id')->pluck('member_id');

        return $this->household->members()->whereNull('user_id')->get()
            ->reject(fn (Member $member) => $targeted->contains($member->id))
            ->sortBy(fn (Member $member) => mb_strtolower($member->label()), SORT_STRING)
            ->values();
    }

    /**
     * @return list<HouseholdRole>
     */
    public function roles(): array
    {
        return HouseholdRole::cases();
    }

    private function show(CreatedInvite $created): void
    {
        $this->link = $created->url();
        $this->linkFor = $created->invite->email;
        $this->status = $created->emailed
            ? __('Invitation emailed to :email. The link is below in case you want to send it yourself.', ['email' => $created->invite->email])
            : __('No email was sent. Copy the link below and send it to :email yourself.', ['email' => $created->invite->email]);

        $this->forgetLists();
    }

    private function clearLink(): void
    {
        $this->link = null;
        $this->linkFor = null;
    }

    private function forgetLists(): void
    {
        unset($this->pending, $this->unlinkedMembers);
    }
}; ?>

<section class="space-y-6" aria-labelledby="invites-heading" data-test="household-invites">
    <div>
        <flux:heading id="invites-heading" level="2" size="lg">{{ __('Invite someone') }}</flux:heading>
        <flux:subheading>{{ __('They join through a link that works once and lasts seven days.') }}</flux:subheading>
    </div>

    <form wire:submit="invite" class="space-y-6" data-test="invite-form">
        <x-error-summary prefix="invite-" :only="['email', 'role', 'memberId']" />

        <flux:input id="invite-email" error:id="invite-error-email" wire:model="email" type="email" :label="__('Email address')" required autocomplete="off" data-test="invite-email-input" />

        <flux:select id="invite-role" error:id="invite-error-role" wire:model="role" aria-describedby="invite-role-guide" :label="__('Role')" required data-test="invite-role">
            @foreach ($this->roles() as $role)
                <flux:select.option :value="$role->value">{{ $role->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <x-role-guide id="invite-role-guide" :roles="$this->roles()" />

        <flux:select id="invite-memberId" error:id="invite-error-memberId" wire:model="memberId" :label="__('Joins as')" :description="__('A Member nobody signs in as yet, or a new Member carrying their name.')" data-test="invite-member">
            <flux:select.option value="">{{ __('A new Member') }}</flux:select.option>
            @foreach ($this->unlinkedMembers as $member)
                <flux:select.option :value="(string) $member->id">{{ $member->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <div class="flex flex-wrap items-center gap-4">
            <flux:button variant="primary" type="submit" data-test="invite-submit">
                {{ __('Invite') }}
            </flux:button>

            {{-- Always rendered, so that a message appearing later is read out. --}}
            <x-status-message :message="$status" />
        </div>
    </form>

    @if ($link !== null)
        <div class="space-y-3 rounded-lg border-2 border-zinc-300 p-4" x-data="{ copied: false }" data-test="invite-link">
            <flux:heading level="3">{{ __('Link for :email', ['email' => $linkFor]) }}</flux:heading>

            <p class="text-sm text-muted">{{ __('This link is shown only now. If you lose it, use New link on the invite below.') }}</p>

            <div class="flex items-end gap-2">
                <div class="grow">
                    <flux:input x-ref="link" :value="$link" readonly :label="__('Invite link')" x-on:focus="$el.select()" />
                </div>

                <flux:button type="button" x-on:click="navigator.clipboard.writeText($refs.link.value).then(() => copied = true)" data-test="invite-copy">
                    {{ __('Copy link') }}
                </flux:button>
            </div>

            <p role="status" class="text-sm font-medium text-success" x-text="copied ? @js(__('Link copied.')) : ''"></p>

            <flux:button type="button" variant="filled" wire:click="dismissLink" data-test="invite-link-done">{{ __('Done') }}</flux:button>
        </div>
    @endif

    <div class="space-y-3">
        <flux:heading id="invites-invites" level="3">{{ __('Waiting to be accepted') }}</flux:heading>

        <x-error-summary prefix="invites-" :only="['invites']" />

        @if ($this->pending->isEmpty())
            <p class="text-sm text-muted" data-test="invites-empty">{{ __('Nobody is waiting to join.') }}</p>
        @else
            <ul class="space-y-3" aria-labelledby="invites-invites">
            @foreach ($this->pending as $row)
            <li wire:key="invite-{{ $row->id }}" class="rounded-lg border border-zinc-300 bg-surface p-4" data-test="invite-row">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="font-medium break-words">{{ $row->email }}</p>
                        <p class="text-sm text-muted">
                            {{ $row->roleLabel }}
                            <span aria-hidden="true">·</span>
                            {{ $row->memberLabel ?? __('A new Member') }}
                            <span aria-hidden="true">·</span>
                            {{ __('Works until :date', ['date' => $row->lastDay]) }}
                        </p>
                        <p class="text-sm text-muted" data-test="invite-role-description">{{ $row->roleDescription }}</p>
                    </div>

                    <div class="flex shrink-0 gap-2">
                        <flux:button size="sm" wire:click="newLink({{ $row->id }})" :aria-label="__('New link for :email', ['email' => $row->email])" data-test="invite-new-link">{{ __('New link') }}</flux:button>
                        <flux:button size="sm" variant="danger" wire:click="revoke({{ $row->id }})" :aria-label="__('Revoke the invite for :email', ['email' => $row->email])" data-test="invite-revoke">{{ __('Revoke') }}</flux:button>
                    </div>
                </div>
            </li>
            @endforeach
            </ul>
        @endif
    </div>
</section>
