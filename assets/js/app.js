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
});