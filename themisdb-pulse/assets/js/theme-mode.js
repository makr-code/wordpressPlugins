(function () {
    'use strict';

    var root = document.documentElement;
    var storageKey = 'tv3ThemeMode';
    var media = window.matchMedia('(prefers-color-scheme: dark)');

    function storedMode() {
        try {
            var value = window.localStorage.getItem(storageKey);
            return value === 'dark' || value === 'light' ? value : '';
        } catch (error) {
            return '';
        }
    }

    function effectiveMode() {
        return storedMode() || (media.matches ? 'dark' : 'light');
    }

    function applyMode(mode) {
        root.setAttribute('data-tv3-theme', mode);
        document.querySelectorAll('[data-tv3-theme-toggle]').forEach(function (button) {
            var dark = mode === 'dark';
            button.hidden = false;
            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
            button.setAttribute('aria-label', dark ? 'Hellen Modus aktivieren' : 'Dark Mode aktivieren');
            button.setAttribute('title', dark ? 'Hellen Modus aktivieren' : 'Dark Mode aktivieren');
        });
        document.dispatchEvent(new CustomEvent('tv3:theme-mode', {
            detail: { mode: mode }
        }));
    }

    applyMode(effectiveMode());
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            applyMode(effectiveMode());
        });
    }

    if (typeof media.addEventListener === 'function') {
        media.addEventListener('change', function () {
            if (!storedMode()) {
                applyMode(media.matches ? 'dark' : 'light');
            }
        });
    }

    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element)) {
            return;
        }
        var button = event.target.closest('[data-tv3-theme-toggle]');
        if (!button) {
            return;
        }

        var nextMode = root.getAttribute('data-tv3-theme') === 'dark' ? 'light' : 'dark';
        try {
            window.localStorage.setItem(storageKey, nextMode);
        } catch (error) {
            // The preference remains active for this page even if storage is unavailable.
        }
        applyMode(nextMode);
    });
}());
