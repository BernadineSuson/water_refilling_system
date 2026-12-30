document.addEventListener('DOMContentLoaded', () => {
    const printButton = document.querySelector('[data-audit-print]');
    if (printButton) {
        printButton.addEventListener('click', () => window.print());
    }
});
