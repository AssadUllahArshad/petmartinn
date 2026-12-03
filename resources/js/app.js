document.addEventListener('click', async (event) => {
    if (!(event.target instanceof Element)) return;
    const copy = event.target.closest('[data-copy-text]');
    if (copy instanceof HTMLElement) {
        const status = copy.closest('nav')?.querySelector('[data-copy-status]');
        try {
            await navigator.clipboard.writeText(copy.dataset.copyText ?? '');
            if (status) status.textContent = 'Copied exactly.';
        } catch {
            if (status) status.textContent = 'Select and copy the stored text above.';
        }
    }
    document.querySelectorAll('details.mega-menu[open]').forEach((menu) => {
        if (!menu.contains(event.target)) menu.open = false;
    });
});
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('details.mega-menu[open]').forEach((menu) => {
        menu.open = false;
        menu.querySelector('summary')?.focus();
    });
});
