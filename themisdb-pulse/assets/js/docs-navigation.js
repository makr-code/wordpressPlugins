(function () {
    'use strict';

    var mobileQuery = window.matchMedia('(max-width: 680px)');

    function init() {
        document.querySelectorAll('.tv3-docs-sidebar-col-fixed').forEach(function (column) {
            if (column.dataset.tv3DocsNavReady === '1') {
                return;
            }

            var sidebar = column.querySelector('.tv3-docs-sidebar');
            if (!sidebar) {
                return;
            }

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'tv3-docs-nav-toggle';
            button.setAttribute('aria-expanded', 'true');
            button.setAttribute('aria-controls', sidebar.id || 'tv3-docs-navigation');
            if (!sidebar.id) {
                sidebar.id = 'tv3-docs-navigation';
            }

            function render() {
                var collapsed = mobileQuery.matches && button.getAttribute('aria-expanded') !== 'true';
                sidebar.classList.toggle('is-collapsed-mobile', collapsed);
                button.hidden = !mobileQuery.matches;
                button.textContent = collapsed
                    ? 'Dokumentationsnavigation anzeigen'
                    : 'Dokumentationsnavigation ausblenden';
            }

            if (mobileQuery.matches) {
                button.setAttribute('aria-expanded', 'false');
            }

            button.addEventListener('click', function () {
                button.setAttribute(
                    'aria-expanded',
                    button.getAttribute('aria-expanded') === 'true' ? 'false' : 'true'
                );
                render();
            });

            if (typeof mobileQuery.addEventListener === 'function') {
                mobileQuery.addEventListener('change', render);
            }

            column.insertBefore(button, sidebar);
            column.dataset.tv3DocsNavReady = '1';
            render();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
