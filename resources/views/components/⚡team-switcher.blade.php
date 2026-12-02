<?php

use App\Data\UserTeam;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public function currentTeam(): ?array
    {
        $team = Auth::user()->currentTeam;

        return $team ? [
            'id' => $team->id,
            'name' => $team->name,
            'slug' => $team->slug,
        ] : null;
    }

    /**
     * @return Collection<int, UserTeam>
     */
    public function teams(): Collection
    {
        return Auth::user()->toUserTeams(includeCurrent: true);
    }

    public function switchTeam(string $slug): void
    {
        $user = Auth::user();

        abort_unless(
            $user->belongsToTeam($team = Team::where('slug', $slug)->firstOrFail()),
            403
        );

        $currentTeamSlug = $user->currentTeam?->slug;

        $user->switchTeam($team);

        if (! request()->header('Referer')) {
            $this->redirectRoute('dashboard', ['current_team' => $team->slug], navigate: true);

            return;
        }

        if (! $currentTeamSlug) {
            $this->redirect(request()->header('Referer'), navigate: true);

            return;
        }

        $redirectTo = $this->replaceCurrentTeamInReferer(
            request()->header('Referer'),
            $currentTeamSlug,
            $team->slug,
        );

        $this->redirect($redirectTo ?? request()->header('Referer'), navigate: true);
    }

    protected function replaceCurrentTeamInReferer(string $referer, string $currentTeamSlug, string $newTeamSlug): ?string
    {
        $redirectTo = preg_replace(
            '#/'.preg_quote($currentTeamSlug, '#').'(?=/|\?|$)#',
            '/'.$newTeamSlug,
            $referer,
            1,
        );

        return preg_replace(
            '#([?&]current_team=)'.preg_quote($currentTeamSlug, '#').'(?=&|$)#',
            '$1'.$newTeamSlug,
            $redirectTo ?? $referer,
            1,
        );
    }
}; ?>

<div>
    <x-ui.dropdown position="bottom" align="start">
        <x-ui.button variant="ghost" class="group w-full justify-start " data-test="team-switcher-trigger">
            <x-ui.icon name="users" class="hidden size-4 " />
            <span class="truncate font-semibold ">{{ $this->currentTeam()['name'] ?? __('Select team') }}</span>
            <x-ui.icon
                name="chevrons-up-down"
                variant="micro"
                class="ms-auto size-4 "
            />
        </x-ui.button>

        <x-ui.menu class="min-w-56">
            <x-ui.menu.heading>{{ __('Teams') }}</x-ui.menu.heading>

            @foreach ($this->teams() as $team)
                <x-ui.menu.item
                    wire:click="switchTeam('{{ $team->slug }}')"
                    class="cursor-pointer"
                    data-test="team-switcher-item"
                >
                    <div class="flex w-full items-center justify-between">
                        <span>{{ $team->name }}</span>
                        @if ($team->isCurrent)
                            <x-ui.icon name="check" class="size-4" />
                        @endif
                    </div>
                </x-ui.menu.item>
            @endforeach

            <x-ui.menu.separator />

            <x-ui.modal.trigger name="create-team-switcher">
                <x-ui.menu.item icon="plus" class="cursor-pointer" data-test="team-switcher-new-team">
                    {{ __('New team') }}
                </x-ui.menu.item>
            </x-ui.modal.trigger>
        </x-ui.menu>
    </x-ui.dropdown>
</div>
