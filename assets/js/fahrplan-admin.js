/**
 * Bildungswege – Kasten-Editor auf der Bearbeiten-Seite eines Weges.
 *
 * Die Eingabefelder tragen keine name-Attribute. Beim Speichern sammelt dieses
 * Skript alle Kästen in EIN verstecktes JSON-Feld (bil_haltestellen_json), damit
 * auch große Wege unter PHPs max_input_vars bleiben.
 *
 * Bleibt das Feld leer (Skript nicht geladen), ändert der Server nichts an
 * den Kästen.
 */
( function () {
	'use strict';

	var liste = document.getElementById( 'bil-kaesten' );
	var feld = document.getElementById( 'bil-haltestellen-json' );
	var vorlage = document.getElementById( 'bil-kasten-vorlage' );
	if ( ! liste || ! feld ) {
		return;
	}

	function wert( wurzel, f ) {
		var el = wurzel.querySelector( '[data-f="' + f + '"]' );
		if ( ! el ) {
			return '';
		}
		return el.type === 'checkbox' ? el.checked : el.value;
	}

	function sammeln() {
		var out = [];
		liste.querySelectorAll( '.bil-kasten-form' ).forEach( function ( k ) {
			out.push( {
				id: wert( k, 'id' ),
				name: wert( k, 'name' ),
				stufe: parseInt( wert( k, 'stufe' ), 10 ) || 1,
				art: wert( k, 'art' ),
				regional: wert( k, 'regional' ),
				pflicht: wert( k, 'pflicht' ),
				punkte: wert( k, 'punkte' ),
				titel: wert( k, 'titel' ),
				fragen: wert( k, 'fragen' )
			} );
		} );
		return out;
	}

	/** Nächste freie ID: Buchstabe der vorhandenen IDs + höchste Nummer + 1. */
	function naechsteId() {
		var max = 0;
		var buchstabe = 'K';
		liste.querySelectorAll( '[data-f="id"]' ).forEach( function ( el ) {
			var m = /^([A-Z]+)(\d+)$/i.exec( el.value.trim() );
			if ( m ) {
				buchstabe = m[ 1 ].toUpperCase();
				max = Math.max( max, parseInt( m[ 2 ], 10 ) );
			}
		} );
		var n = String( max + 1 );
		return buchstabe + ( n.length < 2 ? '0' + n : n );
	}

	liste.addEventListener( 'click', function ( e ) {
		var knopf = e.target.closest( 'button' );
		var kasten = knopf ? knopf.closest( '.bil-kasten-form' ) : null;
		if ( ! kasten ) {
			return;
		}
		if ( knopf.classList.contains( 'bil-loeschen' ) ) {
			var name = wert( kasten, 'name' ) || wert( kasten, 'id' );
			if ( window.confirm( 'Kasten „' + name + '“ entfernen? Wirksam erst beim Speichern.' ) ) {
				kasten.remove();
			}
		} else if ( knopf.classList.contains( 'bil-hoch' ) && kasten.previousElementSibling ) {
			liste.insertBefore( kasten, kasten.previousElementSibling );
		} else if ( knopf.classList.contains( 'bil-runter' ) && kasten.nextElementSibling ) {
			liste.insertBefore( kasten.nextElementSibling, kasten );
		}
	} );

	// Farbe des Rahmens folgt der Art.
	liste.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '[data-f="art"]' ) ) {
			var k = e.target.closest( '.bil-kasten-form' );
			k.className = k.className.replace( /\bbil-art--\S+/, '' ).trim() + ' bil-art--' + e.target.value;
		}
	} );

	var neu = document.getElementById( 'bil-kasten-neu' );
	if ( neu && vorlage ) {
		neu.addEventListener( 'click', function () {
			var frag = vorlage.content.cloneNode( true );
			var id = frag.querySelector( '[data-f="id"]' );
			if ( id ) {
				id.value = naechsteId();
			}
			liste.appendChild( frag );
			var name = liste.lastElementChild.querySelector( '[data-f="name"]' );
			if ( name ) {
				name.focus();
			}
		} );
	}

	if ( feld.form ) {
		feld.form.addEventListener( 'submit', function () {
			feld.value = JSON.stringify( sammeln() );
		} );
	}
} )();
