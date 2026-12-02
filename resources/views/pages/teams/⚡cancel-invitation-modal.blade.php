<?php

use App\Models\Team;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public string $invitationCode = '';

    public string $invitationEmail = '';

    public string $modalName = 'cancel-invitation';

    public function mount(
        Team $team,
        ?string $invitationCode = null,
        ?string $invitationEmail = null,
        ?string $modalName = null,
    ): void
    {
        $this->team = $team;
        $this->invitationCode = $invitationCode ?? '';
        $this->invitationEmail = $invitationEmail ?? '';
        $this->modalName = $modalName ?? ($invitationCode ? "cancel-invitation-{$invitationCode}" : 'cancel-invitation');
    }

    public function cancelInvitation(): void
    {
        $invitation = $this->team->invitations()->where('token_hash', hash('sha256', $this->invitationCode))->firstOrFail();

        if ($this->invitationEmail === '') {
            $this->invitationEmail = $invitation->email;
        }

        Gate::authorize('cancelInvitation', $this->team);

        $invitation->delete();

        $this->dispatch('close-modal', name: $this->modalName);

        $this->dispatch('candler-status', message: __('Invitation cancelled.'));

        $this->redirectRoute('teams.edit', ['team' => $this->team->slug], navigate: true);
    }
}; ?>

<x-ui.modal :name="$modalName" focusable class="max-w-lg">
    <form wire:submit="cancelInvitation" class="space-y-6">
        <div>
            <x-ui.heading size="lg">{{ __('Cancel invitation') }}</x-ui.heading>
            <x-ui.subheading>
                {{ __('Are you sure you want to cancel the invitation for :email?', ['email' => $invitationEmail]) }}
            </x-ui.subheading>
        </div>
        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <x-ui.modal.close>
                <x-ui.button variant="filled">{{ __('Keep invitation') }}</x-ui.button>
            </x-ui.modal.close>
            <x-ui.button variant="danger" type="submit" data-test="cancel-invitation-confirm">{{ __('Cancel invitation') }}</x-ui.button>
        </div>
    </form>
</x-ui.modal>
