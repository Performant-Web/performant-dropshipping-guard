( function () {
	var cfg = window.perfguardAdmin;
	var api = window.wp && window.wp.apiFetch;
	if ( ! cfg || ! api ) {
		return;
	}
	var NET = 'Could not reach the site. Try again.';

	function call( method, path, data ) {
		var o = { path: cfg.base + path, method: method };
		if ( data ) {
			o.data = data;
		}
		return api( o );
	}

	function message( e ) {
		return e && e.message ? e.message : NET;
	}

	function notice( parent, text, bad ) {
		var n = parent.querySelector( '[data-perfguard-notice]' );
		if ( ! n ) {
			n = document.createElement( 'div' );
			n.setAttribute( 'data-perfguard-notice', '' );
			parent.insertBefore( n, parent.firstChild );
		}
		n.className = 'notice inline ' + ( bad ? 'notice-error' : 'notice-success' );
		n.innerHTML = '<p></p>';
		n.firstChild.textContent = text;
	}

	function reload() {
		window.location.reload();
	}

	document.addEventListener( 'click', function ( ev ) {
		var b = ev.target.closest && ev.target.closest( '[data-perfguard-action]' );
		if ( ! b ) {
			return;
		}
		var cancel = 'cancel' === b.getAttribute( 'data-perfguard-action' );
		b.disabled = true;
		call( 'POST', cancel ? '/check/cancel' : '/check' ).then( reload, function ( e ) {
			b.disabled = false;
			notice( b.closest( '.wrap' ), message( e ), true );
		} );
	} );

	document.addEventListener( 'click', function ( ev ) {
		var b = ev.target.closest && ev.target.closest( '[data-perfguard-order]' );
		if ( ! b ) {
			return;
		}
		var action = b.getAttribute( 'data-perfguard-order' );
		var id = b.getAttribute( 'data-id' );
		var path = '/orders/' + id + ( 'check' === action ? '/check' : '/review' );
		b.disabled = true;
		call( 'POST', path, 'check' === action ? null : { reviewed: 'review' === action } ).then( reload, function ( e ) {
			b.disabled = false;
			notice( b.closest( '.perfguard-box' ), message( e ), true );
		} );
	} );

	var form = document.querySelector( '[data-perfguard-settings]' );
	if ( form ) {
		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			call( 'POST', '/settings', {
				min_margin: form.elements.min_margin.value,
				daily: form.elements.daily.checked
			} ).then( function ( r ) {
				if ( r.check_started ) {
					return reload();
				}
				notice( form, 'Settings saved.', false );
			}, function ( e ) {
				notice( form, message( e ), true );
			} );
		} );
	}

	var keep = document.querySelector( '[data-perfguard-keep]' );
	if ( keep ) {
		keep.addEventListener( 'change', function () {
			var out = document.querySelector( '[data-perfguard-saved]' );
			call( 'POST', '/settings', { keep_data: keep.checked } ).then( function () {
				out.textContent = 'Saved.';
			}, function ( e ) {
				out.textContent = message( e );
			} );
		} );
	}

	var copy = document.querySelector( '[data-perfguard-copy]' );
	if ( copy ) {
		copy.addEventListener( 'click', function () {
			var box = document.getElementById( 'perfguard-diagnostics' );
			var out = document.querySelector( '[data-perfguard-copied]' );
			var fallback = function () {
				box.select();
				out.textContent = 'Press Ctrl+C (Cmd+C on a Mac) to copy.';
			};
			if ( ! navigator.clipboard ) {
				return fallback();
			}
			navigator.clipboard.writeText( box.value ).then( function () {
				out.textContent = 'Copied.';
			}, fallback );
		} );
	}

	var line = document.querySelector( '[data-perfguard-progress]' );
	if ( line ) {
		setInterval( function () {
			call( 'GET', '/status' ).then( function ( s ) {
				if ( ! s.progress ) {
					return reload();
				}
				line.firstChild.textContent = 'Checking products: ' + s.progress.done + ' of ' + s.progress.total;
			}, function () {} );
		}, 3000 );
	}
}() );
