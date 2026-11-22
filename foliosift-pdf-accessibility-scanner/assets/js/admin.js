/**
 * Foliosift admin screens. Two parts, each doing nothing on a page without its elements.
 *
 * 1. Overview tab: runs the scan from this window, one request at a time.
 *
 * The page works without this file: Start, Pause and Resume are admin-post forms and the
 * background batches run through WP-Cron. When this file runs, it sends the same actions to
 * the REST route softglaze-pdft/v1/scan instead, and while a scan is running it asks the server
 * for one batch ("tick") at a time. The next request is sent 3 seconds after the previous
 * answer arrives, never on a fixed timer, so a slow batch can never pile up requests on a
 * shared host. It stops when the scan is idle or paused, while the tab is hidden, and after
 * three failed requests in a row.
 *
 * Data comes from window.softglazePdftScan (printed with wp_add_inline_script()); every
 * sentence shown here is translated on the server.
 *
 * 2. Detail view and bulk "Set decision" form: shows the basis choice only for "Probably exempt",
 * and turns the "Record this suggestion as our decision" link (which works without this file by
 * reloading the page with the form filled in) into a button that fills the form in place. Neither
 * saves anything: the person still selects Save.
 *
 * 3. Network report (Network Admin > Sites > PDF Accessibility report): the Refresh, Set up and
 * Queue forms run their task through the REST route softglaze-pdft/v1/network, ten sites per
 * request, each request sent only after the previous answer arrived. Without this file each form
 * runs one batch per page load and the page offers a Continue button. Data comes from
 * window.softglazePdftNetwork.
 */
( function () {
	'use strict';

	var config = window.softglazePdftScan;
	var box = document.getElementById( 'softglaze-pdft-scan' );

	if ( ! config || ! box || ! window.fetch ) {
		return;
	}

	var TICK_DELAY_MS = 3000;
	var MAX_ERRORS = 3;

	var scan = config.scan;
	var inFlight = false;
	var queuedAction = null;
	var timer = null;
	var errors = 0;

	var progress = box.querySelector( '[role="progressbar"]' );
	var meter = box.querySelector( 'progress' );
	var message = document.getElementById( 'softglaze-pdft-scan-message' );
	var stopped = box.querySelector( '.softglaze-pdft-scan-stopped' );
	var buttons = {
		start: box.querySelector( '[data-softglaze-pdft-button="start"]' ),
		pause: box.querySelector( '[data-softglaze-pdft-button="pause"]' ),
		resume: box.querySelector( '[data-softglaze-pdft-button="resume"]' ),
		retry: box.querySelector( '[data-softglaze-pdft-button="retry"]' )
	};

	/**
	 * Sets the text of every element marked with data-softglaze-pdft-field="name".
	 */
	function setField( name, text ) {
		var nodes = document.querySelectorAll( '[data-softglaze-pdft-field="' + name + '"]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			if ( nodes[ i ].textContent !== text ) {
				nodes[ i ].textContent = text;
			}
		}
	}

	/**
	 * Shows the buttons that fit the scan and keeps keyboard focus on a visible one.
	 */
	function updateButtons() {
		var focused = document.activeElement;
		var focusLost = false;
		var wanted = {
			start: scan.idle,
			pause: scan.running,
			resume: scan.paused
		};

		Object.keys( wanted ).forEach( function ( key ) {
			var button = buttons[ key ];
			if ( ! button ) {
				return;
			}
			if ( ! wanted[ key ] && focused === button ) {
				focusLost = true;
			}
			button.hidden = ! wanted[ key ];
			button.disabled = false;
		} );

		if ( focusLost ) {
			Object.keys( wanted ).some( function ( key ) {
				if ( wanted[ key ] && buttons[ key ] ) {
					buttons[ key ].focus();
					return true;
				}
				return false;
			} );
		}
	}

	/**
	 * Updates the screen from one response body (or the data printed with the page).
	 */
	function render( body ) {
		scan = body.scan;

		progress.setAttribute( 'aria-valuemax', String( scan.progress.max ) );
		progress.setAttribute( 'aria-valuenow', String( scan.progress.value ) );
		progress.setAttribute( 'aria-valuetext', scan.progress.text );
		if ( meter ) {
			meter.max = scan.progress.max;
			meter.value = scan.progress.value;
		}

		// Only a changed sentence is written, so the polite live region speaks only when something changed.
		if ( message.textContent !== scan.message ) {
			message.textContent = scan.message;
		}

		var note = box.querySelector( '[data-softglaze-pdft-field="note"]' );
		if ( note ) {
			note.textContent = body.note || '';
			note.hidden = ! body.note;
		}

		setField( 'state_label', scan.state_label );
		setField( 'progress_label', scan.progress_label );
		setField( 'started_text', scan.started_text || currentText( 'started_text' ) );
		setField( 'last_tick_text', scan.last_tick_text || currentText( 'last_tick_text' ) );
		setField( 'last_full_scan_text', scan.last_full_scan_text );
		setField( 'next_tick_text', scan.next_tick_text );

		if ( body.totals ) {
			renderTotals( body.totals );
		}

		updateButtons();
	}

	/**
	 * The current text of a field, so an empty value from the server keeps the printed placeholder.
	 */
	function currentText( name ) {
		var node = document.querySelector( '[data-softglaze-pdft-field="' + name + '"]' );
		return node ? node.textContent : '';
	}

	/**
	 * A number in the page language, as the server prints it with number_format_i18n().
	 */
	function formatNumber( value ) {
		try {
			return Number( value ).toLocaleString( document.documentElement.lang || undefined );
		} catch ( error ) {
			return String( value );
		}
	}

	/**
	 * Updates the numbers marked with data-softglaze-pdft-count="found", "source:x", "status:x",
	 * "signal:x" or "usage:x", and the list of files that could not be read.
	 */
	function renderTotals( totals ) {
		var nodes = document.querySelectorAll( '[data-softglaze-pdft-count]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			var key = nodes[ i ].getAttribute( 'data-softglaze-pdft-count' );
			var value = 0;
			if ( 'found' === key ) {
				value = totals.found;
			} else if ( 0 === key.indexOf( 'source:' ) ) {
				value = totals.sources[ key.slice( 7 ) ] || 0;
			} else if ( 0 === key.indexOf( 'status:' ) ) {
				value = totals.statuses[ key.slice( 7 ) ] || 0;
			} else if ( 0 === key.indexOf( 'signal:' ) && totals.signals ) {
				value = totals.signals[ key.slice( 7 ) ] || 0;
			} else if ( 0 === key.indexOf( 'usage:' ) && totals.usage ) {
				value = totals.usage[ key.slice( 6 ) ] || 0;
			} else if ( 0 === key.indexOf( 'suggestion:' ) && totals.suggestions ) {
				value = totals.suggestions[ key.slice( 11 ) ] || 0;
			} else if ( 0 === key.indexOf( 'decision:' ) && totals.decisions ) {
				value = totals.decisions[ key.slice( 9 ) ] || 0;
			}
			var text = formatNumber( value );
			if ( nodes[ i ].textContent !== text ) {
				nodes[ i ].textContent = text;
			}
		}

		if ( totals.unreadable && totals.signals ) {
			renderUnreadable( totals.unreadable, totals.signals.unreadable || 0 );
		}
	}

	/**
	 * Rebuilds the list of files that could not be read. Every value is set as text, never as
	 * HTML: file names come from the uploads folder and reasons from the server's own strings.
	 */
	function renderUnreadable( items, total ) {
		var list = document.querySelector( '[data-softglaze-pdft-list="unreadable"]' );
		var empty = document.querySelector( '.softglaze-pdft-unreadable-empty' );
		var more = document.querySelector( '[data-softglaze-pdft-field="unreadable_more"]' );
		if ( ! list ) {
			return;
		}

		var signature = JSON.stringify( items );
		if ( list.getAttribute( 'data-softglaze-pdft-signature' ) !== signature ) {
			list.setAttribute( 'data-softglaze-pdft-signature', signature );
			while ( list.firstChild ) {
				list.removeChild( list.firstChild );
			}
			items.forEach( function ( item ) {
				var row = document.createElement( 'li' );
				var name = document.createElement( item.edit_url ? 'a' : 'span' );
				name.className = 'softglaze-pdft-file';
				name.textContent = item.name;
				if ( item.edit_url ) {
					name.href = item.edit_url;
				}
				var status = document.createElement( 'span' );
				status.className = 'softglaze-pdft-file-status';
				status.textContent = item.status;
				var reason = document.createElement( 'span' );
				reason.className = 'softglaze-pdft-file-reason';
				reason.textContent = item.reason;
				row.appendChild( name );
				row.appendChild( document.createTextNode( ' ' ) );
				row.appendChild( status );
				row.appendChild( document.createTextNode( ' ' ) );
				row.appendChild( reason );
				list.appendChild( row );
			} );
		}
		list.hidden = 0 === items.length;
		if ( empty ) {
			empty.hidden = 0 < items.length;
		}
		if ( more ) {
			var rest = Math.max( 0, total - items.length );
			more.hidden = 0 === rest;
			more.textContent = config.i18n.unreadableMore.replace( '%s', formatNumber( rest ) );
		}
	}

	function clearTimer() {
		if ( null !== timer ) {
			window.clearTimeout( timer );
			timer = null;
		}
	}

	/**
	 * Plans the next batch, 3 seconds from now, when the scan runs and this tab is visible.
	 */
	function scheduleTick() {
		clearTimer();
		if ( inFlight || ! scan.running || errors >= MAX_ERRORS || 'visible' !== document.visibilityState ) {
			return;
		}
		timer = window.setTimeout( function () {
			timer = null;
			send( 'tick' );
		}, TICK_DELAY_MS );
	}

	function showStopped() {
		clearTimer();
		setField( 'stopped', config.i18n.stopped );
		stopped.hidden = false;
	}

	/**
	 * Sends one action. While a request is in flight nothing else is sent: a button press waits
	 * for the answer, and a tick is simply not sent.
	 */
	function send( action ) {
		if ( inFlight ) {
			if ( 'tick' !== action ) {
				queuedAction = action;
			}
			return;
		}

		clearTimer();
		inFlight = true;

		window.fetch( config.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify( { action: action } )
		} )
			.then( function ( response ) {
				return response.json().then( function ( body ) {
					if ( ! response.ok || ! body || ! body.scan ) {
						throw new Error( 'Request failed' );
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				errors = 0;
				stopped.hidden = true;
				render( body );
			} )
			.catch( function () {
				errors++;
				if ( errors >= MAX_ERRORS ) {
					showStopped();
				} else {
					setField( 'note', config.i18n.failed );
					var note = box.querySelector( '[data-softglaze-pdft-field="note"]' );
					if ( note ) {
						note.hidden = false;
					}
				}
			} )
			.then( function () {
				inFlight = false;
				if ( null !== queuedAction ) {
					var next = queuedAction;
					queuedAction = null;
					send( next );
					return;
				}
				scheduleTick();
			} );
	}

	// The form buttons send their action through REST; without this script they submit the form.
	[ 'start', 'pause', 'resume' ].forEach( function ( key ) {
		var button = buttons[ key ];
		if ( ! button ) {
			return;
		}
		button.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			if ( 'pause' === key ) {
				clearTimer();
			}
			send( key );
		} );
	} );

	if ( buttons.retry ) {
		buttons.retry.addEventListener( 'click', function () {
			errors = 0;
			stopped.hidden = true;
			send( 'tick' );
		} );
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( 'visible' === document.visibilityState ) {
			scheduleTick();
		} else {
			clearTimer();
		}
	} );

	render( { scan: scan, totals: config.totals, note: '' } );
	scheduleTick();
}() );

( function () {
	'use strict';

	var forms = document.querySelectorAll( '[data-softglaze-pdft-decision-form]' );

	/**
	 * The checked radio of a group in a form, or null.
	 */
	function checked( form, name ) {
		return form.querySelector( 'input[type="radio"][name="' + name + '"]:checked' );
	}

	/**
	 * Shows the basis choice only while "Probably exempt" is chosen; the server ignores a basis
	 * sent with any other decision.
	 */
	function syncBasis( form ) {
		var basis = form.querySelector( '[data-softglaze-pdft-basis-choice]' );
		var decision = checked( form, 'softglaze_pdft_decision' );
		if ( basis ) {
			basis.hidden = ! decision || 'probably_exempt' !== decision.value;
		}
	}

	Array.prototype.forEach.call( forms, function ( form ) {
		syncBasis( form );
		form.addEventListener( 'change', function ( event ) {
			if ( event.target && 'softglaze_pdft_decision' === event.target.name ) {
				syncBasis( form );
			}
		} );
	} );

	var link = document.querySelector( 'a.softglaze-pdft-prefill' );
	var form = document.getElementById( 'softglaze-pdft-decision-form' );
	if ( ! link || ! form ) {
		return;
	}

	// A real button: it acts on this page instead of loading another one.
	var button = document.createElement( 'button' );
	button.type = 'button';
	button.className = link.className;
	button.textContent = link.textContent;
	if ( link.hasAttribute( 'aria-describedby' ) ) {
		button.setAttribute( 'aria-describedby', link.getAttribute( 'aria-describedby' ) );
	}
	link.parentNode.replaceChild( button, link );

	button.addEventListener( 'click', function () {
		var decision = form.querySelector( 'input[name="softglaze_pdft_decision"][value="' + link.getAttribute( 'data-softglaze-pdft-prefill-decision' ) + '"]' );
		var basisValue = link.getAttribute( 'data-softglaze-pdft-prefill-basis' );
		var basis = basisValue ? form.querySelector( 'input[name="softglaze_pdft_basis"][value="' + basisValue + '"]' ) : null;
		if ( ! decision ) {
			return;
		}
		decision.checked = true;
		if ( basis ) {
			basis.checked = true;
		}
		syncBasis( form );

		var status = document.querySelector( '.softglaze-pdft-prefill-status' );
		var message = link.getAttribute( 'data-softglaze-pdft-prefill-message' );
		if ( status && message ) {
			var notice = document.createElement( 'div' );
			notice.className = 'notice inline notice-info';
			var text = document.createElement( 'p' );
			text.textContent = message;
			notice.appendChild( text );
			while ( status.firstChild ) {
				status.removeChild( status.firstChild );
			}
			status.appendChild( notice );
		}
		decision.focus();
	} );
}() );

( function () {
	'use strict';

	var config = window.softglazePdftNetwork;
	var box = document.getElementById( 'softglaze-pdft-network' );

	if ( ! config || ! box || ! window.fetch ) {
		return;
	}

	var MAX_ERRORS = 3;
	var RETRY_DELAY_MS = 3000;

	var running = false;
	var errors = 0;
	var wrap = box.querySelector( '.softglaze-pdft-network-progress' );
	var progress = wrap ? wrap.querySelector( '[role="progressbar"]' ) : null;
	var meter = wrap ? wrap.querySelector( 'progress' ) : null;
	var message = box.querySelector( '.softglaze-pdft-network-message' );
	var forms = box.querySelectorAll( 'form[data-softglaze-pdft-network-task]' );

	/**
	 * Writes the polite live line, only when its text changes.
	 */
	function say( text ) {
		if ( message && message.textContent !== text ) {
			message.textContent = text;
		}
	}

	/**
	 * A number in the page language, as the server prints it with number_format_i18n().
	 */
	function formatNumber( value ) {
		try {
			return Number( value ).toLocaleString( document.documentElement.lang || undefined );
		} catch ( error ) {
			return String( value );
		}
	}

	/**
	 * Marks every form button busy (aria-disabled keeps keyboard focus where it is).
	 */
	function setBusy( busy ) {
		Array.prototype.forEach.call( forms, function ( form ) {
			var button = form.querySelector( 'button' );
			if ( button ) {
				if ( busy ) {
					button.setAttribute( 'aria-disabled', 'true' );
				} else {
					button.removeAttribute( 'aria-disabled' );
				}
			}
		} );
	}

	function showProgress( done, total ) {
		var max = Math.max( 1, total );
		var value = Math.min( done, max );
		if ( wrap ) {
			wrap.hidden = false;
		}
		if ( progress ) {
			progress.setAttribute( 'aria-valuemax', String( max ) );
			progress.setAttribute( 'aria-valuenow', String( value ) );
		}
		if ( meter ) {
			meter.max = max;
			meter.value = value;
		}
		say( config.i18n.progress.replace( '%1$s', formatNumber( value ) ).replace( '%2$s', formatNumber( total ) ) );
	}

	/**
	 * Sends one batch; the next one is sent from its answer, so only one request is ever open.
	 */
	function run( task, offset ) {
		window.fetch( config.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify( { task: task, offset: offset } )
		} )
			.then( function ( response ) {
				return response.json().then( function ( body ) {
					if ( ! response.ok || ! body || 'boolean' !== typeof body.done ) {
						throw new Error( 'Request failed' );
					}
					return body;
				} );
			} )
			.then( function ( body ) {
				errors = 0;
				showProgress( body.next_offset, body.total );
				if ( body.done ) {
					say( config.i18n.reload );
					window.location.assign( config.reportUrl + '&softglaze_pdft_notice=' + encodeURIComponent( task + '_done' ) + '&softglaze_pdft_task=' + encodeURIComponent( task ) );
					return;
				}
				run( task, body.next_offset );
			} )
			.catch( function () {
				errors++;
				if ( errors >= MAX_ERRORS ) {
					running = false;
					setBusy( false );
					say( config.i18n.stopped );
					return;
				}
				say( config.i18n.failed );
				window.setTimeout( function () {
					run( task, offset );
				}, RETRY_DELAY_MS );
			} );
	}

	// The forms send their task through REST; without this script they post to admin-post.php.
	Array.prototype.forEach.call( forms, function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( running ) {
				return;
			}
			running = true;
			errors = 0;
			setBusy( true );
			var field = form.querySelector( 'input[name="softglaze_pdft_offset"]' );
			run( form.getAttribute( 'data-softglaze-pdft-network-task' ), field ? parseInt( field.value, 10 ) || 0 : 0 );
		} );
	} );
}() );
