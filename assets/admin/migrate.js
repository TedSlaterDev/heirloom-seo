/* global jQuery, hseoMigrate */
( function ( $ ) {
	'use strict';

	$( function () {
		var $root = $( '#hseo-migrate' );
		if ( ! $root.length || ! window.hseoMigrate ) {
			return;
		}
		var cfg = window.hseoMigrate;
		var RETRY_DELAYS = [ 2000, 5000, 10000 ]; // A busy host's 502 or a timeout gets three more tries.

		function ajax( data ) {
			return $.post( cfg.ajaxUrl, $.extend( { action: cfg.action, nonce: cfg.nonce }, data ) );
		}

		function fmt( template, values ) {
			var i = 0;
			return template.replace( /%(?:(\d+)\$)?d/g, function ( m, n ) {
				return String( n ? values[ parseInt( n, 10 ) - 1 ] : values[ i++ ] );
			} );
		}

		var $scan = $( '#hseo-migrate-scan' );
		var $results = $( '#hseo-migrate-results' );

		$scan.on( 'click', function ( e ) {
			e.preventDefault();
			$scan.prop( 'disabled', true ).text( cfg.i18n.scanning );
			ajax( { op: 'detect' } )
				.done( function ( res ) {
					var sources = ( res && res.data && res.data.sources ) || [];
					if ( ! sources.length ) {
						$results.empty().append( $( '<p></p>' ).text( cfg.i18n.none ) );
						return;
					}
					$results.empty();
					sources.forEach( function ( s ) {
						var $src = $( '<div class="hseo-migrate-source"></div>' ).data( {
							source: s.key,
							total: s.total,
						} );
						$src.append( $( '<strong></strong>' ).text( s.label ), document.createTextNode( ' — ' + s.total + ' ' + cfg.i18n.posts + ' ' ) );
						if ( s.resume ) {
							$src.data( 'resume', s.resume );
							$src.append(
								$( '<span class="hseo-migrate-stopped"></span>' ).text( fmt( cfg.i18n.stoppedAt, [ s.resume.after, s.resume.seen ] ) + ' ' ),
								$( '<button type="button" class="button button-primary hseo-migrate-resume"></button>' ).text( cfg.i18n.resume ),
								document.createTextNode( ' ' ),
								$( '<button type="button" class="button hseo-migrate-run"></button>' ).text( cfg.i18n.startOver ),
								document.createTextNode( ' ' )
							);
						} else {
							$src.append( $( '<button type="button" class="button button-primary hseo-migrate-run"></button>' ).text( cfg.i18n.import ), document.createTextNode( ' ' ) );
						}
						$src.append(
							// A stopped run shows its own mode; Resume keeps it (the server does too).
							$( '<label style="white-space:nowrap"></label>' ).append( $( '<input type="checkbox" class="hseo-migrate-overwrite" />' ).prop( 'checked', !! ( s.resume && s.resume.overwrite ) ), document.createTextNode( ' ' + cfg.i18n.overwrite ) ),
							$( '<div class="hseo-migrate-progress" style="display:none"><div class="hseo-migrate-bar"><span></span></div><em></em></div>' )
						);
						$results.append( $src );
					} );
				} )
				.fail( function () {
					$results.empty().append( $( '<p></p>' ).text( cfg.i18n.scanFailed ) );
				} )
				.always( function () {
					$scan.prop( 'disabled', false ).text( cfg.i18n.scan );
				} );
		} );

		$results.on( 'click', '.hseo-migrate-run, .hseo-migrate-resume', function ( e ) {
			e.preventDefault();
			var $src = $( this ).closest( '.hseo-migrate-source' );
			var resume = $( this ).hasClass( 'hseo-migrate-resume' ) ? $src.data( 'resume' ) : null;
			if ( resume ) {
				$src.find( '.hseo-migrate-overwrite' ).prop( 'checked', !! resume.overwrite );
			}
			run( $src, resume ? { after: resume.after, seen: resume.seen, imported: resume.imported, failed: resume.failed } : { after: 0, seen: 0, imported: 0, failed: 0 } );
		} );

		function run( $src, state ) {
			var source = $src.data( 'source' );
			var total = parseInt( $src.data( 'total' ), 10 ) || 0;
			var overwrite = $src.find( '.hseo-migrate-overwrite' ).is( ':checked' ) ? 1 : 0;
			var $progress = $src.find( '.hseo-migrate-progress' ).show();
			var $bar = $progress.find( 'span' );
			var $label = $progress.find( 'em' );
			var tries = 0;
			$src.find( 'button, .hseo-migrate-overwrite' ).prop( 'disabled', true );
			$src.find( '.hseo-migrate-stopped, .hseo-migrate-continue' ).remove();

			function show() {
				var pct = total ? Math.min( 100, Math.round( ( state.seen / total ) * 100 ) ) : 100;
				$bar.css( 'width', pct + '%' );
				$label.text( fmt( cfg.i18n.progress, [ state.seen, total, state.imported ] ) );
			}

			function stop() {
				// Out of retries: keep the place (the server keeps it too) and offer to go on.
				$label.text( ( state.after > 0 ? fmt( cfg.i18n.stopped, [ state.after ] ) : cfg.i18n.notStarted ) + ' ' );
				$label.after(
					$( '<button type="button" class="button hseo-migrate-continue"></button>' )
						.text( cfg.i18n.resume )
						.on( 'click', function ( ev ) {
							ev.preventDefault();
							run( $src, state );
						} )
				);
			}

			function retry() {
				if ( tries >= RETRY_DELAYS.length ) {
					stop();
					return;
				}
				$label.text( cfg.i18n.retrying );
				setTimeout( step, RETRY_DELAYS[ tries++ ] );
			}

			function step() {
				ajax( { op: 'import', source: source, after: state.after, overwrite: overwrite } )
					.done( function ( res ) {
						if ( ! res || ! res.success || ! res.data ) {
							retry();
							return;
						}
						tries = 0;
						var d = res.data;
						if ( d.notes && d.notes.length ) {
							var $notes = $( '<ul class="hseo-migrate-notes"></ul>' );
							d.notes.forEach( function ( note ) {
								$notes.append( $( '<li></li>' ).text( note ) );
							} );
							$progress.after( $notes );
						}
						state.after = parseInt( d.after, 10 ) || state.after;
						state.seen += parseInt( d.ids, 10 ) || 0;
						state.imported += parseInt( d.imported, 10 ) || 0;
						state.failed += parseInt( d.failed, 10 ) || 0;
						show();
						if ( d.done ) {
							$bar.css( 'width', '100%' );
							var msg = cfg.i18n.doneMsg.replace( '%d', state.imported );
							if ( state.failed ) {
								msg += ' ' + cfg.i18n.failedMsg.replace( '%d', state.failed );
							}
							$label.text( msg );
						} else {
							step();
						}
					} )
					.fail( retry );
			}

			show();
			step();
		}
	} );
} )( jQuery );
