(function () {
    'use strict';

    document.querySelectorAll('.rider-update-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.submitter && event.submitter.value === 'Failed') {
                form.querySelectorAll('input[name="cash_collected"], input[name="empty_round"], input[name="empty_slim"]')
                    .forEach(function (input) {
                        input.value = '0';
                    });
            }
        });
    });
}());
