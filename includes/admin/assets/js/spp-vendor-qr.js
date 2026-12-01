/**
 * Split Pay — vendor QR renderer (3.8.0).
 *
 * Draws an SVG QR code for each .spp-vendor-qr[data-spp-qr-url] container
 * using the bundled MIT qrcode-generator library (spp-qrcode-lib.js) and
 * wires the "Download QR code (SVG)" button. Everything happens in the
 * browser — no external services are contacted.
 */
( function () {
	'use strict';

	function renderOne( el ) {
		var url = el.getAttribute( 'data-spp-qr-url' );
		var target = el.querySelector( '.spp-vendor-qr__code' );
		if ( ! url || ! target || typeof window.qrcode !== 'function' ) {
			return;
		}

		// Type 0 = auto-size, error correction M (15%) — comfortable for
		// product permalinks while staying easily scannable when printed.
		var qr = window.qrcode( 0, 'M' );
		qr.addData( url );
		qr.make();
		target.innerHTML = qr.createSvgTag( { cellSize: 5, margin: 4, scalable: true } );

		var btn = el.querySelector( '.spp-vendor-qr__download' );
		if ( btn ) {
			btn.addEventListener( 'click', function () {
				var svg = target.innerHTML;
				if ( ! svg ) {
					return;
				}
				var blob = new Blob( [ svg ], { type: 'image/svg+xml;charset=utf-8' } );
				var a = document.createElement( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = 'split-pay-qr-code.svg';
				document.body.appendChild( a );
				a.click();
				document.body.removeChild( a );
				URL.revokeObjectURL( a.href );
			} );
		}
	}

	function init() {
		var nodes = document.querySelectorAll( '.spp-vendor-qr[data-spp-qr-url]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			renderOne( nodes[ i ] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
