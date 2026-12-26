(() => {
    const help = document.getElementById('rp-help');
    const trigger = document.querySelector('[data-rp-help]');
    if (!help || !trigger) return;
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.setAttribute('aria-controls', help.id);
    trigger.addEventListener('click', () => {
        if (!help.showModal) {
            window.alert(help.textContent.trim().replace(/\s*\n\s*/g, '\n'));
            return;
        }
        help.showModal();
        help.scrollTop = 0;
    });
})();
