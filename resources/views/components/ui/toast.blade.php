<div
    x-data="candlerStatus"
    x-on:candler-status.window="announce($event.detail.message)"
    class="c-status"
    role="status"
    x-text="message"
    x-bind:class="{ 'c-status-visible': message !== '' }"
></div>
