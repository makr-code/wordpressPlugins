(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var dialog = document.getElementById('themisdb-checkout-dialog');
        if (!dialog) return;
        var frame = dialog.querySelector('iframe');
        var trigger;
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-themisdb-open-cart], .tpd-order-btn');
            if (!button) return;
            event.preventDefault();
            trigger = button;
            var url = new URL(window.themisdbCheckout.url);
            if (button.matches('.tpd-order-btn')) {
                var selection = new URL(button.href, window.location.href);
                ['edition', 'modules'].forEach(function (key) {
                    if (selection.searchParams.has(key)) url.searchParams.set(key, selection.searchParams.get(key));
                });
            }
            frame.src = url.href;
            dialog.showModal();
            document.body.classList.add('themisdb-cart-is-open');
            dialog.querySelector('[data-themisdb-close-cart]').focus();
        });
        function close() { dialog.close(); }
        dialog.querySelector('[data-themisdb-close-cart]').addEventListener('click', close);
        dialog.addEventListener('click', function (event) {
            if (event.target !== dialog) return;
            var bounds = dialog.getBoundingClientRect();
            if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) close();
        });
        dialog.addEventListener('close', function () {
            document.body.classList.remove('themisdb-cart-is-open');
            if (trigger && trigger.isConnected) trigger.focus();
        });
        window.addEventListener('message', function (event) {
            if (event.origin !== window.location.origin || event.source !== frame.contentWindow || !event.data) return;
            if (event.data.type === 'themisdb-close-cart') close();
            if (event.data.type === 'themisdb-cart-state') {
                var count = Math.max(0, parseInt(event.data.count, 10) || 0);
                var total = Math.max(0, parseFloat(event.data.total) || 0);
                var currency = event.data.currency || 'EUR';
                document.querySelectorAll('.themisdb-cart-button').forEach(function (button) {
                    var badge = button.querySelector('.themisdb-cart-count');
                    var live = button.querySelector('.themisdb-cart-live');
                    if (badge) {
                        badge.textContent = count > 99 ? '99+' : String(count);
                        badge.hidden = count === 0;
                    }
                    var price = new Intl.NumberFormat('de-DE', { style: 'currency', currency: currency }).format(total);
                    var label = count === 0
                        ? 'Warenkorb ist leer'
                        : count + ' ' + (count === 1 ? 'Position' : 'Positionen') + ' im Warenkorb, Gesamt ' + price;
                    button.setAttribute('aria-label', label + ', Warenkorb und Kasse öffnen');
                    if (live) live.textContent = label;
                });
            }
        });
    });
})();
