<?php
/**
 * Bildungsfahrplan: Linien mit Haltestellen, Selbsteinschätzung, Quereinstieg.
 *
 * ============================================================================
 *  WORUM ES GEHT
 * ============================================================================
 *  Neu gewählte Betriebsratsmitglieder (später auch SBV, JAV, Vertrauensleute)
 *  sehen ihre Ausbildung als Bahnlinie. Jede Haltestelle steht für ein Seminar,
 *  eine Reihe oder ein regionales Angebot. Wer schon Vorwissen hat, beantwortet
 *  Fragen in Fahrtrichtung. Die erste Frage, die er nicht beantworten kann, ist
 *  der Stopp und damit der Quereinstieg.
 *
 *  Das Modul ist ZUSÄTZLICH. Suche, Detailseiten und Reihen bleiben, wie sie
 *  sind; der Fahrplan liest nur.
 *
 *  Öffentlich: [bi_fahrplan linie="betriebsrat"] zeigt eine Linie als
 *  senkrechte Strecke mit Abfahrtstafeln (kommende Termine, Ortsfilter).
 *  Themenfelder hängen als aufklappbare Zweige an ihrem Umsteigebahnhof.
 *
 * ============================================================================
 *  DATENMODELL (Phase 1)
 * ============================================================================
 *  Linie       = Beitragstyp „bi_linie" (Titel, Einleitung im Editor,
 *                Schlüssel, Farbe, Zielgruppe).
 *  Haltestelle = Eintrag in der JSON-Liste _bil_haltestellen an der Linie:
 *
 *      id        global eindeutig über alle Linien (H01, H02 …), damit eine
 *                Linie auf Haltestellen einer anderen verweisen kann
 *                (Leitung und Gremien kommt erst nach BR kompakt).
 *      name      Anzeigename
 *      abschnitt Grundlagen, Themenfeld …
 *      stufe     0–4 (0 = Ringlinie)
 *      art       pflicht | grundlage | wahl | spezialisierung | umstieg |
 *                regional | ring
 *      titel     Seminartitel, an denen die Termine hängen – Präsenz UND
 *                Online. Titel statt Seminarnummer: die gilt nur für einen
 *                Jahrgang, der Titel überlebt den Wechsel.
 *      nach      Vorgänger [{id, formal}]. formal = die Voraussetzung lautet
 *                „Teilnahme am Seminar …" – solche Haltestellen werden nie
 *                übersprungen, nur als möglicher Quereinstieg markiert.
 *      hinweis   z. B. „Erforderlich für: Wirtschaftsausschuss" am Umstieg
 *      besucht   regionale Haltestellen: nur „Schon besucht? ja/nein"
 *      fragen    {einstieg, praxis:[{frage, bezug}]}
 *      themen_hash  Fingerabdruck der Themen, als die Fragen zuletzt geprüft
 *                wurden. Weicht er ab, meldet die Prüfliste „Themen geändert".
 *
 *  Warum JSON an der Linie und keine eigene Tabelle: Eine Linie wird als
 *  Ganzes gepflegt, umsortiert und exportiert. Rund hundert Haltestellen
 *  passen bequem in ein Meta-Feld, und es gibt kein Schema zu migrieren.
 *
 * ============================================================================
 *  OHNE KI (Festlegung 12.11.2026)
 * ============================================================================
 *  Das Modul funktioniert vollständig ohne KI. Gespeicherte Fragen gelten
 *  immer; fehlen sie, baut ersatzfragen() sie regelbasiert aus Titel und
 *  Stichpunkten der Themen. KI wäre später höchstens ein optionaler Knopf.
 *
 * ============================================================================
 *  NUR AUF DER ZENTRALE (Festlegung 12.11.2026)
 * ============================================================================
 *  Linien pflegt nur die Zentrale (oder eine Einzelinstallation ohne
 *  Abgleich). Auf einer Quelle bleibt das Modul stumm: kein Menü, keine
 *  Speicherung. Der Abgleich fließt nur Quelle → Zentrale; Linien müssten
 *  sonst als erste Daten in die Gegenrichtung laufen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BI_Fahrplan {

	/** Beitragstyp der Linie */
	const CPT = 'bi_linie';

	/** Meta-Felder der Linie */
	const META_HALTESTELLEN = '_bil_haltestellen';
	const META_SCHLUESSEL   = '_bil_schluessel';
	const META_FARBE        = '_bil_farbe';
	const META_ZIELGRUPPE   = '_bil_zielgruppe';

	/** Mitgelieferte Startbelegung (aus der bestätigten Prüfliste erzeugt) */
	const STARTBELEGUNG = 'assets/data/fahrplan-startbelegung.json';

	/** Arten einer Haltestelle => Beschriftung */
	const ARTEN = array(
		'pflicht'         => 'Pflicht',
		'grundlage'       => 'Grundlage',
		'wahl'            => 'Wahl',
		'spezialisierung' => 'Spezialisierung',
		'umstieg'         => 'Umstieg',
		'regional'        => 'Regional',
		'ring'            => 'Ring',
	);

	/** Antwortskalen der Selbsteinschätzung */
	const SKALA_EINSTIEG = array( 'neu' => 'neu für mich', 'teilweise' => 'teilweise', 'sicher' => 'sicher' );
	const SKALA_PRAXIS   = array( 'nicht' => 'könnte ich nicht', 'hilfe' => 'nur mit Hilfe', 'selbst' => 'könnte ich selbst', 'erklaeren' => 'könnte ich anderen erklären' );
	const SKALA_BESUCHT  = array( 'ja' => 'ja', 'nein' => 'nein' );

	public static function init() {
		// Den Shortcode gibt es überall, damit er auf einer Quelle nicht als
		// roher Text „[bi_fahrplan]" auf der Seite steht. Dort bleibt er leer.
		add_shortcode( 'bi_fahrplan', array( __CLASS__, 'shortcode' ) );
		if ( ! self::aktiv() ) {
			return; // Quelle: Modul bleibt stumm
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_beschluss' ) );
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'hinweis_startbelegung' ) );
		add_action( 'admin_post_bi_fahrplan_start', array( __CLASS__, 'handle_startbelegung' ) );
		add_action( 'admin_post_bi_fahrplan_export', array( __CLASS__, 'handle_export' ) );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'admin_columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'admin_column_content' ), 10, 2 );
	}

	/** Auf einer Quelle des Abgleichs bleibt der Fahrplan aus. */
	public static function aktiv() {
		return ! ( class_exists( 'BI_Sync' ) && method_exists( 'BI_Sync', 'ist_quelle' ) && BI_Sync::ist_quelle() );
	}

	public static function register() {
		register_post_type( self::CPT, array(
			'labels' => array(
				'name'          => 'Bildungsfahrplan',
				'singular_name' => 'Linie',
				'add_new'       => 'Neue Linie',
				'add_new_item'  => 'Neue Linie anlegen',
				'edit_item'     => 'Linie bearbeiten',
				'search_items'  => 'Linien durchsuchen',
				'not_found'     => 'Keine Linien gefunden',
				'menu_name'     => 'Bildungsfahrplan',
				'all_items'     => 'Bildungsfahrplan',
			),
			// Phase 1: nur Pflege. Die öffentliche Ansicht kommt mit Phase 2 als Shortcode.
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => 'bi-seminarsuche',
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor' ),
		) );
	}

	/* ===================================================================
	 *  Reine Hilfsfunktionen (ohne Datenbank, siehe tests/test-fahrplan.php)
	 * =================================================================== */

	/**
	 * Vergleichsform eines Titels – dieselbe Regel wie BI_Verweise::norm(),
	 * hier eigenständig, damit der Fahrplan auch ohne das Verweise-Modul läuft.
	 */
	/** Ungültiges UTF-8 ersetzen – sonst liefern die /u-Muster null statt Text. */
	public static function utf8( $s ) {
		$s = (string) $s;
		if ( '' === $s || preg_match( '//u', $s ) ) {
			return $s;
		}
		return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : utf8_encode( $s );
	}

	public static function norm( $s ) {
		$s = self::utf8( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
		$s = str_replace( "\xC2\xAD", '', $s );
		$s = str_replace( array( '–', '—', '‑', '‐' ), '-', $s );
		$s = str_replace( array( '„', '“', '”', '»', '«', '‚', '‘', '’' ), '"', $s );
		$s = preg_replace( '/\s+/u', ' ', $s );
		$s = preg_replace( '/\s+-\s*|\s*-\s+/u', ' - ', $s );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $s ), 'UTF-8' ) : strtolower( trim( $s ) );
	}

	/**
	 * Vorgänger aus der Kurzschreibweise lesen: „H01!, H02" –
	 * das Ausrufezeichen markiert eine formale Voraussetzung.
	 *
	 * @return array [ ['id'=>'H01','formal'=>true], … ]
	 */
	public static function parse_nach( $text ) {
		$out  = array();
		$seen = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $text ) as $teil ) {
			$teil = strtoupper( trim( $teil ) );
			if ( '' === $teil ) {
				continue;
			}
			$formal = '!' === substr( $teil, -1 );
			$id     = rtrim( $teil, '!' );
			if ( ! preg_match( '/^[A-Z][A-Z0-9_-]{0,15}$/', $id ) || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array( 'id' => $id, 'formal' => $formal );
		}
		return $out;
	}

	/** Gegenstück zu parse_nach(). */
	public static function nach_text( $nach ) {
		$teile = array();
		foreach ( (array) $nach as $n ) {
			if ( ! empty( $n['id'] ) ) {
				$teile[] = $n['id'] . ( ! empty( $n['formal'] ) ? '!' : '' );
			}
		}
		return implode( ', ', $teile );
	}

	/** Text eines Feldes säubern (eine Zeile). */
	private static function zeile( $s ) {
		$s = wp_strip_all_tags( (string) $s );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Eine Haltestelle in die gespeicherte Form bringen. Unbekanntes fällt weg,
	 * Fehlendes bekommt einen leeren Wert – so muss niemand beim Lesen prüfen.
	 */
	public static function sanitize_haltestelle( $h ) {
		$h   = is_array( $h ) ? $h : array();
		$id  = strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $h['id'] ?? '' ) ) );
		$art = (string) ( $h['art'] ?? '' );

		$nach = $h['nach'] ?? array();
		if ( is_string( $nach ) ) {
			$nach = self::parse_nach( $nach );
		}
		$nach_sauber = array();
		foreach ( (array) $nach as $n ) {
			$nid = strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $n['id'] ?? '' ) ) );
			if ( '' !== $nid && $nid !== $id ) {
				$nach_sauber[ $nid ] = array( 'id' => $nid, 'formal' => ! empty( $n['formal'] ) );
			}
		}

		$titel = $h['titel'] ?? array();
		if ( is_string( $titel ) ) {
			$titel = preg_split( '/\r\n|\r|\n/', $titel );
		}
		$titel = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'zeile' ), (array) $titel ), 'strlen' ) ) );

		$fragen = is_array( $h['fragen'] ?? null ) ? $h['fragen'] : array();
		$praxis = array();
		foreach ( (array) ( $fragen['praxis'] ?? array() ) as $p ) {
			$frage = self::zeile( is_array( $p ) ? ( $p['frage'] ?? '' ) : $p );
			if ( '' !== $frage ) {
				$praxis[] = array( 'frage' => $frage, 'bezug' => self::zeile( is_array( $p ) ? ( $p['bezug'] ?? '' ) : '' ) );
			}
		}

		$stufe = (int) ( $h['stufe'] ?? 0 );

		return array(
			'id'          => $id,
			'name'        => self::zeile( $h['name'] ?? '' ),
			'abschnitt'   => self::zeile( $h['abschnitt'] ?? '' ),
			'stufe'       => max( 0, min( 4, $stufe ) ),
			'art'         => isset( self::ARTEN[ $art ] ) ? $art : 'wahl',
			'titel'       => $titel,
			'nach'        => array_values( $nach_sauber ),
			'hinweis'     => self::zeile( $h['hinweis'] ?? '' ),
			'besucht'     => self::zeile( $h['besucht'] ?? '' ),
			'fragen'      => array(
				'einstieg' => self::zeile( $fragen['einstieg'] ?? '' ),
				'praxis'   => array_slice( $praxis, 0, 6 ),
			),
			'themen_hash' => preg_replace( '/[^a-f0-9]/', '', (string) ( $h['themen_hash'] ?? '' ) ),
		);
	}

	/** Ganze Liste säubern; Einträge ohne ID oder Namen fallen weg. */
	public static function sanitize_haltestellen( $liste ) {
		$out = array();
		foreach ( (array) $liste as $h ) {
			$s = self::sanitize_haltestelle( $h );
			if ( '' !== $s['id'] && '' !== $s['name'] ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * Stichpunkte aus „Themen im Seminar". Verstanden werden <li>-Listen (so
	 * speichert der Import) und Aufzählungszeichen • und ▸ (so liefern die
	 * GBi-Tabelle und die Online-Daten).
	 */
	public static function stichpunkte( $themen ) {
		$t = self::utf8( $themen );
		if ( preg_match_all( '#<li[^>]*>(.*?)</li>#is', $t, $m ) ) {
			$items = $m[1];
		} else {
			$items = preg_split( '/\s*[•▸]\s*/u', $t );
		}
		$out = array();
		foreach ( $items as $i ) {
			// Nicht trim() mit „•▸" in der Zeichenliste: trim arbeitet byteweise und
			// schnitte so das letzte Byte eines anderen Mehrbyte-Zeichens ab.
			$i = (string) preg_replace( '/\s+/u', ' ', self::utf8( html_entity_decode( wp_strip_all_tags( $i ), ENT_QUOTES, 'UTF-8' ) ) );
			$i = trim( (string) preg_replace( '/^[\s•▸-]+|[\s•▸-]+$/u', '', $i ) );
			if ( '' !== $i && ! in_array( $i, $out, true ) && 'Themen im Seminar' !== $i ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/** Fingerabdruck der Stichpunkte (unabhängig von Formatierung und Groß/klein). */
	public static function themen_hash( $stichpunkte ) {
		if ( ! $stichpunkte ) {
			return '';
		}
		return md5( implode( '|', array_map( array( __CLASS__, 'norm' ), (array) $stichpunkte ) ) );
	}

	/**
	 * Ersatzfragen ohne KI: Einstiegsfrage aus Titel und zwei Stichpunkten,
	 * Praxisfragen = die ersten drei Stichpunkte unverändert.
	 */
	public static function ersatzfragen( $name, $stichpunkte ) {
		$sp       = array_values( (array) $stichpunkte );
		$einstieg = 'Wie sicher bist du bei „' . $name . '“?';
		if ( $sp ) {
			$einstieg .= ' Zum Beispiel: ' . implode( '; ', array_slice( $sp, 0, 2 ) );
		}
		$praxis = array();
		foreach ( array_slice( $sp, 0, 3 ) as $s ) {
			$praxis[] = array( 'frage' => $s, 'bezug' => $s );
		}
		return array( 'einstieg' => $einstieg, 'praxis' => $praxis );
	}

	/**
	 * Die Fragen, die der Fahrplan für eine Haltestelle stellt.
	 *
	 * @param array $h           gesäuberte Haltestelle
	 * @param array $stichpunkte aktuelle Stichpunkte ihrer Themen
	 * @return array [art=>'besucht'|'fragen'|'keine', einstieg, praxis, quelle=>'gespeichert'|'ersatz', themen_geaendert=>bool]
	 */
	public static function fragen( $h, $stichpunkte ) {
		if ( 'ring' === $h['art'] || 'umstieg' === $h['art'] ) {
			return array( 'art' => 'keine', 'einstieg' => '', 'praxis' => array(), 'quelle' => '', 'themen_geaendert' => false );
		}
		if ( '' !== $h['besucht'] || 'regional' === $h['art'] ) {
			$frage = '' !== $h['besucht'] ? $h['besucht'] : 'Hast du »' . $h['name'] . '« schon besucht?';
			return array( 'art' => 'besucht', 'einstieg' => $frage, 'praxis' => array(), 'quelle' => 'gespeichert', 'themen_geaendert' => false );
		}
		$hash      = self::themen_hash( $stichpunkte );
		$geaendert = '' !== $h['themen_hash'] && '' !== $hash && $hash !== $h['themen_hash'];
		if ( '' !== $h['fragen']['einstieg'] ) {
			return array(
				'art'              => 'fragen',
				'einstieg'         => $h['fragen']['einstieg'],
				'praxis'           => $h['fragen']['praxis'],
				'quelle'           => 'gespeichert',
				'themen_geaendert' => $geaendert,
			);
		}
		$e = self::ersatzfragen( $h['name'], $stichpunkte );
		return array( 'art' => 'fragen', 'einstieg' => $e['einstieg'], 'praxis' => $e['praxis'], 'quelle' => 'ersatz', 'themen_geaendert' => false );
	}

	/**
	 * Fahrtrichtung: Haltestellen so ordnen, dass jeder Vorgänger vor seinem
	 * Nachfolger kommt. Bei Gleichstand gilt die gepflegte Reihenfolge.
	 * Vorgänger aus anderen Linien gelten als schon erreicht.
	 *
	 * @return array [ 'ids' => [..], 'zyklus' => [ids, die in einem Kreis hängen] ]
	 */
	public static function reihenfolge( $haltestellen ) {
		$pos  = array();
		$offen = array();
		foreach ( $haltestellen as $i => $h ) {
			$pos[ $h['id'] ] = $i;
		}
		foreach ( $haltestellen as $h ) {
			$offen[ $h['id'] ] = array();
			foreach ( $h['nach'] as $n ) {
				if ( isset( $pos[ $n['id'] ] ) ) {
					$offen[ $h['id'] ][ $n['id'] ] = true;
				}
			}
		}
		$ids = array();
		while ( $offen ) {
			$bereit = null;
			foreach ( $offen as $id => $vor ) {
				if ( ! $vor && ( null === $bereit || $pos[ $id ] < $pos[ $bereit ] ) ) {
					$bereit = $id;
				}
			}
			if ( null === $bereit ) {
				break; // Kreis
			}
			$ids[] = $bereit;
			unset( $offen[ $bereit ] );
			foreach ( $offen as $id => $vor ) {
				unset( $offen[ $id ][ $bereit ] );
			}
		}
		$zyklus = array_keys( $offen );
		usort( $zyklus, function ( $a, $b ) use ( $pos ) {
			return $pos[ $a ] - $pos[ $b ];
		} );
		return array( 'ids' => array_merge( $ids, $zyklus ), 'zyklus' => $zyklus );
	}

	/**
	 * Strukturfehler über ALLE Linien: doppelte IDs, unbekannte Vorgänger, Kreise.
	 *
	 * @param array $linien [schluessel => [haltestellen]]
	 * @return array Fehlertexte
	 */
	public static function strukturfehler( $linien ) {
		$fehler = array();
		$wo     = array();
		foreach ( $linien as $schl => $hs ) {
			foreach ( $hs as $h ) {
				if ( isset( $wo[ $h['id'] ] ) ) {
					$fehler[] = sprintf( 'ID %s kommt doppelt vor (%s und %s).', $h['id'], $wo[ $h['id'] ], $schl );
				}
				$wo[ $h['id'] ] = $schl;
			}
		}
		foreach ( $linien as $schl => $hs ) {
			foreach ( $hs as $h ) {
				foreach ( $h['nach'] as $n ) {
					if ( ! isset( $wo[ $n['id'] ] ) ) {
						$fehler[] = sprintf( '%s „%s“: Vorgänger %s gibt es nicht.', $h['id'], $h['name'], $n['id'] );
					}
				}
			}
			$r = self::reihenfolge( $hs );
			if ( $r['zyklus'] ) {
				$fehler[] = sprintf( 'Linie %s: Die Haltestellen %s verweisen im Kreis aufeinander.', $schl, implode( ', ', $r['zyklus'] ) );
			}
		}
		return $fehler;
	}

	/**
	 * Eine Startbelegung (JSON) lesen und prüfen.
	 *
	 * @return array|WP_Error|null [linien => [...]] oder null, wenn die Datei fehlt/kaputt ist
	 */
	public static function lies_paket( $json ) {
		$d = json_decode( (string) $json, true );
		if ( ! is_array( $d ) || empty( $d['linien'] ) || ! is_array( $d['linien'] ) ) {
			return null;
		}
		$linien = array();
		foreach ( $d['linien'] as $l ) {
			$schl = sanitize_key( $l['schluessel'] ?? '' );
			if ( '' === $schl ) {
				continue;
			}
			$linien[] = array(
				'schluessel'   => $schl,
				'titel'        => self::zeile( $l['titel'] ?? $schl ),
				'farbe'        => self::farbe( $l['farbe'] ?? '' ),
				'zielgruppe'   => self::zeile( $l['zielgruppe'] ?? '' ),
				'einleitung'   => (string) ( $l['einleitung'] ?? '' ),
				'haltestellen' => self::sanitize_haltestellen( $l['haltestellen'] ?? array() ),
			);
		}
		return $linien ? array( 'linien' => $linien ) : null;
	}

	/** Hex-Farbe oder leer. */
	public static function farbe( $s ) {
		$s = trim( (string) $s );
		return preg_match( '/^#[0-9a-fA-F]{6}$/', $s ) ? strtoupper( $s ) : '';
	}

	/* ===================================================================
	 *  Daten lesen
	 * =================================================================== */

	/** Haltestellen einer Linie. */
	public static function haltestellen( $post_id ) {
		$raw = get_post_meta( $post_id, self::META_HALTESTELLEN, true );
		$arr = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		return self::sanitize_haltestellen( is_array( $arr ) ? $arr : array() );
	}

	/** Alle Linien (alle Status außer Papierkorb): post_id => [schluessel, titel, haltestellen]. */
	public static function alle_linien() {
		$posts = get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		) );
		$out = array();
		foreach ( $posts as $p ) {
			$out[ $p->ID ] = array(
				'schluessel'   => (string) get_post_meta( $p->ID, self::META_SCHLUESSEL, true ),
				'titel'        => $p->post_title,
				'haltestellen' => self::haltestellen( $p->ID ),
			);
		}
		return $out;
	}

	/**
	 * Kommende, sichtbare Termine zu einer Menge Titel – EINE Abfrage.
	 *
	 * @param array $titel Seminartitel
	 * @return array norm(Titel) => [ ['id'=>int,'pt'=>string,'start'=>string], … ] nach Datum
	 */
	public static function termine_zu_titeln( $titel ) {
		global $wpdb;
		$titel = array_values( array_unique( array_filter( (array) $titel, 'strlen' ) ) );
		if ( ! $titel ) {
			return array();
		}
		// Titel in der DB können Doppel-Leerzeichen oder andere Striche tragen. Deshalb
		// nicht per IN über den Titel filtern, sondern alle kommenden Termine holen und
		// in PHP über norm() vergleichen – wenige tausend Zeilen, ein Aufruf je Seite.
		$pts  = function_exists( 'bi_seminar_post_types' ) ? bi_seminar_post_types() : array( BI_CPT );
		$in   = implode( ',', array_fill( 0, count( $pts ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, p.post_type, m.meta_value AS start
			   FROM {$wpdb->posts} p
			  INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_bi_startdatum'
			   LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_bi_anzeigen'
			  WHERE p.post_type IN ($in)
			    AND p.post_status = 'publish'
			    AND m.meta_value >= %s
			    AND ( a.meta_value IS NULL OR a.meta_value <> '0' )
			  ORDER BY m.meta_value ASC, p.ID ASC",
			array_merge( $pts, array( current_time( 'Y-m-d' ) ) )
		) );
		$gesucht = array_flip( array_map( array( __CLASS__, 'norm' ), $titel ) );
		$map     = array();
		foreach ( (array) $rows as $r ) {
			$k = self::norm( $r->post_title );
			if ( isset( $gesucht[ $k ] ) ) {
				$map[ $k ][] = array( 'id' => (int) $r->ID, 'pt' => $r->post_type, 'start' => $r->start );
			}
		}
		return $map;
	}

	/**
	 * Stichpunkte einer Haltestelle: aus dem nächsten Termin des ersten Titels,
	 * der überhaupt Themen trägt.
	 */
	public static function stichpunkte_fuer( $h, $termine ) {
		foreach ( $h['titel'] as $t ) {
			foreach ( $termine[ self::norm( $t ) ] ?? array() as $termin ) {
				$sp = self::stichpunkte( get_post_meta( $termin['id'], '_bi_themen', true ) );
				if ( $sp ) {
					return $sp;
				}
			}
		}
		return array();
	}

	/* ===================================================================
	 *  Admin: Metaboxen
	 * =================================================================== */

	public static function admin_assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style( 'bi-fahrplan-admin', BI_URL . 'assets/css/fahrplan-admin.css', array(), BI_VERSION );
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script( 'bi-fahrplan-admin', BI_URL . 'assets/js/fahrplan-admin.js', array(), BI_VERSION, true );
		}
	}

	public static function add_meta_boxes() {
		add_meta_box( 'bi-linie-angaben', 'Angaben zur Linie', array( __CLASS__, 'render_angaben' ), self::CPT, 'side', 'high' );
		add_meta_box( 'bi-linie-pruefung', 'Prüfliste', array( __CLASS__, 'render_pruefung' ), self::CPT, 'normal', 'high' );
		add_meta_box( 'bi-linie-haltestellen', 'Haltestellen', array( __CLASS__, 'render_haltestellen' ), self::CPT, 'normal', 'default' );
	}

	public static function render_angaben( $post ) {
		wp_nonce_field( 'bi_linie_speichern', 'bi_linie_nonce' );
		$schl  = (string) get_post_meta( $post->ID, self::META_SCHLUESSEL, true );
		$farbe = (string) get_post_meta( $post->ID, self::META_FARBE, true );
		$ziel  = (string) get_post_meta( $post->ID, self::META_ZIELGRUPPE, true );
		?>
		<p><label for="bil-schluessel"><strong>Schlüssel</strong></label><br>
			<input type="text" id="bil-schluessel" name="bil_schluessel" value="<?php echo esc_attr( $schl ); ?>" class="widefat" pattern="[a-z0-9-]+">
			<span class="description">Kurzname für Shortcode und Export, z. B. <code>betriebsrat</code>.</span></p>
		<p><label for="bil-farbe"><strong>Linienfarbe</strong></label><br>
			<input type="color" id="bil-farbe" name="bil_farbe" value="<?php echo esc_attr( $farbe ? $farbe : '#C4161C' ); ?>"></p>
		<p><label for="bil-zielgruppe"><strong>Zielgruppe</strong></label><br>
			<textarea id="bil-zielgruppe" name="bil_zielgruppe" class="widefat" rows="2"><?php echo esc_textarea( $ziel ); ?></textarea></p>
		<?php if ( '' !== $schl ) : ?>
			<p><strong>Auf einer Seite einbinden</strong><br>
				<code>[bi_fahrplan linie="<?php echo esc_html( $schl ); ?>"]</code><br>
				<span class="description">Entwürfe sieht nur die Redaktion.</span></p>
		<?php endif; ?>
		<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bi_fahrplan_export&linie=' . $post->ID ), 'bi_fahrplan_export' ) ); ?>">Linie als JSON exportieren</a></p>
		<?php
	}

	/**
	 * Prüfliste: was an der Linie fehlt oder sich geändert hat. Wird bei jedem
	 * Öffnen neu berechnet – sie speichert nichts.
	 */
	public static function render_pruefung( $post ) {
		$hs      = self::haltestellen( $post->ID );
		$linien  = array();
		foreach ( self::alle_linien() as $pid => $l ) {
			$linien[ '' !== $l['schluessel'] ? $l['schluessel'] : 'linie-' . $pid ] = $l['haltestellen'];
		}
		$fehler  = self::strukturfehler( $linien );
		$alle_t  = array();
		foreach ( $hs as $h ) {
			$alle_t = array_merge( $alle_t, $h['titel'] );
		}
		$termine = self::termine_zu_titeln( $alle_t );
		$zeilen  = self::pruef_zeilen( $hs, $termine );

		$zaehler = array( 'ok' => 0, 'warn' => 0, 'fehler' => 0 );
		foreach ( $zeilen as $z ) {
			$zaehler[ $z['stufe'] ]++;
		}
		?>
		<div class="bil-pruefung">
			<?php if ( $fehler ) : ?>
				<div class="notice notice-error inline"><p><strong>Aufbau der Linien:</strong></p><ul>
					<?php foreach ( $fehler as $f ) : ?><li><?php echo esc_html( $f ); ?></li><?php endforeach; ?>
				</ul></div>
			<?php endif; ?>
			<p class="bil-summe">
				<span class="bil-chip bil-ok"><?php echo (int) $zaehler['ok']; ?> in Ordnung</span>
				<span class="bil-chip bil-warn"><?php echo (int) $zaehler['warn']; ?> mit Hinweis</span>
				<span class="bil-chip bil-fehler"><?php echo (int) $zaehler['fehler']; ?> mit Fehler</span>
			</p>
			<?php if ( $zaehler['warn'] + $zaehler['fehler'] ) : ?>
			<table class="widefat striped bil-pruef-tabelle">
				<thead><tr><th>ID</th><th>Haltestelle</th><th>Nächster Termin</th><th>Befund</th></tr></thead>
				<tbody>
				<?php foreach ( $zeilen as $z ) : ?>
					<?php if ( 'ok' === $z['stufe'] ) { continue; } ?>
					<tr class="bil-<?php echo esc_attr( $z['stufe'] ); ?>">
						<td><?php echo esc_html( $z['id'] ); ?></td>
						<td><?php echo esc_html( $z['name'] ); ?></td>
						<td><?php echo $z['termin'] ? esc_html( date_i18n( 'd.m.Y', strtotime( $z['termin'] ) ) ) : '–'; ?></td>
						<td><?php echo esc_html( implode( ' · ', $z['befund'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
			<p class="description">Haken „Themen geprüft“ in der Haltestelle setzen und speichern, sobald die Fragen zu geänderten Themen passen.</p>
		</div>
		<?php
	}

	/**
	 * Befund je Haltestelle (auch für Tests und spätere Ansichten nutzbar).
	 *
	 * @return array [ ['id','name','stufe'=>'ok'|'warn'|'fehler','befund'=>[],'termin'=>'Y-m-d'|'' ], … ]
	 */
	public static function pruef_zeilen( $hs, $termine ) {
		$ids = array();
		foreach ( $hs as $h ) {
			$ids[ $h['id'] ] = true;
		}
		$out = array();
		foreach ( $hs as $h ) {
			$befund = array();
			$stufe  = 'ok';
			$termin = '';
			foreach ( $h['titel'] as $t ) {
				$first = $termine[ self::norm( $t ) ][0] ?? null;
				if ( $first && ( '' === $termin || $first['start'] < $termin ) ) {
					$termin = $first['start'];
				}
			}
			$braucht_termin = ! in_array( $h['art'], array( 'umstieg', 'regional' ), true );
			if ( $braucht_termin && ! $h['titel'] ) {
				$befund[] = 'kein Seminartitel hinterlegt';
				$stufe    = 'fehler';
			} elseif ( $braucht_termin && '' === $termin ) {
				$befund[] = 'kein kommender Termin';
				$stufe    = 'warn';
			}
			$sp = $termin ? self::stichpunkte_fuer( $h, $termine ) : array();
			$f  = self::fragen( $h, $sp );
			if ( 'fragen' === $f['art'] ) {
				if ( 'ersatz' === $f['quelle'] ) {
					$befund[] = $sp ? 'keine eigenen Fragen – Ersatzfragen aus den Themen' : 'keine eigenen Fragen und keine Themen – nur Grobfrage';
					$stufe    = 'fehler' === $stufe ? $stufe : 'warn';
				} elseif ( $f['themen_geaendert'] ) {
					$befund[] = 'Themen geändert – Fragen prüfen';
					$stufe    = 'fehler' === $stufe ? $stufe : 'warn';
				} elseif ( count( $f['praxis'] ) < 3 && $sp ) {
					$befund[] = 'weniger als drei Praxisfragen';
					$stufe    = 'fehler' === $stufe ? $stufe : 'warn';
				}
			}
			foreach ( $h['nach'] as $n ) {
				if ( ! isset( $ids[ $n['id'] ] ) ) {
					$befund[] = 'Vorgänger ' . $n['id'] . ' aus anderer Linie';
				}
			}
			$out[] = array( 'id' => $h['id'], 'name' => $h['name'], 'stufe' => $stufe, 'befund' => $befund, 'termin' => $termin );
		}
		return $out;
	}

	/**
	 * Haltestellen-Editor. Die Felder tragen KEINE name-Attribute: Beim Absenden
	 * packt fahrplan-admin.js alles in ein einziges JSON-Feld. Rund hundert
	 * Haltestellen mal fünfzehn Felder lägen sonst über max_input_vars (1000),
	 * und PHP würde den Rest stillschweigend abschneiden.
	 */
	public static function render_haltestellen( $post ) {
		$hs = self::haltestellen( $post->ID );
		?>
		<input type="hidden" name="bil_haltestellen_json" id="bil-haltestellen-json" value="" data-bil-unveraendert="1">
		<p class="description">
			Reihenfolge = Fahrtrichtung bei Gleichstand. <strong>Vorgänger</strong> als IDs mit Komma, ein <code>!</code> dahinter
			heißt formale Voraussetzung (z. B. <code>H01!, H02</code>). <strong>Seminartitel</strong>: einer je Zeile, Präsenz und Online.
			IDs gelten über alle Linien.
		</p>
		<table class="widefat bil-hs-tabelle" id="bil-hs-tabelle">
			<thead><tr>
				<th class="bil-c-zug"></th><th>ID</th><th>Abschnitt</th><th>Stufe</th><th>Art</th><th>Haltestelle</th>
				<th>Seminartitel</th><th>Vorgänger</th><th class="bil-c-aktion"></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $hs as $h ) {
				self::render_zeile( $h );
			}
			?>
			</tbody>
		</table>
		<template id="bil-hs-vorlage"><?php self::render_zeile( self::sanitize_haltestelle( array( 'art' => 'wahl', 'stufe' => 3 ) ) ); ?></template>
		<p><button type="button" class="button" id="bil-hs-neu">Haltestelle hinzufügen</button>
			<span class="description"><?php echo (int) count( $hs ); ?> Haltestellen</span></p>
		<?php
	}

	/** Eine Haltestelle als Tabellenzeile plus aufklappbare Fragen. */
	private static function render_zeile( $h ) {
		$praxis = $h['fragen']['praxis'];
		while ( count( $praxis ) < 3 ) {
			$praxis[] = array( 'frage' => '', 'bezug' => '' );
		}
		?>
		<tr class="bil-hs" data-hash="<?php echo esc_attr( $h['themen_hash'] ); ?>">
			<td class="bil-c-zug">
				<button type="button" class="button-link bil-hoch" aria-label="nach oben">▲</button>
				<button type="button" class="button-link bil-runter" aria-label="nach unten">▼</button>
			</td>
			<td><input type="text" data-f="id" value="<?php echo esc_attr( $h['id'] ); ?>" size="5"></td>
			<td><input type="text" data-f="abschnitt" value="<?php echo esc_attr( $h['abschnitt'] ); ?>"></td>
			<td><select data-f="stufe">
				<?php for ( $i = 0; $i <= 4; $i++ ) : ?>
					<option value="<?php echo (int) $i; ?>" <?php selected( $h['stufe'], $i ); ?>><?php echo 0 === $i ? 'Ring' : (int) $i; ?></option>
				<?php endfor; ?>
			</select></td>
			<td><select data-f="art">
				<?php foreach ( self::ARTEN as $k => $l ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $h['art'], $k ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select></td>
			<td><input type="text" data-f="name" value="<?php echo esc_attr( $h['name'] ); ?>" class="bil-breit"></td>
			<td><textarea data-f="titel" rows="2" class="bil-breit"><?php echo esc_textarea( implode( "\n", $h['titel'] ) ); ?></textarea></td>
			<td><input type="text" data-f="nach" value="<?php echo esc_attr( self::nach_text( $h['nach'] ) ); ?>"></td>
			<td class="bil-c-aktion">
				<button type="button" class="button-link bil-fragen-auf">Fragen</button>
				<button type="button" class="button-link bil-loeschen" aria-label="Haltestelle entfernen">✕</button>
			</td>
		</tr>
		<tr class="bil-hs-fragen" hidden>
			<td></td>
			<td colspan="8">
				<div class="bil-fragen-raster">
					<label>Hinweis (Umstieg)<input type="text" data-f="hinweis" value="<?php echo esc_attr( $h['hinweis'] ); ?>"></label>
					<label>„Schon besucht?“-Frage (regional)<input type="text" data-f="besucht" value="<?php echo esc_attr( $h['besucht'] ); ?>"></label>
					<label class="bil-voll">Einstiegsfrage (Situation)<textarea data-f="einstieg" rows="2"><?php echo esc_textarea( $h['fragen']['einstieg'] ); ?></textarea></label>
					<?php foreach ( $praxis as $i => $p ) : ?>
						<label>Praxisfrage <?php echo (int) ( $i + 1 ); ?><input type="text" data-f="praxis_frage" value="<?php echo esc_attr( $p['frage'] ); ?>"></label>
						<label>Bezug in „Themen im Seminar“<input type="text" data-f="praxis_bezug" value="<?php echo esc_attr( $p['bezug'] ); ?>"></label>
					<?php endforeach; ?>
					<label class="bil-voll bil-haken"><input type="checkbox" data-f="geprueft"> Themen geprüft – aktuelle Themen als Stand für diese Fragen übernehmen</label>
				</div>
			</td>
		</tr>
		<?php
	}

	/* ===================================================================
	 *  Speichern
	 * =================================================================== */

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['bi_linie_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bi_linie_nonce'] ) ), 'bi_linie_speichern' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( BI_CAP ) ) {
			return;
		}

		$schl = sanitize_title( wp_unslash( $_POST['bil_schluessel'] ?? '' ) );
		update_post_meta( $post_id, self::META_SCHLUESSEL, $schl );
		update_post_meta( $post_id, self::META_FARBE, self::farbe( wp_unslash( $_POST['bil_farbe'] ?? '' ) ) );
		update_post_meta( $post_id, self::META_ZIELGRUPPE, sanitize_textarea_field( wp_unslash( $_POST['bil_zielgruppe'] ?? '' ) ) );

		// Ohne JavaScript kommt kein JSON an – dann bleiben die Haltestellen, wie sie sind.
		$json = isset( $_POST['bil_haltestellen_json'] ) ? (string) wp_unslash( $_POST['bil_haltestellen_json'] ) : '';
		if ( '' === $json ) {
			return;
		}
		$roh = json_decode( $json, true );
		if ( ! is_array( $roh ) ) {
			return;
		}

		$hs = self::sanitize_haltestellen( $roh );

		// „Themen geprüft": aktuellen Fingerabdruck übernehmen.
		$geprueft = array();
		foreach ( $roh as $r ) {
			if ( ! empty( $r['geprueft'] ) && ! empty( $r['id'] ) ) {
				$geprueft[ strtoupper( (string) $r['id'] ) ] = true;
			}
		}
		if ( $geprueft ) {
			$hs = self::hash_setzen( $hs, $geprueft );
		}

		self::speichere_haltestellen( $post_id, $hs );
	}

	/** Fingerabdruck der aktuellen Themen für die genannten IDs (null = alle) setzen. */
	public static function hash_setzen( $hs, $nur = null ) {
		$alle_t = array();
		foreach ( $hs as $h ) {
			$alle_t = array_merge( $alle_t, $h['titel'] );
		}
		$termine = self::termine_zu_titeln( $alle_t );
		foreach ( $hs as $i => $h ) {
			if ( null !== $nur && empty( $nur[ $h['id'] ] ) ) {
				continue;
			}
			$hs[ $i ]['themen_hash'] = self::themen_hash( self::stichpunkte_fuer( $h, $termine ) );
		}
		return $hs;
	}

	public static function speichere_haltestellen( $post_id, $hs ) {
		update_post_meta( $post_id, self::META_HALTESTELLEN, wp_slash( wp_json_encode( array_values( $hs ), JSON_UNESCAPED_UNICODE ) ) );
	}

	/* ===================================================================
	 *  Startbelegung und Export
	 * =================================================================== */

	/** Schlüssel der schon angelegten Linien. */
	private static function vorhandene_schluessel() {
		$out = array();
		foreach ( self::alle_linien() as $l ) {
			if ( '' !== $l['schluessel'] ) {
				$out[ $l['schluessel'] ] = true;
			}
		}
		return $out;
	}

	/** Startbelegung aus der mitgelieferten Datei, oder null. */
	public static function startbelegung() {
		$datei = BI_PATH . self::STARTBELEGUNG;
		if ( ! file_exists( $datei ) ) {
			return null;
		}
		return self::lies_paket( file_get_contents( $datei ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Hinweis mit Knopf in der Linienliste, solange Linien der Startbelegung fehlen. */
	public static function hinweis_startbelegung() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . self::CPT !== $screen->id || ! current_user_can( BI_CAP ) ) {
			return;
		}
		if ( isset( $_GET['bil_angelegt'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<div class="notice notice-success is-dismissible"><p>%d Linien als Entwurf angelegt. Einleitung schreiben, dann veröffentlichen.</p></div>', (int) $_GET['bil_angelegt'] ); // phpcs:ignore
		}
		$paket = self::startbelegung();
		if ( ! $paket ) {
			return;
		}
		$da     = self::vorhandene_schluessel();
		$fehlen = array();
		foreach ( $paket['linien'] as $l ) {
			if ( empty( $da[ $l['schluessel'] ] ) ) {
				$fehlen[] = $l['titel'] . ' (' . count( $l['haltestellen'] ) . ' Haltestellen)';
			}
		}
		if ( ! $fehlen ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=bi_fahrplan_start' ), 'bi_fahrplan_start' );
		printf(
			'<div class="notice notice-info"><p><strong>Startbelegung Bildungsfahrplan:</strong> %s</p><p><a class="button button-primary" href="%s">Als Entwurf anlegen</a></p></div>',
			esc_html( implode( ', ', $fehlen ) ),
			esc_url( $url )
		);
	}

	/** Fehlende Linien der Startbelegung als Entwurf anlegen. Vorhandene bleiben unberührt. */
	public static function handle_startbelegung() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_fahrplan_start' );
		$paket = self::startbelegung();
		$n     = 0;
		if ( $paket ) {
			$da = self::vorhandene_schluessel();
			foreach ( $paket['linien'] as $i => $l ) {
				if ( ! empty( $da[ $l['schluessel'] ] ) ) {
					continue;
				}
				$id = wp_insert_post( array(
					'post_type'    => self::CPT,
					'post_status'  => 'draft',
					'post_title'   => $l['titel'],
					'post_content' => wp_kses_post( $l['einleitung'] ),
					'menu_order'   => $i,
				), true );
				if ( is_wp_error( $id ) || ! $id ) {
					continue;
				}
				update_post_meta( $id, self::META_SCHLUESSEL, $l['schluessel'] );
				update_post_meta( $id, self::META_FARBE, $l['farbe'] );
				update_post_meta( $id, self::META_ZIELGRUPPE, $l['zielgruppe'] );
				// Fragen der Startbelegung gelten als zu den heutigen Themen geprüft.
				self::speichere_haltestellen( $id, self::hash_setzen( $l['haltestellen'] ) );
				$n++;
			}
		}
		wp_safe_redirect( add_query_arg( 'bil_angelegt', $n, admin_url( 'edit.php?post_type=' . self::CPT ) ) );
		exit;
	}

	/** Eine Linie als JSON herunterladen (gleiche Form wie die Startbelegung). */
	public static function handle_export() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_fahrplan_export' );
		$pid  = absint( $_GET['linie'] ?? 0 );
		$post = $pid ? get_post( $pid ) : null;
		if ( ! $post || self::CPT !== $post->post_type ) {
			wp_die( 'Linie nicht gefunden.' );
		}
		$schl  = (string) get_post_meta( $pid, self::META_SCHLUESSEL, true );
		$paket = array(
			'version' => 1,
			'stand'   => current_time( 'Y-m-d' ),
			'linien'  => array( array(
				'schluessel'   => $schl,
				'titel'        => $post->post_title,
				'farbe'        => (string) get_post_meta( $pid, self::META_FARBE, true ),
				'zielgruppe'   => (string) get_post_meta( $pid, self::META_ZIELGRUPPE, true ),
				'einleitung'   => $post->post_content,
				'haltestellen' => self::haltestellen( $pid ),
			) ),
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="fahrplan-' . sanitize_file_name( $schl ? $schl : 'linie-' . $pid ) . '.json"' );
		echo wp_json_encode( $paket, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/* ===================================================================
	 *  Frontend: Linienansicht [bi_fahrplan] (Phase 2, ohne Einschätzung)
	 * =================================================================== */

	public static function register_assets() {
		wp_register_style( 'bi-fahrplan', BI_URL . 'assets/css/fahrplan.css', array( 'bi-detailseiten' ), BI_VERSION );
		wp_register_script( 'bi-fahrplan', BI_URL . 'assets/js/fahrplan.js', array(), BI_VERSION, true );
	}

	/**
	 * Kommende Termine einer Haltestelle über alle ihre Titel, nach Datum.
	 *
	 * @param array $h       Haltestelle
	 * @param array $termine termine_zu_titeln()
	 * @return array post_id => ['id','pt','start']
	 */
	public static function termine_fuer_halt( $h, $termine ) {
		$out = array();
		foreach ( $h['titel'] as $t ) {
			foreach ( $termine[ self::norm( $t ) ] ?? array() as $termin ) {
				$out[ $termin['id'] ] = $termin;
			}
		}
		uasort( $out, function ( $a, $b ) {
			return strcmp( $a['start'], $b['start'] ) ?: $a['id'] - $b['id'];
		} );
		return $out;
	}

	/** Ort eines Termins in Kurzform – „Online" für Online-Seminare. */
	private static function ort_label( $post_id, $post_type ) {
		if ( BI_ONLINE === $post_type ) {
			return 'Online';
		}
		return BI_Reihen::ort_kurz( BI_CPT::ort_anzeige( $post_id ) );
	}

	/**
	 * Gliederung einer Linie für die Ansicht: Hauptstrecke und Zweige.
	 *
	 * Ein Abschnitt mit einer Umstieg-Haltestelle wird zum Zweig: Auf der
	 * Hauptstrecke steht nur der Umsteigebahnhof, seine Haltestellen hängen
	 * darunter. So bleibt die Betriebsrat-Linie lesbar, obwohl sie 94
	 * Haltestellen hat – wer im Wirtschaftsausschuss sitzt, klappt genau
	 * diesen Zweig auf. Innerhalb gilt die Fahrtrichtung aus reihenfolge().
	 *
	 * @return array [ 'haupt' => [ids], 'zweige' => [ umstieg_id => [ids] ] ]
	 */
	public static function gliederung( $hs ) {
		$ordnung = self::reihenfolge( $hs )['ids'];
		$nach_id = array();
		foreach ( $hs as $h ) {
			$nach_id[ $h['id'] ] = $h;
		}
		$umstieg_von = array(); // abschnitt => id des Umsteigebahnhofs
		foreach ( $ordnung as $id ) {
			$h = $nach_id[ $id ];
			if ( 'umstieg' === $h['art'] && '' !== $h['abschnitt'] && ! isset( $umstieg_von[ $h['abschnitt'] ] ) ) {
				$umstieg_von[ $h['abschnitt'] ] = $id;
			}
		}
		$haupt  = array();
		$zweige = array();
		foreach ( $ordnung as $id ) {
			$h  = $nach_id[ $id ];
			$um = $umstieg_von[ $h['abschnitt'] ] ?? null;
			if ( null === $um || $um === $id ) {
				$haupt[] = $id;
				// Nicht überschreiben: Haltestellen des Zweigs können in der
				// Fahrtrichtung VOR ihrem Umsteigebahnhof liegen (AuG II nach AuG I).
				if ( $um === $id && ! isset( $zweige[ $id ] ) ) {
					$zweige[ $id ] = array();
				}
			} else {
				$zweige[ $um ][] = $id;
			}
		}
		// Umsteigebahnhöfe ans Ende der Hauptstrecke: Erst die Grundlagen
		// durchfahren, dann umsteigen. So steht es auch auf der Karte.
		$vorne  = array();
		$hinten = array();
		foreach ( $haupt as $id ) {
			if ( isset( $zweige[ $id ] ) ) {
				$hinten[] = $id;
			} else {
				$vorne[] = $id;
			}
		}
		return array( 'haupt' => array_merge( $vorne, $hinten ), 'zweige' => $zweige );
	}

	/**
	 * Kurzfassung der Freistellung als „Tarifzone": wer zahlt.
	 *
	 * @param array $namen Begriffe der Taxonomie Freistellung
	 * @return array [ ['text'=>…, 'variante'=>'ag'|'igm'|'sonst'] ]
	 */
	public static function tarifzonen( $namen ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $namen as $n ) {
			$k = preg_replace( '/\s+/', '', strtolower( (string) $n ) );
			if ( preg_match( '/37(,|abs\.?|\()6/', $k ) || false !== strpos( $k, '179' ) || preg_match( '/65/', $k ) ) {
				$z = array( 'text' => 'Arbeitgeber zahlt', 'variante' => 'ag' );
			} elseif ( preg_match( '/37(,|abs\.?|\()7/', $k ) || false !== strpos( $k, 'bildungsurlaub' ) || false !== strpos( $k, 'igmetall' ) ) {
				$z = array( 'text' => 'IG Metall zahlt', 'variante' => 'igm' );
			} else {
				continue;
			}
			if ( empty( $seen[ $z['variante'] ] ) ) {
				$seen[ $z['variante'] ] = true;
				$out[]                  = $z;
			}
		}
		return $out;
	}

	/** Die Linie zum Schlüssel (veröffentlicht; Entwürfe nur für die Redaktion). */
	private static function linie_zu( $schluessel ) {
		$status = current_user_can( BI_CAP ) ? array( 'publish', 'draft', 'pending', 'private' ) : array( 'publish' );
		$posts  = get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => $status,
			'posts_per_page' => -1,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		) );
		foreach ( $posts as $p ) {
			if ( '' === $schluessel || get_post_meta( $p->ID, self::META_SCHLUESSEL, true ) === $schluessel ) {
				return $p;
			}
		}
		return null;
	}

	/** [bi_fahrplan linie="betriebsrat"] */
	public static function shortcode( $atts ) {
		if ( ! self::aktiv() ) {
			return '';
		}
		$a = shortcode_atts( array(
			'linie'    => '',
			'termine'  => 4,
			// Ende der Amtszeit für den Zeitplan der Fahrkarte:
			// „betriebsrat" = nächste regelmäßige BR-Wahl (alle vier Jahre, 2026, 2030 …),
			// ein Datum JJJJ-MM-TT, oder „aus".
			'amtszeit' => 'betriebsrat',
		), $atts, 'bi_fahrplan' );

		$linie = self::linie_zu( sanitize_key( $a['linie'] ) );
		if ( ! $linie ) {
			return current_user_can( BI_CAP )
				? '<p class="bil-leer"><strong>Bildungsfahrplan:</strong> Linie „' . esc_html( $a['linie'] ) . '“ nicht gefunden. Schlüssel unter Bildungsprogramm → Bildungsfahrplan prüfen.</p>'
				: '';
		}

		wp_enqueue_style( 'bi-detailseiten' );
		wp_enqueue_style( 'bi-fahrplan' );
		wp_enqueue_script( 'bi-fahrplan' );

		return self::render_linie( $linie, max( 1, (int) $a['termine'] ), self::amtszeit_ende( $a['amtszeit'], current_time( 'Y-m-d' ) ) );
	}

	/**
	 * Ende der Amtszeit für den Zeitplan.
	 *
	 * Regelmäßige Betriebsratswahlen finden alle vier Jahre vom 1. März bis
	 * 31. Mai statt (§ 13 BetrVG): 2022, 2026, 2030 … Die Amtszeit endet
	 * spätestens am 31. Mai des nächsten Wahljahres.
	 *
	 * Gezählt wird ab dem Jahr NACH dem laufenden: Wer im Wahljahr plant – auch
	 * im März, mitten in der Wahlzeit –, ist neu gewählt oder wird es gerade,
	 * und seine Amtszeit reicht bis zur übernächsten Wahl.
	 *
	 * @return string Y-m-d oder '' (kein Zeitplan)
	 */
	public static function amtszeit_ende( $wert, $heute ) {
		$wert = trim( (string) $wert );
		if ( '' === $wert || 'aus' === $wert ) {
			return '';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wert ) ) {
			return $wert;
		}
		$jahr = (int) substr( $heute, 0, 4 ) + 1;
		while ( 2 !== $jahr % 4 ) {
			$jahr++;
		}
		return $jahr . '-05-31';
	}

	/**
	 * Beschlussvorlagen (§ 37 Abs. 6 BetrVG) für die Termine einer Fahrkarte als
	 * ZIP – je Seminar ein Word-Schreiben aus BI_Beschluss, Wortlaut unverändert.
	 * Ohne Personendaten: Name, Betrieb und Sitzungsdatum bleiben Punktelinien.
	 *
	 *   ?bi_fahrplan_beschluss=123-456-789
	 *
	 * Öffentlich und ohne Nonce, weil nur öffentliche Seminardaten eingesetzt
	 * werden und ganze Seiten im Cache liegen können. Zugelassen sind höchstens
	 * 30 Schreiben zu veröffentlichten, sichtbaren Seminaren. Ein Seminar darf
	 * mehrfach vorkommen: In der Gremienplanung braucht jede Person ihr eigenes
	 * Schreiben.
	 */
	public static function handle_beschluss() {
		if ( ! isset( $_GET['bi_fahrplan_beschluss'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$ids = self::beschluss_ids( wp_unslash( $_GET['bi_fahrplan_beschluss'] ) ); // phpcs:ignore
		if ( ! $ids || ! class_exists( 'BI_Beschluss' ) || ! BI_Beschluss::available() ) {
			status_header( 404 );
			wp_die( 'Für diese Auswahl gibt es keine Beschlussvorlage.', 'Bildungsfahrplan', array( 'response' => 404 ) );
		}
		$zip_datei = wp_tempnam( 'bi-fahrplan-beschluss' );
		$zip       = new ZipArchive();
		if ( true !== $zip->open( $zip_datei, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			wp_die( 'Die Datei konnte nicht erzeugt werden.' );
		}
		$n = 0;
		foreach ( $ids as $i => $id ) {
			$bytes = BI_Beschluss::bytes( $id );
			if ( '' !== $bytes ) {
				$zip->addFromString( sprintf( '%02d_%s', $i + 1, BI_Beschluss::filename( $id ) ), $bytes );
				$n++;
			}
		}
		$zip->close();
		if ( ! $n ) {
			@unlink( $zip_datei ); // phpcs:ignore
			wp_die( 'Die Datei konnte nicht erzeugt werden.' );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="Beschlussvorlagen_Bildungsfahrplan.zip"' );
		header( 'Content-Length: ' . filesize( $zip_datei ) );
		readfile( $zip_datei ); // phpcs:ignore
		@unlink( $zip_datei ); // phpcs:ignore
		exit;
	}

	/** IDs aus „123-456" prüfen: nur veröffentlichte, sichtbare Seminare, höchstens 30 (Wiederholung erlaubt). */
	public static function beschluss_ids( $roh ) {
		$out = array();
		$ok  = array();
		foreach ( preg_split( '/[^0-9]+/', (string) $roh ) as $teil ) {
			$id = (int) $teil;
			if ( $id <= 0 ) {
				continue;
			}
			if ( ! isset( $ok[ $id ] ) ) {
				$ok[ $id ] = ( ! function_exists( 'bi_is_seminar_post' ) || bi_is_seminar_post( $id ) )
					&& 'publish' === get_post_status( $id ) && BI_CPT::is_visible( $id );
			}
			if ( ! $ok[ $id ] ) {
				continue;
			}
			$out[] = $id;
			if ( count( $out ) >= 30 ) {
				break;
			}
		}
		return $out;
	}

	/** Ganze Linienansicht. Öffentlich für Vorschau und Tests. */
	public static function render_linie( $linie, $sichtbar = 4, $amtszeit_ende = '' ) {
		$hs = self::haltestellen( $linie->ID );
		if ( ! $hs ) {
			return '';
		}
		$nach_id = array();
		$titel   = array();
		foreach ( $hs as $h ) {
			$nach_id[ $h['id'] ] = $h;
			$titel               = array_merge( $titel, $h['titel'] );
		}
		// Namen von Vorgängern aus anderen Linien (Leitung und Gremien → BR kompakt)
		$namen = array();
		foreach ( self::alle_linien() as $l ) {
			foreach ( $l['haltestellen'] as $x ) {
				$namen[ $x['id'] ] = $x['name'];
			}
		}
		$termine = self::termine_zu_titeln( $titel );

		// Meta und Begriffe aller gezeigten Termine auf einmal laden statt je Zeile.
		$ids = array();
		foreach ( $termine as $liste ) {
			foreach ( $liste as $t ) {
				$ids[] = $t['id'];
			}
		}
		if ( $ids && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
			if ( function_exists( 'update_object_term_cache' ) ) {
				update_object_term_cache( $ids, bi_seminar_post_types() );
			}
		}

		$farbe = (string) get_post_meta( $linie->ID, self::META_FARBE, true );
		$ziel  = (string) get_post_meta( $linie->ID, self::META_ZIELGRUPPE, true );
		$g     = self::gliederung( $hs );
		$orte  = array();

		$ctx = array(
			'nach_id'  => $nach_id,
			'namen'    => $namen,
			'termine'  => $termine,
			'sichtbar' => $sichtbar,
			'orte'     => &$orte,
		);

		$stationen = '';
		foreach ( $g['haupt'] as $id ) {
			$zweig = $g['zweige'][ $id ] ?? null;
			$stationen .= self::render_halt( $nach_id[ $id ], $ctx, $zweig );
		}

		ksort( $orte, SORT_NATURAL | SORT_FLAG_CASE );
		$filter = '';
		if ( count( $orte ) > 1 ) {
			$filter = '<div class="bil-filter"><label for="bil-ort-' . (int) $linie->ID . '">Bildungszentrum</label>'
				. '<select id="bil-ort-' . (int) $linie->ID . '" data-bil-ort><option value="">alle</option>';
			foreach ( array_keys( $orte ) as $o ) {
				$filter .= '<option value="' . esc_attr( $o ) . '">' . esc_html( $o ) . '</option>';
			}
			$filter .= '</select></div>';
		}

		// Selbsteinschätzung (Phase 3): Fragen je Haltestelle, aus gespeicherten
		// Fragen oder – ohne KI – aus den Stichpunkten der Themen.
		$sp_map = array();
		foreach ( $hs as $h ) {
			$sp_map[ $h['id'] ] = self::stichpunkte_fuer( $h, $termine );
		}
		// Fahrkarte (Phase 4): je Haltestelle die kommenden Termine in Kurzform.
		$fk = array();
		foreach ( $hs as $h ) {
			$fk[ $h['id'] ] = array();
			foreach ( self::termine_fuer_halt( $h, $termine ) as $tid => $t ) {
				$fk[ $h['id'] ][] = array(
					'id' => $tid,
					's'  => $t['start'],
					'e'  => (string) get_post_meta( $tid, '_bi_enddatum', true ),
					'o'  => self::ort_label( $tid, $t['pt'] ),
					'u'  => (string) get_permalink( $tid ),
					'x'  => BI_Detail::nicht_buchbar( $tid ),
				);
			}
		}
		$daten          = self::einschaetzung_daten( $hs, $g, $sp_map, $fk );
		$daten['linie'] = get_the_title( $linie );
		$daten['heute'] = current_time( 'Y-m-d' );
		$daten['amtszeit_ende'] = $amtszeit_ende;
		$daten['beschluss']     = ( class_exists( 'BI_Beschluss' ) && BI_Beschluss::available() )
			? add_query_arg( 'bi_fahrplan_beschluss', '', home_url( '/' ) )
			: '';
		$panel = $daten['haupt']
			? self::einschaetzung_panel( (int) $linie->ID )
				. '<script type="application/json" data-bil-daten>' . wp_json_encode( $daten, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>'
			: '';

		$entwurf = 'publish' !== $linie->post_status
			? '<p class="bil-entwurf">Entwurf – nur für die Redaktion sichtbar.</p>'
			: '';

		$einleitung = trim( (string) $linie->post_content );
		$einleitung = '' !== $einleitung ? '<div class="bil-einleitung">' . wpautop( wp_kses_post( $einleitung ) ) . '</div>' : '';

		$stil = $farbe ? ' style="--bil-farbe:' . esc_attr( $farbe ) . '"' : '';

		return '<div class="igm-seite igm-seite--fahrplan" data-bil-fahrplan' . $stil . '>'
			. '<div class="igm-breite">'
			. $entwurf
			. BI_Detail::abschnitt( get_the_title( $linie ), $ziel, 'Bildungsfahrplan' )
			. $einleitung
			. $panel
			. self::legende()
			. $filter
			. '<ol class="bil-linie">' . $stationen . '</ol>'
			. '</div></div>';
	}

	/**
	 * Daten für die Selbsteinschätzung im Browser.
	 *
	 * Die Strecke wird in Fahrtrichtung abgefragt: erst die Hauptstrecke, dann –
	 * nach Wahl des Ausschusses oder der Aufgabe – ein Zweig. Umsteigebahnhöfe
	 * und Ringlinie stellen keine Fragen und fehlen deshalb in den Listen.
	 *
	 * @param array $hs     Haltestellen der Linie
	 * @param array $g      gliederung( $hs )
	 * @param array $sp_map id => aktuelle Stichpunkte
	 * @return array [ halte => {id: {...}}, haupt => [ids], zweige => [ {id,name,hinweis,ids} ] ]
	 */
	public static function einschaetzung_daten( $hs, $g, $sp_map, $fk = array() ) {
		$halte = array();
		foreach ( $hs as $h ) {
			$f = self::fragen( $h, $sp_map[ $h['id'] ] ?? array() );
			$halte[ $h['id'] ] = array(
				'id'       => $h['id'],
				'name'     => $h['name'],
				'typ'      => $f['art'], // besucht | fragen | keine
				'einstieg' => $f['einstieg'],
				'praxis'   => array_values( array_map( function ( $p ) {
					return $p['frage'];
				}, $f['praxis'] ) ),
				'nach'     => $h['nach'],
				'stufe'    => $h['stufe'],
				'termine'  => $fk[ $h['id'] ] ?? array(),
			);
		}
		$fragt = function ( $id ) use ( $halte ) {
			return isset( $halte[ $id ] ) && 'keine' !== $halte[ $id ]['typ'];
		};
		$zweige = array();
		foreach ( $g['zweige'] as $um => $ids ) {
			$nach_id = null;
			foreach ( $hs as $h ) {
				if ( $h['id'] === $um ) {
					$nach_id = $h;
				}
			}
			$zweige[] = array(
				'id'      => $um,
				'name'    => preg_replace( '/^Umstieg:\s*/u', '', $nach_id ? $nach_id['name'] : $um ),
				'hinweis' => $nach_id ? $nach_id['hinweis'] : '',
				'ids'     => array_values( array_filter( $ids, $fragt ) ),
			);
		}
		return array(
			'halte'  => $halte,
			'haupt'  => array_values( array_filter( $g['haupt'], $fragt ) ),
			'zweige' => $zweige,
		);
	}

	/** Weiche und Fragebereich. Der Inhalt der Fragen kommt von fahrplan.js. */
	private static function einschaetzung_panel( $linie_id ) {
		return '<section class="bil-weiche" data-bil-weiche aria-labelledby="bil-weiche-titel-' . (int) $linie_id . '">'
			. '<h3 class="bil-weiche__titel" id="bil-weiche-titel-' . (int) $linie_id . '">Wo steigst du ein?</h3>'
			. '<div class="bil-weiche__wahl" data-bil-start>'
			. '<button type="button" class="bil-knopf" data-bil-modus="neu"><strong>Ich fange neu an</strong><span>Dein Fahrplan beginnt an der ersten Haltestelle.</span></button>'
			. '<button type="button" class="bil-knopf" data-bil-modus="vorwissen"><strong>Ich habe schon Vorwissen</strong><span>Ich möchte wissen, wo ich stehe. Ein paar Fragen, Haltestelle für Haltestelle.</span></button>'
			. '</div>'
			. '<p class="bil-weiche__gremium">Du planst für das ganze Gremium? Schätze nacheinander für jede Person ein und übernimm sie mit einem Kürzel ins Gremium. Namen werden nirgends gespeichert.</p>'
			. '<div class="bil-frage" data-bil-frage hidden aria-live="polite"></div>'
			. '<div class="bil-gremium" data-bil-gremium hidden></div>'
			. '<noscript><p>Für die Einschätzung wird JavaScript benötigt. Die Linie mit allen Terminen steht unten.</p></noscript>'
			. '</section>';
	}

	/** Kleine Legende: Stufen und Zeichen. */
	private static function legende() {
		return '<ul class="bil-legende" aria-label="Legende">'
			. '<li><span class="bil-punkt bil-punkt--grundlage"></span>Haltestelle</li>'
			. '<li><span class="bil-punkt bil-punkt--umstieg"></span>Umsteigen: Themenfeld nach Aufgabe oder Ausschuss</li>'
			. '<li><span class="bil-punkt bil-punkt--regional"></span>regional bei deiner Geschäftsstelle</li>'
			. '<li><span class="bil-stufe">2</span>Stufe 1 Einstieg · 2 Überblick · 3 Spezialisierung · 4 Vernetzung, Leitung</li>'
			. '</ul>';
	}

	/** Eine Haltestelle samt Abfahrtstafel – und bei einem Umsteigebahnhof sein Zweig. */
	private static function render_halt( $h, &$ctx, $zweig = null ) {
		$art     = $h['art'];
		$klassen = 'bil-halt bil-halt--' . $art;
		$kopf    = '';
		if ( $h['stufe'] > 0 ) {
			$kopf .= '<span class="bil-stufe" title="Stufe ' . (int) $h['stufe'] . '">' . (int) $h['stufe'] . '</span>';
		}
		$kopf .= '<span class="bil-halt__name">' . esc_html( $h['name'] ) . '</span>';

		// Termine und Tarifzone
		$termine = self::termine_fuer_halt( $h, $ctx['termine'] );

		$badges = '';
		if ( $termine ) {
			$frei = wp_get_object_terms( (int) array_key_first( $termine ), BI_TAX_FREI, array( 'fields' => 'names' ) );
			foreach ( self::tarifzonen( is_wp_error( $frei ) ? array() : $frei ) as $z ) {
				$badges .= '<span class="bil-tarif bil-tarif--' . esc_attr( $z['variante'] ) . '">' . esc_html( $z['text'] ) . '</span>';
			}
		}

		// Voraussetzungen aus den Vorgängern
		$formal = array();
		foreach ( $h['nach'] as $n ) {
			if ( $n['formal'] && isset( $ctx['namen'][ $n['id'] ] ) ) {
				$formal[] = '»' . $ctx['namen'][ $n['id'] ] . '«';
			}
		}
		$info = '';
		if ( '' !== $h['hinweis'] ) {
			$info .= '<p class="bil-halt__hinweis">' . esc_html( $h['hinweis'] ) . '</p>';
		}
		if ( $formal ) {
			$info .= '<p class="bil-halt__vor">Voraussetzung: ' . esc_html( implode( ', ', $formal ) ) . '</p>';
		}
		if ( 'regional' === $art || '' !== $h['besucht'] ) {
			$info .= '<p class="bil-halt__regional">Regional bei deiner Geschäftsstelle. '
				. '<a href="' . esc_url( BI_Detail::gs_such_url() ) . '" target="_blank" rel="noopener">Geschäftsstelle finden</a></p>';
		}

		$tafel = '';
		if ( $termine ) {
			$zeilen = '';
			$i      = 0;
			foreach ( $termine as $tid => $t ) {
				$ort = self::ort_label( $tid, $t['pt'] );
				if ( '' !== $ort ) {
					$ctx['orte'][ $ort ] = true;
				}
				$zeilen .= '<div class="bil-termin' . ( $i >= $ctx['sichtbar'] ? ' bil-termin--mehr' : '' ) . '" data-ort="' . esc_attr( $ort ) . '">'
					. BI_Detail::termin_zeile( $tid ) . '</div>';
				$i++;
			}
			$mehr = count( $termine ) > $ctx['sichtbar']
				? '<button type="button" class="bil-mehr" data-bil-mehr>Alle ' . count( $termine ) . ' Termine zeigen</button>'
				: '';
			$naechster = reset( $termine );
			$tafel     = '<details class="bil-tafel">'
				. '<summary><span class="bil-tafel__titel">Abfahrtstafel</span> '
				. '<span class="bil-tafel__info" data-bil-anzahl>' . count( $termine ) . ( 1 === count( $termine ) ? ' Termin' : ' Termine' )
				. ' · nächster am ' . esc_html( date_i18n( 'd.m.Y', strtotime( $naechster['start'] ) ) ) . '</span></summary>'
				. '<div class="bil-tafel__zeilen igm-termine">' . $zeilen . '</div>'
				. '<p class="bil-tafel__leer" hidden>An diesem Bildungszentrum gibt es zurzeit keinen Termin.</p>'
				. $mehr
				. '</details>';
		} elseif ( ! in_array( $art, array( 'umstieg', 'regional', 'ring' ), true ) && '' === $h['besucht'] ) {
			$tafel = '<p class="bil-tafel__keine">Zurzeit kein Termin ausgeschrieben.</p>';
		}

		$inhalt = '<div class="bil-halt__kopf">' . $kopf . '</div>'
			. ( $badges ? '<div class="bil-halt__badges">' . $badges . '</div>' : '' )
			. $info . $tafel;

		if ( null !== $zweig ) {
			$unter = '';
			foreach ( $zweig as $zid ) {
				$unter .= self::render_halt( $ctx['nach_id'][ $zid ], $ctx );
			}
			return '<li class="' . esc_attr( $klassen ) . '" id="halt-' . esc_attr( $h['id'] ) . '">'
				. '<span class="bil-halt__punkt" aria-hidden="true"></span>'
				. $inhalt
				. '<details class="bil-zweig"><summary>' . count( $zweig ) . ' Haltestellen in diesem Themenfeld</summary>'
				. '<ol class="bil-linie bil-linie--zweig">' . $unter . '</ol></details></li>';
		}
		return '<li class="' . esc_attr( $klassen ) . '" id="halt-' . esc_attr( $h['id'] ) . '">'
			. '<span class="bil-halt__punkt" aria-hidden="true"></span>'
			. $inhalt . '</li>';
	}

	/* ===================================================================
	 *  Linienliste
	 * =================================================================== */

	public static function admin_columns( $cols ) {
		$neu = array();
		foreach ( $cols as $k => $v ) {
			$neu[ $k ] = $v;
			if ( 'title' === $k ) {
				$neu['bil_schluessel']   = 'Schlüssel';
				$neu['bil_haltestellen'] = 'Haltestellen';
			}
		}
		return $neu;
	}

	public static function admin_column_content( $col, $post_id ) {
		if ( 'bil_schluessel' === $col ) {
			$farbe = (string) get_post_meta( $post_id, self::META_FARBE, true );
			if ( $farbe ) {
				printf( '<span class="bil-farbpunkt" style="background:%s"></span> ', esc_attr( $farbe ) );
			}
			echo esc_html( (string) get_post_meta( $post_id, self::META_SCHLUESSEL, true ) );
		} elseif ( 'bil_haltestellen' === $col ) {
			echo (int) count( self::haltestellen( $post_id ) );
		}
	}
}

