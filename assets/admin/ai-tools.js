/* global hseoAiTools, wp */
( function () {
	'use strict';

	var cfg = window.hseoAiTools;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n;
	var AT_ONCE = 3; // Requests side by side: quick, and few enough for a small host.
	var GIVE_UP = 4; // Failures in a row that end a run.

	function $( selector, root ) {
		return ( root || document ).querySelector( selector );
	}
	function $$( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}
	function on( root, event, selector, handler ) {
		if ( root ) {
			root.addEventListener( event, function ( e ) {
				var hit = e.target.closest( selector );
				if ( hit && root.contains( hit ) ) {
					handler( hit, e );
				}
			} );
		}
	}
	function fmt( template ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return template.replace( /%(?:(\d+)\$)?[ds]/g, function ( m, n ) {
			return String( n ? values[ n - 1 ] : values[ i++ ] );
		} );
	}
	function money( dollars ) {
		return dollars > 0 && dollars < 0.01 ? t.cheap : '$' + dollars.toFixed( 2 );
	}

	/** One admin-ajax call. Resolves with the data, rejects with an Error holding a readable message. */
	function post( data ) {
		var body = new FormData();
		body.append( 'action', cfg.action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data ).forEach( function ( key ) {
			var value = data[ key ];
			if ( Array.isArray( value ) ) {
				value.forEach( function ( one ) {
					body.append( key + '[]', one );
				} );
			} else if ( value && typeof value === 'object' ) {
				Object.keys( value ).forEach( function ( id ) {
					if ( Array.isArray( value[ id ] ) ) {
						// An empty list must still arrive: as a number no link has.
						( value[ id ].length ? value[ id ] : [ -1 ] ).forEach( function ( one ) {
							body.append( key + '[' + id + '][]', one );
						} );
					} else {
						body.append( key + '[' + id + ']', value[ id ] );
					}
				} );
			} else {
				body.append( key, value );
			}
		} );

		function passing( message ) {
			var error = new Error( message );
			error.passing = true; // Worth trying the next item: not every one would fail.
			return error;
		}
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then(
			function ( response ) {
				return response.json().catch( function () {
					throw passing( t.server + ' (HTTP ' + response.status + ')' );
				} );
			},
			function () {
				throw passing( t.server );
			}
		).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( ( json && json.data && json.data.message ) || t.server );
			}
			return json.data || {};
		} );
	}

	function note( row, text, wrong ) {
		var el = $( '.hseo-draft-note', row );
		el.textContent = text;
		el.classList.toggle( 'is-wrong', !! wrong );
	}

	/** A row that needs nothing more: saved, skipped or undone. */
	function done( row, text ) {
		row.classList.add( 'is-done' );
		$$( 'button, textarea, input', row ).forEach( function ( control ) {
			control.disabled = true;
		} );
		note( row, text, false );
	}

	// --- The review list ---------------------------------------------------------

	var review = $( '.hseo-ai-review' );
	var list = review && $( '.hseo-drafts', review );
	var waiting = review && $( '.hseo-ai-waiting', review );
	var task = review && review.dataset.task;

	function open() {
		return list ? $$( '.hseo-draft:not(.is-done)', list ) : [];
	}

	/** `count`: drafts waiting on the server, when an answer just said. */
	function refreshReview( count ) {
		var rows = open();
		if ( typeof count === 'number' ) {
			waiting.textContent = count.toLocaleString();
			waiting.dataset.count = count;
			$( '.hseo-ai-more', review ).hidden = count <= rows.length;
		}
		$( '.hseo-ai-save-all', review ).textContent = fmt( t.saveAll, rows.length );
		$( '.hseo-ai-save-all', review ).disabled = ! rows.length;
		$( '.hseo-ai-skip-all', review ).hidden = ! rows.length;
		if ( list.children.length ) {
			review.hidden = false;
		}
		badge();
	}

	/** The count on this job's own tab. */
	function badge() {
		var tab = $( '.hseo-tab.is-active' );
		var el = $( '.hseo-tab-count', tab );
		var number = parseInt( waiting.dataset.count, 10 ) || 0;
		if ( ! el && number ) {
			el = document.createElement( 'span' );
			el.className = 'hseo-tab-count';
			tab.appendChild( el );
		}
		if ( el ) {
			el.hidden = ! number;
			el.innerHTML = number.toLocaleString() + '<span class="screen-reader-text"> ' + t.waiting + '</span>';
		}
	}

	function valueOf( row ) {
		var box = $( 'textarea', row );
		return box ? box.value : $$( 'input[type="checkbox"]:checked', row ).map( function ( input ) {
			return input.value;
		} );
	}

	function busy( row, yes ) {
		$$( 'button, textarea, input', row ).forEach( function ( control ) {
			control.disabled = yes || control.hasAttribute( 'data-off' );
		} );
	}

	/** Moves the keyboard on when the button just used goes away. */
	function next( row ) {
		var rows = open();
		var after = rows.filter( function ( other ) {
			return row.compareDocumentPosition( other ) & Node.DOCUMENT_POSITION_FOLLOWING;
		} )[ 0 ] || rows[ 0 ];
		( after ? $( '.hseo-draft-save', after ) : $( 'h2', review ) ).focus();
	}

	/** Resolves with how many were saved. */
	function save( rows ) {
		var items = {};
		rows.forEach( function ( row ) {
			items[ row.dataset.id ] = valueOf( row );
			busy( row, true );
			note( row, t.saving, false );
		} );
		return post( { op: 'save', task: task, items: items } ).then( function ( data ) {
			var saved = 0;
			rows.forEach( function ( row ) {
				var problem = data.items[ row.dataset.id ];
				if ( problem === '' ) {
					saved++;
					done( row, t.saved );
				} else {
					busy( row, false );
					note( row, problem || t.server, true );
				}
			} );
			refreshReview( data.waiting );
			return saved;
		}, function ( error ) {
			rows.forEach( function ( row ) {
				busy( row, false );
				note( row, error.message, true );
			} );
			return 0;
		} );
	}

	if ( review ) {
		refreshReview();

		on( list, 'input', 'textarea', function ( box ) {
			$( '.hseo-draft-count', box.parentNode ).textContent = fmt( t.chars, Array.from( box.value ).length );
		} );
		on( list, 'click', '.hseo-draft-save', function ( button ) {
			var row = button.closest( '.hseo-draft' );
			save( [ row ] ).then( function ( saved ) {
				if ( saved ) {
					next( row );
				}
			} );
		} );
		on( list, 'click', '.hseo-draft-skip', function ( button ) {
			var row = button.closest( '.hseo-draft' );
			busy( row, true );
			post( { op: 'skip', task: task, ids: [ row.dataset.id ] } ).then( function ( data ) {
				done( row, t.skipped );
				refreshReview( data.waiting );
				next( row );
				recount();
			}, function ( error ) {
				busy( row, false );
				note( row, error.message, true );
			} );
		} );

		$( '.hseo-ai-save-all', review ).addEventListener( 'click', function () {
			var rows = open();
			var total = rows.length;
			var saved = 0;
			var status = $( '.hseo-ai-review-status', review );
			this.disabled = true;
			status.textContent = t.saving;
			( function batch() {
				var some = rows.splice( 0, 20 );
				if ( some.length ) {
					save( some ).then( function ( n ) {
						saved += n;
						batch();
					} );
					return;
				}
				status.textContent = saved === total ? fmt( t.savedAll, saved ) : fmt( t.savedSome, saved, total - saved );
				refreshReview();
				$( 'h2', review ).focus();
			}() );
		} );

		$( '.hseo-ai-skip-all', review ).addEventListener( 'click', function () {
			var rows = open();
			var ids = rows.map( function ( row ) {
				return row.dataset.id;
			} );
			if ( ! window.confirm( fmt( t.skipAll, rows.length ) ) ) {
				return;
			}
			post( { op: 'skip', task: task, ids: ids } ).then( function ( data ) {
				rows.forEach( function ( row ) {
					done( row, t.skipped );
				} );
				refreshReview( data.waiting );
				recount();
				$( 'h2', review ).focus();
			}, function ( error ) {
				$( '.hseo-ai-review-status', review ).textContent = error.message;
			} );
		} );
	}

	// --- A run ---------------------------------------------------------------------

	var panel = $( '.hseo-ai' );
	var start = panel && $( '.hseo-ai-start', panel );
	var running = false;
	var stopping = false;

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( running ) {
			e.preventDefault();
			e.returnValue = t.leave;
		}
	} );

	/** Write a draft for each ID, a few side by side, and add each to the review list. */
	function run( ids ) {
		var total = ids.length;
		var before = parseInt( waiting.dataset.count, 10 ) || 0;
		var tally = { done: 0, draft: 0, nothing: 0, failed: 0, cost: 0 };
		var inRow = 0;
		var ended = '';
		var status = $( '.hseo-ai-status', panel );
		var bar = $( '.hseo-migrate-bar', panel );
		var lanes = [];

		function complain( title, text ) {
			var li = document.createElement( 'li' );
			li.textContent = title ? title + ': ' + text : text;
			$( '.hseo-ai-trouble', panel ).appendChild( li );
		}

		function show() {
			var percent = Math.round( 100 * tally.done / total );
			bar.setAttribute( 'aria-valuenow', percent );
			$( 'span', bar ).style.width = percent + '%';
			if ( ! stopping && ! ended ) {
				$( '.hseo-ai-count-now', panel ).textContent = fmt( t.progress, tally.done, total );
			}
		}

		function one() {
			if ( stopping || ended || ! ids.length ) {
				return Promise.resolve();
			}
			return post( { op: 'run', task: task, id: ids.shift() } ).then( function ( data ) {
				tally.done++;
				tally[ data.state ]++;
				tally.cost += ( data.cost || 0 ) / 1e6;
				inRow = data.state === 'failed' ? inRow + 1 : 0;
				if ( data.html ) {
					list.insertAdjacentHTML( 'beforeend', data.html );
					refreshReview( before + tally.draft );
				} else if ( data.note ) {
					complain( data.title, data.note );
				}
			}, function ( error ) {
				if ( ! error.passing ) {
					ended = error.message; // Every other one would fail the same way.
					return;
				}
				tally.done++;
				tally.failed++;
				inRow++;
				complain( '', error.message );
			} ).then( function () {
				if ( inRow >= GIVE_UP && ! ended ) {
					ended = t.trouble;
				}
				show();
				return one();
			} );
		}

		status.textContent = '';
		$( '.hseo-ai-progress', panel ).hidden = false;
		show();
		for ( var i = 0; i < AT_ONCE; i++ ) {
			lanes.push( one() );
		}
		return Promise.all( lanes ).then( function () {
			var parts = [ ended || ( stopping ? t.stopped : t.finished ), fmt( t.drafts, tally.draft ) ];
			if ( tally.nothing ) {
				parts.push( fmt( t.nothing, tally.nothing ) );
			}
			if ( tally.failed ) {
				parts.push( fmt( t.failed, tally.failed ) );
			}
			if ( tally.cost ) {
				parts.push( fmt( t.cost, money( tally.cost ) ) );
			}
			if ( tally.draft ) {
				parts.push( t.review );
			}
			status.textContent = parts.join( ' ' );
			status.classList.toggle( 'is-wrong', !! ended );
			$( '.hseo-ai-progress', panel ).hidden = true;
			return recount();
		} );
	}

	/** What's left to do and what was passed over. Without an answer, the old numbers stay. */
	function recount() {
		return post( { op: 'left', task: task, scope: panel.dataset.scope } ).then( function ( data ) {
			var left = $( '.hseo-ai-left-now', panel );
			if ( left && data.left ) {
				left.textContent = data.left;
			}
			$( '.hseo-ai-passed-now', panel ).textContent = data.passed;
			$( '.hseo-ai-passed', panel ).hidden = data.passed === '0';
		} ).catch( function () {} );
	}

	if ( start ) {
		var size = $( '#hseo-ai-count' );
		var stop = $( '.hseo-ai-stop', panel );
		var status = $( '.hseo-ai-status', panel );

		size.addEventListener( 'change', function () {
			var cost = $( '.hseo-ai-cost', panel );
			if ( cost ) {
				cost.textContent = money( size.value * size.dataset.each );
			}
		} );

		start.addEventListener( 'click', function () {
			running = true;
			stopping = false;
			start.disabled = size.disabled = true;
			stop.hidden = stop.disabled = false;
			$( '.hseo-ai-trouble', panel ).textContent = '';
			status.classList.remove( 'is-wrong' );
			status.textContent = t.starting;
			post( { op: 'start', task: task, count: size.value, scope: panel.dataset.scope } ).then( function ( data ) {
				if ( data.ids.length ) {
					return run( data.ids );
				}
				status.textContent = t.none;
			} ).catch( function ( error ) {
				status.textContent = error.message;
				status.classList.add( 'is-wrong' );
			} ).then( function () {
				var focused = document.activeElement === stop || document.activeElement === document.body;
				running = false;
				start.disabled = size.disabled = false;
				stop.hidden = true;
				if ( focused ) {
					start.focus();
				}
			} );
		} );

		stop.addEventListener( 'click', function () {
			stopping = true;
			stop.disabled = true;
			status.textContent = t.stopping;
		} );
	}

	on( panel, 'click', '.hseo-ai-again', function ( button ) {
		button.disabled = true;
		post( { op: 'again', task: task } ).then( function () {
			window.location.reload();
		}, function ( error ) {
			button.disabled = false;
			button.insertAdjacentText( 'afterend', ' ' + error.message );
		} );
	} );

	// --- Merge suggestions --------------------------------------------------------

	var merge = $( '.hseo-ai-merge' );
	on( merge, 'click', '.hseo-ai-merge-start', function ( button ) {
		var status = $( '.hseo-ai-merge-status', merge );
		var spinner = $( '.spinner', merge );
		button.disabled = true;
		status.classList.remove( 'is-wrong' );
		spinner.classList.add( 'is-active' );
		status.textContent = t.thinking;
		post( { op: 'merge' } ).then( function ( data ) {
			$( '.hseo-ai-merge-list', merge ).innerHTML = data.html;
			status.textContent = t.finished;
		}, function ( error ) {
			status.textContent = error.message;
			status.classList.add( 'is-wrong' );
		} ).then( function () {
			spinner.classList.remove( 'is-active' );
			button.disabled = false;
			button.focus();
		} );
	} );
	on( merge, 'click', '.hseo-merge-dismiss', function ( button ) {
		var row = button.closest( '.hseo-merge' );
		button.disabled = true;
		post( { op: 'dismiss', id: row.dataset.id } ).then( function () {
			var after = row.nextElementSibling || row.previousElementSibling;
			row.remove();
			( after ? $( '.hseo-merge-dismiss', after ) : $( '.hseo-ai-merge-start', merge ) ).focus();
		}, function ( error ) {
			button.disabled = false;
			$( '.hseo-ai-merge-status', merge ).textContent = error.message;
		} );
	} );

	// --- Saved: Undo ----------------------------------------------------------------

	on( $( '.hseo-ai-saved' ), 'click', '.hseo-ai-undo', function ( button ) {
		var row = button.closest( '.hseo-draft' );
		button.disabled = true;
		post( { op: 'undo', key: row.dataset.key } ).then( function () {
			var after = $$( '.hseo-draft:not(.is-done) .hseo-ai-undo:not(:disabled)' )[ 0 ];
			done( row, t.undone );
			if ( window.wp && wp.a11y ) {
				wp.a11y.speak( t.undone );
			}
			if ( after ) {
				after.focus();
			}
		}, function ( error ) {
			button.disabled = false;
			note( row, error.message, true );
		} );
	} );

	// --- Setup: the price under each model --------------------------------------------

	on( $( '.hseo-ai-setup' ), 'change', '.hseo-ai-model', function ( select ) {
		$( '.hseo-ai-price', document.getElementById( select.id + '-price' ) ).textContent = select.options[ select.selectedIndex ].dataset.line;
	} );
}() );
