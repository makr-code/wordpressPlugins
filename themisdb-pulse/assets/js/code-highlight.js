(function () {
    'use strict';

    function init() {
        if (!window.hljs || typeof window.hljs.highlightElement !== 'function') {
            return;
        }
        document.querySelectorAll(
            '.tv3-single-main pre code, .tv3-page-main pre code, .tv3-single-main .wp-block-code code, .tv3-page-main .wp-block-code code'
        ).forEach(function (block) {
            if (block.dataset.tv3HlDone !== '1') {
                window.hljs.highlightElement(block);
                block.dataset.tv3HlDone = '1';
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
}());
