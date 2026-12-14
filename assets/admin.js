/* global mySmsWc, jQuery */
( function ( $ ) {
	'use strict';

	var cfg = window.mySmsWc || {};
	var i18n = cfg.i18n || {};

	function greekUpper( text ) {
		return Array.from( text.toUpperCase() ).map( function ( ch ) {
			if ( /[Ͱ-Ͽἀ-῿]/.test( ch ) ) {
				return ch.normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' );
			}
			return ch;
		} ).join( '' );
	}

	function analyze( text, channel, marketing ) {
		var chars = Array.from( text );
		var extra = marketing ? Number( cfg.linkLength ) : 0;
		var out = { length: chars.length + extra, segments: 0, ucs2: false, over: false };
		out.over = out.length > Number( cfg.maxLength );
		if ( 'viber' === channel ) {
			return out;
		}
		var units = 0;
		var upper = Array.from( greekUpper( text ) );
		var ucs2 = false;
		upper.forEach( function ( ch ) {
			if ( cfg.gsmBasic.indexOf( ch ) !== -1 ) {
				units += 1;
			} else if ( cfg.gsmExtended.indexOf( ch ) !== -1 ) {
				units += 2;
			} else {
				ucs2 = true;
			}
		} );
		if ( ucs2 ) {
			units = 0;
			upper.forEach( function ( ch ) {
				units += ch.length > 1 ? 2 : 1;
			} );
		}
		units += extra;
		var single = ucs2 ? 70 : 160;
		var multi = ucs2 ? 67 : 153;
		out.ucs2 = ucs2;
		out.segments = units > 0 ? ( units <= single ? 1 : Math.ceil( units / multi ) ) : 0;
		return out;
	}

	function updateCounter( $field ) {
		var marketing = 1 === parseInt( $field.attr( 'data-marketing' ), 10 );
		var channel = $field.attr( 'data-channel' ) || cfg.channel;
		var res = analyze( $field.val(), channel, marketing );
		var label = 'viber' === channel ? res.length + '/' + cfg.maxLength + ' ' + i18n.characters : res.length + ' ' + i18n.characters;
		if ( 'viber' !== channel ) {
			label += ' / ' + res.segments + ' ' + ( 1 === res.segments ? i18n.smsOne : i18n.sms ) + ( res.ucs2 ? ' (' + i18n.ucs2 + ')' : '' );
		}
		var $counter = $field.nextAll( '.my-sms-wc-counter' ).first();
		$counter.text( label + ( res.over ? ' - ' + i18n.tooLong : '' ) ).toggleClass( 'my-sms-wc-over', res.over );
	}

	$( function () {
		var $last = null;

		$( document ).on( 'focus', 'textarea[data-counter]', function () {
			$last = $( this );
		} );

		$( 'textarea[data-counter]' ).each( function () {
			updateCounter( $( this ) );
		} ).on( 'input', function () {
			updateCounter( $( this ) );
		} );

		$( document ).on( 'click', '.my-sms-wc-chip', function () {
			var $chips = $( this ).closest( '.my-sms-wc-chips' );
			var $target = $chips.prevAll( 'textarea[data-counter]' ).first();
			var $set = $chips.prevAll( '.my-sms-wc-msgset' ).first();
			if ( $set.length ) {
				$target = $last && $set.find( $last ).length ? $last : $set.find( 'textarea[data-counter]' ).first();
			}
			if ( ! $target.length && $last ) {
				$target = $last;
			}
			if ( ! $target.length ) {
				$target = $chips.closest( 'form, .my-sms-wc-metabox' ).find( 'textarea[data-counter]' ).first();
			}
			if ( ! $target.length ) {
				return;
			}
			var el = $target.get( 0 );
			var token = $( this ).attr( 'data-var' );
			var start = el.selectionStart || 0;
			var end = el.selectionEnd || 0;
			el.value = el.value.slice( 0, start ) + token + el.value.slice( end );
			el.focus();
			el.selectionStart = el.selectionEnd = start + token.length;
			$target.trigger( 'input' );
		} );

		$( document ).on( 'click', '.my-sms-wc-send', function () {
			var $box = $( this ).closest( '.my-sms-wc-metabox' );
			var $result = $box.find( '.my-sms-wc-result' ).removeClass( 'my-sms-wc-error' ).text( i18n.sending );
			var $spinner = $box.find( '.my-sms-wc-spinner' ).addClass( 'is-active' );
			var $button = $( this ).prop( 'disabled', true );
			$.post( cfg.ajaxUrl, {
				action: 'my_sms_wc_send_order_message',
				nonce: cfg.sendNonce,
				order_id: $box.attr( 'data-order' ),
				message: $box.find( 'textarea' ).val()
			} ).done( function ( response ) {
				var ok = response && response.success;
				$result.toggleClass( 'my-sms-wc-error', ! ok ).text( response && response.data ? response.data.message : i18n.error );
			} ).fail( function ( xhr ) {
				var msg = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : i18n.error;
				$result.addClass( 'my-sms-wc-error' ).text( msg );
			} ).always( function () {
				$spinner.removeClass( 'is-active' );
				$button.prop( 'disabled', false );
			} );
		} );

		$( document ).on( 'click', '.my-sms-wc-preview', function () {
			var $form = $( this ).closest( 'form' );
			var $out = $form.find( '.my-sms-wc-preview-result' ).text( i18n.counting );
			var data = $form.serializeArray().filter( function ( f ) {
				return 0 === f.name.indexOf( 'filters[' );
			} );
			data.push( { name: 'action', value: 'my_sms_wc_campaign_preview' } );
			data.push( { name: 'nonce', value: cfg.campaignNonce } );
			$.post( cfg.ajaxUrl, data ).done( function ( response ) {
				$out.text( response && response.data ? response.data.message : i18n.error );
			} ).fail( function () {
				$out.text( i18n.error );
			} );
		} );

		function format( pattern, args ) {
			var i = 0;
			return String( pattern ).replace( /%(?:(\d)\$)?[sd]/g, function ( m, pos ) {
				var idx = pos ? parseInt( pos, 10 ) - 1 : i++;
				return undefined === args[ idx ] ? '' : args[ idx ];
			} );
		}

		var $keys = $( '#my-sms-wc-tracking-keys' );
		if ( $keys.length ) {
			var $keyInput = $( '#my-sms-wc-tracking' );
			var $keyStatus = $( '.my-sms-wc-tracking-status' ).text( i18n.keysLoading );
			$.post( cfg.ajaxUrl, { action: 'my_sms_wc_tracking_meta_keys', nonce: cfg.trackingNonce } ).done( function ( response ) {
				var list = response && response.success && response.data ? response.data.keys : null;
				if ( ! $.isArray( list ) ) {
					$keyStatus.text( i18n.keysError );
					return;
				}
				if ( ! list.length ) {
					$keyStatus.text( i18n.keysNone );
					return;
				}
				$keyStatus.text( '' );
				$.each( list, function ( i, row ) {
					var label = row.sample ? format( i18n.keyOption, [ row.key, row.sample, row.count ] ) : format( i18n.keyOptionNoSample, [ row.key, row.count ] );
					if ( row.courier ) {
						label += ' [' + row.courier + ']';
					}
					$keys.append( $( '<option>' ).val( row.key ).text( label ) );
				} );
				$keys.attr( 'size', Math.min( 8, list.length + 1 ) );
			} ).fail( function () {
				$keyStatus.text( i18n.keysError );
			} );
			$keys.on( 'change', function () {
				if ( $keys.val() ) {
					$keyInput.val( $keys.val() ).trigger( 'change' );
				}
			} );
		}

		var $preset = $( '#my-sms-wc-tracking-preset' );
		var $urlInput = $( '#my-sms-wc-tracking-url' );
		if ( $preset.length && $urlInput.length ) {
			var $example = $( '.my-sms-wc-tracking-example' );
			var matchPreset = function () {
				var value = $.trim( $urlInput.val() );
				var slug = value ? 'custom' : '';
				$preset.find( 'option[data-url]' ).each( function () {
					if ( $( this ).attr( 'data-url' ) === value ) {
						slug = $( this ).val();
					}
				} );
				$preset.val( slug );
			};
			var updateExample = function () {
				var value = $.trim( $urlInput.val() );
				if ( value.indexOf( '{tracking_number}' ) === -1 ) {
					$example.text( i18n.exampleAuto );
					return;
				}
				$example.text( format( i18n.exampleLink, [ value.split( '{tracking_number}' ).join( encodeURIComponent( cfg.trackingSample ) ) ] ) );
			};
			$preset.on( 'change', function () {
				var slug = $preset.val();
				if ( 'custom' === slug ) {
					$urlInput.trigger( 'focus' );
				} else {
					$urlInput.val( slug ? $preset.find( 'option:selected' ).attr( 'data-url' ) : '' );
				}
				updateExample();
			} );
			$urlInput.on( 'input', function () {
				matchPreset();
				updateExample();
			} );
			updateExample();
		}

		var $progress = $( '.my-sms-wc-progress' );
		if ( $progress.length && 'yes' === $progress.attr( 'data-live' ) ) {
			var poll = function () {
				$.post( cfg.ajaxUrl, {
					action: $progress.attr( 'data-action' ) || 'my_sms_wc_campaign_progress',
					nonce: cfg[ $progress.attr( 'data-nonce' ) || 'campaignNonce' ],
					campaign_id: $progress.attr( 'data-campaign' ),
					run_id: $progress.attr( 'data-run' )
				} ).done( function ( response ) {
					if ( ! response || ! response.success ) {
						return;
					}
					var d = response.data;
					$( '.my-sms-wc-status' ).text( d.status_label );
					$.each( [ 'total', 'sent', 'skipped', 'failed', 'pending' ], function ( i, key ) {
						$( '.my-sms-wc-stat-' + key ).text( d[ key ] );
					} );
					$progress.find( 'progress' ).attr( 'value', d.done ).attr( 'max', Math.max( d.total, 1 ) );
					if ( d.finished ) {
						window.location.reload();
					}
				} );
			};
			window.setInterval( poll, 5000 );
		}
		var $segType = $( '#my-sms-wc-seg-type' );
		if ( $segType.length ) {
			var showParams = function () {
				$( '.my-sms-wc-seg-param' ).hide().filter( '[data-type="' + $segType.val() + '"]' ).show();
			};
			$segType.on( 'change', showParams );
			showParams();
		}

		if ( $( '.my-sms-wc-segments-running' ).length ) {
			window.setInterval( function () {
				$.post( cfg.ajaxUrl, { action: 'my_sms_wc_segments_status', nonce: cfg.campaignNonce } ).done( function ( response ) {
					if ( response && response.success && ! response.data.running ) {
						window.location.reload();
					}
				} );
			}, 4000 );
		}
	} );
}( jQuery ) );
