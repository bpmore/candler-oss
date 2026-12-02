@props(['initials', 'iconTrailing' => null])
<x-ui.button variant="quiet" aria-label="{{ __('Account menu for :initials', ['initials' => $initials]) }}">
    <x-ui.avatar :initials="$initials" />
    @if ($iconTrailing)<x-ui.icon :name="$iconTrailing" />@endif
</x-ui.button>
