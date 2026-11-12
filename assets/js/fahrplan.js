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
 *   Fahrkarte      ab dem Stopp der Rest der Strecke mit Terminvorschlag in
 *                  zeitlicher Folge (Phase 4), zum Drucken.
 *   Phase 5        Zeitplan bis zum Ende der Amtszeit, Kalenderdatei (.ics),
 *                  Beschlussvorlagen nach § 37 Abs. 6 als ZIP (Server).
 *   Teilen-Link    Antworten, Ort und Terminwahl stehen im Link hinter #bil=.
 *                  Der Teil hinter # geht nie an den Server.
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

	/**
	 * Die Haltestellen der Fahrkarte: ab dem Stopp der Rest der befahrenen
	 * Strecke. „Neu anfangen" = die ganze Hauptstrecke. Ohne Stopp keine.
	 */
	Weg.strecke = function ( d, s ) {
		if ( s.modus === 'neu' ) {
			return d.haupt.slice();
		}
		if ( ! s.stopp ) {
			return [];
		}
		var liste = s.liste && s.liste.length ? s.liste : d.haupt;
		var i = liste.indexOf( s.stopp );
		return i < 0 ? [ s.stopp ] : liste.slice( i );
	};

	/**
	 * Fahrkarte mit Terminvorschlag in plausibler Reihenfolge: Der Termin einer
	 * Haltestelle beginnt erst NACH dem Ende der gewählten Termine ihrer
	 * Vorgänger auf dieser Fahrkarte. Haltestellen ohne Vorgänger auf der Karte
	 * (z. B. die sechs BR-kompakt-Seminare untereinander, oder die Angebote
	 * der Linie Leitung und Gremien) stehen nebeneinander und dürfen sich im
	 * Kalender beliebig verteilen.
	 * Vorgeschlagen wird der früheste buchbare Termin (sonst der früheste);
	 * eine eigene Wahl gilt, solange sie in die Reihenfolge passt.
	 *
	 * @param gewaehlt { id: terminId | '' } – '' heißt „bewusst keiner“
	 * @return [ { id, name, stufe, typ, optionen: [termin], wahl: termin|null, ab: 'Y-m-d' } ]
	 */
	Weg.fahrkarte = function ( d, ids, ort, gewaehlt, heute ) {
		var ende = {}; // id => Ende des gewählten Termins
		var zeilen = [];
		gewaehlt = gewaehlt || {};
		ids.forEach( function ( id ) {
			var h = d.halte[ id ];
			if ( ! h ) {
				return;
			}
			var grenze = '';
			( h.nach || [] ).forEach( function ( n ) {
				if ( ende[ n.id ] && ende[ n.id ] > grenze ) {
					grenze = ende[ n.id ];
				}
			} );
			var optionen = ( h.termine || [] ).filter( function ( t ) {
				if ( ort && t.o !== ort ) {
					return false;
				}
				return grenze ? t.s > grenze : t.s >= ( heute || '' );
			} );
			var wahl = null;
			var eigen = gewaehlt[ id ];
			if ( eigen !== '' ) {
				optionen.forEach( function ( t ) {
					if ( String( t.id ) === String( eigen ) ) {
						wahl = t;
					}
				} );
				if ( ! wahl ) {
					optionen.forEach( function ( t ) {
						if ( ! wahl && ! t.x ) {
							wahl = t;
						}
					} );
				}
				if ( ! wahl && optionen.length ) {
					wahl = optionen[ 0 ];
				}
			}
			if ( wahl ) {
				ende[ id ] = wahl.e || wahl.s;
			}
			zeilen.push( { id: id, name: h.name, stufe: h.stufe || 0, typ: h.typ, optionen: optionen, wahl: wahl, ab: grenze } );
		} );
		return zeilen;
	};

	/* ---------- Phase 5: Kalender und Zeitplan ---------- */

	function tagNach( iso ) {
		var p = iso.split( '-' );
		var t = new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] + 1 ) );
		return t.toISOString().slice( 0, 10 );
	}

	function icsText( t ) {
		return String( t || '' ).replace( /\\/g, '\\\\' ).replace( /;/g, '\\;' ).replace( /,/g, '\\,' ).replace( /\r?\n/g, '\\n' );
	}

	/** Zeilen auf 75 Zeichen falten (RFC 5545) – grob nach Zeichen, reicht für Kalender-Apps. */
	function falten( zeile ) {
		var out = [];
		while ( zeile.length > 74 ) {
			out.push( zeile.slice( 0, 74 ) );
			zeile = ' ' + zeile.slice( 74 );
		}
		out.push( zeile );
		return out.join( '\r\n' );
	}

	/**
	 * Kalenderdatei (.ics) für die gewählten Termine der Fahrkarte: ganztägige
	 * Einträge von Beginn bis Ende, mit Ort und Link zum Termin.
	 *
	 * @param stempel UTC-Zeitstempel JJJJMMTTTHHMMSSZ (für DTSTAMP)
	 */
	Weg.ics = function ( zeilen, linie, stempel ) {
		var l = [ 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//IG Metall Bildung//Bildungsfahrplan//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH' ];
		zeilen.forEach( function ( z ) {
			if ( ! z.wahl ) {
				return;
			}
			var t = z.wahl;
			l.push( 'BEGIN:VEVENT' );
			l.push( 'UID:fahrplan-' + ( z.uid || t.id ) + '@bildungsprogramm' );
			l.push( 'DTSTAMP:' + stempel );
			l.push( 'DTSTART;VALUE=DATE:' + t.s.replace( /-/g, '' ) );
			l.push( 'DTEND;VALUE=DATE:' + tagNach( t.e || t.s ).replace( /-/g, '' ) );
			l.push( falten( 'SUMMARY:' + icsText( z.name ) ) );
			if ( t.o ) {
				l.push( falten( 'LOCATION:' + icsText( t.o ) ) );
			}
			l.push( falten( 'DESCRIPTION:' + icsText( 'Bildungsfahrplan ' + ( linie || '' ) + ( t.u ? ' – ' + t.u : '' ) ) ) );
			if ( t.u ) {
				l.push( falten( 'URL:' + t.u ) );
			}
			l.push( 'END:VEVENT' );
		} );
		l.push( 'END:VCALENDAR' );
		return l.join( '\r\n' ) + '\r\n';
	};

	/**
	 * Zeitplan der Amtszeit: gewählte Termine nach Halbjahr.
	 *
	 * @return { halbjahre: [ { titel, eintraege: [ { name, s, e, o } ] } ], ohne: [namen], spaeter: [namen], frei: n }
	 *   ohne    Haltestellen ohne gewählten Termin
	 *   spaeter Termine nach dem Ende der Amtszeit
	 *   frei    Halbjahre der Amtszeit ohne Seminar (ab dem aktuellen)
	 */
	Weg.zeitplan = function ( zeilen, heute, ende ) {
		var hj = {};
		var ohne = [];
		var spaeter = [];
		zeilen.forEach( function ( z ) {
			if ( ! z.wahl ) {
				ohne.push( z.name );
				return;
			}
			if ( ende && z.wahl.s > ende ) {
				spaeter.push( z.name );
			}
			var j = z.wahl.s.slice( 0, 4 );
			var h = +z.wahl.s.slice( 5, 7 ) <= 6 ? 1 : 2;
			var k = j + '-' + h;
			if ( ! hj[ k ] ) {
				hj[ k ] = { schluessel: k, titel: h + '. Halbjahr ' + j, eintraege: [] };
			}
			hj[ k ].eintraege.push( { name: z.name, s: z.wahl.s, e: z.wahl.e, o: z.wahl.o } );
		} );
		var liste = Object.keys( hj ).sort().map( function ( k ) {
			hj[ k ].eintraege.sort( function ( a, b ) {
				return a.s < b.s ? -1 : ( a.s > b.s ? 1 : 0 );
			} );
			return hj[ k ];
		} );
		var frei = 0;
		if ( ende && heute ) {
			var j = +heute.slice( 0, 4 );
			var h = +heute.slice( 5, 7 ) <= 6 ? 1 : 2;
			var ej = +ende.slice( 0, 4 );
			var eh = +ende.slice( 5, 7 ) <= 6 ? 1 : 2;
			while ( j < ej || ( j === ej && h <= eh ) ) {
				if ( ! hj[ j + '-' + h ] ) {
					frei++;
				}
				h++;
				if ( h > 2 ) {
					h = 1;
					j++;
				}
			}
		}
		return { halbjahre: liste, ohne: ohne, spaeter: spaeter, frei: frei };
	};

	/* ---------- Phase 5: Gremienplanung ---------- */

	/** Kürzel säubern: höchstens 12 Zeichen, sonst „Mitglied n“. Kürzel gehen nie in den Link. */
	Weg.kuerzel = function ( text, n ) {
		var k = String( text || '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 12 );
		return k || 'Mitglied ' + n;
	};

	/**
	 * Plan für das ganze Gremium.
	 *
	 * @param personen [ { kuerzel, modus, antworten, gewaehlt } ]
	 * @return { personen: [ { kuerzel, nr, stopp, quer, zeilen } ], halbjahre: [ { titel, eintraege: [ { kuerzel, name, s, e, o, id } ] } ], gemeinsam: [ { name, s, o, wer: [kuerzel] } ] }
	 */
	Weg.gremium = function ( d, personen, ort ) {
		var out = [];
		var hj = {};
		var proTermin = {};
		personen.forEach( function ( p, i ) {
			var kuerzel = Weg.kuerzel( p.kuerzel, i + 1 );
			var s = Weg.wiederholen( d, p.modus, p.antworten || [] );
			var erg = Weg.ergebnis( d, s );
			var zeilen = Weg.fahrkarte( d, Weg.strecke( d, s ), ort, p.gewaehlt || {}, d.heute );
			out.push( { kuerzel: kuerzel, nr: i + 1, stopp: erg.stopp, quer: erg.quer, zeilen: zeilen } );
			zeilen.forEach( function ( z ) {
				if ( ! z.wahl ) {
					return;
				}
				var t = z.wahl;
				var k = t.s.slice( 0, 4 ) + '-' + ( +t.s.slice( 5, 7 ) <= 6 ? 1 : 2 );
				if ( ! hj[ k ] ) {
					hj[ k ] = { schluessel: k, titel: k.slice( 5 ) + '. Halbjahr ' + k.slice( 0, 4 ), eintraege: [] };
				}
				hj[ k ].eintraege.push( { kuerzel: kuerzel, name: z.name, s: t.s, e: t.e, o: t.o, id: t.id } );
				if ( ! proTermin[ t.id ] ) {
					proTermin[ t.id ] = { name: z.name, s: t.s, e: t.e, o: t.o, wer: [] };
				}
				proTermin[ t.id ].wer.push( kuerzel );
			} );
		} );
		var halbjahre = Object.keys( hj ).sort().map( function ( k ) {
			hj[ k ].eintraege.sort( function ( a, b ) {
				return a.s < b.s ? -1 : ( a.s > b.s ? 1 : ( a.kuerzel < b.kuerzel ? -1 : 1 ) );
			} );
			return hj[ k ];
		} );
		var gemeinsam = Object.keys( proTermin ).map( function ( id ) {
			return proTermin[ id ];
		} ).filter( function ( t ) {
			return t.wer.length > 1;
		} ).sort( function ( a, b ) {
			return a.s < b.s ? -1 : 1;
		} );
		return { personen: out, halbjahre: halbjahre, gemeinsam: gemeinsam };
	};

	/** Kalender für das Gremium: je Person und Termin ein Eintrag, Kürzel vorn im Titel. */
	Weg.gremiumIcs = function ( plan, linie, stempel ) {
		var zeilen = [];
		plan.personen.forEach( function ( p ) {
			p.zeilen.forEach( function ( z ) {
				if ( z.wahl ) {
					zeilen.push( { name: p.kuerzel + ': ' + z.name, wahl: z.wahl, uid: p.nr + '-' + z.wahl.id } );
				}
			} );
		} );
		return Weg.ics( zeilen, linie, stempel );
	};

	/** Zustand für den Teilen-Link. Enthält nur Antworten und Terminwahl – nichts Persönliches. */
	Weg.kodieren = function ( z ) {
		var o = { v: 1, m: z.modus === 'neu' ? 'n' : 'v', a: z.antworten || [] };
		if ( z.ort ) {
			o.o = z.ort;
		}
		if ( z.gewaehlt && Object.keys( z.gewaehlt ).length ) {
			o.w = z.gewaehlt;
		}
		// Gremium: Antworten und Terminwahl je Person – bewusst OHNE Kürzel.
		if ( z.gremium && z.gremium.length ) {
			o.g = z.gremium.map( function ( p ) {
				var x = { m: p.modus === 'neu' ? 'n' : 'v', a: p.antworten || [] };
				if ( p.gewaehlt && Object.keys( p.gewaehlt ).length ) {
					x.w = p.gewaehlt;
				}
				return x;
			} );
		}
		return encodeURIComponent( JSON.stringify( o ) );
	};

	Weg.dekodieren = function ( text ) {
		try {
			var o = JSON.parse( decodeURIComponent( text ) );
			if ( ! o || o.v !== 1 || ! Array.isArray( o.a ) ) {
				return null;
			}
			var wahl = function ( roh ) {
				var w = {};
				if ( roh && typeof roh === 'object' ) {
					Object.keys( roh ).forEach( function ( k ) {
						if ( /^[A-Z0-9_-]{1,16}$/.test( k ) ) {
							w[ k ] = /^\d*$/.test( String( roh[ k ] ) ) ? String( roh[ k ] ) : '';
						}
					} );
				}
				return w;
			};
			var antw = function ( roh ) {
				return ( Array.isArray( roh ) ? roh : [] ).filter( function ( x ) {
					return typeof x === 'string' && x.length < 20;
				} ).slice( 0, 200 );
			};
			var w = wahl( o.w );
			var gremium = ( Array.isArray( o.g ) ? o.g : [] ).slice( 0, 40 ).map( function ( p, i ) {
				return { kuerzel: 'Mitglied ' + ( i + 1 ), modus: p && p.m === 'n' ? 'neu' : 'vorwissen', antworten: antw( p && p.a ), gewaehlt: wahl( p && p.w ) };
			} );
			return {
				gremium: gremium,
				modus: o.m === 'n' ? 'neu' : 'vorwissen',
				antworten: o.a.filter( function ( x ) {
					return typeof x === 'string' && x.length < 20;
				} ).slice( 0, 200 ),
				ort: typeof o.o === 'string' ? o.o.slice( 0, 60 ) : '',
				gewaehlt: w
			};
		} catch ( e ) {
			return null;
		}
	};

	/** Antworten erneut abspielen (Teilen-Link). Unpassende Antworten beenden das Abspielen. */
	Weg.wiederholen = function ( d, modus, antworten ) {
		var s = Weg.start( d, modus );
		for ( var i = 0; i < antworten.length && s.phase !== 'fertig'; i++ ) {
			var f = Weg.frage( d, s );
			var gueltig = f && f.optionen.some( function ( o ) {
				return o.wert === antworten[ i ];
			} );
			if ( ! gueltig ) {
				break;
			}
			s = Weg.antwort( d, s, antworten[ i ] );
		}
		return s;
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

	function datum( iso, mitJahr ) {
		var p = String( iso || '' ).split( '-' );
		if ( p.length !== 3 ) {
			return '';
		}
		return p[ 2 ] + '.' + p[ 1 ] + '.' + ( mitJahr ? p[ 0 ] : '' );
	}

	function zeitraum( t ) {
		if ( ! t.e || t.e === t.s ) {
			return datum( t.s, true );
		}
		return datum( t.s, false ) + '–' + datum( t.e, true );
	}

	function terminText( t ) {
		return zeitraum( t ) + ( t.o ? ' · ' + t.o : '' ) + ( t.x ? ' (' + t.x + ')' : '' );
	}

	var HASH = 'bil=';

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
		var ortWahl = wurzel.querySelector( '[data-bil-ort]' );
		var stapel = [];
		var antworten = [];
		var gewaehlt = {};
		var s = null;
		var gremium = []; // [ { kuerzel, modus, antworten, gewaehlt } ] – nur im Browser
		var gremiumBox = weiche.querySelector( '[data-bil-gremium]' );
		var planOffen = false;

		function ort() {
			return ortWahl ? ortWahl.value : '';
		}

		function linkSchreiben() {
			if ( ! window.history || ! history.replaceState ) {
				return;
			}
			var basis = location.href.split( '#' )[ 0 ];
			if ( ! s && ! gremium.length ) {
				history.replaceState( null, '', basis );
				return;
			}
			history.replaceState( null, '', basis + '#' + HASH + Weg.kodieren( {
				modus: s ? s.modus : 'vorwissen',
				antworten: s ? antworten : [],
				ort: ort(),
				gewaehlt: s ? gewaehlt : {},
				gremium: gremium
			} ) );
		}

		function zurStrecke( ziel ) {
			if ( ziel && ziel.scrollIntoView ) {
				ziel.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		}

		function knopf( klasse, text, aktion ) {
			var b = el( 'button', klasse, text );
			b.type = 'button';
			b.addEventListener( 'click', aktion );
			return b;
		}

		/* ---------- Fahrkarte ---------- */

		function fahrkarte( erg ) {
			var ids = Weg.strecke( d, s );
			var karte = el( 'section', 'bil-fahrkarte' );
			karte.setAttribute( 'aria-label', 'Deine Fahrkarte' );

			var kopf = el( 'div', 'bil-fahrkarte__kopf' );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__kicker', 'Fahrkarte · Bildungsfahrplan' ) );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__linie', d.linie || '' ) );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__stand', 'Stand ' + datum( d.heute, true ) + ( ort() ? ' · ' + ort() : '' ) ) );
			karte.appendChild( kopf );

			if ( erg.quer.length ) {
				var q = el( 'div', 'bil-fahrkarte__quer' );
				q.appendChild( el( 'strong', '', 'Vorher klären (Quereinstieg): ' ) );
				q.appendChild( document.createTextNode( erg.quer.map( function ( id ) {
					return name( d, id );
				} ).join( ', ' ) ) );
				karte.appendChild( q );
			}

			if ( ! ids.length ) {
				karte.appendChild( el( 'p', 'bil-fahrkarte__leer', 'Auf dieser Strecke fehlt dir keine Haltestelle mehr.' ) );
				return karte;
			}

			var liste = el( 'ol', 'bil-fahrkarte__liste' );
			var zeitplanEl = el( 'div', 'bil-zeitplan' );
			var aktionenEl = el( 'div', 'bil-fahrkarte__aktionen' );
			function zeichnen() {
				liste.innerHTML = '';
				var zeilen = Weg.fahrkarte( d, ids, ort(), gewaehlt, d.heute );
				zeitplanZeichnen( zeitplanEl, zeilen );
				aktionenZeichnen( aktionenEl, zeilen );
				zeilen.forEach( function ( z ) {
					var li = el( 'li', 'bil-fk' );
					if ( z.stufe ) {
						li.appendChild( el( 'span', 'bil-stufe', String( z.stufe ) ) );
					}
					var rumpf = el( 'div', 'bil-fk__rumpf' );
					rumpf.appendChild( el( 'span', 'bil-fk__name', z.name ) );
					if ( z.optionen.length ) {
						var sel = el( 'select', 'bil-fk__wahl' );
						sel.setAttribute( 'aria-label', 'Termin für ' + z.name );
						sel.appendChild( new Option( '– noch kein Termin –', '' ) );
						z.optionen.forEach( function ( t ) {
							var o = new Option( terminText( t ), String( t.id ) );
							o.selected = !! z.wahl && z.wahl.id === t.id;
							sel.appendChild( o );
						} );
						sel.addEventListener( 'change', function () {
							gewaehlt[ z.id ] = sel.value;
							zeichnen();
							linkSchreiben();
						} );
						rumpf.appendChild( sel );
						rumpf.appendChild( el( 'span', 'bil-fk__gewaehlt', z.wahl ? terminText( z.wahl ) : 'Termin noch offen' ) );
						if ( z.wahl ) {
							var a = el( 'a', 'bil-fk__link', 'Zum Termin' );
							a.href = z.wahl.u;
							rumpf.appendChild( a );
						}
					} else {
						rumpf.appendChild( el( 'span', 'bil-fk__keiner', z.typ === 'besucht'
							? 'Regional bei deiner Geschäftsstelle'
							: ( ort() ? 'Kein passender Termin in ' + ort() + ' – Filter „alle“ zeigt mehr' : 'Zurzeit kein passender Termin' ) ) );
					}
					li.appendChild( rumpf );
					liste.appendChild( li );
				} );
			}
			zeichnen();
			karte.appendChild( liste );
			karte.appendChild( zeitplanEl );
			karte.appendChild( aktionenEl );
			karte.appendChild( el( 'p', 'bil-fahrkarte__fuss', 'Termine in zeitlicher Folge vorgeschlagen: Ein Seminar beginnt erst nach dem Ende der Seminare, auf denen es aufbaut. Freistellung und Anmeldung bitte mit deinem Gremium und dem Arbeitgeber abstimmen.' ) );
			karte.zeichnen = zeichnen;
			return karte;
		}

		/* ---------- Zeitplan der Amtszeit (Phase 5) ---------- */

		function zeitplanZeichnen( ziel, zeilen ) {
			ziel.innerHTML = '';
			if ( ! d.amtszeit_ende ) {
				ziel.hidden = true;
				return;
			}
			ziel.hidden = false;
			var zp = Weg.zeitplan( zeilen, d.heute, d.amtszeit_ende );
			ziel.appendChild( el( 'p', 'bil-zeitplan__titel', 'Zeitplan bis zum Ende der Amtszeit (' + datum( d.amtszeit_ende, true ) + ')' ) );
			if ( ! zp.halbjahre.length ) {
				ziel.appendChild( el( 'p', 'bil-zeitplan__info', 'Noch kein Termin gewählt.' ) );
				return;
			}
			var tl = el( 'ol', 'bil-zeitplan__liste' );
			zp.halbjahre.forEach( function ( hj ) {
				var li = el( 'li', 'bil-zeitplan__hj' );
				li.appendChild( el( 'span', 'bil-zeitplan__hjtitel', hj.titel ) );
				var ul = el( 'ul' );
				hj.eintraege.forEach( function ( e ) {
					ul.appendChild( el( 'li', '', zeitraum( e ) + ' · ' + e.name + ( e.o ? ' (' + e.o + ')' : '' ) ) );
				} );
				li.appendChild( ul );
				tl.appendChild( li );
			} );
			ziel.appendChild( tl );
			var info = [];
			if ( zp.frei ) {
				info.push( zp.frei + ( zp.frei === 1 ? ' Halbjahr' : ' Halbjahre' ) + ' der Amtszeit noch ohne Seminar – Raum für dein Themenfeld und „Aktuell und vernetzt“.' );
			}
			if ( zp.spaeter.length ) {
				info.push( 'Nach dem Ende der Amtszeit: ' + zp.spaeter.join( ', ' ) + '.' );
			}
			if ( zp.ohne.length ) {
				info.push( 'Noch ohne Termin: ' + zp.ohne.join( ', ' ) + '.' );
			}
			info.forEach( function ( t ) {
				ziel.appendChild( el( 'p', 'bil-zeitplan__info', t ) );
			} );
		}

		/* ---------- Kalender und Beschlussvorlagen (Phase 5) ---------- */

		function aktionenZeichnen( ziel, zeilen ) {
			ziel.innerHTML = '';
			var gewaehlteIds = zeilen.filter( function ( z ) {
				return !! z.wahl;
			} ).map( function ( z ) {
				return z.wahl.id;
			} );
			if ( ! gewaehlteIds.length ) {
				return;
			}
			ziel.appendChild( knopf( 'bil-link', 'In den Kalender (.ics)', function () {
				var stempel = new Date().toISOString().replace( /[-:]/g, '' ).replace( /\.\d+/, '' );
				var blob = new Blob( [ Weg.ics( zeilen, d.linie, stempel ) ], { type: 'text/calendar;charset=utf-8' } );
				var a = el( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = 'Bildungsfahrplan.ics';
				document.body.appendChild( a );
				a.click();
				setTimeout( function () {
					URL.revokeObjectURL( a.href );
					a.remove();
				}, 1000 );
			} ) );
			if ( d.beschluss ) {
				var b = el( 'a', 'bil-link', 'Beschlussvorlagen § 37 Abs. 6 (Word)' );
				b.href = d.beschluss + gewaehlteIds.slice( 0, 30 ).join( '-' );
				b.setAttribute( 'rel', 'nofollow' );
				ziel.appendChild( b );
			}
		}

		/* ---------- Ergebnis ---------- */

		var karteAktiv = null;

		function zeigeErgebnis() {
			var erg = Weg.ergebnis( d, s );
			var ziel = markieren( wurzel, d, erg );
			box.innerHTML = '';
			var h = el( 'div', 'bil-ergebnis' );
			if ( erg.stopp ) {
				h.appendChild( el( 'p', 'bil-ergebnis__kicker', erg.modus === 'neu' ? 'Dein Start' : 'Dein Einstieg' ) );
				h.appendChild( el( 'p', 'bil-ergebnis__titel', 'Du bist hier: ' + name( d, erg.stopp ) ) );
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

			karteAktiv = fahrkarte( erg );
			h.appendChild( karteAktiv );

			var leiste = el( 'div', 'bil-frage__leiste' );
			if ( ziel ) {
				leiste.appendChild( knopf( 'bil-knopf bil-knopf--voll', 'Zur Haltestelle', function () {
					zurStrecke( ziel );
				} ) );
			}
			leiste.appendChild( knopf( 'bil-knopf bil-knopf--rand', 'Fahrkarte drucken', function () {
				drucken( karteAktiv );
			} ) );
			leiste.appendChild( kopierKnopf() );
			leiste.appendChild( knopf( 'bil-link', 'Neu einschätzen', zuruecksetzen ) );
			h.appendChild( leiste );

			// Gremienplanung: diese Einschätzung mit Kürzel übernehmen
			var gr = el( 'div', 'bil-uebernehmen' );
			var lab = el( 'label', 'bil-uebernehmen__label', 'Für das Gremium: ' );
			var inp = el( 'input', 'bil-uebernehmen__kuerzel' );
			inp.type = 'text';
			inp.maxLength = 12;
			inp.placeholder = 'Mitglied ' + ( gremium.length + 1 );
			inp.setAttribute( 'aria-label', 'Kürzel für diese Person (keine Namen nötig)' );
			lab.appendChild( inp );
			gr.appendChild( lab );
			gr.appendChild( knopf( 'bil-knopf bil-knopf--rand', 'Ins Gremium übernehmen', function () {
				gremium.push( {
					kuerzel: Weg.kuerzel( inp.value, gremium.length + 1 ),
					modus: s.modus,
					antworten: antworten.slice(),
					gewaehlt: JSON.parse( JSON.stringify( gewaehlt ) )
				} );
				planOffen = true;
				zuruecksetzen();
				gremiumZeichnen();
				weiche.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} ) );
			h.appendChild( gr );
			box.appendChild( h );
			linkSchreiben();
		}

		/* ---------- Fragen ---------- */

		function zeigeFrage() {
			karteAktiv = null;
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

			var antw = el( 'div', 'bil-frage__antworten' + ( f.typ === 'wahl' ? ' bil-frage__antworten--wahl' : '' ) );
			f.optionen.forEach( function ( o ) {
				var b = el( 'button', 'bil-antwort' );
				b.type = 'button';
				b.appendChild( el( 'span', 'bil-antwort__text', o.text ) );
				if ( o.hinweis ) {
					b.appendChild( el( 'span', 'bil-antwort__hinweis', o.hinweis ) );
				}
				b.addEventListener( 'click', function () {
					stapel.push( { s: s, n: antworten.length } );
					antworten.push( o.wert );
					s = Weg.antwort( d, s, o.wert );
					zeigeFrage();
				} );
				antw.appendChild( b );
			} );
			box.appendChild( antw );

			var leiste = el( 'div', 'bil-frage__leiste' );
			leiste.appendChild( knopf( 'bil-link', 'Zurück', function () {
				if ( stapel.length ) {
					var alt = stapel.pop();
					s = alt.s;
					antworten.length = alt.n;
					zeigeFrage();
				} else {
					zuruecksetzen();
				}
			} ) );
			leiste.appendChild( knopf( 'bil-link', 'Abbrechen', zuruecksetzen ) );
			box.appendChild( leiste );
			var erste = antw.querySelector( 'button' );
			if ( erste ) {
				erste.focus( { preventScroll: true } );
			}
		}

		function drucken( bereich ) {
			if ( ! bereich ) {
				return;
			}
			document.body.classList.add( 'bil-druck' );
			bereich.classList.add( 'is-druck' );
			var weg = function () {
				document.body.classList.remove( 'bil-druck' );
				bereich.classList.remove( 'is-druck' );
				window.removeEventListener( 'afterprint', weg );
			};
			window.addEventListener( 'afterprint', weg );
			window.print();
		}

		function kopierKnopf() {
			var b = knopf( 'bil-link', 'Link kopieren', function () {
				var url = location.href;
				var fertig = function () {
					b.textContent = 'Link kopiert';
					setTimeout( function () {
						b.textContent = 'Link kopieren';
					}, 2500 );
				};
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( url ).then( fertig, function () {
						window.prompt( 'Link zum Kopieren:', url );
					} );
				} else {
					window.prompt( 'Link zum Kopieren:', url );
				}
			} );
			return b;
		}

		/* ---------- Gremienplanung (Phase 5) ---------- */

		function gremiumZeichnen() {
			if ( ! gremiumBox ) {
				return;
			}
			gremiumBox.innerHTML = '';
			gremiumBox.hidden = ! gremium.length;
			if ( ! gremium.length ) {
				linkSchreiben();
				return;
			}
			var plan = Weg.gremium( d, gremium, ort() );

			var kopf = el( 'div', 'bil-gremium__kopf' );
			kopf.appendChild( el( 'span', 'bil-gremium__titel', 'Gremium · ' + gremium.length + ( gremium.length === 1 ? ' Person' : ' Personen' ) ) );
			var chips = el( 'ul', 'bil-gremium__personen' );
			plan.personen.forEach( function ( p, i ) {
				var li = el( 'li', 'bil-gremium__person' );
				li.appendChild( el( 'strong', '', p.kuerzel ) );
				li.appendChild( el( 'span', '', p.stopp ? ' · Einstieg: ' + name( d, p.stopp ) : ' · Strecke bekannt' ) );
				var x = knopf( 'bil-gremium__weg', '✕', function () {
					gremium.splice( i, 1 );
					gremiumZeichnen();
				} );
				x.setAttribute( 'aria-label', p.kuerzel + ' aus dem Gremium entfernen' );
				li.appendChild( x );
				chips.appendChild( li );
			} );
			kopf.appendChild( chips );
			gremiumBox.appendChild( kopf );

			var leiste = el( 'div', 'bil-frage__leiste' );
			leiste.appendChild( knopf( 'bil-knopf bil-knopf--voll', planOffen ? 'Gremiumsplan ausblenden' : 'Gremiumsplan anzeigen', function () {
				planOffen = ! planOffen;
				gremiumZeichnen();
			} ) );
			leiste.appendChild( el( 'span', 'bil-gremium__tipp', 'Weitere Person: oben neu einschätzen und übernehmen.' ) );
			gremiumBox.appendChild( leiste );

			if ( planOffen ) {
				gremiumBox.appendChild( gremiumPlan( plan ) );
			}
			linkSchreiben();
		}

		function gremiumPlan( plan ) {
			var sek = el( 'section', 'bil-gremiumsplan' );
			sek.setAttribute( 'aria-label', 'Gremiumsplan' );
			var kopf = el( 'div', 'bil-fahrkarte__kopf' );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__kicker', 'Gremiumsplan · Bildungsfahrplan' ) );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__linie', d.linie || '' ) );
			kopf.appendChild( el( 'span', 'bil-fahrkarte__stand', 'Stand ' + datum( d.heute, true ) + ( ort() ? ' · ' + ort() : '' ) ) );
			sek.appendChild( kopf );

			// Gesamtübersicht nach Halbjahr
			var ue = el( 'div', 'bil-gremiumsplan__teil' );
			ue.appendChild( el( 'p', 'bil-zeitplan__titel', 'Übersicht nach Halbjahr' + ( d.amtszeit_ende ? ' (Amtszeit bis ' + datum( d.amtszeit_ende, true ) + ')' : '' ) ) );
			if ( ! plan.halbjahre.length ) {
				ue.appendChild( el( 'p', 'bil-zeitplan__info', 'Noch keine Termine gewählt.' ) );
			}
			plan.halbjahre.forEach( function ( hj ) {
				ue.appendChild( el( 'p', 'bil-gremiumsplan__hj', hj.titel ) );
				var tab = el( 'table', 'bil-gremiumsplan__tabelle' );
				var thead = el( 'thead' );
				var tr = el( 'tr' );
				[ 'Zeitraum', 'Seminar', 'Ort', 'Wer' ].forEach( function ( t ) {
					tr.appendChild( el( 'th', '', t ) );
				} );
				thead.appendChild( tr );
				tab.appendChild( thead );
				var tb = el( 'tbody' );
				hj.eintraege.forEach( function ( e ) {
					var r = el( 'tr' );
					r.appendChild( el( 'td', 'bil-nowrap', zeitraum( e ) ) );
					r.appendChild( el( 'td', '', e.name ) );
					r.appendChild( el( 'td', '', e.o || '' ) );
					r.appendChild( el( 'td', 'bil-nowrap', e.kuerzel ) );
					tb.appendChild( r );
				} );
				tab.appendChild( tb );
				ue.appendChild( tab );
			} );
			if ( plan.gemeinsam.length ) {
				ue.appendChild( el( 'p', 'bil-zeitplan__info', 'Gemeinsam unterwegs: ' + plan.gemeinsam.map( function ( g ) {
					return g.name + ' (' + datum( g.s, true ) + ', ' + g.wer.join( ' + ' ) + ')';
				} ).join( '; ' ) + '. Fahrgemeinschaft und Vertretung im Gremium bedenken.' ) );
			}
			sek.appendChild( ue );

			// Einzelkarten
			var ek = el( 'div', 'bil-gremiumsplan__teil' );
			ek.appendChild( el( 'p', 'bil-zeitplan__titel', 'Fahrkarten je Person' ) );
			var raster = el( 'div', 'bil-einzelkarten' );
			plan.personen.forEach( function ( p ) {
				var k = el( 'div', 'bil-einzelkarte' );
				k.appendChild( el( 'p', 'bil-einzelkarte__wer', p.kuerzel ) );
				k.appendChild( el( 'p', 'bil-einzelkarte__einstieg', p.stopp ? 'Einstieg: ' + name( d, p.stopp ) : 'Strecke bekannt – Themenfeld oder „Aktuell und vernetzt“' ) );
				if ( p.quer.length ) {
					k.appendChild( el( 'p', 'bil-einzelkarte__quer', 'Vorher klären: ' + p.quer.map( function ( id ) {
						return name( d, id );
					} ).join( ', ' ) ) );
				}
				var ul = el( 'ul' );
				p.zeilen.forEach( function ( z ) {
					ul.appendChild( el( 'li', '', z.name + ' – ' + ( z.wahl ? terminText( z.wahl ) : ( z.typ === 'besucht' ? 'regional, Geschäftsstelle' : 'Termin offen' ) ) ) );
				} );
				k.appendChild( ul );
				raster.appendChild( k );
			} );
			ek.appendChild( raster );
			sek.appendChild( ek );

			// Aktionen
			var akt = el( 'div', 'bil-fahrkarte__aktionen' );
			akt.appendChild( knopf( 'bil-link', 'Gremiumsplan drucken', function () {
				drucken( sek );
			} ) );
			var ids = [];
			plan.personen.forEach( function ( p ) {
				p.zeilen.forEach( function ( z ) {
					if ( z.wahl ) {
						ids.push( z.wahl.id );
					}
				} );
			} );
			if ( ids.length ) {
				akt.appendChild( knopf( 'bil-link', 'Kalender für alle (.ics)', function () {
					var stempel = new Date().toISOString().replace( /[-:]/g, '' ).replace( /\.\d+/, '' );
					var blob = new Blob( [ Weg.gremiumIcs( plan, d.linie, stempel ) ], { type: 'text/calendar;charset=utf-8' } );
					var a = el( 'a' );
					a.href = URL.createObjectURL( blob );
					a.download = 'Bildungsfahrplan-Gremium.ics';
					document.body.appendChild( a );
					a.click();
					setTimeout( function () {
						URL.revokeObjectURL( a.href );
						a.remove();
					}, 1000 );
				} ) );
				if ( d.beschluss ) {
					var b = el( 'a', 'bil-link', 'Beschlussvorlagen für alle (Word, ' + Math.min( ids.length, 30 ) + ' Schreiben)' );
					b.href = d.beschluss + ids.slice( 0, 30 ).join( '-' );
					b.setAttribute( 'rel', 'nofollow' );
					akt.appendChild( b );
				}
			}
			akt.appendChild( kopierKnopf() );
			akt.appendChild( knopf( 'bil-link', 'Gremium leeren', function () {
				if ( window.confirm( 'Alle Personen aus dem Gremiumsplan entfernen?' ) ) {
					gremium = [];
					planOffen = false;
					gremiumZeichnen();
				}
			} ) );
			sek.appendChild( akt );
			sek.appendChild( el( 'p', 'bil-fahrkarte__fuss', 'Kürzel stehen nur auf dieser Seite. Ein geteilter Link enthält keine Kürzel – dort heißen die Personen „Mitglied 1, 2 …“.' ) );
			return sek;
		}

		function zuruecksetzen() {
			s = null;
			stapel = [];
			antworten = [];
			gewaehlt = {};
			karteAktiv = null;
			markierungLoeschen( wurzel );
			box.hidden = true;
			box.innerHTML = '';
			startWahl.hidden = false;
			linkSchreiben();
		}

		function starten( modus ) {
			s = Weg.start( d, modus );
			stapel = [];
			antworten = [];
			gewaehlt = {};
			startWahl.hidden = true;
			box.hidden = false;
		}

		box.tabIndex = -1;
		startWahl.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '[data-bil-modus]' );
			if ( ! b ) {
				return;
			}
			starten( b.getAttribute( 'data-bil-modus' ) );
			zeigeFrage();
		} );

		// Ortsfilter wirkt auch auf die Terminvorschläge der Fahrkarte.
		if ( ortWahl ) {
			ortWahl.addEventListener( 'change', function () {
				if ( karteAktiv && karteAktiv.zeichnen ) {
					karteAktiv.zeichnen();
					linkSchreiben();
				}
				if ( gremium.length ) {
					gremiumZeichnen();
				}
			} );
		}

		// Geteilter Link: Antworten abspielen und Ergebnis zeigen.
		var h = location.hash.indexOf( '#' + HASH ) === 0 ? Weg.dekodieren( location.hash.slice( HASH.length + 1 ) ) : null;
		if ( h && h.gremium && h.gremium.length ) {
			gremium = h.gremium;
			planOffen = true;
		}
		if ( h && ! h.antworten.length && 'neu' !== h.modus ) {
			h = null; // nur Gremium im Link, keine laufende Einschätzung
		}
		if ( h ) {
			starten( h.modus );
			s = Weg.wiederholen( d, h.modus, h.antworten );
			antworten = h.antworten.slice( 0, h.antworten.length );
			gewaehlt = h.gewaehlt;
			if ( h.ort && ortWahl ) {
				var gibt = Array.prototype.some.call( ortWahl.options, function ( o ) {
					return o.value === h.ort;
				} );
				if ( gibt ) {
					ortWahl.value = h.ort;
					ortWahl.dispatchEvent( new Event( 'change' ) );
				}
			}
			zeigeFrage();
		}
		if ( gremium.length ) {
			if ( ortWahl && location.hash ) {
				var hh = Weg.dekodieren( location.hash.slice( HASH.length + 1 ) );
				if ( hh && hh.ort && ! ortWahl.value ) {
					ortWahl.value = hh.ort;
					ortWahl.dispatchEvent( new Event( 'change' ) );
				}
			}
			gremiumZeichnen();
		}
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
