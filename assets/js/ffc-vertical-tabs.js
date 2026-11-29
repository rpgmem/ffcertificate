/**
 * FFC — vertical tabs (`.ffc-vtabs`), the shared tab component of the admin
 * editors: the certificate form editor, the personal calendar editor, and the
 * audience calendar and audience editors.
 *
 * Progressive enhancement for the `[data-ffc-vtabs]` container printed by
 * `AdminUI::render_vertical_tabs()` or its streaming primitives. On init it
 * adds the `is-ready` class (which lets the CSS hide inactive panels), wires
 * the WAI-ARIA tablist interaction (click + roving-tabindex arrow keys), and
 * keeps the active tab in sync with a `#ffc-tab-<key>` URL hash so a panel
 * can be deep-linked and survives reload / back-forward.
 *
 * A card in the editor's side column that carries `data-ffc-vtab-only`
 * shows only while one of the tabs it names is open.
 *
 * When the layout tab becomes visible it refreshes any CodeMirror instance
 * inside it — CodeMirror mis-measures its gutters when initialised in a
 * `display:none` panel, so it needs a refresh once shown.
 *
 * @since 6.7.x
 */
( function ( $ ) {
	'use strict';

	var HASH_PREFIX  = 'ffc-tab-';
	var PANEL_PREFIX = 'ffc-tabpanel-';

	/**
	 * Tab key (e.g. "geolocation") from a tab anchor, derived from its
	 * `aria-controls` panel id.
	 *
	 * @param {jQuery} $tab
	 * @returns {string}
	 */
	function tabKey( $tab ) {
		return String( $tab.attr( 'aria-controls' ) || '' ).replace( PANEL_PREFIX, '' );
	}

	/**
	 * Refresh CodeMirror editors inside a freshly-shown panel so they
	 * re-measure now they have layout.
	 *
	 * @param {jQuery} $panel
	 */
	function refreshCodeEditors( $panel ) {
		$panel.find( '.CodeMirror' ).each( function () {
			if ( this.CodeMirror && typeof this.CodeMirror.refresh === 'function' ) {
				this.CodeMirror.refresh();
			}
		} );
	}

	/**
	 * Re-initialise a TinyMCE editor (`wp_editor`) that started inside a
	 * hidden panel and came up without a height, the way TinyMCE does when
	 * its iframe is measured at `display:none` (#1761: the acknowledgment
	 * notice in the audience editor's Reregistration fields tab). The editor
	 * keeps its id, so its textarea and every script reading it are the same.
	 *
	 * @param {jQuery} $panel
	 */
	function refreshRichEditors( $panel ) {
		var mce = window.tinymce;
		if ( ! mce || typeof mce.get !== 'function' ) {
			return;
		}
		$panel.find( 'textarea.wp-editor-area' ).each( function () {
			var editor = mce.get( this.id );
			if ( ! editor || ( typeof editor.isHidden === 'function' && editor.isHidden() ) ) {
				return;
			}
			var frame = typeof editor.getContainer === 'function' ? editor.getContainer() : null;
			if ( frame && 0 === frame.offsetHeight ) {
				mce.execCommand( 'mceRemoveEditor', false, this.id );
				mce.execCommand( 'mceAddEditor', false, this.id );
			}
		} );
	}

	function setupContainer( $container ) {
		var $tabs = $container.find( '.ffc-vtabs__tab' );
		if ( ! $tabs.length ) {
			return;
		}

		// One set of handlers per container (#2344): `FFC.VerticalTabs.init()`
		// runs on DOM ready and again when a screen calls it, and a second
		// binding would answer every click, key and hash change twice.
		if ( $container.data( 'ffcVtabsBound' ) ) {
			return;
		}
		$container.data( 'ffcVtabsBound', true );

		$container.addClass( 'is-ready' );

		/**
		 * Activate the tab whose panel key matches, updating ARIA state,
		 * panel visibility and (optionally) focus + URL hash.
		 *
		 * @param {string} key
		 * @param {{focus?: boolean, updateHash?: boolean}} [opts]
		 * @returns {boolean} Whether a matching tab was found.
		 */
		function activate( key, opts ) {
			opts = opts || {};
			var matched = false;

			$tabs.each( function () {
				var $tab     = $( this );
				var isTarget = tabKey( $tab ) === key;
				var $panel   = $( '#' + $tab.attr( 'aria-controls' ) );

				$tab
					.toggleClass( 'is-active', isTarget )
					.attr( 'aria-selected', isTarget ? 'true' : 'false' )
					.attr( 'tabindex', isTarget ? '0' : '-1' );
				$panel.toggleClass( 'is-active', isTarget );

				if ( isTarget ) {
					matched = true;
					if ( opts.focus ) {
						$tab.trigger( 'focus' );
					}
					refreshCodeEditors( $panel );
					refreshRichEditors( $panel );
				}
			} );

			if ( matched ) {
				toggleSideCards( key );
			}
			if ( matched && opts.updateHash ) {
				updateHash( key );
			}
			return matched;
		}

		/**
		 * Show only the side-column cards that belong to the open tab. A card
		 * names its tabs, space-separated, in `data-ffc-vtab-only` (#2782);
		 * without the script every card shows.
		 *
		 * @param {string} key
		 */
		function toggleSideCards( key ) {
			$container.closest( '.ffc-editor' ).find( '[data-ffc-vtab-only]' ).each( function () {
				var keys = String( $( this ).attr( 'data-ffc-vtab-only' ) || '' ).split( /\s+/ );
				this.hidden = keys.indexOf( key ) === -1;
			} );
		}

		function updateHash( key ) {
			var newHash = '#' + HASH_PREFIX + key;
			if ( window.history && window.history.replaceState ) {
				// replaceState avoids the scroll jump a direct hash write causes.
				window.history.replaceState( null, '', newHash );
			} else {
				window.location.hash = newHash;
			}
		}

		/**
		 * Tab key encoded in the current URL hash, or null when the hash is
		 * absent / doesn't map to a tab in this container.
		 *
		 * @returns {?string}
		 */
		function keyFromHash() {
			var raw = String( window.location.hash || '' ).replace( /^#/, '' );
			if ( raw.indexOf( HASH_PREFIX ) !== 0 ) {
				return null;
			}
			var key    = raw.slice( HASH_PREFIX.length );
			var exists = $container.find( '[aria-controls="' + PANEL_PREFIX + key + '"]' ).length > 0;
			return exists ? key : null;
		}

		$tabs.on( 'click', function ( e ) {
			e.preventDefault();
			activate( tabKey( $( this ) ), { focus: false, updateHash: true } );
		} );

		$tabs.on( 'keydown', function ( e ) {
			var idx  = $tabs.index( this );
			var next = null;
			switch ( e.key ) {
				case 'ArrowDown':
				case 'ArrowRight':
					next = ( idx + 1 ) % $tabs.length;
					break;
				case 'ArrowUp':
				case 'ArrowLeft':
					next = ( idx - 1 + $tabs.length ) % $tabs.length;
					break;
				case 'Home':
					next = 0;
					break;
				case 'End':
					next = $tabs.length - 1;
					break;
				default:
					return;
			}
			e.preventDefault();
			activate( tabKey( $tabs.eq( next ) ), { focus: true, updateHash: true } );
		} );

		// Reflect external hash changes (back/forward, deep links) onto the
		// active tab without rewriting the hash again.
		$( window ).on( 'hashchange.ffcVerticalTabs', function () {
			var key = keyFromHash();
			if ( key ) {
				activate( key, { focus: false, updateHash: false } );
			}
		} );

		/**
		 * Flag tabs whose panels hold a validation error from the last save
		 * (keys localised into `window.ffcFormTabsErrors`) with a `has-error`
		 * class + indicator dot, and open the first offending tab.
		 *
		 * @returns {boolean} Whether at least one error tab was flagged.
		 */
		function markErrorTabs() {
			var keys = window.ffcFormTabsErrors;
			if ( ! Array.isArray( keys ) || ! keys.length ) {
				return false;
			}
			var flagged = false;
			var errorText = String( ( window.ffcFormTabsErrorText && window.ffcFormTabsErrorText.text ) || 'has an error' );
			keys.forEach( function ( key ) {
				var $tab = $container.find( '[aria-controls="' + PANEL_PREFIX + key + '"]' );
				if ( ! $tab.length ) {
					return;
				}
				flagged = true;
				$tab.addClass( 'has-error' );
				if ( ! $tab.find( '.ffc-vtabs__error-dot' ).length ) {
					$tab.append( '<span class="ffc-vtabs__error-dot" aria-hidden="true"></span>' );
					// The dot is colour only; the words reach a screen reader (#2344).
					$tab.append( $( '<span class="screen-reader-text ffc-vtabs__error-text"></span>' ).text( ', ' + errorText ) );
				}
			} );
			if ( flagged ) {
				activate( keys[0], { focus: false, updateHash: false } );
			}
			return flagged;
		}

		/** Remove the required-tag warning banner, if present. */
		function removeRequiredWarning() {
			$container.find( '.ffc-vtabs__required-warning' ).remove();
		}

		/**
		 * Render the required-tag warning banner at the top of the Layout
		 * panel, listing the missing tags.
		 *
		 * @param {string[]} missing
		 * @param {Object}   cfg
		 */
		function showRequiredWarning( missing, cfg ) {
			removeRequiredWarning();
			var $panel = $( '#' + PANEL_PREFIX + 'layout' );
			if ( ! $panel.length ) {
				return;
			}
			// The `.ffc-notice` component (#1843): the message is its title and
			// the tag list its body, each tag written as text.
			var $list = $( '<p class="ffc-notice-text"></p>' );
			missing.forEach( function ( tag, i ) {
				if ( i ) {
					$list.append( document.createTextNode( ', ' ) );
				}
				$list.append( $( '<code></code>' ).text( tag ) );
			} );
			var warn = window.FFC.notice( 'danger', 'error', [], cfg.message || 'Missing required tags:', { role: 'alert', children: [ $list[ 0 ] ] } );
			warn.classList.add( 'ffc-vtabs__required-warning' );
			$panel.prepend( warn );
		}

		/**
		 * Block the form submit when the certificate layout is missing any
		 * required {{tag}} (localised into window.ffcFormRequiredTags), then
		 * surface a banner on — and open — the Layout tab. The server-side
		 * check in FormEditorSaveHandler stays as the JS-disabled backstop.
		 */
		function setupRequiredTagGuard() {
			var cfg = window.ffcFormRequiredTags;
			if ( ! cfg || ! Array.isArray( cfg.tags ) || ! cfg.tags.length ) {
				return;
			}
			var $form = $container.closest( 'form' );
			if ( ! $form.length ) {
				return;
			}
			$form.on( 'submit.ffcRequiredTags', function ( e ) {
				var $layout = $( '#ffc_pdf_layout' );
				if ( ! $layout.length ) {
					return;
				}
				// Flush CodeMirror into the textarea first — its own submit
				// sync may not have run yet depending on handler order. Guarded
				// so this progressive-enhancement guard never itself blocks the
				// submit if the shared editor helper isn't present.
				if ( window.FFC && window.FFC.CodeEditor ) {
					window.FFC.CodeEditor.flush( $layout );
				}
				var content = String( $layout.val() || '' );
				var missing = cfg.tags.filter( function ( tag ) {
					var accepted = [ tag ];
					if ( cfg.aliases && cfg.aliases[ tag ] ) {
						accepted = accepted.concat( cfg.aliases[ tag ] );
					}
					return ! accepted.some( function ( token ) {
						return content.indexOf( token ) !== -1;
					} );
				} );
				if ( ! missing.length ) {
					removeRequiredWarning();
					return;
				}
				e.preventDefault();
				showRequiredWarning( missing, cfg );
				activate( 'layout', { focus: false, updateHash: false } );
			} );
		}

		/**
		 * Draw a state dot on every tab whose feature has a master toggle
		 * (`data-ffc-tab-masters`), kept in step with the page. A tab is on
		 * when any of its masters is checked, and pending (#1755) when the
		 * feature is on but a field it needs is empty:
		 *
		 * - a checked toggle in the panel names the fields it needs with
		 *   `data-ffc-requires` (a selector list), and at least one of them
		 *   must be filled;
		 * - the tab itself may name fields it always needs, with
		 *   `data-ffc-tab-needs`, and then reads as pending even when off.
		 *
		 * A field inside an `.ffc-hidden` block does not count: that is the
		 * source the admin did not pick. The state is also written as
		 * screen-reader text, so it is not carried by colour alone.
		 */
		function setupStateDots() {
			var $nav = $container.find( '.ffc-vtabs__nav' );
			var text = {
				on: String( $nav.attr( 'data-ffc-state-on' ) || 'On' ),
				off: String( $nav.attr( 'data-ffc-state-off' ) || 'Off' ),
				pending: String( $nav.attr( 'data-ffc-state-pending' ) || 'Incomplete' ),
			};
			var syncs = [];

			// `querySelectorAll`, never `$( selector )`: the selector comes from
			// an attribute, and jQuery would build HTML from a string that
			// starts with `<`. An invalid selector matches nothing.
			function filled( selector ) {
				var found = false;
				var nodes;
				try {
					nodes = document.querySelectorAll( selector );
				} catch ( e ) {
					return false;
				}
				$( nodes ).each( function () {
					var $f = $( this );
					if ( $f.closest( '.ffc-hidden' ).length ) {
						return;
					}
					if ( $f.is( ':checkbox, :radio' ) ? $f.is( ':checked' ) : '' !== String( $f.val() || '' ).trim() ) {
						found = true;
						return false;
					}
				} );
				return found;
			}

			$tabs.each( function () {
				var $tab = $( this );
				var ids  = String( $tab.attr( 'data-ffc-tab-masters' ) || '' ).split( /\s+/ ).filter( Boolean );
				var $masters = $( ids.map( function ( id ) {
					return document.getElementById( id );
				} ).filter( Boolean ) );
				if ( ! $masters.length || $tab.find( '.ffc-vtabs__state' ).length ) {
					return;
				}
				var $panel = $( '#' + $tab.attr( 'aria-controls' ) );
				var needs  = String( $tab.attr( 'data-ffc-tab-needs' ) || '' );
				var $dot = $( '<span class="ffc-vtabs__state" aria-hidden="true"></span>' );
				var $sr  = $( '<span class="screen-reader-text"></span>' );
				$tab.append( $dot, $sr );
				function sync() {
					var on = $masters.filter( ':checked' ).length > 0;
					var pending = '' !== needs && ! filled( needs );
					if ( on && ! pending ) {
						$panel.find( '[data-ffc-requires]:checked' ).each( function () {
							if ( ! filled( String( $( this ).attr( 'data-ffc-requires' ) ) ) ) {
								pending = true;
								return false;
							}
						} );
					}
					var state = pending ? 'pending' : ( on ? 'on' : 'off' );
					$tab.toggleClass( 'is-on', 'on' === state )
						.toggleClass( 'is-off', 'off' === state )
						.toggleClass( 'is-pending', 'pending' === state );
					$sr.text( ' (' + text[ state ] + ')' );
				}
				$masters.on( 'change', sync );
				syncs.push( sync );
				sync();
			} );

			// Any field can move a dot -- a toggle, a list typed into, a
			// location ticked -- so listen once, on the whole container. The
			// sync waits a tick: the handler that shows the picked area source
			// is delegated on `document`, which hears the event after us.
			if ( ! syncs.length ) {
				return; // A second init found every dot drawn; the listener is already bound.
			}
			$container.on( 'input change', function () {
				setTimeout( function () {
					syncs.forEach( function ( sync ) {
						sync();
					} );
				}, 0 );
			} );
		}

		/**
		 * A control the browser rejects on submit may sit in an inactive
		 * panel, which is `display:none` and cannot take focus — the submit
		 * would fail with nothing on screen. Open its tab first. `invalid`
		 * does not bubble, hence the capture listener.
		 */
		function setupInvalidReveal() {
			$container[ 0 ].addEventListener( 'invalid', function ( e ) {
				var panel = e.target && e.target.closest ? e.target.closest( '.ffc-vtabs__panel' ) : null;
				if ( panel && ! panel.classList.contains( 'is-active' ) ) {
					activate( panel.id.replace( PANEL_PREFIX, '' ), { focus: false, updateHash: false } );
				}
			}, true );
		}

		setupStateDots();
		setupInvalidReveal();

		// Initial paint: honour a deep-link hash, else keep the tab the server
		// marked active (the audience editors open the tab a save or a
		// `?tab=` names, #1761), else the first. Don't rewrite the hash on load.
		var $marked    = $tabs.filter( '.is-active' ).first();
		var initialKey = keyFromHash() || tabKey( $marked.length ? $marked : $tabs.first() );
		activate( initialKey, { focus: false, updateHash: false } );

		// A failed save overrides the initial tab so the operator lands on
		// the section they need to fix.
		markErrorTabs();

		// Client-side required-tag save guard.
		setupRequiredTagGuard();
	}

	function initTabs( root ) {
		var $containers = root ? $( root ) : $( '[data-ffc-vtabs]' );
		$containers.each( function () {
			setupContainer( $( this ) );
		} );
	}

	window.FFC = window.FFC || {};
	window.FFC.VerticalTabs = { init: initTabs };

	$( function () {
		initTabs();
	} );
}( jQuery ) );
