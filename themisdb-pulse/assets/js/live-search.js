( function () {
	'use strict';

	function escapeHtml( value ) {
		return String( value || '' )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function safeUrl( value ) {
		try {
			var url = new URL( String( value || '' ), window.location.origin );
			return [ 'http:', 'https:' ].indexOf( url.protocol ) !== -1 ? url.href : '#';
		} catch ( error ) {
			return '#';
		}
	}

	var initializeLiveSearch = function () {
		var config = window.themisdbLiveSearch || {};
		var restUrl = config.restUrl || '/wp-json/wp/v2/search';
		var searchWraps = document.querySelectorAll(
			'.tv3-header-search, .tv3-docs-sidebar-search, .tv3-search-form, .wp-block-search'
		);

		searchWraps.forEach( function ( wrap ) {
			if ( wrap.querySelector( '.tv3-live-search-overlay' ) ) {
				return;
			}

			var input = wrap.querySelector( 'input[type="search"], .wp-block-search__input, input[name="s"]' );
			if ( ! input ) {
				return;
			}

			var overlay = document.createElement( 'div' );
			overlay.className = 'tv3-live-search-overlay';
			overlay.hidden = true;
			document.body.appendChild( overlay );

			var positionOverlay = function () {
				var rect = input.getBoundingClientRect();
				var width = Math.max( 260, Math.min( rect.width + 32, window.innerWidth - 24 ) );
				var left = Math.min( Math.max( 12, rect.left ), window.innerWidth - width - 12 );
				overlay.style.width = width + 'px';
				overlay.style.left = left + 'px';
				overlay.style.top = ( rect.bottom + 10 ) + 'px';
			};

			var closeOverlay = function () {
				overlay.hidden = true;
				overlay.replaceChildren();
				input.setAttribute( 'aria-expanded', 'false' );
				input.removeAttribute( 'aria-activedescendant' );
			};

			var normalizeTypeLabel = function ( type ) {
				switch ( type ) {
					case 'page':
						return 'Seiten';
					case 'post':
						return 'Beiträge';
					case 'attachment':
						return 'Medien';
					case 'product':
						return 'Produkte';
					default:
						return 'Ergebnisse';
				}
			};

			var renderResults = function ( results ) {
				var resultItems = Array.isArray( results ) ? results : [];
				var grouped = {};

				resultItems.forEach( function ( item ) {
					var rawType = item && ( item.subtype || item.type || 'page' );
					var label = normalizeTypeLabel( rawType );
					if ( ! grouped[ label ] ) {
						grouped[ label ] = [];
					}
					grouped[ label ].push( item );
				} );

				var groupLabels = Object.keys( grouped );
				var summary = '<div class="tv3-live-search-header"><div class="tv3-live-search-summary">' +
					resultItems.length + ' Treffer</div><div class="tv3-live-search-groups">' +
					groupLabels.map( function ( groupLabel ) {
						return '<span class="tv3-live-search-group-pill">' + escapeHtml( groupLabel ) +
							' <strong>' + grouped[ groupLabel ].length + '</strong></span>';
					} ).join( '' ) + '</div></div>';

				if ( resultItems.length === 0 ) {
					overlay.innerHTML = summary + '<div class="tv3-live-search-empty">Keine Treffer</div>';
					overlay.hidden = false;
					input.setAttribute( 'aria-expanded', 'true' );
					return;
				}

				var body = groupLabels.map( function ( groupLabel ) {
					var items = grouped[ groupLabel ].map( function ( item ) {
						var title = escapeHtml( item.title && item.title.rendered ? item.title.rendered : ( item.title || 'Ohne Titel' ) );
						var url = escapeHtml( safeUrl( item.url || '#' ) );
						var teaser = '';

						if ( item.excerpt ) {
							teaser = typeof item.excerpt === 'string' ? item.excerpt : item.excerpt.rendered || '';
						} else if ( item.description ) {
							teaser = typeof item.description === 'string' ? item.description : item.description.rendered || '';
						}

						teaser = String( teaser || '' ).replace( /<[^>]*>/g, '' ).replace( /\s+/g, ' ' ).trim();
						if ( teaser.length > 120 ) {
							teaser = teaser.slice( 0, 117 ) + '…';
						}
						if ( ! teaser ) {
							teaser = 'Dokumentation in ' + groupLabel;
						}

						return '<a class="tv3-live-search-item" role="option" href="' + url + '">' +
							'<span class="tv3-live-search-item-main">' +
								'<span class="tv3-live-search-title">' + title + '</span>' +
								'<span class="tv3-live-search-teaser">' + escapeHtml( teaser ) + '</span>' +
							'</span>' +
							'<span class="tv3-live-search-meta">' + escapeHtml( groupLabel ) + '</span>' +
							'</a>';
					} ).join( '' );

					return '<div class="tv3-live-search-group"><div class="tv3-live-search-group-label">' +
						escapeHtml( groupLabel ) + ' <span>' + grouped[ groupLabel ].length + '</span></div>' +
						items + '</div>';
				} ).join( '' );

				overlay.innerHTML = summary + body;
				overlay.hidden = false;
				input.setAttribute( 'aria-expanded', 'true' );
				overlay.setAttribute( 'role', 'listbox' );
				Array.prototype.forEach.call( overlay.querySelectorAll( '.tv3-live-search-item' ), function ( item, index ) {
					item.id = overlay.id + '-option-' + index;
				} );
			};

			var debounceTimer = null;
			input.addEventListener( 'input', function () {
				var term = input.value.trim();
				if ( debounceTimer ) {
					window.clearTimeout( debounceTimer );
				}

				if ( term.length < 2 ) {
					closeOverlay();
					return;
				}

				positionOverlay();
				debounceTimer = window.setTimeout( function () {
					var requestUrl = restUrl + '?search=' + encodeURIComponent( term ) + '&per_page=5';
					fetch( requestUrl )
						.then( function ( response ) {
							if ( ! response.ok ) {
								throw new Error( 'Search request failed' );
							}
							return response.json();
						} )
						.then( renderResults )
						.catch( function () {
							overlay.innerHTML = '<div class="tv3-live-search-empty">Suche fehlgeschlagen</div>';
							positionOverlay();
							overlay.hidden = false;
							input.setAttribute( 'aria-expanded', 'true' );
						} );
				}, 180 );
			} );

			input.addEventListener( 'focus', function () {
				if ( input.value.trim().length >= 2 ) {
					positionOverlay();
					overlay.hidden = false;
				}
			} );

			input.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Escape' ) {
					closeOverlay();
					return;
				}
				if ( overlay.hidden || ( event.key !== 'ArrowDown' && event.key !== 'ArrowUp' && event.key !== 'Enter' ) ) {
					return;
				}

				var items = Array.prototype.slice.call( overlay.querySelectorAll( '.tv3-live-search-item' ) );
				if ( ! items.length ) {
					return;
				}
				var activeIndex = items.findIndex( function ( item ) {
					return item.id === input.getAttribute( 'aria-activedescendant' );
				} );
				if ( event.key === 'Enter' && activeIndex >= 0 ) {
					event.preventDefault();
					window.location.href = items[ activeIndex ].href;
					return;
				}
				if ( event.key !== 'Enter' ) {
					event.preventDefault();
					activeIndex += event.key === 'ArrowDown' ? 1 : -1;
					activeIndex = ( activeIndex + items.length ) % items.length;
					items.forEach( function ( item ) {
						item.setAttribute( 'aria-selected', 'false' );
					} );
					items[ activeIndex ].setAttribute( 'aria-selected', 'true' );
					input.setAttribute( 'aria-activedescendant', items[ activeIndex ].id );
					items[ activeIndex ].scrollIntoView( { block: 'nearest' } );
				}
			} );

			overlay.id = 'tv3-live-search-' + Math.random().toString( 36 ).slice( 2 );
			input.setAttribute( 'role', 'combobox' );
			input.setAttribute( 'aria-autocomplete', 'list' );
			input.setAttribute( 'aria-controls', overlay.id );
			input.setAttribute( 'aria-expanded', 'false' );

			document.addEventListener( 'click', function ( event ) {
				var target = event.target;
				if ( ! ( target instanceof Node ) ) {
					return;
				}
				if ( ! wrap.contains( target ) && ! overlay.contains( target ) ) {
					closeOverlay();
				}
			} );

			window.addEventListener( 'resize', function () {
				if ( ! overlay.hidden ) {
					positionOverlay();
				}
			} );
		} );
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initializeLiveSearch );
	} else {
		initializeLiveSearch();
	}
} )();
