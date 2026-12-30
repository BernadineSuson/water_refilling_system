document.addEventListener('DOMContentLoaded', () => {
    const filterForm = document.querySelector('.reports-filter');
    const periodSelect = document.querySelector('[data-report-period]');
    const printButton = document.querySelector('[data-report-print]');

    if (filterForm && periodSelect) {
        const dateInputs = filterForm.querySelectorAll('input[type="date"]');
        const updateDateInputs = () => {
            const isCustom = periodSelect.value === 'custom';
            dateInputs.forEach((input) => {
                input.readOnly = !isCustom;
            });
        };

        updateDateInputs();
        periodSelect.addEventListener('change', () => {
            updateDateInputs();
            if (periodSelect.value !== 'custom') {
                filterForm.submit();
            }
        });
    }

    if (printButton) {
        printButton.addEventListener('click', () => window.print());
    }
});
