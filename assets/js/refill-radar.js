document.addEventListener('DOMContentLoaded', function () {
    var search = document.querySelector('[data-radar-search]');
    var tableBody = document.querySelector('[data-radar-rows]');
    var resultCount = document.querySelector('[data-radar-count]');

    if (search && tableBody && resultCount) {
        var rows = Array.from(tableBody.querySelectorAll('[data-radar-row]'));

        function filterRows() {
            var query = search.value.trim().toLocaleLowerCase();
            var visible = 0;
            rows.forEach(function (row) {
                var matches = (row.dataset.search || '').toLocaleLowerCase().indexOf(query) !== -1;
                row.hidden = !matches;
                if (matches) {
                    visible += 1;
                }
            });
            resultCount.textContent = rows.length > 0
                ? visible + ' matching customer' + (visible === 1 ? '' : 's')
                : '';
        }

        search.addEventListener('input', filterRows);
        filterRows();
    }

    var filter = document.querySelector('[data-radar-auto-submit]');
    if (filter && filter.form) {
        filter.addEventListener('change', function () {
            filter.form.submit();
        });
    }
});
