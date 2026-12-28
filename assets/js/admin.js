/* CryptoDAX settings screen: secret field buttons and API check panel. */
( function () {
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.cryptodax-generate, .cryptodax-copy' );
		if ( ! btn ) { return; }
		var input = document.getElementById( btn.getAttribute( 'data-target' ) );
		var copy  = btn.parentNode.querySelector( '.cryptodax-copy' );
		if ( btn.classList.contains( 'cryptodax-generate' ) ) {
			var bytes = new Uint8Array( 32 );
			window.crypto.getRandomValues( bytes );
			input.value = Array.prototype.map.call( bytes, function ( b ) { return ( '0' + b.toString( 16 ) ).slice( -2 ); } ).join( '' );
			input.type = 'text';
			if ( copy ) { copy.disabled = false; }
			var save = document.querySelector( '.woocommerce-save-button' );
			if ( save ) { save.disabled = false; }
		} else if ( input.value ) {
			navigator.clipboard.writeText( input.value ).then( function () {
				var label = btn.textContent;
				btn.textContent = cryptodaxAdmin.i18n.copied;
				setTimeout( function () { btn.textContent = label; }, 1500 );
			} );
		}
	} );
	document.addEventListener( 'input', function ( e ) {
		if ( ! e.target.matches( 'input[type=password], input[type=text]' ) ) { return; }
		var copy = e.target.parentNode.querySelector( '.cryptodax-copy' );
		if ( copy ) { copy.disabled = ! e.target.value; }
	} );
} )();

( function () {
	var ajaxUrl = cryptodaxAdmin.ajaxUrl;
	var nonce   = cryptodaxAdmin.nonce;
	var i18n    = cryptodaxAdmin.i18n;
	var icons = { ok: '✔', warn: '⚠', fail: '✖', info: 'ℹ' };
	var out   = document.getElementById( 'cryptodax-check-result' );
	var spin  = document.getElementById( 'cryptodax-check-spinner' );
	if ( ! out ) { return; }
	var btns  = [ document.getElementById( 'cryptodax-run-check' ), document.getElementById( 'cryptodax-test-invoice' ) ];

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML.replace( /"/g, '&quot;' );
	}
	function busy( on ) {
		spin.classList.toggle( 'is-active', on );
		btns.forEach( function ( b ) { b.disabled = on; } );
	}
	function post( action ) {
		var body = new URLSearchParams( { action: action, nonce: nonce } );
		return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } );
	}

	btns[0].addEventListener( 'click', function () {
		busy( true );
		out.innerHTML = '';
		post( 'cryptodax_api_check' ).then( function ( res ) {
			if ( ! res.success ) { throw new Error( ( res.data && res.data.message ) || i18n.failed ); }
			var n = { ok: 0, warn: 0, fail: 0, info: 0 };
			var rows = res.data.checks.map( function ( c ) {
				n[ c.status ]++;
				return '<tr><td class="cdx-icon cdx-' + c.status + '">' + icons[ c.status ] + '</td>' +
					'<td class="cdx-label">' + esc( c.label ) + '</td><td>' + esc( c.detail ) + '</td></tr>';
			} ).join( '' );
			var sum = i18n.summary.replace( '%1$s', n.ok ).replace( '%2$s', n.warn ).replace( '%3$s', n.fail );
			out.innerHTML = '<p><strong class="' + ( n.fail ? 'cdx-fail' : ( n.warn ? 'cdx-warn' : 'cdx-ok' ) ) + '">' + esc( sum ) + '</strong></p><table>' + rows + '</table>';
		} ).catch( function ( e ) {
			out.innerHTML = '<div class="cdx-box fail">' + esc( i18n.failed + ': ' + e.message ) + '</div>';
		} ).finally( function () { busy( false ); } );
	} );

	btns[1].addEventListener( 'click', function () {
		if ( ! window.confirm( i18n.confirm ) ) { return; }
		busy( true );
		out.innerHTML = '';
		post( 'cryptodax_test_invoice' ).then( function ( res ) {
			var d = res.data || {};
			if ( ! res.success ) {
				out.innerHTML = '<div class="cdx-box fail"><strong class="cdx-fail">' + esc( i18n.refused ) +
					( d.code ? ' (HTTP ' + esc( d.code ) + ')' : '' ) + ':</strong> ' + esc( d.message ) +
					( d.hint ? '<br>' + esc( d.hint ) : '' ) + '</div>';
				return;
			}
			out.innerHTML = '<div class="cdx-box ok"><strong class="cdx-ok">' + esc( i18n.created ) + '</strong><br>' +
				esc( i18n.invoice ) + ': <code>' + esc( d.invoice_id ) + '</code> (' + esc( d.reference ) + ')<br>' +
				esc( i18n.page ) + ': <a href="' + esc( d.checkout ) + '" target="_blank" rel="noopener noreferrer">' + esc( d.checkout ) + '</a><br>' +
				( d.read_ok ? esc( i18n.status ) + ': <strong>' + esc( d.status ) + '</strong>' : '<span class="cdx-warn">' + esc( i18n.notread ) + ' ' + esc( d.status ) + '</span>' ) +
				'</div>';
		} ).catch( function ( e ) {
			out.innerHTML = '<div class="cdx-box fail">' + esc( i18n.failed + ': ' + e.message ) + '</div>';
		} ).finally( function () { busy( false ); } );
	} );
} )();
