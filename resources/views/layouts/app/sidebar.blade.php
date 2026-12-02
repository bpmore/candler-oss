<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <a class="skip-navigation" href="#main-content">Skip to main content</a>
        <x-ui.sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <x-ui.sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <x-ui.sidebar.collapse class="lg:hidden" />
            </x-ui.sidebar.header>

            <livewire:team-switcher />

            <x-ui.sidebar.nav>
                <x-ui.sidebar.group :heading="__('Platform')" class="grid">
                    <x-ui.sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </x-ui.sidebar.item>
                    <x-ui.sidebar.item icon="squares-2x2" :href="route('assets.index')" :current="request()->routeIs('assets.*', 'components.*')" wire:navigate>
                        {{ __('Assets') }}
                    </x-ui.sidebar.item>
                    <x-ui.sidebar.item icon="shield-exclamation" :href="route('findings.index')" :current="request()->routeIs('findings.*')" wire:navigate>{{ __('Findings') }}</x-ui.sidebar.item>
                    @if(auth()->user()->hasTeamPermission(auth()->user()->currentTeam, \App\Enums\TeamPermission::ViewAuditLog))
                    <x-ui.sidebar.item icon="clipboard-document-list" :href="route('audit.index')" :current="request()->routeIs('audit.*')" wire:navigate>{{ __('Audit log') }}</x-ui.sidebar.item>
                    @endif
                    @if(auth()->user()->hasTeamPermission(auth()->user()->currentTeam, \App\Enums\TeamPermission::ManageAlerts))
                    <x-ui.sidebar.item icon="bell" :href="route('alerts.index')" :current="request()->routeIs('alerts.*')" wire:navigate>{{ __('Alerts') }}</x-ui.sidebar.item>
                    @endif
                    @if(auth()->user()->hasTeamPermission(auth()->user()->currentTeam, \App\Enums\TeamPermission::ManageGitHub))
                    <x-ui.sidebar.item icon="folder-git-2" :href="route('github.index')" :current="request()->routeIs('github.*')" wire:navigate>{{ __('Connect GitHub') }}</x-ui.sidebar.item>
                    @endif
                </x-ui.sidebar.group>
            </x-ui.sidebar.nav>

            <x-ui.spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </x-ui.sidebar>

        <!-- Mobile User Menu -->
        <x-ui.header class="lg:hidden">
            <x-ui.sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <x-ui.spacer />

            <x-ui.dropdown position="top" align="end">
                <x-ui.profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <x-ui.menu>
                    <x-ui.menu.radio.group>
                        <div class="p-0 text-sm font-normal">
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
                        </div>
                    </x-ui.menu.radio.group>

                    <x-ui.menu.separator />

                    <x-ui.menu.radio.group>
                        <x-ui.menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </x-ui.menu.item>
                    </x-ui.menu.radio.group>

                    <x-ui.menu.separator />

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
                </x-ui.menu>
            </x-ui.dropdown>
        </x-ui.header>

        {{ $slot }}

        <livewire:create-team-modal />

        @persist('toast')
            <x-ui.toast.group>
                <x-ui.toast />
            </x-ui.toast.group>
        @endpersist

        @livewireScripts
    </body>
</html>
