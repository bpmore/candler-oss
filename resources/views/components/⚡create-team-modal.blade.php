<?php

use App\Actions\Teams\CreateTeam;
use App\Rules\TeamName;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public string $teamName = '';

    public function createTeam(CreateTeam $createTeam): void
    {
        $validated = $this->validate([
            'teamName' => ['required', 'string', 'max:255', new TeamName],
        ]);

        $team = $createTeam->handle(Auth::user(), $validated['teamName']);

        $this->dispatch('close-modal', name: 'create-team-switcher');

        $this->reset('teamName');

        $this->dispatch('candler-status', message: __('Team created.'));

        $this->redirectRoute('teams.edit', ['team' => $team->slug], navigate: true);
    }
}; ?>

<x-ui.modal name="create-team-switcher" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    <form wire:submit="createTeam" class="space-y-6">
        <div>
            <x-ui.heading size="lg">{{ __('Create a new team') }}</x-ui.heading>
            <x-ui.subheading>{{ __('Give your team a name to get started.') }}</x-ui.subheading>
        </div>

        <x-ui.input wire:model="teamName" :label="__('Team name')" type="text" required autofocus data-test="switcher-create-team-name" />

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <x-ui.modal.close>
                <x-ui.button variant="filled">{{ __('Cancel') }}</x-ui.button>
            </x-ui.modal.close>

            <x-ui.button variant="primary" type="submit" data-test="switcher-create-team-submit">
                {{ __('Create team') }}
            </x-ui.button>
        </div>
    </form>
</x-ui.modal>
