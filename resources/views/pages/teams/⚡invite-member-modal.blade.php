<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use App\Rules\UniqueTeamInvitation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public string $inviteEmail = '';

    public string $inviteRole = 'member';

    public function mount(Team $team): void
    {
        $this->team = $team;
    }

    public function createInvitation(): void
    {
        Gate::authorize('inviteMember', $this->team);

        $key = 'team-invitation:'.Auth::id().':'.$this->team->id;
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 10)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['inviteEmail' => 'Too many invitations. Try again in one minute.']);
        }
        \Illuminate\Support\Facades\RateLimiter::hit($key, 60);

        $validated = $this->validate([
            'inviteEmail' => ['required', 'string', 'email', 'max:255', new UniqueTeamInvitation($this->team)],
            'inviteRole' => ['required', 'string', Rule::in(array_column(TeamRole::assignable(), 'value'))],
        ]);

        $invitation = $this->team->invitations()->create([
            'email' => $validated['inviteEmail'],
            'role' => TeamRole::from($validated['inviteRole']),
            'invited_by' => Auth::id(),
            'expires_at' => now()->addDays(3),
        ]);

        Notification::route('mail', $invitation->email)
            ->notify(new TeamInvitationNotification($invitation));

        $this->reset('inviteEmail', 'inviteRole');
        $this->dispatch('close-modal', name: 'invite-member');

        $this->dispatch('candler-status', message: __('Invitation sent.'));

        $this->redirectRoute('teams.edit', ['team' => $this->team->slug], navigate: true);
    }

    #[Computed]
    public function availableRoles(): array
    {
        return TeamRole::assignable();
    }
}; ?>

<x-ui.modal name="invite-member" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    <form wire:submit="createInvitation" class="space-y-6">
        <div>
            <x-ui.heading size="lg">{{ __('Invite a team member') }}</x-ui.heading>
            <x-ui.subheading>{{ __('Send an invitation to join this team.') }}</x-ui.subheading>
        </div>

        <div class="space-y-4">
            <x-ui.input wire:model="inviteEmail" type="email" :label="__('Email address')" required data-test="invite-email" />

            <x-ui.select wire:model="inviteRole" :label="__('Role')" data-test="invite-role">
                @foreach ($this->availableRoles as $role)
                    <x-ui.select.option value="{{ $role['value'] }}">{{ $role['label'] }}</x-ui.select.option>
                @endforeach
            </x-ui.select>
        </div>

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <x-ui.modal.close>
                <x-ui.button variant="filled">{{ __('Cancel') }}</x-ui.button>
            </x-ui.modal.close>
            <x-ui.button variant="primary" type="submit" data-test="invite-submit">{{ __('Send invitation') }}</x-ui.button>
        </div>
    </form>
</x-ui.modal>
