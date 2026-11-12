/**
 * Bildungsfahrplan – Linienansicht und Selbsteinschätzung.
 *
 *   Weiche         „Ich fange neu an“ → Einstieg an der ersten Haltestelle.
 *                  „Ich habe schon Vorwissen“ → Fragen in Fahrtrichtung.
 *   Stopp          Die erste Frage, die nicht beantwortet werden kann, ist der
 *                  Quereinstieg (Festlegung 12.11.2026):
 *                    Einstiegsfrage „neu für mich“, Praxisfrage „könnte ich
 *                    nicht“, Besucht-Frage „nein“. „teilweise“ öffnet die
 *                    Praxisfragen; fehlen sie, gilt „teilweise“ als Stopp.
 *   Zweigwahl      Ist die Hauptstrecke durchfahren, wählt man das Themenfeld
 *                  (Ausschuss, Aufgabe) und fährt dort weiter bis zum Stopp.
 *   Quereinstieg   Eine übersprungene Haltestelle, die eine noch offene
 *                  Haltestelle FORMAL voraussetzt, wird nicht ausgegraut,
 *                  sondern als „Quereinstieg möglich – klären“ markiert.
 *   Ortsfilter     zeigt in allen Abfahrtstafeln nur Termine eines Ortes.
 *   Alle Termine   klappt die über das Limit hinaus gerenderten Termine auf.
 *
 * Gespeichert wird nichts – weder auf dem Server noch im Browser.
 *
 * Die Ablauf-Logik (Weg) ist reine Funktion ohne DOM und wird in Node
 * getestet: tests/test-fahrplan-weg.js.
 */
( function ( global ) {
	'use strict';

	/* ================================================================
	 *  Ablauf-Logik
	 * ================================================================ */

	var SKALA_EINSTIEG = [
		{ wert: 'neu', text: 'neu für mich' },
		{ wert: 'teilweise', text: 'teilweise' },
		{ wert: 'sicher', text: 'sicher' }
	];
	var SKALA_PRAXIS = [
		{ wert: 'nicht', text: 'könnte ich nicht' },
		{ wert: 'hilfe', text: 'nur mit Hilfe' },
		{ wert: 'selbst', text: 'könnte ich selbst' },
		{ wert: 'erklaeren', text: 'könnte ich anderen erklären' }
	];
	var SKALA_BESUCHT = [
		{ wert: 'nein', text: 'nein' },
		{ wert: 'ja', text: 'ja' }
	];

	function kopie( s ) {
		return JSON.parse( JSON.stringify( s ) );
	}

	var Weg = {
		start: function ( d, modus ) {
			if ( modus === 'neu' ) {
				return { phase: 'fertig', liste: [], i: 0, k: -1, erreicht: [], besucht: [], stopp: d.haupt[ 0 ] || null, zweig: null, modus: 'neu' };
			}
			var s = { phase: 'haupt', liste: d.haupt.slice(), i: 0, k: -1, erreicht: [], besucht: [], stopp: null, zweig: null, modus: 'vorwissen' };
			if ( ! s.liste.length ) {
				s.phase = d.zweige.length ? 'wahl' : 'fertig';
			}
			return s;
		},

		frage: function ( d, s ) {
			if ( s.phase === 'fertig' ) {
				return null;
			}
			if ( s.phase === 'wahl' ) {
				var opt = d.zweige.map( function ( z ) {
					return { wert: z.id, text: z.name, hinweis: z.hinweis };
				} );
				opt.push( { wert: '', text: 'Noch keine Aufgabe – Fahrplan zeigen' } );
				return {
					typ: 'wahl',
					text: 'Die Grundlagen kennst du. Welche Aufgabe hast du im Gremium?',
					optionen: opt
				};
			}
			var h = d.halte[ s.liste[ s.i ] ];
			var basis = { halt: h, nr: s.i + 1, von: s.liste.length };
			if ( h.typ === 'besucht' ) {
				return Object.assign( basis, { typ: 'besucht', text: h.einstieg, optionen: SKALA_BESUCHT } );
			}
			if ( s.k < 0 ) {
				return Object.assign( basis, { typ: 'einstieg', text: h.einstieg, optionen: SKALA_EINSTIEG } );
			}
			return Object.assign( basis, {
				typ: 'praxis',
				text: h.praxis[ s.k ],
				praxisNr: s.k + 1,
				praxisVon: h.praxis.length,
				optionen: SKALA_PRAXIS
			} );
		},

		antwort: function ( d, alt, wert ) {
			var s = kopie( alt );
			if ( s.phase === 'fertig' ) {
				return s;
			}

			if ( s.phase === 'wahl' ) {
				var z = null;
				d.zweige.forEach( function ( x ) {
					if ( x.id === wert ) {
						z = x;
					}
				} );
				if ( ! z ) {
					s.phase = 'fertig';
					s.stopp = null;
					return s;
				}
				s.erreicht.push( z.id ); // am Umsteigebahnhof angekommen
				s.zweig = z.id;
				s.phase = 'zweig';
				s.liste = z.ids.slice();
				s.i = 0;
				s.k = -1;
				if ( ! s.liste.length ) {
					s.phase = 'fertig';
				}
				return s;
			}

			var id = s.liste[ s.i ];
			var h = d.halte[ id ];
			var stopp = function () {
				s.stopp = id;
				s.phase = 'fertig';
				return s;
			};

			if ( h.typ === 'besucht' ) {
				if ( wert !== 'ja' ) {
					return stopp();
				}
				// Wirklich besucht – damit ist auch eine formale Voraussetzung erfüllt.
				s.besucht.push( id );
				return Weg._weiter( d, s, id );
			}
			if ( s.k < 0 ) {
				if ( wert === 'sicher' ) {
					return Weg._weiter( d, s, id );
				}
				if ( wert === 'teilweise' && h.praxis.length ) {
					s.k = 0;
					return s;
				}
				return stopp();
			}
			if ( wert === 'nicht' ) {
				return stopp();
			}
			s.k++;
			return s.k >= h.praxis.length ? Weg._weiter( d, s, id ) : s;
		},

		_weiter: function ( d, s, id ) {
			s.erreicht.push( id );
			s.i++;
			s.k = -1;
			if ( s.i < s.liste.length ) {
				return s;
			}
			if ( s.phase === 'haupt' && d.zweige.length ) {
				s.phase = 'wahl';
			} else {
				s.phase = 'fertig';
				s.stopp = null;
			}
			return s;
		},

		/**
		 * Ergebnis für die Markierung der Strecke.
		 *   erreicht  kenne ich schon (ausgegraut)
		 *   quer      nur eingeschätzt (nicht besucht), aber eine offene Haltestelle
		 *             setzt sie formal voraus
		 *   stopp     Du bist hier (oder null: alles bekannt bzw. keine Wahl)
		 */
		ergebnis: function ( d, s ) {
			var erreicht = {};
			s.erreicht.forEach( function ( id ) {
				erreicht[ id ] = true;
			} );
			var besucht = {};
			( s.besucht || [] ).forEach( function ( id ) {
				besucht[ id ] = true;
			} );
			var quer = {};
			Object.keys( d.halte ).forEach( function ( yid ) {
				if ( erreicht[ yid ] ) {
					return;
				}
				( d.halte[ yid ].nach || [] ).forEach( function ( n ) {
					if ( n.formal && erreicht[ n.id ] && ! besucht[ n.id ] ) {
						quer[ n.id ] = true;
					}
				} );
			} );
			return {
				erreicht: s.erreicht.filter( function ( id ) {
					return ! quer[ id ];
				} ),
				quer: s.erreicht.filter( function ( id ) {
					return quer[ id ];
				} ),
				besucht: s.besucht || [],
				stopp: s.stopp,
				zweig: s.zweig,
				modus: s.modus
			};
		}
	};

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = Weg;
	}
	if ( typeof document === 'undefined' ) {
		return;
	}

	/* ================================================================
	 *  Oberfläche
	 * ================================================================ */

	function el( tag, klasse, text ) {
		var e = document.createElement( tag );
		if ( klasse ) {
			e.className = klasse;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	}

	function halt( wurzel, id ) {
		return wurzel.querySelector( '#halt-' + id );
	}

	function markierungLoeschen( wurzel ) {
		wurzel.querySelectorAll( '.bil-halt' ).forEach( function ( li ) {
			li.classList.remove( 'is-erreicht', 'is-quer', 'is-hier' );
		} );
		wurzel.querySelectorAll( '.bil-marke' ).forEach( function ( m ) {
			m.remove();
		} );
	}

	function marke( li, klasse, text ) {
		var kopf = li.querySelector( ':scope > .bil-halt__kopf' );
		if ( kopf ) {
			kopf.appendChild( el( 'span', 'bil-marke ' + klasse, text ) );
		}
	}

	function markieren( wurzel, d, erg ) {
		markierungLoeschen( wurzel );
		erg.erreicht.forEach( function ( id ) {
			var li = halt( wurzel, id );
			if ( li ) {
				li.classList.add( 'is-erreicht' );
				marke( li, 'bil-marke--erreicht', erg.besucht.indexOf( id ) >= 0 ? 'besucht' : 'kenne ich' );
			}
		} );
		erg.quer.forEach( function ( id ) {
			var li = halt( wurzel, id );
			if ( li ) {
				li.classList.add( 'is-quer' );
				marke( li, 'bil-marke--quer', 'Quereinstieg möglich – klären' );
			}
		} );
		var ziel = erg.stopp ? halt( wurzel, erg.stopp ) : ( erg.zweig ? halt( wurzel, erg.zweig ) : null );
		if ( erg.stopp && ziel ) {
			ziel.classList.add( 'is-hier' );
			marke( ziel, 'bil-marke--hier', 'Du bist hier' );
		}
		// Der gewählte Zweig bleibt offen, damit man die Strecke weiter sieht.
		if ( erg.zweig ) {
			var um = halt( wurzel, erg.zweig );
			var zw = um ? um.querySelector( ':scope > .bil-zweig' ) : null;
			if ( zw ) {
				zw.open = true;
			}
		}
		if ( ziel ) {
			var p = ziel.parentElement;
			while ( p && p !== wurzel ) {
				if ( p.tagName === 'DETAILS' ) {
					p.open = true;
				}
				p = p.parentElement;
			}
			var tafel = ziel.querySelector( ':scope > .bil-tafel' );
			if ( tafel && erg.stopp ) {
				tafel.open = true;
			}
		}
		return ziel;
	}

	function name( d, id ) {
		return d.halte[ id ] ? d.halte[ id ].name : id;
	}

	function einschaetzung( wurzel ) {
		var datenEl = wurzel.querySelector( '[data-bil-daten]' );
		var weiche = wurzel.querySelector( '[data-bil-weiche]' );
		if ( ! datenEl || ! weiche ) {
			return;
		}
		var d;
		try {
			d = JSON.parse( datenEl.textContent );
		} catch ( e ) {
			return;
		}
		var startWahl = weiche.querySelector( '[data-bil-start]' );
		var box = weiche.querySelector( '[data-bil-frage]' );
		var stapel = [];
		var s = null;

		function zurStrecke( ziel ) {
			if ( ziel && ziel.scrollIntoView ) {
				ziel.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		}

		function zeigeErgebnis() {
			var erg = Weg.ergebnis( d, s );
			var ziel = markieren( wurzel, d, erg );
			box.innerHTML = '';
			var h = el( 'div', 'bil-ergebnis' );
			if ( erg.stopp ) {
				h.appendChild( el( 'p', 'bil-ergebnis__kicker', erg.modus === 'neu' ? 'Dein Start' : 'Dein Einstieg' ) );
				h.appendChild( el( 'p', 'bil-ergebnis__titel', 'Du bist hier: ' + name( d, erg.stopp ) ) );
				var unten = el( 'p', '', 'In der Abfahrtstafel dieser Haltestelle stehen die nächsten Termine.' );
				h.appendChild( unten );
			} else if ( s.zweig || erg.erreicht.length || erg.quer.length ) {
				h.appendChild( el( 'p', 'bil-ergebnis__kicker', 'Dein Stand' ) );
				h.appendChild( el( 'p', 'bil-ergebnis__titel', s.zweig
					? 'Diese Strecke kennst du. Schau in ein weiteres Themenfeld oder in „Aktuell und vernetzt“.'
					: 'Die Grundlagen kennst du. Wähle dein Themenfeld unten auf der Linie.' ) );
			}
			if ( erg.erreicht.length ) {
				h.appendChild( el( 'p', '', erg.erreicht.length + ( erg.erreicht.length === 1 ? ' Haltestelle hast du schon hinter dir – sie ist ausgegraut.' : ' Haltestellen hast du schon hinter dir – sie sind ausgegraut.' ) ) );
			}
			if ( erg.quer.length ) {
				var q = el( 'div', 'bil-ergebnis__quer' );
				q.appendChild( el( 'p', '', 'Quereinstieg möglich – bitte mit deiner Geschäftsstelle oder dem Bildungszentrum klären. Diese Seminare sind für spätere Haltestellen vorgeschrieben:' ) );
				var ul = el( 'ul' );
				erg.quer.forEach( function ( id ) {
					ul.appendChild( el( 'li', '', name( d, id ) ) );
				} );
				q.appendChild( ul );
				h.appendChild( q );
			}
			var leiste = el( 'div', 'bil-frage__leiste' );
			if ( ziel ) {
				var hin = el( 'button', 'bil-knopf bil-knopf--voll', 'Zur Haltestelle' );
				hin.type = 'button';
				hin.addEventListener( 'click', function () {
					zurStrecke( ziel );
				} );
				leiste.appendChild( hin );
			}
			var neu = el( 'button', 'bil-link', 'Neu einschätzen' );
			neu.type = 'button';
			neu.addEventListener( 'click', zuruecksetzen );
			leiste.appendChild( neu );
			h.appendChild( leiste );
			box.appendChild( h );
			box.focus && box.focus();
		}

		function zeigeFrage() {
			var f = Weg.frage( d, s );
			if ( ! f ) {
				zeigeErgebnis();
				return;
			}
			box.innerHTML = '';
			var kopf = el( 'div', 'bil-frage__kopf' );
			if ( f.halt ) {
				kopf.appendChild( el( 'span', 'bil-frage__fortschritt', ( s.phase === 'zweig' ? 'Themenfeld · ' : '' ) + 'Haltestelle ' + f.nr + ' von ' + f.von ) );
				kopf.appendChild( el( 'span', 'bil-frage__halt', f.halt.name ) );
			} else {
				kopf.appendChild( el( 'span', 'bil-frage__fortschritt', 'Umsteigen' ) );
			}
			box.appendChild( kopf );
			if ( f.typ === 'praxis' ) {
				box.appendChild( el( 'p', 'bil-frage__unter', 'Genauer nachgefragt (' + f.praxisNr + ' von ' + f.praxisVon + ')' ) );
			}
			box.appendChild( el( 'p', 'bil-frage__text', f.text ) );

			var antworten = el( 'div', 'bil-frage__antworten' + ( f.typ === 'wahl' ? ' bil-frage__antworten--wahl' : '' ) );
			f.optionen.forEach( function ( o ) {
				var b = el( 'button', 'bil-antwort' );
				b.type = 'button';
				b.appendChild( el( 'span', 'bil-antwort__text', o.text ) );
				if ( o.hinweis ) {
					b.appendChild( el( 'span', 'bil-antwort__hinweis', o.hinweis ) );
				}
				b.addEventListener( 'click', function () {
					stapel.push( s );
					s = Weg.antwort( d, s, o.wert );
					zeigeFrage();
				} );
				antworten.appendChild( b );
			} );
			box.appendChild( antworten );

			var leiste = el( 'div', 'bil-frage__leiste' );
			var zur = el( 'button', 'bil-link', 'Zurück' );
			zur.type = 'button';
			zur.addEventListener( 'click', function () {
				if ( stapel.length ) {
					s = stapel.pop();
					zeigeFrage();
				} else {
					zuruecksetzen();
				}
			} );
			leiste.appendChild( zur );
			var ab = el( 'button', 'bil-link', 'Abbrechen' );
			ab.type = 'button';
			ab.addEventListener( 'click', zuruecksetzen );
			leiste.appendChild( ab );
			box.appendChild( leiste );
			var erste = antworten.querySelector( 'button' );
			if ( erste ) {
				erste.focus( { preventScroll: true } );
			}
		}

		function zuruecksetzen() {
			s = null;
			stapel = [];
			markierungLoeschen( wurzel );
			box.hidden = true;
			box.innerHTML = '';
			startWahl.hidden = false;
		}

		box.tabIndex = -1;
		startWahl.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '[data-bil-modus]' );
			if ( ! b ) {
				return;
			}
			s = Weg.start( d, b.getAttribute( 'data-bil-modus' ) );
			stapel = [];
			startWahl.hidden = true;
			box.hidden = false;
			zeigeFrage();
		} );
	}

	function tafeln( wurzel ) {
		var auswahl = wurzel.querySelector( '[data-bil-ort]' );

		wurzel.addEventListener( 'click', function ( e ) {
			var knopf = e.target.closest( '[data-bil-mehr]' );
			if ( ! knopf ) {
				return;
			}
			knopf.closest( '.bil-tafel' ).classList.add( 'ist-alle' );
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
	}

	document.querySelectorAll( '[data-bil-fahrplan]' ).forEach( function ( wurzel ) {
		tafeln( wurzel );
		einschaetzung( wurzel );
	} );
} )( this );
