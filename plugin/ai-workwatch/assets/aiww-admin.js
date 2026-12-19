/* AI WorkWatch admin: live refresh of the dashboard figures and chart tooltips. */
( function () {
	'use strict';
	var cfg = window.AIWW_LIVE || {};
	var live = document.querySelectorAll( '.aiww-live' );

	function get( obj, path ) {
		return path.split( '.' ).reduce( function ( o, k ) {
			return o && o[ k ] !== undefined ? o[ k ] : undefined;
		}, obj );
	}
	function money( v ) {
		v = Number( v );
		return v >= 1 ? v.toFixed( 2 ) : v.toFixed( 4 );
	}
	function text( el, v ) {
		if ( v === undefined || v === null ) {
			return;
		}
		if ( String( el.textContent ) !== String( v ) ) {
			el.textContent = v;
		}
	}
	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s;
		return d.innerHTML;
	}

	function render( d ) {
		document.querySelectorAll( '[data-live]' ).forEach( function ( el ) {
			var key = el.getAttribute( 'data-live' );
			var v = get( d, key );
			if ( /^costs\.|^account\.balance/.test( key ) && v !== undefined && v !== null ) {
				v = key === 'account.balance' ? Number( v ).toFixed( 2 ) : money( v );
			}
			text( el, v );
		} );
		var list = document.getElementById( 'aiww-activity' );
		if ( list && d.activity ) {
			var seen = {};
			list.querySelectorAll( 'li' ).forEach( function ( li ) {
				seen[ li.getAttribute( 'data-k' ) || li.textContent.replace( /\d+ \w+ ago$/, '' ) ] = 1;
			} );
			list.innerHTML = d.activity.map( function ( a ) {
				var k = a.type + a.text;
				return '<li data-k="' + esc( k ) + '" class="is-' + ( a.state || 'plain' ) + ( seen[ k ] || ! Object.keys( seen ).length ? '' : ' is-new' ) + '">' +
					'<span class="aiww-feed-type">' + esc( a.type ) + '</span><span class="aiww-feed-text">' + esc( a.text ) +
					'</span><time title="' + esc( a.when ) + '">' + esc( a.ago ) + '</time></li>';
			} ).join( '' );
		}
		live.forEach( function ( l ) {
			l.classList.remove( 'is-stale' );
		} );
	}

	function poll() {
		if ( ! cfg.url || document.hidden ) {
			return;
		}
		fetch( cfg.url, { headers: { 'X-WP-Nonce': cfg.nonce }, credentials: 'same-origin' } )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( r.status );
				}
				return r.json();
			} )
			.then( render )
			.catch( function () {
				live.forEach( function ( l ) {
					l.classList.add( 'is-stale' );
				} );
			} );
	}
	if ( document.querySelector( '[data-live]' ) ) {
		poll();
		setInterval( poll, ( cfg.every || 30 ) * 1000 );
		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden ) {
				poll();
			}
		} );
	}

	/* Chart tooltip: hover or keyboard focus on a day column. */
	document.querySelectorAll( '.aiww-chart-wrap' ).forEach( function ( wrap ) {
		var tip = wrap.querySelector( '.aiww-tip' );
		function show( g ) {
			var box = g.getBoundingClientRect();
			var w = wrap.getBoundingClientRect();
			var mark = g.querySelector( '.mark' ) || g.querySelector( '.hit' );
			var mb = mark.getBoundingClientRect();
			tip.textContent = g.getAttribute( 'data-tip' );
			tip.style.left = ( box.left - w.left + box.width / 2 ) + 'px';
			tip.style.top = ( ( g.querySelector( '.mark' ) ? mb.top : box.bottom - 20 ) - w.top ) + 'px';
			tip.hidden = false;
		}
		wrap.querySelectorAll( '.bar' ).forEach( function ( g ) {
			g.addEventListener( 'pointerenter', function () {
				show( g );
			} );
			g.addEventListener( 'focus', function () {
				show( g );
			} );
			g.addEventListener( 'pointerleave', function () {
				tip.hidden = true;
			} );
			g.addEventListener( 'blur', function () {
				tip.hidden = true;
			} );
		} );
	} );
}() );
