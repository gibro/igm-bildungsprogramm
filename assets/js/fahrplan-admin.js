/**
 * Bildungsfahrplan – Haltestellen-Editor auf der Bearbeiten-Seite einer Linie.
 *
 * Die Eingabefelder tragen keine name-Attribute. Beim Speichern sammelt dieses
 * Skript alle Haltestellen in EIN verstecktes JSON-Feld (bil_haltestellen_json).
 * Grund: rund hundert Haltestellen mal fünfzehn Felder lägen über PHPs
 * max_input_vars (Standard 1000) – PHP würde den Rest stillschweigend kappen.
 *
 * Bleibt das Feld leer (Skript nicht geladen), ändert der Server nichts an
 * den Haltestellen.
 */
( function () {
	'use strict';

	var tabelle = document.getElementById( 'bil-hs-tabelle' );
	var feld = document.getElementById( 'bil-haltestellen-json' );
	var vorlage = document.getElementById( 'bil-hs-vorlage' );
	if ( ! tabelle || ! feld ) {
		return;
	}
	var tbody = tabelle.tBodies[ 0 ];
	var form = feld.form;

	/** Die Fragenzeile gehört immer direkt unter ihre Haltestelle. */
	function fragenZeile( zeile ) {
		var n = zeile.nextElementSibling;
		return n && n.classList.contains( 'bil-hs-fragen' ) ? n : null;
	}

	function wert( wurzel, f ) {
		var el = wurzel.querySelector( '[data-f="' + f + '"]' );
		if ( ! el ) {
			return '';
		}
		return el.type === 'checkbox' ? el.checked : el.value;
	}

	function sammeln() {
		var liste = [];
		tbody.querySelectorAll( 'tr.bil-hs' ).forEach( function ( z ) {
			var fz = fragenZeile( z );
			var praxis = [];
			if ( fz ) {
				var fragen = fz.querySelectorAll( '[data-f="praxis_frage"]' );
				var bezuege = fz.querySelectorAll( '[data-f="praxis_bezug"]' );
				fragen.forEach( function ( el, i ) {
					if ( el.value.trim() !== '' ) {
						praxis.push( { frage: el.value, bezug: bezuege[ i ] ? bezuege[ i ].value : '' } );
					}
				} );
			}
			liste.push( {
				id: wert( z, 'id' ),
				abschnitt: wert( z, 'abschnitt' ),
				stufe: parseInt( wert( z, 'stufe' ), 10 ) || 0,
				art: wert( z, 'art' ),
				name: wert( z, 'name' ),
				titel: wert( z, 'titel' ),
				nach: wert( z, 'nach' ),
				themen_hash: z.getAttribute( 'data-hash' ) || '',
				hinweis: fz ? wert( fz, 'hinweis' ) : '',
				besucht: fz ? wert( fz, 'besucht' ) : '',
				geprueft: fz ? wert( fz, 'geprueft' ) : false,
				fragen: { einstieg: fz ? wert( fz, 'einstieg' ) : '', praxis: praxis }
			} );
		} );
		return liste;
	}

	/** Nächste freie ID: höchste H-Nummer + 1. Gilt nur für diese Linie; doppelte meldet die Prüfliste. */
	function naechsteId() {
		var max = 0;
		tbody.querySelectorAll( '[data-f="id"]' ).forEach( function ( el ) {
			var m = /^H(\d+)$/i.exec( el.value.trim() );
			if ( m ) {
				max = Math.max( max, parseInt( m[ 1 ], 10 ) );
			}
		} );
		var n = String( max + 1 );
		return 'H' + ( n.length < 2 ? '0' + n : n );
	}

	tabelle.addEventListener( 'click', function ( e ) {
		var knopf = e.target.closest( 'button' );
		if ( ! knopf ) {
			return;
		}
		var zeile = knopf.closest( 'tr' );
		if ( zeile && zeile.classList.contains( 'bil-hs-fragen' ) ) {
			return;
		}
		var fz = zeile ? fragenZeile( zeile ) : null;

		if ( knopf.classList.contains( 'bil-fragen-auf' ) && fz ) {
			fz.hidden = ! fz.hidden;
			knopf.setAttribute( 'aria-expanded', fz.hidden ? 'false' : 'true' );
		} else if ( knopf.classList.contains( 'bil-loeschen' ) ) {
			var name = wert( zeile, 'name' ) || wert( zeile, 'id' );
			if ( window.confirm( 'Haltestelle „' + name + '“ entfernen? Wirksam erst beim Speichern.' ) ) {
				if ( fz ) {
					fz.remove();
				}
				zeile.remove();
			}
		} else if ( knopf.classList.contains( 'bil-hoch' ) ) {
			var vor = zeile.previousElementSibling;
			while ( vor && ! vor.classList.contains( 'bil-hs' ) ) {
				vor = vor.previousElementSibling;
			}
			if ( vor ) {
				tbody.insertBefore( zeile, vor );
				if ( fz ) {
					tbody.insertBefore( fz, vor );
				}
			}
		} else if ( knopf.classList.contains( 'bil-runter' ) ) {
			var nach = ( fz || zeile ).nextElementSibling; // nächste Haltestelle
			if ( nach ) {
				var nachFragen = fragenZeile( nach );
				var ziel = ( nachFragen || nach ).nextElementSibling;
				tbody.insertBefore( zeile, ziel );
				if ( fz ) {
					tbody.insertBefore( fz, ziel );
				}
			}
		}
	} );

	var neu = document.getElementById( 'bil-hs-neu' );
	if ( neu && vorlage ) {
		neu.addEventListener( 'click', function () {
			var frag = vorlage.content.cloneNode( true );
			var idFeld = frag.querySelector( '[data-f="id"]' );
			if ( idFeld ) {
				idFeld.value = naechsteId();
			}
			tbody.appendChild( frag );
			var letzte = tbody.querySelectorAll( 'tr.bil-hs' );
			var name = letzte[ letzte.length - 1 ].querySelector( '[data-f="name"]' );
			if ( name ) {
				name.focus();
			}
		} );
	}

	if ( form ) {
		form.addEventListener( 'submit', function () {
			feld.value = JSON.stringify( sammeln() );
		} );
	}
} )();
