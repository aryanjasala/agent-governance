/**
 * Axle shared screen helpers. Loaded by AxleUi::enqueue().
 * window.axleUi.relativeTime( date ): "just now", "5 minutes ago", "in 2 hours"
 *   (lower case, so it reads well mid-sentence). date: a Date, a Unix timestamp
 *   in seconds or milliseconds, or an ISO string; a string without a zone is read as UTC.
 * window.axleUi.speak( text ): announces a live result to screen readers.
 * window.axleUi.breakCode( root ): lets long .axle-code values (paths, addresses,
 *   hook names) wrap between their parts, after / . ? & = - _ . Runs on load;
 *   call it again for .axle-code added later.
 * Generated from _dev/repo-template. Do not edit it in a plugin.
 */
( function () {
	// An older copy from another Axle plugin may have loaded first, without breakCode.
	if ( window.axleUi && window.axleUi.breakCode ) {
		return;
	}

	var l10n = window.axleUiL10n || { justNow: 'just now' };
	var units = [
		[ 'year', 31536000 ],
		[ 'month', 2592000 ],
		[ 'week', 604800 ],
		[ 'day', 86400 ],
		[ 'hour', 3600 ],
		[ 'minute', 60 ],
	];

	function toTime( date ) {
		if ( date instanceof Date ) {
			return date.getTime();
		}
		if ( 'number' === typeof date ) {
			return date < 1e12 ? date * 1000 : date;
		}
		var text = String( date || '' );
		if ( /^\d+$/.test( text ) ) {
			return toTime( Number( text ) );
		}
		if ( text && ! /(Z|[+-]\d\d:?\d\d)$/.test( text ) ) {
			text = text.replace( ' ', 'T' ) + 'Z';
		}
		return Date.parse( text );
	}

	function relativeTime( date ) {
		var time = toTime( date );
		if ( isNaN( time ) ) {
			return '';
		}
		var diff = ( time - Date.now() ) / 1000;
		var abs = Math.abs( diff );
		if ( abs < 60 ) {
			return l10n.justNow;
		}
		for ( var i = 0; i < units.length; i++ ) {
			if ( abs >= units[ i ][ 1 ] ) {
				var value = Math.round( diff / units[ i ][ 1 ] );
				try {
					return new Intl.RelativeTimeFormat( document.documentElement.lang || undefined, { numeric: 'always' } ).format( value, units[ i ][ 0 ] );
				} catch ( error ) {
					var count = Math.abs( value ) + ' ' + units[ i ][ 0 ] + ( 1 === Math.abs( value ) ? '' : 's' );
					return value < 0 ? count + ' ago' : 'in ' + count;
				}
			}
		}
		return l10n.justNow;
	}

	function speak( text ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( String( text ) );
		}
	}

	var SEPARATORS = '/.?&=-_';

	function isSeparator( character ) {
		return -1 !== SEPARATORS.indexOf( character );
	}

	// Adds <wbr> after each separator that is followed by more of the value. It adds no
	// text, so copying the value gives the same characters.
	function breakText( node ) {
		var text = node.nodeValue;
		var fragment = document.createDocumentFragment();
		var start = 0;

		for ( var i = 1; i < text.length - 1; i++ ) {
			if ( isSeparator( text.charAt( i ) ) && ! isSeparator( text.charAt( i + 1 ) ) && ! /\s/.test( text.charAt( i + 1 ) ) ) {
				fragment.appendChild( document.createTextNode( text.slice( start, i + 1 ) ) );
				fragment.appendChild( document.createElement( 'wbr' ) );
				start = i + 1;
			}
		}

		if ( 0 === start ) {
			return;
		}

		fragment.appendChild( document.createTextNode( text.slice( start ) ) );
		node.parentNode.replaceChild( fragment, node );
	}

	function breakCode( root ) {
		var scope = root && root.querySelectorAll ? root : document;

		Array.prototype.forEach.call( scope.querySelectorAll( '.axle-code' ), function ( code ) {
			if ( code.hasAttribute( 'data-axle-breaks' ) ) {
				return;
			}
			code.setAttribute( 'data-axle-breaks', '' );

			var walker = document.createTreeWalker( code, window.NodeFilter.SHOW_TEXT );
			var nodes = [];
			while ( walker.nextNode() ) {
				nodes.push( walker.currentNode );
			}
			nodes.forEach( breakText );
		} );
	}

	window.axleUi = Object.assign( window.axleUi || {}, { relativeTime: relativeTime, speak: speak, breakCode: breakCode } );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			breakCode();
		} );
	} else {
		breakCode();
	}
}() );
