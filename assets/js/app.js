document.addEventListener('DOMContentLoaded', function () {
    var toggle = document.querySelector('[data-password-toggle]');
    var password = document.getElementById('password');

    if (toggle && password) {
        toggle.addEventListener('click', function () {
            var showPassword = password.type === 'password';
            password.type = showPassword ? 'text' : 'password';
            toggle.textContent = showPassword ? 'Hide' : 'Show';
            toggle.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
        });
    }

    var shell = document.querySelector('.app-shell');
    var sidebarToggle = document.querySelector('[data-sidebar-toggle]');
    var sidebarClose = document.querySelector('[data-sidebar-close]');

    if (!shell || !sidebarToggle) {
        return;
    }

    var mobileLayout = window.matchMedia('(max-width: 900px)');

    if (!mobileLayout.matches) {
        sidebarToggle.setAttribute('aria-expanded', 'true');
    }

    function setSidebarOpen(isOpen) {
        shell.classList.toggle('sidebar-open', isOpen);
        sidebarToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    }

    sidebarToggle.addEventListener('click', function () {
        if (mobileLayout.matches) {
            setSidebarOpen(!shell.classList.contains('sidebar-open'));
            return;
        }

        var isCollapsed = shell.classList.toggle('sidebar-collapsed');
        sidebarToggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
    });

    if (sidebarClose) {
        sidebarClose.addEventListener('click', function () {
            setSidebarOpen(false);
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setSidebarOpen(false);
        }
    });

    mobileLayout.addEventListener('change', function (event) {
        setSidebarOpen(false);
        if (!event.matches) {
            shell.classList.remove('sidebar-collapsed');
            sidebarToggle.setAttribute('aria-expanded', 'true');
        }
    });

    var employeeSelect = document.getElementById('user-employee-select');
    var employeeFields = document.querySelector('[data-new-employee-fields]');

    if (employeeSelect && employeeFields) {
        var requiredEmployeeFields = employeeFields.querySelectorAll(
            '[name="employee_first_name"], [name="employee_last_name"]'
        );

        function updateEmployeeFields() {
            var createProfile = employeeSelect.value === 'new';
            employeeFields.hidden = !createProfile;
            requiredEmployeeFields.forEach(function (field) {
                field.required = createProfile;
            });
        }

        employeeSelect.addEventListener('change', updateEmployeeFields);
        updateEmployeeFields();
    }

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });
});