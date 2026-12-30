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
		var path = '/orders/' + id + '/' + ( 'review' === action || 'unreview' === action ? 'review' : action );
		var data = { reviewed: 'review' === action };
		if ( 'check' === action ) {
			data = null;
		} else if ( 'extra' === action ) {
			data = { extra_order: b.parentNode.querySelector( 'input' ).value };
		}
		b.disabled = true;
		call( 'POST', path, data ).then( reload, function ( e ) {
			b.disabled = false;
			notice( b.closest( '.perfguard-box' ), message( e ), true );
		} );
	} );

	var form = document.querySelector( '[data-perfguard-settings]' );
	if ( form ) {
		var q = function ( el, sel ) {
			return el.querySelector( sel );
		};
		var rows = function ( list ) {
			return form.querySelectorAll( '[data-perfguard-list=' + list + '] [data-perfguard-row]' );
		};
		var limits = function () {
			[ 'rules', 'rates' ].forEach( function ( l ) {
				var full = rows( l ).length >= 20;
				q( form, '[data-perfguard-add=' + l + ']' ).disabled = full;
				q( form, '[data-perfguard-limit=' + l + ']' ).hidden = ! full;
			} );
			q( form, '[data-perfguard-empty]' ).hidden = rows( 'rules' ).length > 0;
		};
		var val = function ( row, f ) {
			var el = q( row, '[data-f=' + f + ']:not([hidden])' );
			return el ? el.value : '';
		};
		var kinds = function ( row ) {
			var scope = val( row, 'scope' );
			row.querySelectorAll( '[data-kind]' ).forEach( function ( s ) {
				s.hidden = s.getAttribute( 'data-kind' ) !== scope;
			} );
		};
		form.addEventListener( 'click', function ( ev ) {
			var add = ev.target.closest( '[data-perfguard-add]' );
			var rm = ev.target.closest( '[data-perfguard-remove]' );
			if ( add ) {
				var l = add.getAttribute( 'data-perfguard-add' );
				var row = q( form, '[data-perfguard-tpl=' + l + ']' ).content.firstElementChild.cloneNode( true );
				q( form, '[data-perfguard-list=' + l + ']' ).appendChild( row );
				kinds( row );
			} else if ( rm ) {
				rm.closest( '[data-perfguard-row]' ).remove();
			} else {
				return;
			}
			limits();
		} );
		form.addEventListener( 'change', function ( ev ) {
			var row = ev.target.closest( '[data-perfguard-row]' );
			var gone = row && q( row, '.perfguard-missing' );
			if ( gone ) {
				gone.remove();
			}
			if ( row && 'scope' === ev.target.getAttribute( 'data-f' ) ) {
				kinds( row );
			}
		} );
		var fail = function ( path ) {
			var p = path.split( '.' );
			var row = 'extra_rules' === p[ 0 ] && p[ 1 ] ? rows( 'rules' )[ p[ 1 ] ] : null;
			var el = form.elements[ path ];
			if ( 'rates' === p[ 0 ] ) {
				row = p[ 1 ] ? Array.prototype.filter.call( rows( 'rates' ), function ( r ) {
					return val( r, 'code' ) === p[ 1 ];
				} )[ 0 ] : null;
				el = row ? q( row, '[data-f=rate]' ) : q( form, '[data-perfguard-add=rates]' );
			} else if ( row ) {
				el = q( row, '[data-f=' + ( p[ 2 ] || 'fixed' ) + ']:not([hidden])' );
			}
			if ( el ) {
				el.setAttribute( 'aria-invalid', 'true' );
				el.focus();
			}
		};
		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			form.querySelectorAll( '[aria-invalid]' ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			var rates = {};
			rows( 'rates' ).forEach( function ( r ) {
				rates[ val( r, 'code' ) ] = val( r, 'rate' );
			} );
			var data = { min_margin: form.elements.min_margin.value, rates: rates, extra_rules: [] };
			[ 'daily', 'ship_in', 'fees_in', 'columns' ].forEach( function ( n ) {
				data[ n ] = form.elements[ n ].checked;
			} );
			rows( 'rules' ).forEach( function ( r ) {
				var scope = val( r, 'scope' );
				data.extra_rules.push( {
					scope: scope,
					id: 'all' === scope ? '' : val( r, 'id' ),
					fixed: val( r, 'fixed' ) || '0',
					percent: val( r, 'percent' ) || '0',
					of: val( r, 'of' )
				} );
			} );
			call( 'POST', '/settings', data ).then( function ( r ) {
				if ( r.check_started ) {
					return reload();
				}
				notice( form, 'Settings saved.', false );
			}, function ( e ) {
				notice( form, message( e ), true );
				if ( e && e.data && e.data.field ) {
					fail( e.data.field );
				}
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
