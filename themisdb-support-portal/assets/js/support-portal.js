/**
 * ThemisDB Support Portal – Frontend JavaScript
 *
 * Handles:
 *  - License file drag-and-drop / selection + AJAX authentication
 *  - New ticket form submission via AJAX
 *  - Ticket detail modal (loads ticket HTML via AJAX)
 *  - Logout
 */
jQuery(function ($) {
    'use strict';

    var settings = window.themisdbSupport || {};

    var loginDialog = document.getElementById('themisdb-support-login-dialog');
    if (loginDialog) {
        var loginTemplate = loginDialog.querySelector('[data-themisdb-support-login-template]');
        var loginContent = loginDialog.querySelector('[data-themisdb-support-login-content]');
        var existingLogin = document.getElementById('themisdb-support-license-form');
        var loginOrigin;
        var loginTrigger;
        // Reuse a portal's existing form, preserving its handlers and selected file.
        if (!existingLogin) {
            loginContent.appendChild(loginTemplate.content);
        }
        loginTemplate.remove();
        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-themisdb-support-login-open]');
            if (!trigger) return;
            event.preventDefault();
            loginTrigger = trigger;
            if (existingLogin && !loginContent.contains(existingLogin)) {
                var loginWrapper = existingLogin.closest('.themisdb-support-login-wrap') || existingLogin;
                loginOrigin = document.createComment('support-login-origin');
                loginWrapper.replaceWith(loginOrigin);
                loginContent.appendChild(loginWrapper);
            }
            loginDialog.showModal();
            document.body.classList.add('themisdb-support-login-open');
        });
        loginDialog.querySelector('[data-themisdb-support-login-close]').addEventListener('click', function () {
            loginDialog.close();
        });
        loginDialog.addEventListener('click', function (event) {
            if (event.target !== loginDialog) return;
            var bounds = loginDialog.getBoundingClientRect();
            if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
                loginDialog.close();
            }
        });
        loginDialog.addEventListener('close', function () {
            if (loginOrigin) {
                loginOrigin.replaceWith(loginContent.firstElementChild);
                loginOrigin = null;
            }
            document.body.classList.remove('themisdb-support-login-open');
            if (loginTrigger && loginTrigger.isConnected) loginTrigger.focus();
        });
    }

    // -------------------------------------------------------------------------
    // Utility helpers
    // -------------------------------------------------------------------------

    function showMessage($container, type, text) {
        var cssClass = type === 'success'
            ? 'themisdb-support-notice-success'
            : 'themisdb-support-notice-error';
        $container.html(
            '<div class="themisdb-support-notice ' + cssClass + '">' +
            '<p>' + $('<span>').text(text).html() + '</p>' +
            '</div>'
        );
    }

    // -------------------------------------------------------------------------
    // License file login
    // -------------------------------------------------------------------------

    var $loginForm     = $('#themisdb-support-license-form');
    var $fileInput     = $('#themisdb-support-license-file');
    var $uploadArea    = $('#themisdb-support-upload-area');
    var $fileName      = $('#themisdb-support-file-name');
    var $loginBtn      = $('#themisdb-support-login-btn');
    var $loginMessages = $('#themisdb-support-login-messages');

    $(document).on('submit', '.themisdb-support-recovery-form', function (event) {
        event.preventDefault();
        var $form = $(this);
        var $button = $form.find('button[type="submit"]');
        var $messages = $form.find('.themisdb-support-recovery-messages');
        if ($button.prop('disabled')) return;
        $button.prop('disabled', true);
        $messages.empty();
        $.ajax({
            url: settings.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_license_recovery_request',
                nonce: settings.nonce,
                email: $form.find('[name="email"]').val(),
                order_number: $form.find('[name="order_number"]').val()
            },
            success: function (response) {
                showMessage($messages, response && response.success ? 'success' : 'error',
                    response && response.data && response.data.message ? response.data.message : settings.strings.error);
            },
            error: function (xhr) {
                var response = xhr.responseJSON;
                showMessage($messages, 'error', response && response.data && response.data.message ? response.data.message : settings.strings.error);
            },
            complete: function () { $button.prop('disabled', false); }
        });
    });

    // Enable submit button and show file name after a file is chosen
    $fileInput.on('change', function () {
        var file = this.files && this.files[0];
        if (file) {
            $fileName.text(file.name).show();
            $uploadArea.addClass('themisdb-file-selected');
            $loginBtn.prop('disabled', false);
        } else {
            $fileName.hide();
            $uploadArea.removeClass('themisdb-file-selected');
            $loginBtn.prop('disabled', true);
        }
    });

    // Drag-and-drop visual feedback
    $uploadArea
        .on('dragover dragenter', function (e) {
            e.preventDefault();
            $(this).addClass('themisdb-drag-over');
        })
        .on('dragleave dragend drop', function () {
            $(this).removeClass('themisdb-drag-over');
        });

    // Form submission
    $loginForm.on('submit', function (e) {
        e.preventDefault();

        var file = $fileInput[0].files && $fileInput[0].files[0];
        if (!file) {
            showMessage($loginMessages, 'error', settings.strings.select_file);
            return;
        }

        $loginBtn.prop('disabled', true).text(settings.strings.verifying || '…');
        $loginMessages.empty();

        var reader = new FileReader();
        reader.onerror = reader.onabort = function () {
            showMessage($loginMessages, 'error', settings.strings.file_read_error);
            $loginBtn.prop('disabled', false).text(settings.strings.auth_with_license);
        };

        reader.onload = function (evt) {
            var fileContent = evt.target.result;

            $.ajax({
                url:  settings.ajaxUrl,
                type: 'POST',
                data: {
                    action:               'themisdb_support_license_auth',
                    license_file_content: fileContent,
                    nonce:                settings.nonce,
                },
                success: function (response) {
                    if (response.success) {
                        showMessage($loginMessages, 'success', response.data.message);
                        setTimeout(function () {
                            window.location.href = response.data.redirect || window.location.href;
                        }, 1200);
                    } else {
                        showMessage($loginMessages, 'error', response.data.message);
                        $loginBtn.prop('disabled', false).text(settings.strings.auth_with_license);
                    }
                },
                error: function () {
                    showMessage($loginMessages, 'error', settings.strings.error);
                    $loginBtn.prop('disabled', false).text(settings.strings.auth_with_license);
                },
            });
        };

        reader.readAsText(file);
    });

    // -------------------------------------------------------------------------
    // New ticket form
    // -------------------------------------------------------------------------

    var $toggleFormBtn  = $('#themisdb-support-toggle-form');
    var $newTicketForm  = $('#themisdb-support-new-ticket-form');
    var $cancelTicket   = $('#themisdb-cancel-ticket');
    var $submitTicket   = $('#themisdb-submit-ticket');
    var $ticketMessages = $('#themisdb-new-ticket-messages');
    var $ticketSearch = $('#themisdb-support-ticket-search');
    var activeTicketStatus = '';

    function filterTickets() {
        var query = ($ticketSearch.val() || '').trim().toLowerCase();
        var visible = 0;
        $('[data-themisdb-ticket-row]').each(function () {
            var $row = $(this);
            var statusMatches = !activeTicketStatus || $row.attr('data-status') === activeTicketStatus;
            var searchMatches = !query || ($row.attr('data-search') || '').indexOf(query) !== -1;
            var matches = statusMatches && searchMatches;
            $row.toggle(matches);
            if (matches) visible++;
        });
        $('.themisdb-support-ticket-filter-empty').prop('hidden', visible !== 0);
    }

    $ticketSearch.on('input', filterTickets);
    $(document).on('click', '[data-themisdb-ticket-status]', function () {
        activeTicketStatus = $(this).attr('data-themisdb-ticket-status') || '';
        $('[data-themisdb-ticket-status]').removeClass('is-active').attr('aria-pressed', 'false');
        $(this).addClass('is-active').attr('aria-pressed', 'true');
        filterTickets();
    });
    $('[data-themisdb-ticket-status]').attr('aria-pressed', function () {
        return $(this).hasClass('is-active') ? 'true' : 'false';
    });

    $toggleFormBtn.on('click', function () {
        var $form = $('#themisdb-support-new-ticket-form');
        if ($form.is(':visible')) {
            $form.slideUp(200);
        } else {
            $form.slideDown(200);
            $form.find('input, textarea').first().focus();
        }
    });

    $cancelTicket.on('click', function () {
        $('#themisdb-support-new-ticket-form').slideUp(200);
        $newTicketForm[0].reset();
        $ticketMessages.empty();
    });

    $newTicketForm.on('submit', function (e) {
        e.preventDefault();

        var subject  = $('#themisdb-ticket-subject').val().trim();
        var message  = $('#themisdb-ticket-message').val().trim();
        var priority = $('#themisdb-ticket-priority').val();

        if (!subject || !message) {
            showMessage($ticketMessages, 'error', settings.strings.fill_required_fields || 'Bitte füllen Sie Betreff und Nachricht aus.');
            return;
        }

        $submitTicket.prop('disabled', true).text(settings.strings.submitting || '…');
        $ticketMessages.empty();

        $.ajax({
            url:  settings.ajaxUrl,
            type: 'POST',
            data: {
                action:   'themisdb_support_new_ticket',
                subject:  subject,
                message:  message,
                priority: priority,
                nonce:    settings.nonce,
            },
            success: function (response) {
                if (response.success) {
                    showMessage($ticketMessages, 'success',
                        response.data.message + ' (' + response.data.ticket_number + ')'
                    );
                    $newTicketForm[0].reset();
                    // Reload the page after a short delay to show the new ticket
                    setTimeout(function () { window.location.reload(); }, 2000);
                } else {
                    showMessage($ticketMessages, 'error', response.data.message);
                    $submitTicket.prop('disabled', false).text(settings.strings.submit_ticket);
                }
            },
            error: function () {
                showMessage($ticketMessages, 'error', settings.strings.error);
                $submitTicket.prop('disabled', false).text(settings.strings.submit_ticket);
            },
        });
    });

    // -------------------------------------------------------------------------
    // Ticket detail modal
    // -------------------------------------------------------------------------

    var $modal         = $('#themisdb-support-ticket-modal');
    var $modalContent  = $('#themisdb-support-ticket-detail-content');
    var $modalClose    = $modal.find('.themisdb-support-modal-close');
    var $modalBackdrop = $modal.find('.themisdb-support-modal-backdrop');
    var $modalOpener   = null;

    function openModal(ticketId) {
        if (!$modal.is(':visible')) {
            $modalOpener = $(document.activeElement);
        }
        $modal.attr('aria-hidden', 'false');
        $modal.show();
        $('body').addClass('themisdb-modal-open');
        $modalClose.focus();
        $modalContent.html(
            '<div class="themisdb-support-loading">' +
            '<span class="dashicons dashicons-update themisdb-spin"></span>' +
            (settings.strings.loading || 'Lädt…') +
            '</div>'
        );

        $.ajax({
            url:  settings.ajaxUrl,
            type: 'POST',
            data: {
                action:    'themisdb_support_get_ticket',
                ticket_id: ticketId,
                nonce:     settings.nonce,
            },
            success: function (response) {
                if (response.success) {
                    $modalContent.html(response.data.html);
                } else {
                    $modalContent.html(
                        '<p class="themisdb-support-notice themisdb-support-notice-error">' +
                        $('<span>').text(response.data.message).html() +
                        '</p>'
                    );
                }
            },
            error: function () {
                $modalContent.html(
                    '<p class="themisdb-support-notice themisdb-support-notice-error">' +
                    (settings.strings.error || 'Error') + '</p>'
                );
            },
        });
    }

    function closeModal() {
        $modal.hide();
        $modal.attr('aria-hidden', 'true');
        $('body').removeClass('themisdb-modal-open');
        $modalContent.empty();
        if ($modalOpener && $modalOpener.length) {
            $modalOpener.focus();
        }
        $modalOpener = null;
    }

    $(document).on('click', '.themisdb-view-ticket', function (e) {
        e.preventDefault();
        openModal($(this).data('ticket-id'));
    });

    $(document).on('submit', '.themisdb-support-ticket-reply-form', function (event) {
        event.preventDefault();
        var $form = $(this);
        var $button = $form.find('button[type="submit"]');
        var $messages = $form.find('.themisdb-support-ticket-reply-messages');
        var ticketId = $form.data('ticket-id');
        var message = $form.find('[name="message"]').val().trim();
        if (!message || $button.prop('disabled')) return;
        $button.prop('disabled', true).text(settings.strings.replying || 'Antwort wird gesendet…');
        $messages.empty();
        $.ajax({
            url: settings.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_support_ticket_reply',
                ticket_id: ticketId,
                message: message,
                nonce: settings.nonce,
            },
            success: function (response) {
                if (response.success) {
                    openModal(ticketId);
                } else {
                    showMessage($messages, 'error', response.data.message);
                    $button.prop('disabled', false).text(settings.strings.send_reply || 'Antwort senden');
                }
            },
            error: function () {
                showMessage($messages, 'error', settings.strings.error);
                $button.prop('disabled', false).text(settings.strings.send_reply || 'Antwort senden');
            },
        });
    });

    $modalClose.on('click', closeModal);
    $modalBackdrop.on('click', closeModal);

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $modal.is(':visible')) {
            closeModal();
            return;
        }
        if (e.key !== 'Tab' || !$modal.is(':visible')) {
            return;
        }

        var $focusable = $modal.find('a[href], button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])').filter(':visible');
        if (!$focusable.length) {
            e.preventDefault();
            $modal.attr('tabindex', '-1').focus();
            return;
        }
        var first = $focusable[0];
        var last = $focusable[$focusable.length - 1];
        if (e.shiftKey && document.activeElement === first) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
        }
    });

    // -------------------------------------------------------------------------
    // Logout
    // -------------------------------------------------------------------------

    $('#themisdb-support-logout-btn').on('click', function (e) {
        e.preventDefault();

        $.ajax({
            url:  settings.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_support_logout',
                nonce:  settings.nonce,
            },
            success: function (response) {
                window.location.href = (response.success && response.data.redirect)
                    ? response.data.redirect
                    : window.location.href;
            },
            error: function () {
                window.location.reload();
            },
        });
    });

    // -------------------------------------------------------------------------
    // Dashboard tabs
    // -------------------------------------------------------------------------

    function ownTabElements($root, selector) {
        return $root.find(selector).filter(function () {
            return $(this).closest('[data-themisdb-dashboard-tabs]')[0] === $root[0];
        });
    }

    function selectTab($tab, focus) {
        var $root = $tab.closest('[data-themisdb-dashboard-tabs]');
        var target = $tab.attr('aria-controls');
        if (!$root.length || !target) {
            return;
        }

        ownTabElements($root, '[role="tab"]').each(function () {
            var $button = $(this);
            var isActive = $button.is($tab);
            $button.toggleClass('themisdb-support-tabs__link--active', isActive);
            $button.attr('aria-selected', isActive ? 'true' : 'false');
            $button.attr('tabindex', isActive ? '0' : '-1');
        });

        ownTabElements($root, '[role="tabpanel"]').each(function () {
            var $panel = $(this);
            var isTarget = $panel.attr('id') === target;
            $panel.toggleClass('themisdb-support-tabs__panel--hidden', !isTarget);
            $panel.prop('hidden', !isTarget);
        });
        if (focus) {
            $tab.trigger('focus');
        }
    }

    $(document).on('click', '[data-themisdb-dashboard-tabs] [role="tab"]', function () {
        selectTab($(this), false);
    });

    $(document).on('keydown', '[data-themisdb-dashboard-tabs] [role="tab"]', function (event) {
        var $tab = $(this);
        var $tabs = ownTabElements($tab.closest('[data-themisdb-dashboard-tabs]'), '[role="tab"]');
        var index = $tabs.index($tab);
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            index = (index + (event.key === 'ArrowRight' ? 1 : -1) + $tabs.length) % $tabs.length;
        } else if (event.key === 'Home') {
            index = 0;
        } else if (event.key === 'End') {
            index = $tabs.length - 1;
        } else {
            return;
        }
        event.preventDefault();
        selectTab($tabs.eq(index), true);
    });

    function activateTabLink(hash) {
        var tab = document.getElementById(hash.slice(1));
        if (tab && tab.getAttribute('role') === 'tab' && $(tab).closest('[data-themisdb-dashboard-tabs]').length) {
            selectTab($(tab), true);
        }
    }

    $(document).on('click', 'a[href^="#themisdb-"]', function () {
        activateTabLink(this.getAttribute('href'));
    });
    $(window).on('hashchange', function () { activateTabLink(window.location.hash); });
    activateTabLink(window.location.hash);

    // The hub must remain usable without the theme's optional overlay script.
    var $orderOverlay = $('.themisdb-order-overlay');
    var $orderOpener = $();
    function closeOrderOverlay() {
        $orderOverlay.prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('themisdb-order-overlay-open');
        $orderOpener.trigger('focus');
    }
    $(document).on('click', '[data-themisdb-open-order-overlay]', function (event) {
        event.preventDefault();
        $orderOpener = $(this);
        $orderOverlay.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('themisdb-order-overlay-open');
        $orderOverlay.find('[data-themisdb-close-order-overlay]').filter('button').first().trigger('focus');
    });
    $(document).on('click', '[data-themisdb-close-order-overlay]', closeOrderOverlay);
    $(document).on('keydown', function (event) {
        if (!$orderOverlay.length || $orderOverlay.prop('hidden')) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            closeOrderOverlay();
        } else if (event.key === 'Tab') {
            var $focusable = $orderOverlay.find('a[href], button:enabled, input:enabled, select:enabled, textarea:enabled, [tabindex="0"]').filter(':visible');
            var first = $focusable[0], last = $focusable[$focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                $(last).trigger('focus');
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                $(first).trigger('focus');
            }
        }
    });

});
