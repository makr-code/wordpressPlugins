(function () {
    'use strict';

    var patterns = [
        { pattern: /^Tags?:/i, className: 'has-fa-icon has-fa-tag', selector: '.tv3-post-meta-label, .tv3-page-meta-label' },
        { pattern: /^(Modified|Stand):/i, className: 'has-fa-icon has-fa-modified', selector: '.tv3-page-meta-label, .tv3-post-meta-label' },
        { pattern: /^(Author|By|Written by):/i, className: 'has-fa-icon has-fa-author', selector: '.tv3-post-meta-label, .tv3-page-meta-label' },
        { pattern: /^(Reading time|Lesezeit|Read time):/i, className: 'has-fa-icon has-fa-read-time', selector: '.tv3-post-meta-label, .tv3-page-meta-label, .tv3-read-time' },
        { pattern: /^(Read more|Beitrag lesen|Seite lesen|Mehr erfahren).*→?$/i, className: 'has-fa-icon has-fa-read-more', selector: '.tv3-docs-grid-card-link a, .tv3-product-card__cta a, .tv3-pricing-card__cta, .tv3-download-link, [class*="read-more"]' },
    ];

    function processElements() {
        patterns.forEach(function (item) {
            document.querySelectorAll(item.selector).forEach(function (element) {
                if (item.pattern.test((element.textContent || '').trim())) {
                    item.className.split(' ').forEach(function (className) {
                        element.classList.add(className);
                    });
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', processElements);
    } else {
        processElements();
    }
    window.setTimeout(processElements, 500);
}());
