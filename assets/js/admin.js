/**
 * NordicSearch admin script: copy support info, search check, migration self-test.
 * Vanilla JS, no external requests except the store's own endpoints (and, for the search check, the competitor's
 * public endpoint on the same site, called from this browser).
 */
( function () {
	'use strict';
	var D = window.nordicsearchAdmin || {};

	function copyText( text, done ) {
		function fallback() {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			try { document.execCommand( 'copy' ); } catch ( e ) { /* ignore */ }
			document.body.removeChild( ta );
			done();
		}
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, fallback );
		} else {
			fallback();
		}
	}

	var copyBtn = document.getElementById( 'nordicsearch-copy-support' );
	if ( copyBtn ) {
		copyBtn.addEventListener( 'click', function () {
			var ta = document.getElementById( copyBtn.getAttribute( 'data-target' ) );
			if ( ! ta ) { return; }
			var label = copyBtn.textContent;
			copyText( ta.value, function () {
				copyBtn.textContent = copyBtn.getAttribute( 'data-done' ) || 'OK';
				setTimeout( function () { copyBtn.textContent = label; }, 1800 );
			} );
		} );
	}

	// ------------------------------------------------------------------ search check (F1)

	var C = D.check;
	var runBtn = document.getElementById( 'nordicsearch-check-run' );

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		if ( text !== undefined && text !== null ) { e.textContent = text; }
		return e;
	}

	function fmt( s ) {
		var a = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( s ).replace( /%(\d+\$)?[ds]/g, function ( m, pos ) {
			var idx = pos ? parseInt( pos, 10 ) - 1 : i++;
			return a[ idx ];
		} );
	}

	/** HTML (from a price field) to plain text: never inserted as markup. */
	function plain( html ) {
		if ( ! html ) { return ''; }
		var doc = new DOMParser().parseFromString( String( html ), 'text/html' );
		return ( doc.body.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	function safeImg( url ) {
		return typeof url === 'string' && /^(https?:)?\/\//i.test( url ) || ( typeof url === 'string' && url.charAt( 0 ) === '/' ) ? url : '';
	}

	function fetchJson( url, opts ) {
		return fetch( url, opts ).then( function ( r ) {
			if ( ! r.ok ) { throw new Error( 'HTTP ' + r.status ); }
			return r.json();
		} );
	}

	/** The competitor's public endpoint, called from this browser (same site, same cookies as any visitor except login). */
	function askCompetitor( q ) {
		var ep = C.endpoint;
		if ( ! ep ) { return Promise.resolve( null ); }
		var url = ep.url.replace( '{q}', encodeURIComponent( q ) );
		if ( ep.kind === 'aws' ) {
			var body = new URLSearchParams( { action: 'aws_action', keyword: q, typedata: 'json', aws_page: '', aws_tax: '' } );
			return fetchJson( ep.url.split( '?' )[0], { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( d ) {
				var items = [];
				( d && d.products || [] ).forEach( function ( p ) {
					items.push( { name: plain( p.title ), price: plain( p.f_price || p.price ), image: p.image || '' } );
				} );
				return { total: items.length, items: items.slice( 0, 5 ) };
			} );
		}
		return fetchJson( url, { credentials: 'same-origin', headers: { Accept: 'application/json' } } ).then( function ( d ) {
			var items = [];
			if ( ep.kind === 'fibo' ) {
				( d && d.suggestions || [] ).forEach( function ( x ) {
					if ( x.type === 'product' ) {
						var img = '';
						var m = /src=["']([^"']+)["']/i.exec( x.thumb_html || '' );
						if ( m ) { img = m[ 1 ]; }
						items.push( { name: plain( x.value ), price: plain( x.price ), image: img } );
					}
				} );
				return { total: items.length, items: items.slice( 0, 5 ) };
			}
			( Array.isArray( d ) ? d : [] ).forEach( function ( p ) {
				items.push( {
					name: plain( p.name ),
					price: plain( p.price_html || '' ),
					image: p.images && p.images[ 0 ] ? p.images[ 0 ].thumbnail || p.images[ 0 ].src : ''
				} );
			} );
			return { total: items.length, items: items.slice( 0, 5 ) };
		} );
	}

	/** NordicSearch through its own REST route: preview=1 (admin and nonce only): never counted in the statistics. */
	function askNordic( q ) {
		var url = C.ns + '?preview=1&limit=5&q=' + encodeURIComponent( q );
		return fetchJson( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': D.nonce } } ).then( function ( d ) {
			if ( d.status === 'skipped' ) { return { skipped: true, total: 0, items: [] }; }
			var items = ( d.results || [] ).slice( 0, 5 ).map( function ( r ) {
				return { name: plain( r.name ), price: plain( r.price_html ), image: r.image || '' };
			} );
			return { total: d.total || 0, items: items, fallback: d.status === 'fallback' };
		} );
	}

	function marks() {
		try { return JSON.parse( window.localStorage.getItem( 'nordicsearch_check_marks' ) || '{}' ); } catch ( e ) { return {}; }
	}
	function setMark( q, v ) {
		var m = marks();
		m[ q ] = v;
		try { window.localStorage.setItem( 'nordicsearch_check_marks', JSON.stringify( m ) ); } catch ( e ) { /* ignore */ }
	}

	function listBox( title, res, failed ) {
		var box = el( 'div', 'ns-check-col' );
		box.appendChild( el( 'strong', '', title ) );
		if ( failed ) {
			box.appendChild( el( 'p', 'description', C.i18n.failed ) );
			return box;
		}
		if ( ! res ) { return box; }
		box.appendChild( el( 'div', 'description', res.total > 0 ? fmt( C.i18n.results, res.total ) : C.i18n.noResults ) );
		var ul = el( 'ul', 'ns-check-list' );
		res.items.forEach( function ( it ) {
			var li = el( 'li' );
			var src = safeImg( it.image );
			if ( src ) {
				var im = el( 'img' );
				im.src = src;
				im.alt = '';
				im.width = 32;
				im.height = 32;
				li.appendChild( im );
			}
			li.appendChild( el( 'span', 'ns-check-name', it.name ) );
			if ( it.price ) { li.appendChild( el( 'span', 'ns-check-price', it.price ) ); }
			ul.appendChild( li );
		} );
		box.appendChild( ul );
		return box;
	}

	function runCheck() {
		var out = document.getElementById( 'nordicsearch-check-out' );
		var src = Array.prototype.slice.call( document.querySelectorAll( '.ns-check-src:checked' ) ).map( function ( c ) { return c.value; } );
		var typed = ( document.getElementById( 'nordicsearch-check-typed' ) || {} ).value || '';
		var both = document.getElementById( 'nordicsearch-check-both' );
		both = !! ( both && both.checked );
		out.textContent = '';
		if ( ! src.length ) { out.appendChild( el( 'p', '', C.i18n.nothing ) ); return; }
		out.appendChild( el( 'p', '', C.i18n.running ) );
		runBtn.disabled = true;
		fetchJson( C.queries, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': D.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify( { sources: src, typed: typed } )
		} ).then( function ( plan ) {
			var rows = [];
			var chain = Promise.resolve();
			plan.queries.forEach( function ( it ) {
				chain = chain.then( function () {
					// FiboSearch's own saved searches: with FiboSearch statistics on, only NordicSearch is asked.
					var askComp = ! ( it.source === 'fibo' && ! both );
					var comp = askComp ? askCompetitor( it.q ).then( function ( r ) { return { r: r }; }, function () { return { err: true }; } ) : Promise.resolve( { r: it.source === 'fibo' ? { total: 0, items: [] } : null, assumed: true } );
					var ns = askNordic( it.q ).then( function ( r ) { return { r: r }; }, function () { return { err: true }; } );
					return Promise.all( [ comp, ns ] ).then( function ( pair ) {
						rows.push( { it: it, comp: pair[ 0 ], ns: pair[ 1 ] } );
					} );
				} );
			} );
			return chain.then( function () { return { plan: plan, rows: rows }; } );
		} ).then( function ( res ) {
			out.textContent = '';
			var zero = 0;
			var zeroFound = 0;
			var counted = 0;
			res.rows.forEach( function ( x ) {
				if ( x.comp.r && ! x.comp.err ) {
					++counted;
					if ( x.comp.r.total === 0 ) {
						++zero;
						if ( x.ns.r && x.ns.r.total > 0 ) { ++zeroFound; }
					}
				}
			} );
			out.appendChild( el( 'p', 'ns-check-summary', fmt( C.i18n.summary, zero, counted, C.engine.name, zeroFound ) ) );
			if ( res.plan.skipped > 0 ) { out.appendChild( el( 'p', 'description', fmt( C.i18n.skipped, res.plan.skipped ) ) ); }
			var m = marks();
			res.rows.forEach( function ( x ) {
				var row = el( 'div', 'ns-check-row' );
				var h = el( 'h4', '', x.it.q );
				var tag = x.it.source === 'cats' ? C.i18n.testdata : ( x.it.source === 'fibo' ? C.i18n.fibo : C.i18n.typed );
				h.appendChild( el( 'span', 'ns-check-tag', tag ) );
				row.appendChild( h );
				var cols = el( 'div', 'ns-check-cols' );
				cols.appendChild( listBox( C.engine.name, x.comp.r, x.comp.err ) );
				var nsBox = listBox( 'NordicSearch', x.ns.r, x.ns.err );
				var bar = el( 'div', 'ns-check-mark' );
				[ [ 1, C.i18n.relevant ], [ 0, C.i18n.notRelevant ] ].forEach( function ( o ) {
					var b = el( 'button', 'button button-small', o[ 1 ] );
					b.type = 'button';
					b.setAttribute( 'aria-pressed', m[ x.it.q ] === o[ 0 ] ? 'true' : 'false' );
					b.addEventListener( 'click', function () {
						setMark( x.it.q, o[ 0 ] );
						Array.prototype.forEach.call( bar.querySelectorAll( 'button' ), function ( bb ) { bb.setAttribute( 'aria-pressed', 'false' ); } );
						b.setAttribute( 'aria-pressed', 'true' );
					} );
					bar.appendChild( b );
				} );
				nsBox.appendChild( bar );
				cols.appendChild( nsBox );
				row.appendChild( cols );
				out.appendChild( row );
			} );
			out.appendChild( el( 'p', 'description', C.i18n.marked ) );
		} ).catch( function () {
			out.textContent = '';
			out.appendChild( el( 'p', 'notice notice-error', C.i18n.failed ) );
		} ).then( function () { runBtn.disabled = false; } );
	}

	if ( runBtn && C ) { runBtn.addEventListener( 'click', runCheck ); }

	// ------------------------------------------------------------------ migration self-test (M8)

	var M = D.migration;
	var stOut = document.getElementById( 'nordicsearch-selftest-out' );
	if ( M && M.run && stOut ) {
		stOut.textContent = M.i18n.run;
		// The pages as a visitor gets them: no login, no cache-buster. Our field must be on at least one of them, and no
		// page may still show FiboSearch's markup (a stale cache).
		var urls = ( M.urls && M.urls.length ) ? M.urls : [ D.homeUrl ];
		Promise.all( urls.map( function ( u ) {
			return fetch( u, { credentials: 'omit' } ).then( function ( r ) {
				return r.text().then( function ( html ) {
					return { code: r.status, found: html.indexOf( 'data-nordicsearch' ) !== -1, stale: html.indexOf( 'dgwt-wcas' ) !== -1 };
				} );
			} ).catch( function () {
				return { code: 0, found: false, stale: false };
			} );
		} ) ).then( function ( list ) {
			var res = {
				code: list.every( function ( x ) { return x.code === 200; } ) ? 200 : 0,
				found: list.some( function ( x ) { return x.found; } ),
				stale: list.some( function ( x ) { return x.stale; } )
			};
			stOut.textContent = res.found && !res.stale && res.code === 200 ? M.i18n.ok : M.i18n.failed;
			return fetch( M.selftest, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': D.nonce, 'Content-Type': 'application/json' },
				body: JSON.stringify( res )
			} ).catch( function () {} );
		} );
	}

	window.nordicsearchAdminTools = { copyText: copyText, data: D };
}() );
