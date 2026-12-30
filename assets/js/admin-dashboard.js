document.addEventListener('DOMContentLoaded', () => {
    const refreshButton = document.querySelector('[data-dashboard-refresh]');
    if (refreshButton) {
        refreshButton.addEventListener('click', () => window.location.reload());
    }

    document.querySelectorAll('[data-dashboard-toggle]').forEach((button) => {
        const target = document.getElementById(button.dataset.target);
        if (!target) {
            return;
        }

        const extraRows = target.querySelectorAll('[data-dashboard-extra]');
        const moreLabel = button.dataset.moreLabel || 'Show all';
        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', () => {
            const expanded = button.getAttribute('aria-expanded') === 'true';
            extraRows.forEach((row) => {
                row.hidden = expanded;
            });
            button.setAttribute('aria-expanded', String(!expanded));
            button.textContent = expanded ? moreLabel : 'Show fewer';
        });
    });
});
