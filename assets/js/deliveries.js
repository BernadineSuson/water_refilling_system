(function () {
    'use strict';

    var printButton = document.getElementById('delivery-print-manifest');
    if (printButton) {
        printButton.addEventListener('click', function () {
            window.print();
        });
    }
}());
