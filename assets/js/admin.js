/**
 * Hooksmith admin screens. Everything works without this file except adding placements and conditions.
 */
/* global jQuery, wp, hksmAdmin */
( function ( $ ) {
	'use strict';

	var data = window.hksmAdmin || { presets: [], help: {}, modes: {}, i18n: {}, editor: false };

	/* Copy and confirm buttons, on every screen. */

	$( document ).on( 'click', '.hksm-copy', function () {
		var button = $( this );
		var field = document.getElementById( button.data( 'target' ) );
		var label = button.text();
		var done = function () {
			button.text( data.i18n.copied );
			window.setTimeout( function () {
				button.text( label );
			}, 2000 );
		};

		if ( window.navigator.clipboard ) {
			window.navigator.clipboard.writeText( field.value ).then( done );
		} else {
			field.select();
			document.execCommand( 'copy' );
			done();
		}
	} );

	$( document ).on( 'click', '.hksm-confirm', function ( event ) {
		if ( ! window.confirm( $( this ).data( 'confirm' ) || data.i18n.confirm ) ) {
			event.preventDefault();
		}
	} );

	$( document ).on( 'submit', '#hksm-list-form', function ( event ) {
		var form = $( this );
		var submitter = event.originalEvent && event.originalEvent.submitter;
		var chosen = [ form.find( 'select[name="action"]' ).val(), form.find( 'select[name="action2"]' ).val() ];
		var ticked = form.find( 'input[name="snippet[]"]:checked' ).length;

		if ( submitter && 'filter_action' === submitter.name ) {
			return;
		}
		if ( ticked && -1 !== chosen.indexOf( 'delete' ) && ! window.confirm( data.i18n.confirmBulkDelete ) ) {
			event.preventDefault();
		}
	} );

	/* The add/edit form. */

	$( function () {
		var form = $( '#hksm-form' );
		if ( ! form.length ) {
			return;
		}

		var id = String( form.data( 'id' ) );
		var draftKey = 'hksm_draft_' + id;
		var textarea = $( '#hksm-code' );
		var editor = null;
		var submitting = false;
		var nextRow = 1000;

		if ( data.editor && window.wp && wp.codeEditor ) {
			editor = wp.codeEditor.initialize( textarea[ 0 ], data.editor ).codemirror;
			editor.setOption( 'mode', data.modes[ $( '#hksm-type' ).val() ] );
			markErrorLine( parseInt( form.data( 'error-line' ), 10 ) );
		}

		function markErrorLine( line ) {
			if ( line > 0 ) {
				editor.addLineClass( line - 1, 'background', 'hksm-error-line' );
				editor.scrollIntoView( { line: line - 1, ch: 0 }, 100 );
			}
		}

		/* Placements. */

		function presetsFor( type ) {
			return data.presets.filter( function ( preset ) {
				return -1 !== preset.types.indexOf( type );
			} );
		}

		function helpFor( type, hook, custom ) {
			if ( 'php' === type ) {
				return data.help.php[ hook ] || data.help.php[ 'default' ];
			}
			return custom && hook ? data.help.web.custom : '';
		}

		function refreshRow( row ) {
			var hook = String( row.find( '.hksm-preset' ).val() || '' ).split( '|' )[ 0 ];
			var custom = '@custom' === hook;

			row.find( '.hksm-custom' ).toggle( custom );
			row.find( '.hksm-shortcode' ).toggle( '@shortcode' === hook );
			row.find( '.hksm-priority' ).toggle( '@shortcode' !== hook && '@root' !== hook );
			row.find( '.hksm-help' ).text(
				helpFor( $( '#hksm-type' ).val(), custom ? row.find( '.hksm-custom' ).val() : hook, custom )
			);
		}

		function fillPresets( row ) {
			var select = row.find( '.hksm-preset' );
			var current = select.val();

			select.empty();
			presetsFor( $( '#hksm-type' ).val() ).forEach( function ( preset ) {
				select.append( $( '<option>' ).val( preset.key ).text( preset.label ) );
			} );
			select.val( current );
			if ( null === select.val() ) {
				select.prop( 'selectedIndex', 0 );
				row.find( '.hksm-priority' ).val( String( select.val() ).split( '|' )[ 1 ] );
			}
		}

		function placementRows() {
			return $( '#hksm-placements .hksm-placement' );
		}

		function refreshPlacements() {
			var rows = placementRows();

			rows.each( function () {
				refreshRow( $( this ) );
			} );
			// The last placement can't be removed: a snippet needs one.
			rows.find( '.hksm-remove-placement' ).toggle( rows.length > 1 );
		}

		function addRow( index ) {
			var row = $( $( '#hksm-placement-row' ).html().replace( /__i__/g, index ).trim() );

			$( '#hksm-placements' ).append( row );
			fillPresets( row );
			return row;
		}

		function showOutput() {
			$( '.hksm-output-field' ).prop( 'hidden', -1 === [ 'css', 'js' ].indexOf( $( '#hksm-type' ).val() ) );
		}

		$( '#hksm-type' ).on( 'change', function () {
			var type = $( this ).val();

			showOutput();

			placementRows().each( function () {
				fillPresets( $( this ) );
			} );
			refreshPlacements();
			if ( editor ) {
				editor.setOption( 'mode', data.modes[ type ] );
			}
		} );

		form.on( 'change', '.hksm-preset', function () {
			var row = $( this ).closest( '.hksm-placement' );

			row.find( '.hksm-priority' ).val( String( $( this ).val() ).split( '|' )[ 1 ] );
			refreshRow( row );
		} );
		form.on( 'input', '.hksm-custom', function () {
			refreshRow( $( this ).closest( '.hksm-placement' ) );
		} );
		form.on( 'click', '.hksm-add-placement', function () {
			var row = addRow( nextRow++ );

			row.find( '.hksm-priority' ).val( String( row.find( '.hksm-preset' ).val() ).split( '|' )[ 1 ] );
			refreshPlacements();
		} );
		form.on( 'click', '.hksm-remove-placement', function () {
			$( this ).closest( '.hksm-placement' ).remove();
			refreshPlacements();
		} );

		/* Conditions. */

		var nextGroup = 1000;
		var nextRule = 1000;

		function refreshConditions() {
			var varies = form.find( '.hksm-groups .hksm-rule' ).is( function () {
				return -1 !== ( data.varies || [] ).indexOf( $( this ).attr( 'data-rule' ) );
			} );

			$( '.hksm-cache-warning' ).prop( 'hidden', ! varies );
		}

		function ruleRow( type, g, r ) {
			var html = $( '.hksm-rule-template[data-type="' + type + '"]' ).html();

			return $( html.replace( /__g__/g, g ).replace( /__r__/g, r ).trim() );
		}

		function addGroup( g ) {
			var group = $( $( '#hksm-group-template' ).html().replace( /__g__/g, g ).trim() );

			$( '.hksm-groups' ).append( group );
			return group;
		}

		function watchSearch( input ) {
			var source = input.attr( 'data-source' );

			if ( ! $.fn.autocomplete || ! window.wp || ! wp.apiFetch ) {
				return;
			}
			input
				.autocomplete( {
					minLength: 2,
					delay: 300,
					source: function ( request, respond ) {
						wp.apiFetch( { path: searchPath( source, request.term ) } )
							.then( function ( rows ) {
								respond( rows.map( searchChoice.bind( null, source ) ) );
							} )
							.catch( function () {
								respond( [] );
							} );
					},
					// Arrowing through suggestions would otherwise put their value, an id, in the box.
					focus: function () {
						return false;
					},
					select: function ( event, ui ) {
						var box = $( this ).closest( '.hksm-rule-value' );
						var value = JSON.stringify( ui.item.value );
						var listed = box.find( 'li' ).is( function () {
							return $( this ).attr( 'data-value' ) === value;
						} );

						if ( ! listed ) {
							addItem( box, value, ui.item.label );
						}
						this.value = '';
						return false;
					},
				} )
				.on( 'keydown', function ( event ) {
					// Enter picks a suggestion; it never saves the snippet.
					if ( 'Enter' === event.key ) {
						event.preventDefault();
					}
				} );
		}

		function searchPath( source, term ) {
			var path = 'user' === source ? '/wp/v2/users?context=edit' : '/wp/v2/search?type=' + source;

			return path + '&per_page=20&search=' + encodeURIComponent( term );
		}

		// Titles arrive with HTML entities.
		function plainText( html ) {
			return new window.DOMParser().parseFromString( html, 'text/html' ).documentElement.textContent;
		}

		function searchChoice( source, row ) {
			// A term search names each term's taxonomy as its type.
			var value = 'term' === source ? { id: row.id, tax: row.type } : { id: row.id };

			var title = 'user' === source ? row.username : plainText( row.title );

			return { label: title || '#' + row.id, value: value };
		}

		// The hidden field carries the whole list as one value, so long lists stay within PHP's input limit.
		function syncItems( box ) {
			box.find( '.hksm-items-value' ).val(
				'[' +
					box
						.find( '.hksm-items li' )
						.map( function () {
							return $( this ).attr( 'data-value' );
						} )
						.get()
						.join( ',' ) +
					']'
			);
		}

		function addItem( box, value, label ) {
			var item = $( '<li>' ).attr( 'data-value', value );

			item.append( $( '<span>' ).text( label ) );
			item.append( ' ' );
			item.append(
				$( '<button type="button" class="button-link button-link-delete hksm-remove-item">' ).text(
					data.i18n.removeItem
				)
			);
			box.find( '.hksm-items' ).append( item );
			syncItems( box );
		}

		form.on( 'click', '.hksm-add-group', function () {
			var group = addGroup( nextGroup++ );

			group.find( '.hksm-rules' ).append( ruleRow( 'where', group.attr( 'data-g' ), nextRule++ ) );
			refreshConditions();
		} );
		form.on( 'click', '.hksm-add-rule', function () {
			var group = $( this ).closest( '.hksm-group' );

			group.find( '.hksm-rules' ).append( ruleRow( 'where', group.attr( 'data-g' ), nextRule++ ) );
			refreshConditions();
		} );
		form.on( 'change', '.hksm-rule-type', function () {
			var rule = $( this ).closest( '.hksm-rule' );
			var row = ruleRow( $( this ).val(), rule.closest( '.hksm-group' ).attr( 'data-g' ), nextRule++ );

			rule.replaceWith( row );
			row.find( '.hksm-search' ).each( function () {
				watchSearch( $( this ) );
			} );
			refreshConditions();
		} );
		form.on( 'click', '.hksm-remove-rule', function () {
			var group = $( this ).closest( '.hksm-group' );

			$( this ).closest( '.hksm-rule' ).remove();
			// A group with no rules would be refused on save.
			if ( ! group.find( '.hksm-rule' ).length ) {
				group.remove();
			}
			refreshConditions();
		} );
		form.on( 'click', '.hksm-remove-group', function () {
			$( this ).closest( '.hksm-group' ).remove();
			refreshConditions();
		} );
		form.on( 'click', '.hksm-remove-item', function () {
			var box = $( this ).closest( '.hksm-rule-value' );

			$( this ).closest( 'li' ).remove();
			syncItems( box );
		} );
		form.find( '.hksm-groups .hksm-search' ).each( function () {
			watchSearch( $( this ) );
		} );

		// The draft keeps each list's names beside its values; the fields alone only hold ids.
		function itemNames() {
			var names = {};

			form.find( '.hksm-groups .hksm-items-value' ).each( function () {
				names[ this.name ] = $( this )
					.closest( '.hksm-rule-value' )
					.find( '.hksm-items li span' )
					.map( function () {
						return $( this ).text();
					} )
					.get();
			} );
			return names;
		}

		function restoreRules( draft ) {
			$( '.hksm-groups' ).empty();
			draft.fields.forEach( function ( field ) {
				var match = field.name.match( /^conditions\[groups\]\[(\d+)\]\[(\d+)\]\[r\]$/ );
				var group, row;

				if ( ! match ) {
					return;
				}
				group = $( '.hksm-group[data-g="' + match[ 1 ] + '"]' );
				if ( ! group.length ) {
					group = addGroup( match[ 1 ] );
				}
				row = ruleRow( field.value, match[ 1 ], match[ 2 ] );
				group.find( '.hksm-rules' ).append( row );
				row.find( '.hksm-search' ).each( function () {
					watchSearch( $( this ) );
				} );
				nextGroup = Math.max( nextGroup, parseInt( match[ 1 ], 10 ) + 1 );
				nextRule = Math.max( nextRule, parseInt( match[ 2 ], 10 ) + 1 );
			} );
			draft.fields.forEach( function ( field ) {
				var names = ( draft.names || {} )[ field.name ];
				var box;

				if ( ! names ) {
					return;
				}
				box = form.find( '[name="' + field.name + '"]' ).closest( '.hksm-rule-value' );
				JSON.parse( field.value ).forEach( function ( value, i ) {
					addItem( box, JSON.stringify( value ), names[ i ] );
				} );
			} );
		}

		/* Unsaved changes and the draft copy. */

		function fields() {
			if ( editor ) {
				editor.save();
			}
			return form.serializeArray().filter( function ( field ) {
				return '_wpnonce' !== field.name && '_wp_http_referer' !== field.name;
			} );
		}

		function storage( action ) {
			try {
				return action( window.sessionStorage );
			} catch ( e ) {
				return null; // Blocked or full: the draft copy is only a safety net.
			}
		}

		function restore( draft ) {
			var ticked = {};

			placementRows().remove();
			restoreRules( draft );
			draft.fields.forEach( function ( field ) {
				var match = field.name.match( /^placements\[(\d+)\]\[preset\]$/ );
				if ( 'type' === field.name ) {
					$( '#hksm-type' ).val( field.value );
				} else if ( match ) {
					addRow( match[ 1 ] );
					nextRow = Math.max( nextRow, parseInt( match[ 1 ], 10 ) + 1 );
				}
			} );
			draft.fields.forEach( function ( field ) {
				var input = form.find( '[name="' + field.name + '"]' ).not( '[type="hidden"]' );

				if ( input.is( ':checkbox' ) ) {
					// Several boxes share a name: each is told apart by its value.
					ticked[ field.name + '\n' + field.value ] = field;
				} else {
					input.val( field.value );
				}
			} );
			form.find( ':checkbox' ).each( function () {
				var key = this.name + '\n' + this.value;

				this.checked = key in ticked;
				delete ticked[ key ];
			} );
			// What is left was ticked but isn't offered now (not found on this site): put its box back.
			Object.keys( ticked ).forEach( function ( key ) {
				var field = ticked[ key ];
				var box;

				if ( 0 !== field.name.indexOf( 'conditions[' ) ) {
					return;
				}
				box = $( '<input type="checkbox">' ).prop( { name: field.name, value: field.value, checked: true } );
				form.find( '[name="' + field.name + '"]' ).last().closest( '.hksm-rule-value' ).append( box );
				box.wrap( '<label class="hksm-check">' ).after( $( '<span>' ).text( ' ' + field.value ) );
			} );
			if ( editor ) {
				editor.setValue( textarea.val() );
				editor.setOption( 'mode', data.modes[ $( '#hksm-type' ).val() ] );
			}
			refreshPlacements();
			refreshConditions();
			showOutput();
		}

		function offerDraft() {
			var draft = storage( function ( store ) {
				return JSON.parse( store.getItem( draftKey ) );
			} );

			if ( ! draft || JSON.stringify( draft.fields ) === JSON.stringify( fields() ) ) {
				return;
			}
			var notice = $( '<div class="notice notice-warning">' ).append( $( '<p>' ).text( data.i18n.restoreText + ' ' ) );
			$( '<button type="button" class="button">' )
				.text( data.i18n.restore )
				.on( 'click', function () {
					restore( draft );
					notice.remove();
				} )
				.appendTo( notice.find( 'p' ) );
			notice.find( 'p' ).append( ' ' );
			$( '<button type="button" class="button-link">' )
				.text( data.i18n.dismiss )
				.on( 'click', function () {
					storage( function ( store ) {
						store.removeItem( draftKey );
					} );
					notice.remove();
				} )
				.appendTo( notice.find( 'p' ) );
			form.before( notice );
		}

		refreshPlacements();
		refreshConditions();

		var initial = JSON.stringify( fields() );

		if ( /[?&]hksm_saved=1/.test( window.location.search ) ) {
			var created = /[?&]hksm_created=1/.test( window.location.search );
			var address = new window.URL( window.location.href );

			storage( function ( store ) {
				store.removeItem( draftKey );
				if ( created ) {
					store.removeItem( 'hksm_draft_0' );
				}
			} );
			// Going Back here after a later save fails must not count as another success.
			address.searchParams.delete( 'hksm_saved' );
			address.searchParams.delete( 'hksm_created' );
			window.history.replaceState( null, '', address.toString() );
		} else if ( ! form.data( 'dirty' ) ) {
			// A refused save already shows what was typed, so there is nothing to offer there.
			offerDraft();
		}

		form.on( 'submit', function () {
			var draft = { fields: fields(), names: itemNames() };

			submitting = true;
			storage( function ( store ) {
				store.setItem( draftKey, JSON.stringify( draft ) );
			} );
		} );

		$( window ).on( 'beforeunload', function ( event ) {
			if ( ! submitting && ( form.data( 'dirty' ) || JSON.stringify( fields() ) !== initial ) ) {
				event.preventDefault();
				return '';
			}
		} );

		$( document ).on( 'keydown', function ( event ) {
			if ( ( event.metaKey || event.ctrlKey ) && 's' === event.key ) {
				event.preventDefault();
				form.find( '#submit' ).trigger( 'click' );
			}
		} );
	} );
} )( jQuery );
