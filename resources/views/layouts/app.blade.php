<x-layouts::app.sidebar :title="$title ?? null">
    <x-ui.main id="main-content" role="main" tabindex="-1">
        {{ $slot }}
    </x-ui.main>
</x-layouts::app.sidebar>
