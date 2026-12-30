document.addEventListener('DOMContentLoaded', function () {
    var closeForm = document.querySelector('[data-finance-close]');
    if (closeForm) {
        var calculation = closeForm.querySelector('.finance-close-calculation');
        var beginningInput = closeForm.querySelector('.js-finance-beginning');
        var endingInput = closeForm.querySelector('.js-finance-ending');
        var expectedOutput = closeForm.querySelector('[data-expected-cash]');
        var varianceOutput = closeForm.querySelector('[data-cash-variance]');

        function toCents(value) {
            var amount = Number(value);
            return Number.isFinite(amount) ? Math.round(amount * 100) : 0;
        }

        function currency(cents) {
            return '₱' + (cents / 100).toLocaleString('en-PH', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        }

        function updateClosingPreview() {
            var expected = toCents(beginningInput.value)
                + toCents(calculation.dataset.cash)
                + toCents(calculation.dataset.rider)
                + toCents(calculation.dataset.deposits)
                - toCents(calculation.dataset.expenses)
                - toCents(calculation.dataset.refunds);
            expectedOutput.textContent = currency(expected);

            if (endingInput.value === '') {
                varianceOutput.textContent = 'Enter ending cash';
                varianceOutput.classList.remove('finance-variance');
                return;
            }

            var variance = toCents(endingInput.value) - expected;
            varianceOutput.textContent = currency(variance);
            varianceOutput.classList.toggle('finance-variance', variance !== 0);
        }

        if (calculation && beginningInput && endingInput && expectedOutput && varianceOutput) {
            beginningInput.addEventListener('input', updateClosingPreview);
            endingInput.addEventListener('input', updateClosingPreview);
            updateClosingPreview();
        }
    }

    document.querySelectorAll('select[name="order_id"], select[name="trip_id"]').forEach(function (select) {
        var amountName = select.name === 'order_id' ? 'payment_amount' : 'rider_remittance';
        var amountInput = select.form.querySelector('[name="' + amountName + '"]');
        if (!amountInput) {
            return;
        }

        function updateAmountLimit() {
            var option = select.options[select.selectedIndex];
            var balance = option ? option.getAttribute('data-balance') : '';
            if (balance) {
                amountInput.max = balance;
            } else {
                amountInput.removeAttribute('max');
            }
        }

        select.addEventListener('change', updateAmountLimit);
        updateAmountLimit();
    });
});
