(function () {
    'use strict';

    var form = document.getElementById('pos-order-form');
    if (!form) {
        var printButton = document.getElementById('pos-print-receipt');
        if (printButton) {
            printButton.addEventListener('click', function () {
                window.print();
            });
        }
        return;
    }

    var lines = document.getElementById('pos-lines');
    var addLineButton = document.getElementById('pos-add-line');
    var containerMode = document.getElementById('pos-container-mode');
    var dueDate = document.getElementById('pos-due-date');
    var depositInput = document.getElementById('pos-deposit');
    var paymentInput = document.getElementById('pos-payment-amount');
    var customerSelect = document.getElementById('pos-customer');
    var emptyContainerPrices = {
        Round: Number(document.getElementById('pos-empty-round-price').value || 0),
        Slim: Number(document.getElementById('pos-empty-slim-price').value || 0),
        Other: Number(document.getElementById('pos-empty-other-price').value || 0)
    };
    var subtotalOutput = document.getElementById('pos-subtotal');
    var depositTotalOutput = document.getElementById('pos-deposit-total');
    var depositTotalRow = document.getElementById('pos-deposit-total-row');
    var totalOutput = document.getElementById('pos-total');
    var paymentHint = document.getElementById('pos-payment-hint');
    var paymentWasAutoFilled = paymentInput.value === '';

    function currency(amount) {
        return '₱' + amount.toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function selectedContainerType() {
        var type = '';
        var selects = lines.querySelectorAll('.pos-product-select');
        for (var index = 0; index < selects.length; index += 1) {
            var option = selects[index].options[selects[index].selectedIndex];
            var currentType = option ? option.getAttribute('data-container') : '';
            if (currentType) {
                if (type && type !== currentType) {
                    return 'mixed';
                }
                type = currentType;
            }
        }
        return type;
    }

    function updateModeFields() {
        var isBorrow = containerMode.value === 'Borrow';
        var borrowFields = form.querySelectorAll('.pos-borrow-field');
        for (var index = 0; index < borrowFields.length; index += 1) {
            borrowFields[index].hidden = !isBorrow;
            var input = borrowFields[index].querySelector('input');
            if (input) {
                input.required = isBorrow;
            }
        }
        updateTotals();
    }

    function updateTotals() {
        var subtotal = 0;
        var waterQuantity = 0;
        var selects = lines.querySelectorAll('.pos-product-select');
        var quantities = lines.querySelectorAll('.pos-quantity');
        for (var index = 0; index < selects.length; index += 1) {
            var option = selects[index].options[selects[index].selectedIndex];
            var unitPrice = option ? Number(option.getAttribute('data-price') || 0) : 0;
            var quantity = Number(quantities[index].value || 0);
            if (Number.isFinite(unitPrice) && Number.isFinite(quantity) && quantity > 0) {
                subtotal += unitPrice * quantity;
                if (option && option.getAttribute('data-container')) {
                    waterQuantity += quantity;
                }
            }
        }

        var depositPerContainer = containerMode.value === 'Borrow'
            ? Number(depositInput.value || 0)
            : 0;
        if (containerMode.value === 'Buy New Container') {
            var containerType = selectedContainerType();
            if (containerType !== 'mixed' && emptyContainerPrices[containerType] !== undefined) {
                subtotal += emptyContainerPrices[containerType] * waterQuantity;
            }
        }
        var depositTotal = depositPerContainer * waterQuantity;
        var total = subtotal + depositTotal;

        subtotalOutput.textContent = currency(subtotal);
        depositTotalOutput.textContent = currency(depositTotal);
        depositTotalRow.hidden = depositTotal <= 0;
        totalOutput.textContent = currency(total);
        if (paymentWasAutoFilled || paymentInput.value === '') {
            paymentInput.value = total.toFixed(2);
            paymentWasAutoFilled = true;
        }

        var selectedCustomer = customerSelect.options[customerSelect.selectedIndex];
        var hasCustomer = Boolean(selectedCustomer && selectedCustomer.value);
        paymentHint.textContent = hasCustomer
            ? 'A remaining balance is allowed only within the selected customer’s credit limit.'
            : 'Walk-in customers without an account must pay the full order total.';
    }

    function constrainContainerOptions() {
        var containerType = selectedContainerType();
        var selects = lines.querySelectorAll('.pos-product-select');
        for (var index = 0; index < selects.length; index += 1) {
            var select = selects[index];
            for (var optionIndex = 0; optionIndex < select.options.length; optionIndex += 1) {
                var option = select.options[optionIndex];
                var optionContainer = option.getAttribute('data-container');
                option.disabled = Boolean(
                    containerType
                    && containerType !== 'mixed'
                    && optionContainer
                    && optionContainer !== containerType
                );
            }
        }
        if (containerType === 'mixed') {
            paymentHint.textContent = 'Round and Slim products must be checked out as separate orders.';
        }
        updateTotals();
    }

    function addLine() {
        if (lines.querySelectorAll('.pos-line').length >= 20) {
            return;
        }
        var firstLine = lines.querySelector('.pos-line');
        if (!firstLine) {
            return;
        }
        var newLine = firstLine.cloneNode(true);
        var select = newLine.querySelector('.pos-product-select');
        var quantity = newLine.querySelector('.pos-quantity');
        select.selectedIndex = 0;
        quantity.value = '1';
        lines.appendChild(newLine);
        constrainContainerOptions();
        select.focus();
    }

    lines.addEventListener('change', function (event) {
        if (event.target.classList.contains('pos-product-select')) {
            constrainContainerOptions();
        } else {
            updateTotals();
        }
    });
    lines.addEventListener('input', updateTotals);
    lines.addEventListener('click', function (event) {
        var removeButton = event.target.closest('.pos-remove-line');
        if (!removeButton) {
            return;
        }
        var allLines = lines.querySelectorAll('.pos-line');
        if (allLines.length <= 1) {
            allLines[0].querySelector('.pos-product-select').selectedIndex = 0;
            allLines[0].querySelector('.pos-quantity').value = '1';
        } else {
            removeButton.closest('.pos-line').remove();
        }
        constrainContainerOptions();
    });
    addLineButton.addEventListener('click', addLine);
    containerMode.addEventListener('change', updateModeFields);
    depositInput.addEventListener('input', updateTotals);
    paymentInput.addEventListener('input', function () {
        paymentWasAutoFilled = false;
    });
    customerSelect.addEventListener('change', updateTotals);

    constrainContainerOptions();
    updateModeFields();
}());
