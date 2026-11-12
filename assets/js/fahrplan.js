/**
 * Bildungsfahrplan – Linienansicht.
 *
 *   Ortsfilter     zeigt in allen Abfahrtstafeln nur Termine eines
 *                  Bildungszentrums (data-ort an jeder Terminzeile).
 *   Alle Termine   klappt die über das Limit hinaus gerenderten Termine auf.
 *
 * Ohne Skript bleibt die Seite vollständig lesbar: Es fehlen nur Filter
 * und das Aufklappen der weiteren Termine.
 */
( function () {
	'use strict';

	document.querySelectorAll( '[data-bil-fahrplan]' ).forEach( function ( wurzel ) {
		var auswahl = wurzel.querySelector( '[data-bil-ort]' );

		wurzel.addEventListener( 'click', function ( e ) {
			var knopf = e.target.closest( '[data-bil-mehr]' );
			if ( ! knopf ) {
				return;
			}
			var tafel = knopf.closest( '.bil-tafel' );
			tafel.classList.add( 'ist-alle' );
			knopf.hidden = true;
		} );

		if ( ! auswahl ) {
			return;
		}

		auswahl.addEventListener( 'change', function () {
			var ort = auswahl.value;
			wurzel.querySelectorAll( '.bil-tafel' ).forEach( function ( tafel ) {
				var treffer = 0;
				tafel.querySelectorAll( '.bil-termin' ).forEach( function ( z ) {
					var passt = ort === '' || z.getAttribute( 'data-ort' ) === ort;
					z.hidden = ! passt;
					if ( passt ) {
						treffer++;
					}
				} );
				// Beim Filtern alle passenden zeigen – sonst verschwänden
				// Treffer hinter dem Limit der ersten vier Zeilen.
				tafel.classList.toggle( 'ist-alle', ort !== '' );
				var mehr = tafel.querySelector( '[data-bil-mehr]' );
				if ( mehr ) {
					mehr.hidden = ort !== '';
				}
				var leer = tafel.querySelector( '.bil-tafel__leer' );
				if ( leer ) {
					leer.hidden = treffer > 0;
				}
				var info = tafel.querySelector( '[data-bil-anzahl]' );
				if ( info ) {
					if ( ! info.hasAttribute( 'data-bil-text' ) ) {
						info.setAttribute( 'data-bil-text', info.textContent );
					}
					info.textContent = ort === ''
						? info.getAttribute( 'data-bil-text' )
						: treffer + ( treffer === 1 ? ' Termin' : ' Termine' ) + ' in ' + ort;
				}
			} );
		} );
	} );
} )();
