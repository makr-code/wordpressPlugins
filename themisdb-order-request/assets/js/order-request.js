/* ThemisDB Order Request Plugin - Frontend JavaScript */

jQuery(document).ready(function($) {
    'use strict';
    
    var currentStep = 1;
    var orderData = {};
    var flowMode = ($('.themisdb-order-flow').data('flow-mode') || 'default').toString();

    // Legacy deep links like #modules/#training should still open the correct step.
    applyLegacyHashRouting();
    
    // Product selection
    $(document).on('click', '.product-card', function() {
        $('.product-card').removeClass('selected');
        $(this).addClass('selected');
        $(this).find('input[type="radio"]').prop('checked', true);
    });
    
    // Kundentyp: B2B-Felder ein-/ausblenden und .selected-Klasse an Options-Labels setzen
    $(document).on('change', 'input[name="customer_type"]', function() {
        var type = $(this).val();
        $('.customer-type-option').removeClass('selected');
        $(this).closest('.customer-type-option').addClass('selected');
        if (type === 'business') {
            $('.themisdb-b2b-fields').slideDown(200);
        } else {
            $('.themisdb-b2b-fields').slideUp(200);
        }
    });

    // Auto-Uppercase und Live-Format-Feedback für Land-ISO-Codes
    $(document).on('input', '#billing_country, #shipping_country', function() {
        var $input = $(this);
        var val = $input.val().toUpperCase().replace(/[^A-Z]/g, '').substring(0, 2);
        $input.val(val);
        if (val.length === 2) {
            $input.removeClass('themisdb-invalid-field');
            $input.next('.themisdb-field-error').remove();
        }
    });

    // Auto-Format PLZ: nur Ziffern wenn Land = DE (live, nach Verlassen des Feldes)
    $(document).on('blur', '#billing_postal_code', function() {
        var country = ($('#billing_country').val() || '').toUpperCase();
        if (country === 'DE') {
            var val = $(this).val().replace(/\D/g, '').substring(0, 5);
            $(this).val(val);
        }
    });

    $(document).on('blur', '#shipping_postal_code', function() {
        var country = ($('#shipping_country').val() || '').toUpperCase();
        if (country === 'DE') {
            var val = $(this).val().replace(/\D/g, '').substring(0, 5);
            $(this).val(val);
        }
    });

    // Module/Training card selection
    $(document).on('change', '.module-card input[type="checkbox"], .training-card input[type="checkbox"]', function() {
        if ($(this).is(':checked')) {
            $(this).closest('.module-card, .training-card').addClass('selected');
        } else {
            $(this).closest('.module-card, .training-card').removeClass('selected');
        }
        calculateTotal();
    });
    
    // Next button
    $(document).on('click', '.button-next', function() {
        var step = parseInt($(this).data('step'), 10);
        var nextStep = parseInt($(this).data('next-step'), 10);
        if (isNaN(nextStep)) {
            nextStep = step + 1;
        }
        var data = collectStepData(step);
        
        if (!validateStep(step, data)) {
            return;
        }
        
        saveOrderStep(step, data, function(response) {
            if (response.success) {
                loadStep(nextStep, true);
            }
        });
    });
    
    // Previous button
    $(document).on('click', '.button-prev', function() {
        var step = parseInt($(this).data('step'), 10);
        var prevStep = parseInt($(this).data('prev-step'), 10);
        if (isNaN(prevStep)) {
            prevStep = step - 1;
        }
        loadStep(prevStep);
    });
    
    // Submit button
    $(document).on('click', '.button-submit', function() {
        var $button = $(this);
        var paymentMethod = $('input[name="payment_method"]:checked').val() || 'bank_transfer';
        var defaultLabel = $button.text();
        $button.prop('disabled', true).text(themisdbOrder.strings.loading);
        
        $.ajax({
            url: themisdbOrder.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_submit_order',
                nonce: themisdbOrder.nonce,
                payment_method: paymentMethod
            },
            success: function(response) {
                if (response.success) {
                    clearFieldErrors();
                    showSuccessMessage(response.data.message);
                    document.dispatchEvent(new CustomEvent('themisdb-order-submitted'));
                    // Redirect or show confirmation
                    if (!document.body.classList.contains('themisdb-checkout-frame')) {
                        setTimeout(function() {
                            window.location.reload();
                        }, 2000);
                    }
                } else {
                    showErrorMessage(response.data.message);
                    if (response.data && response.data.field_errors) {
                        showFieldErrors(response.data.field_errors);
                    }
                    $button.prop('disabled', false).text(defaultLabel);
                }
            },
            error: function() {
                showErrorMessage(themisdbOrder.strings.error);
                $button.prop('disabled', false).text(defaultLabel);
            }
        });
    });
    
    /**
     * Collect step data
     */
    function collectStepData(step) {
        var data = {};
        
        switch(step) {
            case 1:
                data.product_edition = $('input[name="product_edition"]:checked').val();
                break;
                
            case 2:
                data.modules = [];
                $('input[name="modules[]"]:checked').each(function() {
                    data.modules.push($(this).val());
                });
                break;
                
            case 3:
                data.training_modules = [];
                $('input[name="training_modules[]"]:checked').each(function() {
                    data.training_modules.push($(this).val());
                });
                break;
                
            case 4:
                data.customer_name = $('#customer_name').val();
                data.customer_email = $('#customer_email').val();
                data.customer_company = $('#customer_company').val();
                data.customer_type = $('input[name="customer_type"]:checked').val() || 'consumer';
                data.vat_id = $('#vat_id').val();
                data.billing_name = $('#billing_name').val();
                data.billing_address_line1 = $('#billing_address_line1').val();
                data.billing_address_line2 = $('#billing_address_line2').val();
                data.billing_postal_code = $('#billing_postal_code').val();
                data.billing_city = $('#billing_city').val();
                data.billing_country = ($('#billing_country').val() || '').toUpperCase();
                data.shipping_name = $('#shipping_name').val();
                data.shipping_address_line1 = $('#shipping_address_line1').val();
                data.shipping_address_line2 = $('#shipping_address_line2').val();
                data.shipping_postal_code = $('#shipping_postal_code').val();
                data.shipping_city = $('#shipping_city').val();
                data.shipping_country = ($('#shipping_country').val() || '').toUpperCase();
                data.shipping_method = $('#shipping_method').val();
                data.legal_terms_accepted = $('input[name="legal_terms_accepted"]').is(':checked') ? '1' : '';
                data.legal_privacy_accepted = $('input[name="legal_privacy_accepted"]').is(':checked') ? '1' : '';
                data.legal_withdrawal_acknowledged = $('input[name="legal_withdrawal_acknowledged"]').is(':checked') ? '1' : '';
                data.legal_withdrawal_waiver = $('input[name="legal_withdrawal_waiver"]').is(':checked') ? '1' : '';
                break;
        }
        
        return data;
    }
    
    /**
     * Validate step data
     */
    function validateStep(step, data) {
        clearFieldErrors();

        switch(step) {
            case 1:
                if (!data.product_edition) {
                    showErrorMessage('Bitte wählen Sie ein Produkt aus.');
                    showFieldErrors({ product_edition: 'Bitte wählen Sie ein Produkt aus.' });
                    return false;
                }
                break;
                
            case 4:
                if (!data.customer_name || !data.customer_email || !data.billing_name || !data.billing_address_line1 || !data.billing_postal_code || !data.billing_city || !data.billing_country) {
                    var requiredFields = {
                        customer_name: 'Name',
                        customer_email: 'E-Mail',
                        billing_name: 'Rechnungsempfänger',
                        billing_address_line1: 'Rechnungsadresse',
                        billing_postal_code: 'Rechnungs-PLZ',
                        billing_city: 'Rechnungsort',
                        billing_country: 'Rechnungsland'
                    };
                    var missingFields = {};
                    Object.keys(requiredFields).forEach(function(fieldName) {
                        if (!data[fieldName]) {
                            missingFields[fieldName] = requiredFields[fieldName] + ' ist ein Pflichtfeld.';
                        }
                    });
                    showErrorMessage('Bitte füllen Sie alle Pflichtfelder aus.');
                    showFieldErrors(missingFields);
                    return false;
                }
                
                if (!isValidEmail(data.customer_email)) {
                    showErrorMessage('Bitte geben Sie eine gültige E-Mail-Adresse ein.');
                    showFieldErrors({ customer_email: 'Bitte geben Sie eine gültige E-Mail-Adresse ein.' });
                    return false;
                }

                if ((data.customer_type || 'consumer') === 'business' && !data.customer_company) {
                    showErrorMessage('Für Unternehmenskunden ist der Firmenname erforderlich.');
                    showFieldErrors({ customer_company: 'Pflichtfeld für Unternehmenskunden.' });
                    return false;
                }

                if (!/^[A-Z]{2}$/.test(data.billing_country || '')) {
                    showErrorMessage('Bitte geben Sie das Rechnungsland als 2-stelligen ISO-Code an (z. B. DE).');
                    showFieldErrors({ billing_country: 'Ungültiger ISO-Code.' });
                    return false;
                }

                if ((data.billing_country || '') === 'DE' && !/^\d{5}$/.test(data.billing_postal_code || '')) {
                    showErrorMessage('Für Deutschland muss die Rechnungs-PLZ genau 5 Ziffern haben.');
                    showFieldErrors({ billing_postal_code: 'Ungültige PLZ.' });
                    return false;
                }

                if ((data.shipping_postal_code || '').length > 0) {
                    if (!/^[A-Z]{2}$/.test(data.shipping_country || '')) {
                        showErrorMessage('Bitte geben Sie das Lieferland als 2-stelligen ISO-Code an (z. B. DE).');
                        showFieldErrors({ shipping_country: 'Ungültiger ISO-Code.' });
                        return false;
                    }

                    if ((data.shipping_country || '') === 'DE' && !/^\d{5}$/.test(data.shipping_postal_code || '')) {
                        showErrorMessage('Für Deutschland muss die Liefer-PLZ genau 5 Ziffern haben.');
                        showFieldErrors({ shipping_postal_code: 'Ungültige PLZ.' });
                        return false;
                    }
                }

                if ((data.vat_id || '').length > 0 && !/^[A-Z]{2}[A-Z0-9]{2,12}$/.test((data.vat_id || '').toUpperCase())) {
                    showErrorMessage('Die USt-IdNr. hat ein ungültiges Format (z. B. DE123456789).');
                    showFieldErrors({ vat_id: 'Ungültiges USt-IdNr.-Format.' });
                    return false;
                }
                
                if (!$('input[name="legal_terms_accepted"]').is(':checked')) {
                    showErrorMessage('Bitte akzeptieren Sie die AGB.');
                    showFieldErrors({ legal_terms_accepted: 'Bitte akzeptieren Sie die AGB.' });
                    return false;
                }

                if (!$('input[name="legal_privacy_accepted"]').is(':checked')) {
                    showErrorMessage('Bitte akzeptieren Sie die Datenschutzerklärung.');
                    showFieldErrors({ legal_privacy_accepted: 'Bitte akzeptieren Sie die Datenschutzerklärung.' });
                    return false;
                }

                if ((data.customer_type || 'consumer') === 'consumer' && !$('input[name="legal_withdrawal_acknowledged"]').is(':checked')) {
                    showErrorMessage('Bitte bestätigen Sie die Widerrufsbelehrung.');
                    showFieldErrors({ legal_withdrawal_acknowledged: 'Bitte bestätigen Sie die Widerrufsbelehrung.' });
                    return false;
                }
                break;
        }
        
        return true;
    }
    
    /**
     * Save order step
     */
    function saveOrderStep(step, data, callback) {
        $.ajax({
            url: themisdbOrder.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_save_order_step',
                nonce: themisdbOrder.nonce,
                step: step,
                data: data,
                flow_mode: flowMode
            },
            success: function(response) {
                if (!response || !response.success) {
                    var message = (response && response.data && response.data.message) ? response.data.message : themisdbOrder.strings.error;
                    showErrorMessage(message);
                    if (response && response.data && response.data.field_errors) {
                        showFieldErrors(response.data.field_errors);
                    }
                    return;
                }

                clearFieldErrors();
                callback(response);
            },
            error: function() {
                showErrorMessage(themisdbOrder.strings.error);
            }
        });
    }
    
    /**
     * Load step
     */
    function loadStep(step, persisted) {
        // Hide all steps
        $('.order-step-content').hide();
        
        // Show target step
        $('.order-step-content[data-step="' + step + '"]').show();
        
        // Update step indicator
        $('.order-steps .step').each(function(index) {
            var explicitStep = parseInt($(this).attr('data-step-value'), 10);
            var stepNum = isNaN(explicitStep) ? (index + 1) : explicitStep;
            $(this).removeClass('active completed');
            
            if (stepNum < step) {
                $(this).addClass('completed');
            } else if (stepNum === step) {
                $(this).addClass('active');
            }
            if (stepNum === step) {
                $(this).attr('aria-current', 'step');
            } else {
                $(this).removeAttr('aria-current');
            }
        });
        
        currentStep = step;
        document.dispatchEvent(new CustomEvent('themisdb-order-step', { detail: { step: step, persisted: persisted === true } }));

        var $stepHeading = $('.order-step-content[data-step="' + step + '"]').find('h2, h3').first();
        if ($stepHeading.length) {
            $stepHeading.attr('tabindex', '-1').focus({ preventScroll: true });
        }
        
        // Scroll to top
        $('html, body').animate({
            scrollTop: $('.themisdb-order-flow').offset().top - 100
        }, 500);
    }

    function applyLegacyHashRouting() {
        var hashStep = resolveHashStep(window.location.hash);
        if (hashStep === null) {
            return;
        }

        if ($('.order-step-content[data-step="' + hashStep + '"]').length === 0) {
            return;
        }

        loadStep(hashStep);

        if (window.history && typeof window.history.replaceState === 'function') {
            var cleanUrl = window.location.pathname + window.location.search;
            window.history.replaceState(null, document.title, cleanUrl);
        }
    }

    function resolveHashStep(hashValue) {
        var hash = (hashValue || '').toLowerCase();

        if (hash === '#modules') {
            return flowMode === 'express' ? 4 : 2;
        }

        if (hash === '#training') {
            return flowMode === 'express' ? 4 : 3;
        }

        if (hash === '#checkout') {
            return 4;
        }

        return null;
    }
    
    /**
     * Calculate total
     */
    function calculateTotal() {
        var product_edition = $('input[name="product_edition"]:checked').val();
        var modules = [];
        var training_modules = [];
        
        $('input[name="modules[]"]:checked').each(function() {
            modules.push($(this).val());
        });
        
        $('input[name="training_modules[]"]:checked').each(function() {
            training_modules.push($(this).val());
        });
        
        if (!product_edition) {
            return;
        }
        
        $.ajax({
            url: themisdbOrder.ajaxUrl,
            type: 'POST',
            data: {
                action: 'themisdb_calculate_total',
                nonce: themisdbOrder.nonce,
                product_edition: product_edition,
                modules: modules,
                training_modules: training_modules
            },
            success: function(response) {
                if (response.success && response.data.total) {
                    var total = parseFloat(response.data.total);
                    var formatted = formatCurrency(total);
                    
                    // Update total display if exists
                    $('.total-amount strong').text(formatted + ' EUR');
                }
            }
        });
    }
    
    /**
     * Format currency
     */
    function formatCurrency(amount) {
        return amount.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }
    
    /**
     * Validate email
     */
    function isValidEmail(email) {
        var regex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        return regex.test(email);
    }
    
    /**
     * Show success message
     */
    function showSuccessMessage(message) {
        var $notice = $('<div class="themisdb-success-message" role="status" aria-live="polite"></div>').text(message);
        if (document.body.classList.contains('themisdb-checkout-frame')) {
            $notice.attr('role', 'status');
            $('.themisdb-order-flow').prepend($notice);
            return;
        }
        $('.order-step-content:visible').prepend($notice);

        setTimeout(function() {
            $notice.fadeOut(function() {
                $(this).remove();
            });
        }, 6000);
    }

    /**
     * Show error message
     */
    function showErrorMessage(message) {
        $('.themisdb-error-message').remove();
        var $notice = $('<div class="themisdb-error-message" role="alert" tabindex="-1"></div>').text(message);
        $('.order-step-content:visible').prepend($notice);

        setTimeout(function() {
            $notice.fadeOut(function() {
                $(this).remove();
            });
        }, 8000);

        // Zur Meldung scrollen
        $('html, body').animate({
            scrollTop: $('.themisdb-order-flow').offset().top - 80
        }, 400);
        $notice.focus({ preventScroll: true });
    }

    function clearFieldErrors() {
        $('.themisdb-field-error').remove();
        $('.themisdb-invalid-field')
            .removeClass('themisdb-invalid-field')
            .removeAttr('aria-invalid')
            .removeAttr('aria-describedby');
    }

    function showFieldErrors(fieldErrors) {
        if (!fieldErrors) {
            return;
        }

        Object.keys(fieldErrors).forEach(function(fieldName) {
            var selector = '[name="' + fieldName + '"]';
            var $field = $(selector).first();

            if (!$field.length) {
                selector = '[name="' + fieldName + '[]"]';
                $field = $(selector).first();
            }

            if (!$field.length) {
                return;
            }

            $field.addClass('themisdb-invalid-field');
            var errorId = 'themisdb-error-' + fieldName.replace(/[^a-zA-Z0-9_-]/g, '-');
            var $msg = $('<div class="themisdb-field-error" style="color:#b32d2e;margin-top:4px;font-size:12px;"></div>')
                .attr('id', errorId)
                .text(fieldErrors[fieldName]);
            $field.attr('aria-invalid', 'true').attr('aria-describedby', errorId);
            $field.closest('.form-group, td, .legal-check-item').append($msg);
        });

        $('.themisdb-invalid-field').first().focus({ preventScroll: false });
    }
});
