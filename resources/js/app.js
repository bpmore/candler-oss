document.addEventListener('alpine:init', () => {
    const systemTheme = matchMedia('(prefers-color-scheme: dark)');

    Alpine.store('appearance', {
        mode: localStorage.getItem('candler-appearance') || 'system',

        init() {
            Alpine.effect(() => {
                localStorage.setItem('candler-appearance', this.mode);
                this.apply();
            });
            systemTheme.addEventListener('change', () => this.apply());
            document.addEventListener('livewire:navigated', () => this.apply());
        },

        apply() {
            document.documentElement.classList.toggle(
                'dark',
                this.mode === 'dark' || (this.mode === 'system' && systemTheme.matches),
            );
        },
    });

    Alpine.store('navigation', {
        open: false,
        trigger: null,

        init() {
            document.addEventListener('livewire:navigated', () => this.close());
        },

        toggle(trigger) {
            this.trigger = trigger;
            this.open = !this.open;
            if (this.open) {
                Alpine.nextTick(() => document.querySelector('#app-navigation button')?.focus());
            }
        },

        close(restoreFocus = false) {
            this.open = false;
            if (restoreFocus) this.trigger?.focus();
        },
    });

    Alpine.data('candlerDropdown', () => ({
        open: false,
        trigger: null,

        init() {
            this.trigger = this.$el.firstElementChild;
            this.trigger.setAttribute('aria-expanded', 'false');
            this.$refs.items.id ||= 'candler-menu-' + crypto.randomUUID();
            this.trigger.setAttribute('aria-controls', this.$refs.items.id);
        },

        toggleFromTrigger(event) {
            if (this.trigger.contains(event.target)) {
                this.open = !this.open;
                this.trigger.setAttribute('aria-expanded', String(this.open));
            }
        },

        close(restoreFocus = false) {
            if (!this.open) return;
            this.open = false;
            this.trigger.setAttribute('aria-expanded', 'false');
            if (restoreFocus) this.trigger.focus();
        },
    }));

    Alpine.data('candlerStatus', () => ({
        message: '',
        timeout: null,

        announce(message) {
            clearTimeout(this.timeout);
            this.message = message;
            this.timeout = setTimeout(() => this.message = '', 7000);
        },
    }));
});
