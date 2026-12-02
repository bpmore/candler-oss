<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public ?int $memberId = null;

    public string $memberName = '';

    public string $modalName = 'remove-member';

    public function mount(
        Team $team,
        ?int $memberId = null,
        ?string $memberName = null,
        ?string $modalName = null,
    ): void
    {
        $this->team = $team;
        $this->memberId = $memberId;
        $this->memberName = $memberName ?? '';
        $this->modalName = $modalName ?? ($memberId ? "remove-member-{$memberId}" : 'remove-member');
    }

    public function removeMember(): void
    {
        Gate::authorize('removeMember', $this->team);

        app(\App\Actions\Teams\ManageTeamMember::class)->remove($this->team, (int) $this->memberId);

        $this->dispatch('close-modal', name: $this->modalName);

        $this->dispatch('candler-status', message: __('Member removed.'));

        $this->redirectRoute('teams.edit', ['team' => $this->team->slug], navigate: true);
    }
}; ?>

<x-ui.modal :name="$modalName" focusable class="max-w-lg">
    <form wire:submit="removeMember" class="space-y-6">
        <div>
            <x-ui.heading size="lg">{{ __('Remove team member') }}</x-ui.heading>
            <x-ui.subheading>
                {{ __('Are you sure you want to remove :name from this team?', ['name' => $memberName]) }}
            </x-ui.subheading>
        </div>
        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <x-ui.modal.close>
                <x-ui.button variant="filled">{{ __('Cancel') }}</x-ui.button>
            </x-ui.modal.close>
            <x-ui.button variant="danger" type="submit" data-test="remove-member-confirm">{{ __('Remove member') }}</x-ui.button>
        </div>
    </form>
</x-ui.modal>
