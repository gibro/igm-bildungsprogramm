<?php
/**
 * Bildungsfahrplan: die exemplarischen Bildungswege aus dem Heft, mit Hilfe
 * zum Quereinstieg.
 *
 * ============================================================================
 *  WORUM ES GEHT (vereinfachte Fassung, 13.11.2026)
 * ============================================================================
 *  Das Bildungsprogramm zeigt „Exemplarische Bildungswege“: fünf Wege (JAV,
 *  Betriebsrat, SBV, junge Beschäftigte, Vertrauensleute) aus wenigen
 *  farbigen Kästen – Einstieg, Grundlagen, Spezialisierung, Politische
 *  Bildung, Referent*in. Genau das zeigt der Fahrplan auf der Website:
 *
 *    - einen Weg als Bahnlinie: senkrechte Strecke, jede Stufe ein Halt,
 *      die Kästen hängen als Haltestellen daran (Farbe wie im Heft),
 *    - je Kasten die passenden Seminare mit Terminanzahl und nächstem Termin,
 *    - „Wo steigst du ein?“: Wer neu ist, beginnt links. Wer Vorwissen hat,
 *      beantwortet je Kasten bis zu drei Ja/Nein-Fragen in Fahrtrichtung.
 *      Die erste Antwort „nein“ ist der Stopp und damit der Einstieg.
 *
 *  Die erste Fassung (Linie mit 94 Haltestellen, Fahrkarte, Zeitplan,
 *  Kalender, Beschlussvorlagen, Gremium) war zu komplex und ist ersetzt.
 *
 *  Das Modul ist ZUSÄTZLICH. Suche, Detailseiten und Reihen bleiben, wie sie
 *  sind; der Fahrplan liest nur.
 *
 * ============================================================================
 *  DATENMODELL
 * ============================================================================
 *  Weg    = Beitragstyp „bi_linie“ (Titel, Einleitung im Editor, Schlüssel,
 *           Zielgruppe). Der Name des Beitragstyps bleibt aus Phase 1.
 *  Kasten = Eintrag in der JSON-Liste _bil_haltestellen am Weg:
 *
 *      id       eindeutig über alle Wege (B01, J02 …)
 *      name     Überschrift wie im Heft
 *      stufe    Halt auf der Strecke, 1–6 (1 = Einstieg)
 *      art      einstieg | grundlage | spezialisierung | politisch |
 *               referent | optional  (Farbe wie im Heft)
 *      punkte   Aufzählung im Kasten
 *      titel    Seminartitel, an denen die Termine hängen. Ein * am Ende
 *               heißt „beginnt mit“ (Titel tragen im Bestand teils Zusätze
 *               wie „Teil 1“). Titel statt Seminarnummer: Die Nummer gilt
 *               nur für einen Jahrgang.
 *      regional bei der Geschäftsstelle, keine zentralen Termine
 *      pflicht  formale Voraussetzung für den nächsten Schritt
 *               („Teilnahme am Seminar …“). Wird der Kasten per
 *               Quereinstieg übersprungen, heißt es „mit der
 *               Geschäftsstelle klären“ – nie eine Freigabe.
 *      fragen   bis zu drei Ja/Nein-Fragen. Fehlen sie, baut ersatzfragen()
 *               sie aus den Punkten – das Modul braucht keine KI.
 *
 *  referent und optional werden nicht abgefragt.
 *
 * ============================================================================
 *  NUR AUF DER ZENTRALE
 * ============================================================================
 *  Wege pflegt nur die Zentrale (oder eine Einzelinstallation ohne Abgleich).
 *  Auf einer Quelle bleibt das Modul stumm; der Shortcode gibt dort nichts aus.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BI_Fahrplan {

	/** Beitragstyp eines Weges */
	const CPT = 'bi_linie';

	/** Meta-Felder des Weges */
	const META_HALTESTELLEN = '_bil_haltestellen';
	const META_SCHLUESSEL   = '_bil_schluessel';
	const META_ZIELGRUPPE   = '_bil_zielgruppe';

	/** Mitgelieferte Startbelegung (erzeugt von handoff/bildungswege-startbelegung.py) */
	const STARTBELEGUNG = 'assets/data/fahrplan-startbelegung.json';

	/** Arten eines Kastens => Beschriftung (Legende wie im Heft) */
	const ARTEN = array(
		'einstieg'        => 'Einstieg',
		'grundlage'       => 'Grundlagenbildung',
		'spezialisierung' => 'Spezialisierung',
		'politisch'       => 'Politische Bildung',
		'referent'        => 'Ausbildung als Referent*in (optional)',
		'optional'        => 'optional, hilfreich',
	);

	/** Arten, die nicht abgefragt werden */
	const OHNE_FRAGEN = array( 'referent', 'optional' );

	const MAX_STUFE  = 6;
	const MAX_FRAGEN = 3;

	public static function init() {
		// Den Shortcode gibt es überall, damit er auf einer Quelle nicht als
		// roher Text „[bi_fahrplan]“ auf der Seite steht. Dort bleibt er leer.
		add_shortcode( 'bi_fahrplan', array( __CLASS__, 'shortcode' ) );
		if ( ! self::aktiv() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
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
				'name'          => 'Bildungswege',
				'singular_name' => 'Bildungsweg',
				'add_new'       => 'Neuer Weg',
				'add_new_item'  => 'Neuen Bildungsweg anlegen',
				'edit_item'     => 'Bildungsweg bearbeiten',
				'search_items'  => 'Wege durchsuchen',
				'not_found'     => 'Keine Bildungswege gefunden',
				'menu_name'     => 'Bildungswege',
				'all_items'     => 'Bildungswege',
			),
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => 'bi-seminarsuche',
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor', 'page-attributes' ),
		) );
	}

	/* ===================================================================
	 *  Reine Hilfsfunktionen (ohne Datenbank, siehe tests/test-fahrplan.php)
	 * =================================================================== */

	/** Ungültiges UTF-8 reparieren – sonst liefern /u-Regex null. */
	public static function utf8( $s ) {
		$s = (string) $s;
		if ( '' === $s || preg_match( '//u', $s ) ) {
			return $s;
		}
		return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : utf8_encode( $s );
	}

	/** Titel vergleichbar machen: Striche, Anführungszeichen, Leerraum, Groß/klein. */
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
	 * Passt ein Seminartitel zu einem Muster? Ein * am Ende des Musters heißt
	 * „beginnt mit“, sonst muss der Titel gleich sein (nach norm()).
	 */
	public static function passt( $muster, $titel ) {
		return self::passt_norm( self::norm( $muster ), self::norm( $titel ) );
	}

	/** Wie passt(), aber beide Seiten schon durch norm() – spart Arbeit in Schleifen. */
	private static function passt_norm( $m, $t ) {
		if ( '' === $m ) {
			return false;
		}
		if ( '*' === substr( $m, -1 ) ) {
			$anfang = substr( $m, 0, -1 );
			if ( '' === trim( $anfang ) || 0 !== strpos( $t, $anfang ) ) {
				return false;
			}
			// Nicht mitten im Wort enden: „Jugend II*“ darf nicht „Jugend III …“ treffen.
			return ! ( preg_match( '/[\p{L}\p{N}]$/u', $anfang ) && preg_match( '/^[\p{L}\p{N}]/u', (string) substr( $t, strlen( $anfang ) ) ) );
		}
		return $t === $m;
	}

	/** Text einer Zeile säubern. */
	private static function zeile( $s ) {
		$s = wp_strip_all_tags( self::utf8( $s ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/** Liste aus Array oder mehrzeiligem Text, gesäubert, ohne Leere und Doppelte. */
	private static function liste( $v ) {
		if ( is_string( $v ) ) {
			$v = preg_split( '/\r\n|\r|\n/', $v );
		}
		$out = array();
		foreach ( (array) $v as $x ) {
			$x = self::zeile( is_scalar( $x ) ? $x : '' );
			if ( '' !== $x && ! in_array( $x, $out, true ) ) {
				$out[] = $x;
			}
		}
		return $out;
	}

	/**
	 * Einen Kasten in die gespeicherte Form bringen. Unbekanntes fällt weg,
	 * Fehlendes bekommt einen leeren Wert.
	 *
	 * Versteht auch die Form der ersten Fassung (fragen = {einstieg, praxis}),
	 * damit ein früher angelegter Entwurf nicht kaputt geht.
	 */
	public static function sanitize_kasten( $k ) {
		$k   = is_array( $k ) ? $k : array();
		$art = (string) ( $k['art'] ?? '' );

		$fragen = $k['fragen'] ?? array();
		if ( is_array( $fragen ) && ( isset( $fragen['einstieg'] ) || isset( $fragen['praxis'] ) ) ) {
			$alt = array( $fragen['einstieg'] ?? '' );
			foreach ( (array) ( $fragen['praxis'] ?? array() ) as $p ) {
				$alt[] = is_array( $p ) ? ( $p['frage'] ?? '' ) : $p;
			}
			$fragen = $alt;
		}

		return array(
			'id'       => strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $k['id'] ?? '' ) ) ),
			'name'     => self::zeile( $k['name'] ?? '' ),
			'stufe'    => max( 1, min( self::MAX_STUFE, (int) ( $k['stufe'] ?? 1 ) ) ),
			'art'      => isset( self::ARTEN[ $art ] ) ? $art : 'grundlage',
			'punkte'   => self::liste( $k['punkte'] ?? array() ),
			'titel'    => self::liste( $k['titel'] ?? array() ),
			'regional' => ! empty( $k['regional'] ),
			'pflicht'  => ! empty( $k['pflicht'] ),
			'fragen'   => array_slice( self::liste( $fragen ), 0, self::MAX_FRAGEN ),
		);
	}

	/** Ganze Liste säubern; Kästen ohne ID oder Namen fallen weg, doppelte IDs auch. */
	public static function sanitize_kaesten( $liste ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $liste as $k ) {
			$s = self::sanitize_kasten( $k );
			if ( '' !== $s['id'] && '' !== $s['name'] && ! isset( $seen[ $s['id'] ] ) ) {
				$seen[ $s['id'] ] = true;
				$out[]            = $s;
			}
		}
		return $out;
	}

	/**
	 * Fragen eines Kastens. Ohne gespeicherte Fragen: eine Frage je Punkt
	 * (höchstens drei), sonst eine allgemeine zum Namen. Keine KI.
	 *
	 * @return string[] leer bei referent/optional
	 */
	public static function fragen( $k ) {
		if ( in_array( $k['art'], self::OHNE_FRAGEN, true ) ) {
			return array();
		}
		if ( $k['fragen'] ) {
			return $k['fragen'];
		}
		return self::ersatzfragen( $k['name'], $k['punkte'] );
	}

	/** Ersatzfragen ohne KI aus Name und Punkten. */
	public static function ersatzfragen( $name, $punkte ) {
		$out = array();
		foreach ( array_slice( (array) $punkte, 0, self::MAX_FRAGEN ) as $p ) {
			$out[] = 'Kennst du dich schon gut aus mit: ' . $p . '?';
		}
		return $out ? $out : array( 'Kennst du dich mit „' . $name . '“ schon gut aus?' );
	}

	/**
	 * Kästen je Halt (stufe): stufe => [kästen] in gepflegter Reihenfolge,
	 * Halte aufsteigend. Lücken (z. B. nur 1 und 3) bleiben weg.
	 */
	public static function spalten( $kaesten ) {
		$out = array();
		foreach ( $kaesten as $k ) {
			$out[ $k['stufe'] ][] = $k;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Befund je Kasten für die Prüfliste in der Pflege.
	 *
	 * @param array $kaesten Kästen
	 * @param array $treffer id => Termine (seminare_je_kasten)
	 * @return array [ ['id','name','stufe'=>'ok'|'warn'|'fehler','befund'=>[]] ]
	 */
	public static function pruef_zeilen( $kaesten, $treffer ) {
		$out = array();
		foreach ( $kaesten as $k ) {
			$befund = array();
			$stufe  = 'ok';
			if ( ! $k['titel'] && ! $k['regional'] ) {
				$befund[] = 'kein Seminartitel und nicht regional';
				$stufe    = 'fehler';
			}
			foreach ( $k['titel'] as $t ) {
				if ( empty( $treffer[ $k['id'] ]['muster'][ $t ] ) ) {
					$befund[] = 'kein kommender Termin: ' . $t;
					$stufe    = 'fehler' === $stufe ? $stufe : 'warn';
				}
			}
			if ( ! in_array( $k['art'], self::OHNE_FRAGEN, true ) && ! $k['fragen'] ) {
				$befund[] = 'keine eigenen Fragen – Ersatzfragen aus den Punkten';
				$stufe    = 'fehler' === $stufe ? $stufe : 'warn';
			}
			$out[] = array( 'id' => $k['id'], 'name' => $k['name'], 'stufe' => $stufe, 'befund' => $befund );
		}
		return $out;
	}

	/**
	 * Eine Startbelegung (JSON) lesen.
	 *
	 * @return array|null [linien => [...]] oder null, wenn die Datei fehlt/kaputt ist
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
				'zielgruppe'   => self::zeile( $l['zielgruppe'] ?? '' ),
				'einleitung'   => (string) ( $l['einleitung'] ?? '' ),
				'haltestellen' => self::sanitize_kaesten( $l['haltestellen'] ?? array() ),
			);
		}
		return $linien ? array( 'linien' => $linien ) : null;
	}

	/* ===================================================================
	 *  Daten lesen
	 * =================================================================== */

	/** Kästen eines Weges. */
	public static function kaesten( $post_id ) {
		$raw = get_post_meta( $post_id, self::META_HALTESTELLEN, true );
		$arr = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		return self::sanitize_kaesten( is_array( $arr ) ? $arr : array() );
	}

	public static function speichere_kaesten( $post_id, $kaesten ) {
		update_post_meta( $post_id, self::META_HALTESTELLEN, wp_slash( wp_json_encode( array_values( $kaesten ), JSON_UNESCAPED_UNICODE ) ) );
	}

	/**
	 * Alle kommenden, sichtbaren Termine (Präsenz und Online) – eine Abfrage
	 * je Seitenaufruf. Titel in der Datenbank tragen teils doppelte
	 * Leerzeichen oder andere Striche; verglichen wird deshalb in PHP über
	 * norm(), nicht per SQL.
	 *
	 * @return array [ ['id'=>int,'titel'=>string,'start'=>'Y-m-d'], … ] nach Datum
	 */
	private static function kommende_termine() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		global $wpdb;
		$pts  = function_exists( 'bi_seminar_post_types' ) ? bi_seminar_post_types() : array( BI_CPT );
		$in   = implode( ',', array_fill( 0, count( $pts ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.ID, p.post_title, m.meta_value AS start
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
		$cache = array();
		foreach ( (array) $rows as $r ) {
			$cache[] = array( 'id' => (int) $r->ID, 'titel' => (string) $r->post_title, 'start' => (string) $r->start, 'n' => self::norm( $r->post_title ) );
		}
		return $cache;
	}

	/**
	 * Seminare je Kasten aus einer Terminliste – rein, ohne Datenbank.
	 *
	 * @param array $kaesten Kästen
	 * @param array $termine [ ['id','titel','start'], … ] nach Datum
	 * @return array id => [ 'seminare' => [ ['titel','anzahl','naechster','id'] ], 'muster' => [muster => anzahl], 'anzahl' => n, 'naechster' => 'Y-m-d'|'' ]
	 */
	public static function seminare_je_kasten( $kaesten, $termine ) {
		$out = array();
		foreach ( $kaesten as $k ) {
			$gruppen = array(); // norm(titel) => seminar
			$muster  = array();
			$ids     = array();
			foreach ( $k['titel'] as $m ) {
				$muster[ $m ] = 0;
				$mn           = self::norm( $m );
				foreach ( $termine as $t ) {
					if ( ! self::passt_norm( $mn, $t['n'] ?? self::norm( $t['titel'] ) ) ) {
						continue;
					}
					$muster[ $m ]++;
					if ( isset( $ids[ $t['id'] ] ) ) {
						continue;
					}
					$ids[ $t['id'] ] = true;
					$g = $t['n'] ?? self::norm( $t['titel'] );
					if ( ! isset( $gruppen[ $g ] ) ) {
						// Erster Treffer = frühester Termin, weil die Liste nach Datum sortiert ist.
						$gruppen[ $g ] = array( 'titel' => self::zeile( $t['titel'] ), 'anzahl' => 0, 'naechster' => $t['start'], 'id' => $t['id'] );
					}
					$gruppen[ $g ]['anzahl']++;
				}
			}
			$naechster = '';
			foreach ( $gruppen as $g ) {
				if ( '' === $naechster || $g['naechster'] < $naechster ) {
					$naechster = $g['naechster'];
				}
			}
			$out[ $k['id'] ] = array(
				'seminare'  => array_values( $gruppen ),
				'muster'    => $muster,
				'anzahl'    => count( $ids ),
				'naechster' => $naechster,
			);
		}
		return $out;
	}

	/* ===================================================================
	 *  Pflege: Metaboxen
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
		add_meta_box( 'bi-linie-angaben', 'Angaben zum Weg', array( __CLASS__, 'render_angaben' ), self::CPT, 'side', 'high' );
		add_meta_box( 'bi-linie-pruefung', 'Prüfliste', array( __CLASS__, 'render_pruefung' ), self::CPT, 'normal', 'high' );
		add_meta_box( 'bi-linie-haltestellen', 'Kästen', array( __CLASS__, 'render_kaesten' ), self::CPT, 'normal', 'default' );
	}

	public static function render_angaben( $post ) {
		wp_nonce_field( 'bi_linie_speichern', 'bi_linie_nonce' );
		$schl = (string) get_post_meta( $post->ID, self::META_SCHLUESSEL, true );
		$ziel = (string) get_post_meta( $post->ID, self::META_ZIELGRUPPE, true );
		?>
		<p><label for="bil-schluessel"><strong>Schlüssel</strong></label><br>
			<input type="text" id="bil-schluessel" name="bil_schluessel" value="<?php echo esc_attr( $schl ); ?>" class="widefat" pattern="[a-z0-9-]+">
			<span class="description">Kurzname für Shortcode und Export, z. B. <code>betriebsrat</code>.</span></p>
		<p><label for="bil-zielgruppe"><strong>Für wen?</strong></label><br>
			<input type="text" id="bil-zielgruppe" name="bil_zielgruppe" value="<?php echo esc_attr( $ziel ); ?>" class="widefat">
			<span class="description">Erscheint als Knopf zur Auswahl, z. B. „Für Betriebsrät*innen“.</span></p>
		<p><strong>Auf einer Seite einbinden</strong><br>
			<code>[bi_fahrplan]</code> – alle veröffentlichten Wege zur Auswahl<br>
			<?php if ( '' !== $schl ) : ?>
				<code>[bi_fahrplan linie="<?php echo esc_html( $schl ); ?>"]</code> – nur dieser Weg<br>
			<?php endif; ?>
			<span class="description">Entwürfe sieht nur die Redaktion. Reihenfolge der Wege: Feld „Reihenfolge“.</span></p>
		<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bi_fahrplan_export&linie=' . $post->ID ), 'bi_fahrplan_export' ) ); ?>">Weg als JSON exportieren</a></p>
		<?php
	}

	/** Prüfliste: was am Weg fehlt. Wird bei jedem Öffnen neu berechnet. */
	public static function render_pruefung( $post ) {
		$kaesten = self::kaesten( $post->ID );
		$zeilen  = self::pruef_zeilen( $kaesten, self::seminare_je_kasten( $kaesten, self::kommende_termine() ) );
		$zaehler = array( 'ok' => 0, 'warn' => 0, 'fehler' => 0 );
		foreach ( $zeilen as $z ) {
			$zaehler[ $z['stufe'] ]++;
		}
		?>
		<div class="bil-pruefung">
			<p class="bil-summe">
				<span class="bil-chip bil-ok"><?php echo (int) $zaehler['ok']; ?> in Ordnung</span>
				<span class="bil-chip bil-warn"><?php echo (int) $zaehler['warn']; ?> mit Hinweis</span>
				<span class="bil-chip bil-fehler"><?php echo (int) $zaehler['fehler']; ?> mit Fehler</span>
			</p>
			<?php if ( $zaehler['warn'] + $zaehler['fehler'] ) : ?>
			<table class="widefat striped bil-pruef-tabelle">
				<thead><tr><th>ID</th><th>Kasten</th><th>Befund</th></tr></thead>
				<tbody>
				<?php foreach ( $zeilen as $z ) : ?>
					<?php
					if ( 'ok' === $z['stufe'] ) {
						continue;
					}
					?>
					<tr class="bil-<?php echo esc_attr( $z['stufe'] ); ?>">
						<td><?php echo esc_html( $z['id'] ); ?></td>
						<td><?php echo esc_html( $z['name'] ); ?></td>
						<td><?php echo esc_html( implode( ' · ', $z['befund'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Kasten-Editor. Die Felder tragen KEINE name-Attribute: Beim Absenden
	 * packt fahrplan-admin.js alles in ein einziges JSON-Feld – so bleibt
	 * auch ein großer Weg unter PHPs max_input_vars.
	 */
	public static function render_kaesten( $post ) {
		$kaesten = self::kaesten( $post->ID );
		?>
		<input type="hidden" name="bil_haltestellen_json" id="bil-haltestellen-json" value="">
		<p class="description">
			<strong>Halt</strong> = Position auf der Strecke (1 = Einstieg). Kästen mit demselben Halt stehen dort untereinander.
			<strong>Seminartitel</strong>: einer je Zeile; ein <code>*</code> am Ende heißt „beginnt mit“.
			<strong>Fragen</strong>: bis zu drei, eine je Zeile, mit Ja/Nein zu beantworten.
			Die erste Antwort „nein“ ist der Einstieg. Referent*in und optional werden nicht abgefragt.
		</p>
		<div id="bil-kaesten">
			<?php
			foreach ( $kaesten as $k ) {
				self::render_kasten_form( $k );
			}
			?>
		</div>
		<template id="bil-kasten-vorlage"><?php self::render_kasten_form( self::sanitize_kasten( array( 'stufe' => 2 ) ) ); ?></template>
		<p><button type="button" class="button" id="bil-kasten-neu">Kasten hinzufügen</button></p>
		<?php
	}

	/** Ein Kasten als Formularblock. */
	private static function render_kasten_form( $k ) {
		?>
		<fieldset class="bil-kasten-form bil-art--<?php echo esc_attr( $k['art'] ); ?>">
			<div class="bil-kf-kopf">
				<input type="text" data-f="id" value="<?php echo esc_attr( $k['id'] ); ?>" size="4" aria-label="ID">
				<input type="text" data-f="name" value="<?php echo esc_attr( $k['name'] ); ?>" class="bil-kf-name" placeholder="Überschrift wie im Heft" aria-label="Überschrift">
				<label>Halt <select data-f="stufe">
					<?php for ( $i = 1; $i <= self::MAX_STUFE; $i++ ) : ?>
						<option value="<?php echo (int) $i; ?>" <?php selected( $k['stufe'], $i ); ?>><?php echo (int) $i; ?></option>
					<?php endfor; ?>
				</select></label>
				<label>Art <select data-f="art">
					<?php foreach ( self::ARTEN as $a => $l ) : ?>
						<option value="<?php echo esc_attr( $a ); ?>" <?php selected( $k['art'], $a ); ?>><?php echo esc_html( $l ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<label><input type="checkbox" data-f="regional" <?php checked( $k['regional'] ); ?>> regional</label>
				<label title="Teilnahme ist formale Voraussetzung für den nächsten Schritt"><input type="checkbox" data-f="pflicht" <?php checked( $k['pflicht'] ); ?>> Voraussetzung</label>
				<span class="bil-kf-knoepfe">
					<button type="button" class="button-link bil-hoch" aria-label="nach oben">▲</button>
					<button type="button" class="button-link bil-runter" aria-label="nach unten">▼</button>
					<button type="button" class="button-link bil-loeschen" aria-label="Kasten entfernen">✕</button>
				</span>
			</div>
			<div class="bil-kf-raster">
				<label>Punkte im Kasten (eine je Zeile)<textarea data-f="punkte" rows="4"><?php echo esc_textarea( implode( "\n", $k['punkte'] ) ); ?></textarea></label>
				<label>Seminartitel (einer je Zeile)<textarea data-f="titel" rows="4"><?php echo esc_textarea( implode( "\n", $k['titel'] ) ); ?></textarea></label>
				<label class="bil-voll">Fragen zum Quereinstieg (bis zu drei, eine je Zeile)<textarea data-f="fragen" rows="3"><?php echo esc_textarea( implode( "\n", $k['fragen'] ) ); ?></textarea></label>
			</div>
		</fieldset>
		<?php
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['bi_linie_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bi_linie_nonce'] ) ), 'bi_linie_speichern' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( BI_CAP ) ) {
			return;
		}
		update_post_meta( $post_id, self::META_SCHLUESSEL, sanitize_title( wp_unslash( $_POST['bil_schluessel'] ?? '' ) ) );
		update_post_meta( $post_id, self::META_ZIELGRUPPE, sanitize_text_field( wp_unslash( $_POST['bil_zielgruppe'] ?? '' ) ) );

		// Ohne JavaScript kommt kein JSON an – dann bleiben die Kästen, wie sie sind.
		$json = isset( $_POST['bil_haltestellen_json'] ) ? (string) wp_unslash( $_POST['bil_haltestellen_json'] ) : '';
		$roh  = '' !== $json ? json_decode( $json, true ) : null;
		if ( is_array( $roh ) ) {
			self::speichere_kaesten( $post_id, self::sanitize_kaesten( $roh ) );
		}
	}

	/* ===================================================================
	 *  Startbelegung und Export
	 * =================================================================== */

	/** Schlüssel der schon angelegten Wege. */
	private static function vorhandene_schluessel() {
		$out = array();
		foreach ( get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) ) as $pid ) {
			$out[ (string) get_post_meta( $pid, self::META_SCHLUESSEL, true ) ] = $pid;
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

	/** Hinweis mit Knopf in der Liste, solange Wege der Startbelegung fehlen. */
	public static function hinweis_startbelegung() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-' . self::CPT !== $screen->id || ! current_user_can( BI_CAP ) ) {
			return;
		}
		if ( isset( $_GET['bil_angelegt'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<div class="notice notice-success is-dismissible"><p>%d Bildungswege als Entwurf angelegt. Ansehen, dann veröffentlichen.</p></div>', (int) $_GET['bil_angelegt'] ); // phpcs:ignore
		}
		$paket = self::startbelegung();
		if ( ! $paket ) {
			return;
		}
		$da     = self::vorhandene_schluessel();
		$fehlen = array();
		foreach ( $paket['linien'] as $l ) {
			if ( empty( $da[ $l['schluessel'] ] ) ) {
				$fehlen[] = $l['titel'];
			}
		}
		if ( ! $fehlen ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=bi_fahrplan_start' ), 'bi_fahrplan_start' );
		printf(
			'<div class="notice notice-info"><p><strong>Bildungswege aus dem Heft 2027:</strong> %s</p><p><a class="button button-primary" href="%s">Als Entwurf anlegen</a></p></div>',
			esc_html( implode( ', ', $fehlen ) ),
			esc_url( $url )
		);
	}

	/** Fehlende Wege der Startbelegung als Entwurf anlegen. Vorhandene bleiben unberührt. */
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
				update_post_meta( $id, self::META_ZIELGRUPPE, $l['zielgruppe'] );
				self::speichere_kaesten( $id, $l['haltestellen'] );
				$n++;
			}
		}
		wp_safe_redirect( add_query_arg( 'bil_angelegt', $n, admin_url( 'edit.php?post_type=' . self::CPT ) ) );
		exit;
	}

	/** Einen Weg als JSON herunterladen (gleiche Form wie die Startbelegung). */
	public static function handle_export() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_fahrplan_export' );
		$pid  = absint( $_GET['linie'] ?? 0 );
		$post = $pid ? get_post( $pid ) : null;
		if ( ! $post || self::CPT !== $post->post_type ) {
			wp_die( 'Weg nicht gefunden.' );
		}
		$schl  = (string) get_post_meta( $pid, self::META_SCHLUESSEL, true );
		$paket = array(
			'version' => 2,
			'stand'   => current_time( 'Y-m-d' ),
			'linien'  => array( array(
				'schluessel'   => $schl,
				'titel'        => $post->post_title,
				'zielgruppe'   => (string) get_post_meta( $pid, self::META_ZIELGRUPPE, true ),
				'einleitung'   => $post->post_content,
				'haltestellen' => self::kaesten( $pid ),
			) ),
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bildungsweg-' . sanitize_file_name( $schl ? $schl : 'weg-' . $pid ) . '.json"' );
		echo wp_json_encode( $paket, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function admin_columns( $cols ) {
		$neu = array();
		foreach ( $cols as $k => $v ) {
			$neu[ $k ] = $v;
			if ( 'title' === $k ) {
				$neu['bil_schluessel'] = 'Schlüssel';
				$neu['bil_kaesten']    = 'Kästen';
			}
		}
		return $neu;
	}

	public static function admin_column_content( $col, $post_id ) {
		if ( 'bil_schluessel' === $col ) {
			echo esc_html( (string) get_post_meta( $post_id, self::META_SCHLUESSEL, true ) );
		} elseif ( 'bil_kaesten' === $col ) {
			echo (int) count( self::kaesten( $post_id ) );
		}
	}

	/* ===================================================================
	 *  Frontend [bi_fahrplan]
	 * =================================================================== */

	public static function register_assets() {
		wp_register_style( 'bi-fahrplan', BI_URL . 'assets/css/fahrplan.css', array(), BI_VERSION );
		wp_register_script( 'bi-fahrplan', BI_URL . 'assets/js/fahrplan.js', array(), BI_VERSION, true );
	}

	/**
	 * Wege für die Ausgabe: alle veröffentlichten (Redaktion sieht auch
	 * Entwürfe), nach Reihenfolge. Mit Schlüssel nur dieser eine.
	 */
	private static function wege( $schluessel ) {
		$status = current_user_can( BI_CAP ) ? array( 'publish', 'draft', 'pending', 'private' ) : array( 'publish' );
		$out    = array();
		foreach ( get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => $status,
			'posts_per_page' => -1,
			'orderby'        => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
			'no_found_rows'  => true,
		) ) as $p ) {
			if ( '' === $schluessel || get_post_meta( $p->ID, self::META_SCHLUESSEL, true ) === $schluessel ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/** [bi_fahrplan] oder [bi_fahrplan linie="betriebsrat"] */
	public static function shortcode( $atts ) {
		if ( ! self::aktiv() ) {
			return '';
		}
		$a    = shortcode_atts( array( 'linie' => '', 'weg' => '' ), $atts, 'bi_fahrplan' );
		$schl = sanitize_key( '' !== $a['weg'] ? $a['weg'] : $a['linie'] );
		$wege = self::wege( $schl );
		if ( ! $wege ) {
			return current_user_can( BI_CAP )
				? '<p class="bil-leer"><strong>Bildungsfahrplan:</strong> '
					. ( '' !== $schl ? 'Weg „' . esc_html( $schl ) . '“ nicht gefunden.' : 'Noch keine Bildungswege angelegt.' )
					. ' Unter Bildungsprogramm → Bildungswege anlegen oder Schlüssel prüfen.</p>'
				: '';
		}

		wp_enqueue_style( 'bi-fahrplan' );
		wp_enqueue_script( 'bi-fahrplan' );

		$termine = self::kommende_termine();
		$wahl    = '';
		$inhalt  = '';
		foreach ( $wege as $i => $w ) {
			$schl_w = (string) get_post_meta( $w->ID, self::META_SCHLUESSEL, true );
			$anker  = 'bildungsweg-' . ( '' !== $schl_w ? $schl_w : $w->ID );
			$ziel   = (string) get_post_meta( $w->ID, self::META_ZIELGRUPPE, true );
			$wahl  .= '<button type="button" class="bil-wahl__knopf" role="tab" id="' . esc_attr( $anker ) . '-tab"'
				. ' aria-controls="' . esc_attr( $anker ) . '" aria-selected="' . ( 0 === $i ? 'true' : 'false' ) . '"'
				. ' data-bil-tab="' . esc_attr( $anker ) . '">' . esc_html( '' !== $ziel ? $ziel : get_the_title( $w ) ) . '</button>';
			$inhalt .= self::render_weg( $w, $anker, $termine, count( $wege ) > 1, 0 !== $i );
		}

		$nav = count( $wege ) > 1
			? '<div class="bil-wahl" role="tablist" aria-label="Bildungsweg wählen">' . $wahl . '</div>'
			: '';

		return '<div class="bil" data-bil>' . $nav . $inhalt . self::legende() . '</div>';
	}

	/** Ein Weg: Kopf, Einstiegshilfe, Strecke mit Halten. */
	private static function render_weg( $w, $anker, $termine, $als_tab, $versteckt ) {
		$kaesten = self::kaesten( $w->ID );
		$treffer = self::seminare_je_kasten( $kaesten, $termine );
		$ziel    = (string) get_post_meta( $w->ID, self::META_ZIELGRUPPE, true );

		$strecke = '';
		$gruppen = self::spalten( $kaesten );
		$nr      = 0;
		foreach ( $gruppen as $stufe => $liste ) {
			$nr++;
			$letzter = count( $gruppen ) === $nr;
			$strecke .= '<li class="bil-halt' . ( $letzter ? ' bil-halt--ziel' : '' ) . '" data-stufe="' . (int) $stufe . '">'
				. '<span class="bil-halt__punkt" aria-hidden="true"></span>'
				. '<p class="bil-halt__nr">' . ( 1 === $nr ? 'Einstieg · ' : '' ) . (int) $nr . '. Halt' . ( count( $liste ) > 1 ? ' · ' . count( $liste ) . ' Haltestellen' : '' ) . '</p>'
				. '<ul class="bil-halt__stellen">';
			foreach ( $liste as $k ) {
				$strecke .= self::render_kasten( $k, $treffer[ $k['id'] ] );
			}
			$strecke .= '</ul></li>';
		}

		$daten = array( 'kaesten' => array() );
		foreach ( $kaesten as $k ) {
			$daten['kaesten'][] = array(
				'id'      => $k['id'],
				'name'    => $k['name'],
				'stufe'   => $k['stufe'],
				'art'     => $k['art'],
				'pflicht' => $k['pflicht'],
				'fragen'  => self::fragen( $k ),
			);
		}

		$entwurf = 'publish' !== $w->post_status
			? '<p class="bil-entwurf">Entwurf – nur für die Redaktion sichtbar.</p>'
			: '';
		$einleitung = trim( (string) $w->post_content );
		$einleitung = '' !== $einleitung ? '<div class="bil-einleitung">' . wpautop( wp_kses_post( $einleitung ) ) . '</div>' : '';

		$attr = $als_tab ? ' role="tabpanel" aria-labelledby="' . esc_attr( $anker ) . '-tab"' : '';

		return '<section class="bil-weg" id="' . esc_attr( $anker ) . '" data-bil-weg' . $attr . ( $versteckt ? ' hidden' : '' ) . '>'
			. $entwurf
			. '<header class="bil-weg__kopf"><p class="bil-weg__ueber">Bildungsweg</p>'
			. '<h2 class="bil-weg__titel">' . esc_html( get_the_title( $w ) ) . '</h2>'
			. ( '' !== $ziel ? '<p class="bil-weg__ziel">' . esc_html( $ziel ) . '</p>' : '' )
			. '</header>'
			. $einleitung
			. self::einstieg_panel()
			. '<ol class="bil-strecke" aria-label="Strecke">' . $strecke . '</ol>'
			. '<script type="application/json" data-bil-daten>' . wp_json_encode( $daten, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>'
			. '</section>';
	}

	/** „Wo steigst du ein?“ – der Inhalt der Fragen kommt von fahrplan.js. */
	private static function einstieg_panel() {
		return '<div class="bil-einstieg" data-bil-einstieg>'
			. '<h3 class="bil-einstieg__titel">Wo steigst du ein?</h3>'
			. '<div class="bil-einstieg__wahl" data-bil-start>'
			. '<button type="button" class="bil-knopf" data-bil-modus="neu"><strong>Ich fange neu an</strong><span>Zeig mir den Anfang.</span></button>'
			. '<button type="button" class="bil-knopf" data-bil-modus="vorwissen"><strong>Ich habe schon Vorwissen</strong><span>Ein paar Ja/Nein-Fragen, Kasten für Kasten.</span></button>'
			. '</div>'
			. '<div class="bil-frage" data-bil-frage hidden aria-live="polite"></div>'
			. '<div class="bil-ergebnis" data-bil-ergebnis hidden aria-live="polite"></div>'
			. '<noscript><p>Für die Fragen wird JavaScript benötigt. Der Weg mit allen Seminaren steht unten.</p></noscript>'
			. '</div>';
	}

	/** Ein Kasten wie im Heft, darunter aufklappbar die Seminare. */
	private static function render_kasten( $k, $t ) {
		$punkte = '';
		foreach ( $k['punkte'] as $p ) {
			$punkte .= '<li>' . esc_html( $p ) . '</li>';
		}
		$html = '<li class="bil-kasten bil-kasten--' . esc_attr( $k['art'] ) . '" data-bil-kasten="' . esc_attr( $k['id'] ) . '">'
			. '<p class="bil-kasten__marke" data-bil-marke hidden></p>'
			. '<p class="bil-kasten__art">' . esc_html( self::ARTEN[ $k['art'] ] ) . '</p>'
			. '<h3 class="bil-kasten__name">' . esc_html( $k['name'] ) . '</h3>'
			. ( $punkte ? '<ul class="bil-kasten__punkte">' . $punkte . '</ul>' : '' );

		if ( $k['regional'] ) {
			$html .= '<p class="bil-kasten__regional">Regional bei deiner Geschäftsstelle. '
				. '<a href="' . esc_url( BI_Detail::gs_such_url() ) . '" target="_blank" rel="noopener">Geschäftsstelle finden</a></p>';
		}

		if ( $t['seminare'] ) {
			$zeilen = '';
			foreach ( $t['seminare'] as $s ) {
				$zeilen .= '<li><a href="' . esc_url( get_permalink( $s['id'] ) ) . '">' . esc_html( $s['titel'] ) . '</a>'
					. '<span class="bil-seminar__info">' . (int) $s['anzahl'] . ( 1 === (int) $s['anzahl'] ? ' Termin' : ' Termine' )
					. ', nächster am ' . esc_html( date_i18n( 'd.m.Y', strtotime( $s['naechster'] ) ) ) . '</span></li>';
			}
			$n     = count( $t['seminare'] );
			$html .= '<details class="bil-seminare"><summary><span class="bil-seminare__wort">Abfahrten</span> '
				. ( 1 === $n ? '1 Seminar' : $n . ' Seminare' ) . ' · ' . (int) $t['anzahl'] . ( 1 === (int) $t['anzahl'] ? ' Termin' : ' Termine' )
				. '</summary><ul class="bil-seminare__liste">' . $zeilen . '</ul></details>';
		} elseif ( $k['titel'] && ! $k['regional'] ) {
			$html .= '<p class="bil-kasten__keine">Zurzeit kein Termin ausgeschrieben.</p>';
		}

		return $html . '</li>';
	}

	/** Legende wie im Heft. */
	private static function legende() {
		$html = '<ul class="bil-legende" aria-label="Legende">';
		foreach ( self::ARTEN as $a => $l ) {
			$html .= '<li><span class="bil-legende__farbe bil-kasten--' . esc_attr( $a ) . '"></span>' . esc_html( $l ) . '</li>';
		}
		return $html . '</ul>';
	}
}
