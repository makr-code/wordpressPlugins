/**
 * Quality Feedback – Interaktive Bewertungs-Slider
 *
 * Unterstützt:
 *   [data-aqm='…']   – Plugin (aqm/v1)
 *   [data-qf='…']    – Theme-Legacy (themisdb/v1) – rückwärtskompatibel
 *
 * Slider-Anzahl ist beliebig skalierbar: jedes .aqm-slider[data-key] Element
 * wird automatisch erkannt – kein Hardcoding der Kriterien im JS.
 */
( function () {
    'use strict';

    function ensureVisitorCookie() {
        var cookieToken = document.cookie.match( /(?:^|;\s*)aqm_feedback_visitor=([A-Za-z0-9]{32,64})(?:;|$)/ );
        if ( cookieToken ) {
            return cookieToken[1];
        }
        var token = '';
        try {
            token = window.localStorage.getItem( 'aqm_feedback_visitor' ) || '';
        } catch ( e ) {}
        if ( /^[A-Za-z0-9]{32,64}$/.test( token ) ) {
            return token;
        }
        var bytes = new Uint8Array( 48 );
        if ( window.crypto && window.crypto.getRandomValues ) {
            window.crypto.getRandomValues( bytes );
        } else {
            for ( var i = 0; i < bytes.length; i++ ) {
                bytes[i] = Math.floor( Math.random() * 256 );
            }
        }
        var alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        for ( var j = 0; j < bytes.length; j++ ) {
            token += alphabet[ bytes[j] % alphabet.length ];
        }
        document.cookie = 'aqm_feedback_visitor=' + token
            + '; path=/; SameSite=Lax'
            + ( location.protocol === 'https:' ? '; Secure' : '' );
        try {
            window.localStorage.setItem( 'aqm_feedback_visitor', token );
        } catch ( e2 ) {}
        return token;
    }

    // ── Toast ────────────────────────────────────────────────────────────────

    /** Zeigt einen kurzen Toast; bevorzugt im Widget, sonst am Body. */
    function showToast( widget, msg ) {
        var toast = widget.querySelector( '.aqm-toast, .aqm-toast' );
        if ( ! toast ) {
            toast = document.createElement( 'div' );
            toast.className = 'aqm-toast';
            document.body.appendChild( toast );
        }
        toast.textContent = msg;
        toast.classList.add( 'aqm-toast--visible' );
        clearTimeout( toast._aqmTimer );
        toast._aqmTimer = setTimeout( function () {
            toast.classList.remove( 'aqm-toast--visible' );
        }, 2200 );
    }

    // ── Balken-Update ────────────────────────────────────────────────────────

    /** Berechnet den kombinierten Farbton (0–120°, rot → grün). */
    function hslColor( val ) {
        return 'hsl(' + Math.round( val * 1.2 ) + ',60%,42%)';
    }

    /**
     * Aktualisiert Balken und Zahlenwert einer Zeile.
     * Zeigt KI-Wert solange kein User-Feedback, danach Blend-Vorschau.
     */
    function updateBar( row, aiVal, userVal, hasUserFb ) {
        var combined = hasUserFb ? Math.round( aiVal * 0.6 + userVal * 0.4 ) : aiVal;
        var bar      = row.querySelector( '.aqm-bar' );
        var valSpan  = row.querySelector( '.aqm-val' );
        if ( bar ) {
            bar.style.width      = combined + '%';
            bar.style.background = hslColor( combined );
        }
        if ( valSpan ) {
            valSpan.textContent = combined;
        }
    }

    function updateDelta( row, delta, preview ) {
        var badge = row.querySelector( '.aqm-delta' );
        if ( ! badge ) {
            return;
        }
        var value = Number( delta ) || 0;
        badge.textContent = 'Δ ' + ( value > 0 ? '+' : '' ) + value;
        badge.className = 'aqm-delta'
            + ( value > 0 ? ' aqm-delta-positive' : value < 0 ? ' aqm-delta-negative' : ' aqm-delta-neutral' )
            + ( preview ? ' aqm-delta-preview' : '' );
        var slider = row.querySelector( '.aqm-slider' );
        var position = slider ? Math.max( 8, Math.min( 92, Number( slider.value ) || 0 ) ) : 50;
        badge.style.left = position + '%';
        badge.hidden = false;
        badge.setAttribute( 'aria-label', ( preview ? 'Vorschau der Änderung: ' : 'Änderung: ' ) + ( value > 0 ? '+' : '' ) + value );
    }

    function applyServerScores( widget, payload ) {
        var scores = payload && payload.scores;
        var deltas = payload && payload.deltas;
        if ( ! scores ) {
            return;
        }
        Object.keys( scores ).forEach( function ( key ) {
            var row = widget.querySelector( '.aqm-row[data-criterion="' + key + '"]' );
            if ( ! row ) {
                return;
            }
            var score = scores[ key ];
            var slider = row.querySelector( '.aqm-slider' );
            var combined = Number( score.combined );
            var bar = row.querySelector( '.aqm-bar' );
            var value = row.querySelector( '.aqm-val' );
            if ( bar ) {
                bar.style.width = combined + '%';
                bar.style.background = hslColor( combined );
            }
            if ( value ) {
                value.textContent = combined;
            }
            row.dataset.aqmBaseline = String( combined );
            if ( slider && payload.feedback && Object.prototype.hasOwnProperty.call( payload.feedback, key ) ) {
                slider.value = Number( payload.feedback[ key ] );
            }
            updateDelta( row, Number( deltas && deltas[ key ] ) || 0, false );
        } );
    }

    // ── REST-Persistenz ───────────────────────────────────────────────────────

    function saveFeedback( config, payload, onSuccess, onError ) {
        var body = JSON.stringify( Object.assign( {
            post_id: config.postId,
            aqm_nonce: config.nonce,
            visitor_token: config.visitor,
        }, payload ) );
        fetch( config.restUrl, {
            method:  'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-AQM-Nonce':  config.nonce,
                'X-AQM-Visitor': config.visitor,
            },
            body: body,
        } )
        .then( function ( r ) { return r.ok ? r.json() : Promise.reject( r.status ); } )
        .then( function ( data ) {
            if ( typeof onSuccess === 'function' ) {
                onSuccess( data );
            }
        } )
        .catch( function () {
            if ( typeof onError === 'function' ) {
                onError();
            }
        } );
    }

    // ── Reset ────────────────────────────────────────────────────────────────

    function resetFeedback( widget, config ) {
        var sliders = widget.querySelectorAll( '.aqm-slider' );

        // Slider auf KI-Wert zurücksetzen
        sliders.forEach( function ( slider ) {
            var aiVal   = parseInt( slider.getAttribute( 'data-ai' ), 10 );
            slider.value = aiVal;
            slider.removeAttribute( 'data-active' );
            var row = slider.closest( '.aqm-row, .aqm-row' );
            if ( row ) {
                updateBar( row, aiVal, aiVal, false );
                updateDelta( row, 0, false );
            }
        } );

        // Reset-Payload: alle Kriterien auf KI-Wert setzen
        var payload = {};
        sliders.forEach( function ( slider ) {
            var key   = slider.getAttribute( 'data-key' );
            var aiVal = parseInt( slider.getAttribute( 'data-ai' ), 10 );
            if ( key ) {
                payload[ key ] = aiVal;
            }
        } );

        saveFeedback( config, payload, function ( data ) {
            applyServerScores( widget, data );
            // Legacy-Theme: Feedback-Hinweis zurücksetzen
            var note = widget.querySelector( '.aqm-feedback-note' );
            if ( note ) {
                note.className = 'aqm-feedback-note';
                note.innerHTML = 'Schieberegler: Ihre Bewertung';
            }
            showToast( widget, 'Bewertung zurückgesetzt.' );
        }, function () {
            showToast( widget, 'Bewertung konnte nicht gespeichert werden.' );
        } );
    }

    // ── Widget-Initialisierung ────────────────────────────────────────────────

    function initWidget( widget ) {
        var visitor = ensureVisitorCookie();
        // Plugin-Attribut (data-aqm) hat Vorrang; Fallback auf Theme-Legacy (data-qf)
        var raw = widget.getAttribute( 'data-aqm' ) || widget.getAttribute( 'data-qf' );
        if ( ! raw ) { return; }

        var config;
        try { config = JSON.parse( raw ); } catch ( e ) { return; }
        if ( ! config.postId || ! config.restUrl ) { return; }
        config.visitor = visitor;

        var debounceTimer = null;

        // ── Slider-Events ──────────────────────────────────────────────────
        widget.querySelectorAll( '.aqm-slider' ).forEach( function ( slider ) {
            var aiVal = parseInt( slider.getAttribute( 'data-ai' ), 10 );

            // Live-Preview während des Ziehens
            slider.addEventListener( 'input', function () {
                var userVal = parseInt( slider.value, 10 );
                var row     = slider.closest( '.aqm-row, .aqm-row' );
                if ( row ) {
                    var baseline = parseInt(
                        row.dataset.aqmBaseline || row.querySelector( '.aqm-val' ).textContent,
                        10
                    );
                    if ( ! row.dataset.aqmBaseline ) {
                        row.dataset.aqmBaseline = String( baseline );
                    }
                    updateBar( row, aiVal, userVal, true );
                    var preview = Math.round( aiVal * 0.6 + userVal * 0.4 );
                    updateDelta( row, preview - baseline, true );
                }
            } );

            // Debounced Speichern nach Loslassen (400 ms)
            slider.addEventListener( 'change', function () {
                slider.setAttribute( 'data-active', '1' );
                clearTimeout( debounceTimer );
                debounceTimer = setTimeout( function () {
                    var payload = {};
                    widget.querySelectorAll( '.aqm-slider' ).forEach( function ( s ) {
                        var key = s.getAttribute( 'data-key' );
                        if ( key ) {
                            payload[ key ] = parseInt( s.value, 10 );
                        }
                    } );

                    saveFeedback( config, payload, function ( data ) {
                        applyServerScores( widget, data );
                        // Legacy-Theme: Feedback-Hinweis aktualisieren
                        var note = widget.querySelector( '.aqm-feedback-note' );
                        if ( note ) {
                            note.className = 'aqm-feedback-note aqm-feedback-active';
                            note.innerHTML = 'Ihre Bewertung ist eingeflossen '
                                + '<button class="aqm-reset" type="button" aria-label="Bewertung zurücksetzen">↺</button>';
                            var innerBtn = note.querySelector( '.aqm-reset' );
                            if ( innerBtn ) {
                                innerBtn.addEventListener( 'click', function () {
                                    resetFeedback( widget, config );
                                } );
                            }
                        }
                        showToast( widget, 'Bewertung gespeichert ✓' );
                    }, function () {
                        showToast( widget, 'Bewertung konnte nicht gespeichert werden.' );
                    } );
                }, 400 );
            } );
        } );

        // ── Reset-Button ────────────────────────────────────────────────────
        widget.querySelectorAll( '.aqm-reset, .aqm-reset' ).forEach( function ( btn ) {
            btn.addEventListener( 'click', function () {
                resetFeedback( widget, config );
            } );
        } );
    }

    // ── Bootstrap ────────────────────────────────────────────────────────────

    function boot() {
        // Plugin-Wrapper (data-aqm) + Theme-Legacy (data-qf)
        document.querySelectorAll( '[data-aqm], .aqm-widget[data-qf]' )
            .forEach( initWidget );
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', boot );
    } else {
        boot();
    }
} )();
