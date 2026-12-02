<script>
    {
    const mode = localStorage.getItem('candler-appearance') || 'system';
    document.documentElement.classList.toggle(
        'dark',
        mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)
    );
    }
</script>
