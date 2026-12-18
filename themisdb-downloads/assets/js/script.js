/**
 * ThemisDB Downloads Plugin - Frontend JavaScript
 */

(function($) {
    'use strict';
    
    $(document).ready(function() {
        
        // Initialize Mermaid for diagram rendering
        if (typeof mermaid !== 'undefined') {
            mermaid.initialize({
                startOnLoad: true,
                theme: 'default',
                securityLevel: 'strict',
                fontFamily: 'inherit'
            });
        }
        
        // Copy hash to clipboard
        $('.copy-hash-button').on('click', function(e) {
            e.preventDefault();
            
            var button = $(this);
            var hash = button.data('hash');
            
            var originalText = button.text();
            copyToClipboard(hash).then(function() {
                button.text('✓ Kopiert!').addClass('copied');
                announceStatus('Hash in die Zwischenablage kopiert.');
                setTimeout(function() {
                    button.text(originalText).removeClass('copied');
                }, 2000);
            }).catch(function() {
                button.text('Kopieren fehlgeschlagen');
                announceStatus('Der Hash konnte nicht kopiert werden. Bitte manuell markieren.');
            });
        });
        
        // File verification
        $('#themisdb-verify-button').on('click', function(e) {
            e.preventDefault();
            
            var fileInput = document.getElementById('themisdb-file-upload');
            var expectedHashInput = document.getElementById('themisdb-expected-hash');
            var resultDiv = $('#themisdb-verify-result');
            
            if (!fileInput.files.length) {
                showVerifyResult('error', 'Bitte wählen Sie eine Datei aus.');
                return;
            }
            
            if (!expectedHashInput.value.trim()) {
                showVerifyResult('error', 'Bitte geben Sie den erwarteten SHA256-Hash ein.');
                return;
            }
            
            var file = fileInput.files[0];
            var expectedHash = expectedHashInput.value.trim().toLowerCase();
            
            // Show loading state
            showVerifyResult('warning', '⏳ Berechne SHA256-Hash... Dies kann einen Moment dauern.');
            
            // Calculate hash
            calculateSHA256(file).then(function(calculatedHash) {
                if (calculatedHash === expectedHash) {
                    showVerifyResult('success', 
                        '✅ <strong>Verifizierung erfolgreich!</strong><br>' +
                        'Die Datei ist authentisch und wurde nicht manipuliert.<br>' +
                        'SHA256: ' + calculatedHash
                    );
                } else {
                    showVerifyResult('error', 
                        '❌ <strong>Verifizierung fehlgeschlagen!</strong><br>' +
                        'Die Checksums stimmen nicht überein.<br>' +
                        '<strong>Berechnet:</strong> ' + calculatedHash + '<br>' +
                        '<strong>Erwartet:</strong> ' + expectedHash + '<br>' +
                        '<strong>Warnung:</strong> Die Datei könnte beschädigt oder manipuliert sein. Bitte laden Sie sie erneut herunter.'
                    );
                }
            }).catch(function(error) {
                showVerifyResult('error', 'Fehler beim Berechnen des Hash: ' + error.message);
            });
        });
        
        /**
         * Show verification result
         */
        function showVerifyResult(type, message) {
            var resultDiv = $('#themisdb-verify-result');
            resultDiv.removeClass('success error warning').addClass(type);
            resultDiv.html(message);
        }
        
        /**
         * Calculate SHA256 hash of file
         */
        function calculateSHA256(file) {
            return new Promise(function(resolve, reject) {
                // Check for SubtleCrypto API support
                if (!window.crypto || !window.crypto.subtle) {
                    reject(new Error('SHA256-Berechnung wird in diesem Browser nicht unterstützt. Bitte verwenden Sie die Kommandozeile.'));
                    return;
                }
                
                var reader = new FileReader();
                
                reader.onload = function(e) {
                    var buffer = e.target.result;
                    
                    window.crypto.subtle.digest('SHA-256', buffer).then(function(hashBuffer) {
                        var hashArray = Array.from(new Uint8Array(hashBuffer));
                        var hashHex = hashArray.map(function(b) {
                            // Use slice for better browser compatibility instead of padStart
                            return ('0' + b.toString(16)).slice(-2);
                        }).join('');
                        
                        resolve(hashHex);
                    }).catch(reject);
                };
                
                reader.onerror = function() {
                    reject(new Error('Fehler beim Lesen der Datei'));
                };
                
                reader.readAsArrayBuffer(file);
            });
        }
        
        /**
         * Copy text to clipboard
         */
        function copyToClipboard(text) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                return navigator.clipboard.writeText(text).catch(function() {
                    return fallbackCopy(text);
                });
            }
            return fallbackCopy(text);
        }
        
        /**
         * Fallback copy method
         */
        function fallbackCopy(text) {
            var textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-999999px';
            textArea.style.top = '-999999px';
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            
            var copied = false;
            try {
                copied = document.execCommand('copy');
            } catch (err) {
                copied = false;
            } finally {
                document.body.removeChild(textArea);
            }
            return copied ? Promise.resolve() : Promise.reject(new Error('copy_failed'));
        }
        
        // Hash click to copy
        $('.sha256-hash').on('click', function() {
            var hash = $(this).data('hash');
            var original = $(this).css('background-color');
            copyToClipboard(hash).then(function() {
                $(this).css('background-color', '#d7f5d7');
                announceStatus('Hash in die Zwischenablage kopiert.');
                setTimeout(function() {
                    $(this).css('background-color', original);
                }.bind(this), 800);
            }.bind(this)).catch(function() {
                announceStatus('Der Hash konnte nicht kopiert werden. Bitte manuell markieren.');
            });
        });

        function announceStatus(message) {
            var $status = $('#themisdb-downloads-live-status');
            if (!$status.length) {
                $status = $('<div id="themisdb-downloads-live-status" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>').appendTo('body');
            }
            $status.text(message);
        }
        
    });
    
})(jQuery);
