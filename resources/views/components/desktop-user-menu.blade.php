@props(['showTeam' => true])

<x-ui.dropdown position="bottom" align="start">
    <button type="button" class="group flex w-full items-center rounded-lg p-1 hover:bg-zinc-800/5 dark:hover:bg-white/10" data-test="sidebar-menu-button">
        <x-ui.avatar :initials="auth()->user()->initials()" size="sm" />
        <div class=" mx-2 grid flex-1 text-start text-sm leading-tight">
            <span class="truncate font-medium text-zinc-500 group-hover:text-zinc-800 dark:text-white/80 dark:group-hover:text-white">{{ auth()->user()->name }}</span>
            @if($showTeam && auth()->user()->currentTeam)
                <span class="truncate text-xs text-zinc-600 dark:text-zinc-300">{{ auth()->user()->currentTeam->name }}</span>
            @endif
        </div>
        <x-ui.icon name="chevrons-up-down" variant="micro" class=" ms-auto size-4 text-zinc-400 group-hover:text-zinc-800 dark:text-white/80 dark:group-hover:text-white" />
    </button>

    <x-ui.menu>
        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
            <x-ui.avatar
                :name="auth()->user()->name"
                :initials="auth()->user()->initials()"
            />
            <div class="grid flex-1 text-start text-sm leading-tight">
                <x-ui.heading class="truncate">{{ auth()->user()->name }}</x-ui.heading>
                <x-ui.text class="truncate">{{ auth()->user()->email }}</x-ui.text>
            </div>
        </div>
        <x-ui.menu.separator />
        <x-ui.menu.radio.group>
            <x-ui.menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                {{ __('Settings') }}
            </x-ui.menu.item>
            <form method="POST" action="{{ route('logout') }}" class="w-full">
                @csrf
                <x-ui.menu.item
                    as="button"
                    type="submit"
                    icon="arrow-right-start-on-rectangle"
                    class="w-full cursor-pointer"
                    data-test="logout-button"
                >
                    {{ __('Log out') }}
                </x-ui.menu.item>
            </form>
        </x-ui.menu.radio.group>
    </x-ui.menu>
</x-ui.dropdown>
