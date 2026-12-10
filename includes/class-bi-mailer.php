<?php
/**
 * Mail-Trigger-Engine.
 *
 * Trigger werden in der Option bi_mail_triggers als Array gespeichert. Jeder Trigger:
 *   id             Fortlaufende, unveränderliche Nummer (Zeilenschlüssel der Listentabelle,
 *                  Gruppierungsschlüssel der Warteschlange). Altbestände ohne id bekommen
 *                  beim ersten Lesen eine zugewiesen, siehe get_triggers().
 *   active         bool
 *   name           Bezeichnung (intern)
 *   type           geschaeftsstelle | teilnehmer | bildungszentrum | ansprechpartner | custom
 *   recipient      E-Mail (nur type=custom)
 *   from           Absender ("Name <mail>")
 *   reply_to       Antwortadresse ("Antworten an"), mit Platzhaltern; leer = Antworten
 *                  gehen an den Absender. Mehrere Adressen mit Komma trennen.
 *   subject        Betreff (mit Platzhaltern)
 *   body           Text (mit Platzhaltern)
 *   cond_tax       Bedingung: Quelle (optional) – ein Taxonomie-Slug (Begriffe am
 *                  Seminar) oder COND_ANMELDUNG_FREI (die Freistellung, die die
 *                  Person im Anmeldeformular gewählt hat).
 *   cond_value     Bedingung: ein oder mehrere Werte, mit „|" getrennt (optional).
 *                  Mehrere Werte sind ein „oder". Verglichen wird nachsichtig
 *                  über BI_Settings::norm(), siehe cond_value_matches().
 *   cond_op        Bedingung: 'is' = mindestens ein Wert trifft zu, 'not' = keiner
 *   schedule       'instant' = sofort eine Mail je Anmeldung (Standard)
 *                  'weekly'  = Anmeldung wird gesammelt und einmal pro Woche als
 *                              Zusammenfassung verschickt
 *   digest_subject Betreff der Wochenzusammenfassung (nur schedule=weekly)
 *   digest_intro   Einleitungstext der Wochenzusammenfassung (nur schedule=weekly)
 *   attach_seminar   bool – Seminardetails als PDF anhängen (nur schedule=instant)
 *   attach_beschluss bool – Beschlussvorlage nach § 37 Abs. 6 BetrVG als WORD-Datei
 *                    anhängen (nur schedule=instant). Seminardetails erzeugt BI_PDF,
 *                    die Beschlussvorlage BI_Beschluss – jeweils beim Versand.
 *   attach_themenplan bool – Themenplan des Seminars anhängen (nur schedule=instant),
 *                    eine Kopie der Datei aus uploads/bi-themenplaene/ (BI_Themenplan).
 *                    Gibt es zum Seminar keinen, geht die Mail ohne ihn raus.
 *
 * Wöchentlicher Versand:
 *   Trigger mit schedule=weekly senden bei der Anmeldung nichts, sondern legen einen
 *   fertig gerenderten Eintrag in der Warteschlange (Option bi_mail_queue) ab. Der
 *   WP-Cron-Job bi_mail_weekly_digest (Wochentag/Uhrzeit in Option bi_mail_schedule)
 *   fasst die Warteschlange je Benachrichtigung und Empfänger zu einer Mail zusammen.
 *   Weil Betreff/Text schon beim Eintreffen der Anmeldung gerendert werden, bleiben
 *   bereits eingereihte Einträge auch dann korrekt, wenn der Trigger später geändert wird.
 *
 * Admin-Oberfläche (Seite „Benachrichtigungen"):
 *   Übersicht  – Hero mit den drei seitenweiten Einstellungen (Wöchentlicher Versand,
 *                Test-Versand, Darstellung), darunter der Konsistenz-Check und die
 *                Listentabelle aller Benachrichtigungen (BI_Mail_Table).
 *   Bearbeiten – eigene Maske je Benachrichtigung, erreichbar über
 *                admin.php?page=bi-mail-trigger&action=edit&id=…
 *
 * Platzhalter siehe BI_Mailer::placeholders() (Einzelmail) bzw.
 * BI_Mailer::digest_placeholders() (zusätzlich in der Zusammenfassung).
 *
 * Rich Text:
 *   Betreff und Texte werden als reiner Text mit einfachen Steuerzeichen gepflegt
 *   (**fett**, _kursiv_, # Überschrift, - Liste, [Text](url), --- als Trennlinie).
 *   Daraus entstehen beim Versand zwei Fassungen: eine gestaltete HTML-Mail und
 *   eine Klartext-Fassung ohne Steuerzeichen. Beide gehen als multipart/alternative
 *   raus (HTML als Body, Klartext als AltBody) – Programme ohne HTML-Darstellung
 *   zeigen automatisch den Text. Ist die Option bi_mail_format auf 'plain'
 *   gesetzt, wird ausschließlich die Klartext-Fassung verschickt.
 *   Gespeichert wird immer nur der Quelltext mit Steuerzeichen, nie HTML.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BI_Mailer {

	const OPTION        = 'bi_mail_triggers';
	const SEQ_OPTION    = 'bi_mail_trigger_seq';
	const TEST_OPTION   = 'bi_mail_test';
	const QUEUE_OPTION  = 'bi_mail_queue';
	const SCHED_OPTION  = 'bi_mail_schedule';
	const FORMAT_OPTION = 'bi_mail_format';
	const CRON_HOOK     = 'bi_mail_weekly_digest';
	const CRON_SCHED    = 'bi_weekly';
	const PAGE          = 'bi-mail-trigger';

	/** Plural der Listentabelle – bestimmt auch den Nonce ihrer Sammelaktionen */
	const TABLE_PLURAL = 'benachrichtigungen';

	/** Klartext-Fassung der gerade versendeten Mail (siehe apply_alt_body()) */
	private static $alt_body = '';

	public static function init() {
		add_action( 'admin_post_bi_save_trigger', array( __CLASS__, 'save_trigger' ) );
		add_action( 'admin_post_bi_save_format', array( __CLASS__, 'save_format' ) );
		add_action( 'admin_post_bi_save_test', array( __CLASS__, 'save_test' ) );
		add_action( 'admin_post_bi_save_schedule', array( __CLASS__, 'save_schedule' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

		// Zeilen- und Sammelaktionen der Listentabelle laufen über die Seiten-URL und
		// müssen vor jeder Ausgabe abgearbeitet werden – sonst ist kein Redirect möglich.
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );

		// Klartext-Fassung als AltBody -> PHPMailer baut daraus multipart/alternative
		add_action( 'phpmailer_init', array( __CLASS__, 'apply_alt_body' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_weekly' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_cron' ) );
	}

	/** Editor-Assets nur auf der Seite „Benachrichtigungen" */
	public static function admin_assets() {
		if ( ! self::is_page() ) {
			return;
		}
		wp_enqueue_style( 'bi-mail-editor', BI_URL . 'assets/css/mail-editor.css', array(), BI_VERSION );
		wp_enqueue_script( 'bi-mail-editor', BI_URL . 'assets/js/mail-editor.js', array(), BI_VERSION, true );
	}

	/** Läuft gerade die Seite „Benachrichtigungen"? */
	private static function is_page() {
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( wp_unslash( $_REQUEST['page'] ) ) : '';
		return self::PAGE === $page;
	}

	/** Test-Modus-Einstellungen */
	public static function get_test() {
		$t = get_option( self::TEST_OPTION, array() );
		return wp_parse_args( is_array( $t ) ? $t : array(), array( 'enabled' => 0, 'address' => '' ) );
	}

	/** ---------- Benachrichtigungen lesen und schreiben ---------- */

	/**
	 * Alle Benachrichtigungen – jede garantiert mit stabiler ID.
	 *
	 * Vor der Umstellung auf die Listentabelle war der Array-Index der Schlüssel; der
	 * verschiebt sich beim Löschen. Altbestände bekommen hier einmalig eine feste ID
	 * und werden gleich zurückgeschrieben.
	 */
	public static function get_triggers() {
		$t = get_option( self::OPTION, array() );
		if ( ! is_array( $t ) ) {
			return array();
		}

		$missing = false;
		foreach ( $t as $row ) {
			if ( empty( $row['id'] ) ) {
				$missing = true;
				break;
			}
		}
		if ( ! $missing ) {
			return array_values( $t );
		}

		$next = (int) get_option( self::SEQ_OPTION, 0 );
		foreach ( $t as $row ) {
			$next = max( $next, (int) ( $row['id'] ?? 0 ) );
		}
		foreach ( $t as $i => $row ) {
			if ( empty( $row['id'] ) ) {
				$t[ $i ]['id'] = ++$next;
			}
		}
		$t = array_values( $t );

		update_option( self::SEQ_OPTION, $next );
		update_option( self::OPTION, $t );
		return $t;
	}

	/** Eine Benachrichtigung anhand ihrer ID; null, wenn es sie nicht (mehr) gibt. */
	public static function get_trigger( $id ) {
		$id = (int) $id;
		foreach ( self::get_triggers() as $t ) {
			if ( (int) $t['id'] === $id ) {
				return $t;
			}
		}
		return null;
	}

	/** Nächste freie ID (fortlaufend, wird nie wiederverwendet) */
	private static function next_id() {
		$next = (int) get_option( self::SEQ_OPTION, 0 );
		foreach ( self::get_triggers() as $t ) {
			$next = max( $next, (int) $t['id'] );
		}
		$next++;
		update_option( self::SEQ_OPTION, $next );
		return $next;
	}

	/**
	 * Benachrichtigung anlegen oder aktualisieren.
	 *
	 * @param array $data Vollständiger, bereits bereinigter Datensatz. Ohne gültige
	 *                    'id' (bzw. mit einer unbekannten) wird neu angelegt.
	 * @return int ID des gespeicherten Datensatzes.
	 */
	private static function put_trigger( $data ) {
		$all   = self::get_triggers();
		$id    = (int) ( $data['id'] ?? 0 );
		$found = false;

		foreach ( $all as $i => $t ) {
			if ( $id && (int) $t['id'] === $id ) {
				$all[ $i ] = $data;
				$found     = true;
				break;
			}
		}
		if ( ! $found ) {
			$id          = self::next_id();
			$data['id']  = $id;
			$all[]       = $data;
		}

		update_option( self::OPTION, array_values( $all ) );
		return $id;
	}

	/** @return bool true, wenn es die Benachrichtigung gab. */
	private static function delete_trigger( $id ) {
		$id   = (int) $id;
		$all  = self::get_triggers();
		$rest = array();
		$hit  = false;

		foreach ( $all as $t ) {
			if ( (int) $t['id'] === $id ) {
				$hit = true;
				continue;
			}
			$rest[] = $t;
		}
		if ( $hit ) {
			update_option( self::OPTION, $rest );
			if ( BI_Settings::regelwerk() ) {
				BI_Regeln::ziel_entfernt( 'mail', $id );
			}
		}
		return $hit;
	}

	/** Kopie einer Benachrichtigung – immer inaktiv, damit nichts versehentlich doppelt rausgeht. */
	private static function duplicate_trigger( $id ) {
		$t = self::get_trigger( $id );
		if ( ! $t ) {
			return 0;
		}
		$t['id']     = 0;
		$t['active'] = 0;
		$t['name']   = trim( ( $t['name'] ?? '' ) . ' (Kopie)' );
		$neu         = self::put_trigger( $t );
		if ( BI_Settings::regelwerk() ) {
			BI_Regeln::mail_kopieren( (int) $id, $neu );
		}
		return $neu;
	}

	/** @return bool true, wenn der Status geändert wurde. */
	private static function set_active( $id, $active ) {
		$t = self::get_trigger( $id );
		if ( ! $t ) {
			return false;
		}
		$t['active'] = $active ? 1 : 0;
		self::put_trigger( $t );
		return true;
	}

	/** Standard-Trigger bei Aktivierung (nur wenn noch keine existieren) */
	public static function seed_default_triggers() {
		if ( get_option( self::OPTION, null ) !== null ) {
			return;
		}
		$default_from = get_bloginfo( 'name' ) . ' <' . get_option( 'admin_email' ) . '>';
		update_option( self::SEQ_OPTION, 3 );
		update_option( self::OPTION, array(
			array(
				'id'      => 1,
				'active'  => 1,
				'name'    => 'Benachrichtigung an Geschäftsstelle',
				'type'    => 'geschaeftsstelle',
				'recipient' => '',
				'from'    => $default_from,
				'reply_to' => '{email}',   // Antwort geht direkt an die angemeldete Person
				'subject' => 'Neue Seminar-Anmeldung aus Ihrem Gebiet ({plz})',
				'body'    => "Hallo {geschaeftsstelle},\n\nüber das Bildungsprogramm ist eine neue Anmeldung aus Ihrem Gebiet eingegangen.\n\n## Seminar\n\n- **{seminar_titel}**\n- Nummer: {seminar_nummer}\n- Start: {seminar_startdatum}\n\n## Anmeldung\n\n- **{name}**\n- Betrieb: {betrieb}, PLZ {plz}\n- E-Mail: {email}\n- Telefon: {telefon}\n\n**Nachricht:**\n{nachricht}\n\n---\n\n_automatisch erzeugt_",
				'cond_tax' => '', 'cond_value' => '', 'cond_op' => 'is',
				'schedule' => 'instant', 'digest_subject' => '', 'digest_intro' => '',
			),
			array(
				'id'      => 2,
				'active'  => 1,
				'name'    => 'Bestätigung an Teilnehmer',
				'type'    => 'teilnehmer',
				'recipient' => '',
				'from'    => $default_from,
				'reply_to' => '{geschaeftsstelle_email}',   // Antwort geht an die zuständige Geschäftsstelle
				'subject' => 'Ihre Anmeldung zu „{seminar_titel}“',
				'body'    => "Hallo {vorname} {nachname},\n\nvielen Dank für Ihre Anmeldung zum Seminar **{seminar_titel}**.\n\n- Start: {seminar_startdatum}\n- Ort: {seminar_ort}\n\nIhre zuständige Geschäftsstelle ({geschaeftsstelle}) wird sich bei Ihnen melden.\n\nViele Grüße\nIhr Bildungsteam",
				'cond_tax' => '', 'cond_value' => '', 'cond_op' => 'is',
				'schedule' => 'instant', 'digest_subject' => '', 'digest_intro' => '',
				// Teilnehmer bekommen Seminardetails und Beschlussvorlage als PDF mit
				'attach_seminar' => 1, 'attach_beschluss' => 1,
			),
			array(
				'id'      => 3,
				'active'  => 1,
				'name'    => 'Benachrichtigung an das Bildungszentrum',
				'type'    => 'bildungszentrum',
				'recipient' => '',
				'from'    => $default_from,
				'reply_to' => '{email}',   // Antwort geht direkt an die angemeldete Person
				'subject' => 'Neue Anmeldung: {seminar_titel}',
				// Keine Anrede mit {ansprechpartner}: Empfänger ist eine Stelle,
				// keine Person – und das Feld kann leer sein.
				'body'    => "für das Seminar ist eine neue Anmeldung eingegangen.\n\n- Seminar: **{seminar_titel}** ({seminar_nummer})\n- Ort: {seminar_ort}\n- Start: {seminar_startdatum}\n\n- Teilnehmer*in: **{name}**, {betrieb}, PLZ {plz}\n- E-Mail: {email}",
				'cond_tax' => '', 'cond_value' => '', 'cond_op' => 'is',
				'schedule' => 'instant', 'digest_subject' => '', 'digest_intro' => '',
			),
		) );

		// Frische Installation, Regelwerk läuft schon (es wird beim Laden
		// übernommen, also vor der Aktivierung): Die drei Vorlagen bekommen
		// ihre Regeln gleich mit – sonst gingen sie nie raus.
		if ( BI_Settings::regelwerk() ) {
			foreach ( self::get_triggers() as $t ) {
				foreach ( BI_Regeln::aus_trigger( $t ) as $r ) {
					BI_Regeln::put( $r );
				}
			}
		}
	}

	/** ---------- Versand ---------- */

	/**
	 * Benachrichtigungen versenden bzw. für die Wochenzusammenfassung einreihen.
	 *
	 * @param array  $submission Anmeldedaten.
	 * @param string $force_to   Wenn gesetzt (Soforttest): ALLE Mails an diese Adresse,
	 *                           Bedingungen werden ignoriert, auch wöchentliche Trigger
	 *                           gehen sofort raus. Sonst greift ggf. der Test-Modus.
	 * @return int Anzahl sofort versendeter Mails (eingereihte zählen nicht mit).
	 */
	public static function dispatch( $submission, $force_to = '' ) {
		if ( ! $submission ) {
			return 0;
		}
		$ctx  = self::build_context( $submission );
		$english_registration = 'en' === ( $submission['data']['_lang'] ?? '' );
		$test = self::get_test();

		// Umleitungs-Adresse: Soforttest hat Vorrang, sonst globaler Test-Modus
		$route_to = '';
		if ( $force_to && is_email( $force_to ) ) {
			$route_to = $force_to;
		} elseif ( ! empty( $test['enabled'] ) && is_email( $test['address'] ) ) {
			$route_to = $test['address'];
		}

		$sent = 0;
		foreach ( self::get_triggers() as $trigger ) {
			if ( empty( $trigger['active'] ) ) {
				continue;
			}
			// Bedingung nur im Echtbetrieb prüfen (beim Soforttest ignorieren)
			if ( '' === $force_to && ! self::soll_senden( $trigger, $submission ) ) {
				continue;
			}

			$orig = self::resolve_recipient( $trigger, $submission, $ctx );
			$to   = $route_to ? $route_to : $orig;
			if ( ! $to || ! is_email( $to ) ) {
				continue;
			}

			$subject  = self::replace( $trigger['subject'] ?? '', $ctx );
			$body     = self::replace( $trigger['body'] ?? '', $ctx );
			$reply_to = self::replace( $trigger['reply_to'] ?? '', $ctx );

			$english_confirmation = $english_registration && 'teilnehmer' === ( $trigger['type'] ?? '' );
			if ( $english_confirmation ) {
				$confirmation_ctx = $ctx;
				$confirmation_ctx['{seminar_seminarort}'] = bi_is_online( (int) $submission['seminar_id'] ) ? 'Online' : BI_CPT::ort_anzeige( (int) $submission['seminar_id'] );
				$subject = self::replace( 'Your registration for {seminar_titel}', $confirmation_ctx );
				$body = self::replace(
					"Hello {name},\n\nThank you for registering for **{seminar_titel}**. We have received your registration.\n\n- Seminar number: {seminar_nummer}\n- Venue: {seminar_seminarort}\n\nKind regards,\nThe IG Metall education team",
					$confirmation_ctx
				);
			}

			// KEINE KOPIE IM TEST. Ein Probeversand geht an die eingetragene
			// Testadresse – die Kopie ginge aber an den echten Verteiler und
			// damit an Menschen, die gerade nichts von einem Test erfahren
			// sollen. Der Testhinweis im Text nennt stattdessen, wer sie
			// bekommen hätte.
			$cc = $route_to ? '' : self::replace( $trigger['cc'] ?? '', $ctx );

			// Wöchentliche Zusammenfassung: nur einreihen. Der Soforttest ($force_to)
			// umgeht die Warteschlange, damit der Admin sofort ein Ergebnis sieht.
			if ( ! $english_confirmation && '' === $force_to && 'weekly' === self::schedule_of( $trigger ) ) {
				self::queue_add( array(
					'group'          => self::trigger_key( $trigger ),
					'trigger'        => $trigger['name'] ?? '',
					'to'             => $to,
					'from'           => $trigger['from'] ?? '',
					'reply_to'       => $reply_to,
					'cc'             => $cc,
					'subject'        => $subject,
					'body'           => $body,
					'digest_subject' => $trigger['digest_subject'] ?? '',
					'digest_intro'   => $trigger['digest_intro'] ?? '',
					'created'        => current_time( 'mysql' ),
					'test'           => $route_to ? 1 : 0,
					'orig'           => $orig,
				) );
				continue;
			}

			if ( $route_to ) {
				$kopie   = self::replace( $trigger['cc'] ?? '', $ctx );
				$subject = '[TEST] ' . $subject;
				$body    = self::test_hint(
					'diese Mail wäre an „' . ( $orig ?: 'kein Empfänger ermittelt' ) . '“ gegangen'
					. ( '' !== trim( $kopie ) ? ', mit Kopie an „' . $kopie . '“' : '' )
				) . $body;
			}

			// PDF-Anhänge nur beim Sofortversand: In der Wochenzusammenfassung
			// stecken mehrere Seminare in einer Mail, ein Anhang wäre dort nicht zuzuordnen.
			$attachments = self::build_attachments( $trigger, $submission, '' !== $force_to );

			$ok = self::send( $to, $subject, $body, $trigger['from'] ?? '', $reply_to, $attachments, $cc, $english_confirmation );

			if ( $attachments && class_exists( 'BI_PDF' ) ) {
				BI_PDF::cleanup( $attachments ); // temporäre Dateien sofort wieder entfernen
			}

			if ( $ok ) {
				$sent++;
			} else {
				error_log( '[BI-Mailer] Versand an ' . $to . ' fehlgeschlagen (Benachrichtigung: ' . ( $trigger['name'] ?? '?' ) . ')' );
			}
		}
		return $sent;
	}

	/**
	 * Benachrichtigungen zu einer Reihenanmeldung versenden.
	 *
	 * ========================================================================
	 *  EINE MAIL JE EMPFÄNGER, NICHT EINE JE TEIL
	 * ========================================================================
	 *  Eine Reihenanmeldung ist in der Datenbank eine Zeile je Teil. Würde für
	 *  jede Zeile dispatch() laufen, bekäme die angemeldete Person vier
	 *  Bestätigungen für eine Anmeldung und die Geschäftsstelle vier gleiche
	 *  Meldungen – die Zerlegung, die intern richtig ist, schlüge nach außen
	 *  als Wiederholung durch.
	 *
	 *  Deshalb wird je Benachrichtigung erst der Empfänger ermittelt – und zwar
	 *  je Teil, denn er kann sich unterscheiden – und dann nach Adresse
	 *  gruppiert. Jede Adresse bekommt eine Mail, die genau die Teile nennt,
	 *  die sie etwas angehen: Die Teilnehmerin sieht alle vier, das
	 *  Bildungszentrum Lohr nur die beiden, die bei ihm stattfinden.
	 *
	 *  Umfasst eine Gruppe mehrere Teile, stehen die {seminar_*}-Platzhalter für
	 *  die Reihe statt für ein einzelnes Seminar (siehe build_context_gruppe).
	 *  Bei genau einem Teil ist das Ergebnis Zeichen für Zeichen dasselbe wie
	 *  bei einer Einzelanmeldung – bestehende Vorlagen ändern ihr Verhalten
	 *  also nur dort, wo sie es müssen.
	 *
	 * @param array  $submissions Zeilen einer Sammelanmeldung (BI_Registration::sammlung()).
	 * @param string $force_to    Wie bei dispatch(): Soforttest an genau diese Adresse.
	 * @return int Anzahl sofort versendeter Mails.
	 */
	public static function dispatch_reihe( $submissions, $force_to = '' ) {
		$submissions = array_values( array_filter( (array) $submissions ) );
		if ( ! $submissions ) {
			return 0;
		}
		// Eine einzelne Zeile ist keine Sammlung – dann greift der normale Weg.
		if ( 1 === count( $submissions ) ) {
			return self::dispatch( $submissions[0], $force_to );
		}

		$test     = self::get_test();
		$route_to = '';
		if ( $force_to && is_email( $force_to ) ) {
			$route_to = $force_to;
		} elseif ( ! empty( $test['enabled'] ) && is_email( $test['address'] ) ) {
			$route_to = $test['address'];
		}

		// Kontext je Teil einmal bauen: Jeder kostet mehrere Meta-Abfragen und einen
		// PLZ-Nachschlag, und er wird für jede Benachrichtigung erneut gebraucht.
		$ctx_je_teil = array();
		foreach ( $submissions as $i => $sub ) {
			$ctx_je_teil[ $i ] = self::build_context( $sub );
		}

		$sent = 0;
		foreach ( self::get_triggers() as $trigger ) {
			if ( empty( $trigger['active'] ) ) {
				continue;
			}

			// Empfänger je Teil bestimmen und nach Adresse bündeln. Die Bedingung
			// wird ebenfalls je Teil geprüft: Eine Vorlage nur für Online-Seminare
			// darf nicht mitkommen, weil ein anderer Teil in Präsenz läuft.
			$buendel = array();
			foreach ( $submissions as $i => $sub ) {
				if ( '' === $force_to && ! self::soll_senden( $trigger, $sub ) ) {
					continue;
				}
				$to = self::resolve_recipient( $trigger, $sub, $ctx_je_teil[ $i ] );
				if ( ! $to || ! is_email( $to ) ) {
					continue;
				}
				$buendel[ strtolower( $to ) ][] = $sub;
			}

			foreach ( $buendel as $gruppe ) {
				$ctx  = self::build_context_gruppe( $gruppe );
				$orig = self::resolve_recipient( $trigger, $gruppe[0], $ctx );
				$to   = $route_to ? $route_to : $orig;
				if ( ! $to || ! is_email( $to ) ) {
					continue;
				}

				$subject  = self::replace( $trigger['subject'] ?? '', $ctx );
				$body     = self::replace( $trigger['body'] ?? '', $ctx );
				$reply_to = self::replace( $trigger['reply_to'] ?? '', $ctx );
				// Keine Kopie im Test – Begründung beim Einzelversand weiter oben.
				$cc       = $route_to ? '' : self::replace( $trigger['cc'] ?? '', $ctx );

				if ( '' === $force_to && 'weekly' === self::schedule_of( $trigger ) ) {
					self::queue_add( array(
						'group'          => self::trigger_key( $trigger ),
						'trigger'        => $trigger['name'] ?? '',
						'to'             => $to,
						'from'           => $trigger['from'] ?? '',
						'reply_to'       => $reply_to,
						'cc'             => $cc,
						'subject'        => $subject,
						'body'           => $body,
						'digest_subject' => $trigger['digest_subject'] ?? '',
						'digest_intro'   => $trigger['digest_intro'] ?? '',
						'created'        => current_time( 'mysql' ),
						'test'           => $route_to ? 1 : 0,
						'orig'           => $orig,
					) );
					continue;
				}

				if ( $route_to ) {
					$kopie   = self::replace( $trigger['cc'] ?? '', $ctx );
					$subject = '[TEST] ' . $subject;
					$body    = self::test_hint(
						'diese Mail wäre an „' . ( $orig ?: 'kein Empfänger ermittelt' ) . '“ gegangen'
						. ( '' !== trim( $kopie ) ? ', mit Kopie an „' . $kopie . '“' : '' )
					) . $body;
				}

				// Anhänge je Teil dieser Gruppe: Seminardetails und Beschlussvorlage
				// gelten immer für genau ein Seminar.
				$attachments = array();
				foreach ( $gruppe as $sub ) {
					$attachments = array_merge( $attachments, self::build_attachments( $trigger, $sub, '' !== $force_to ) );
				}
				// Dieselbe Datei je Teil (etwa Datenschutzhinweise aus der Mediathek)
				// nur einmal: gleicher Name = gleicher Anhang. Seminardetails und
				// Beschlussvorlage tragen die Seminarnummer im Namen und bleiben.
				$einmal = array();
				foreach ( $attachments as $pfad ) {
					$name = basename( $pfad );
					if ( isset( $einmal[ $name ] ) ) {
						if ( class_exists( 'BI_PDF' ) ) {
							BI_PDF::cleanup( array( $pfad ) );
						}
						continue;
					}
					$einmal[ $name ] = $pfad;
				}
				$attachments = array_values( $einmal );

				$ok = self::send( $to, $subject, $body, $trigger['from'] ?? '', $reply_to, $attachments, $cc );

				if ( $attachments && class_exists( 'BI_PDF' ) ) {
					BI_PDF::cleanup( $attachments );
				}

				if ( $ok ) {
					$sent++;
				} else {
					error_log( '[BI-Mailer] Versand an ' . $to . ' fehlgeschlagen (Benachrichtigung: ' . ( $trigger['name'] ?? '?' ) . ')' );
				}
			}
		}
		return $sent;
	}

	/**
	 * PDF-Anhänge einer Benachrichtigung erzeugen (temporäre Dateien).
	 *
	 * Der Aufrufer muss sie nach dem Versand über BI_PDF::cleanup() wieder löschen.
	 *
	 * @return string[] Dateipfade (leer, wenn nichts angehängt werden soll oder die
	 *                  Erzeugung fehlschlägt – die Mail geht dann ohne Anhang raus).
	 */
	private static function build_attachments( $trigger, $submission, $test = false ) {
		// Seit 1.147.0 sagen die Regeln, was mitgeht – und eine Regel darf an
		// Angaben der Anmeldung hängen (Mitglied nein → Datenschutzhinweise).
		// Die Haken am Trigger werden dann nicht mehr gelesen. Beim Soforttest
		// gehen alle Anhänge der Benachrichtigung mit, wie die Mail selbst auch
		// ohne Bedingung rausgeht.
		$dateien = array();
		if ( BI_Settings::regelwerk() ) {
			$trigger['attach_seminar']    = 0;
			$trigger['attach_beschluss']  = 0;
			$trigger['attach_themenplan'] = 0;
			foreach ( BI_Regeln::anhaenge( (int) ( $trigger['id'] ?? 0 ), $submission, $test ) as $a ) {
				if ( 'datei' === $a['anhang'] ) {
					$dateien[] = (int) $a['datei'];
				} else {
					$trigger[ 'attach_' . $a['anhang'] ] = 1;
				}
			}
		}

		$files = array();
		$ctx   = null;
		foreach ( $dateien as $att_id ) {
			$file = BI_Regeln::mediathek_datei( $att_id );
			if ( ! $file ) {
				continue;
			}
			// Ein PDF mit Formularfeldern, die wie Platzhalter heißen, wird mit
			// den Angaben dieser Anmeldung ausgefüllt (seit 1.148.0) – in der
			// temporären Kopie, nie im Original der Mediathek. Ohne solche
			// Felder geht die Datei unverändert mit wie bisher.
			if ( 'pdf' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) && self::pdf_formular_laden() ) {
				if ( null === $ctx ) {
					$ctx = self::build_context( $submission );
				}
				BI_PDF_Formular::datei_fuellen( $file, $ctx );
			}
			$files[] = $file;
		}

		$will_pdf  = ! empty( $trigger['attach_seminar'] ) || ! empty( $trigger['attach_beschluss'] );
		$will_plan = ! empty( $trigger['attach_themenplan'] );
		if ( ! $will_pdf && ! $will_plan ) {
			return $files;
		}

		$seminar_id = (int) ( $submission['seminar_id'] ?? 0 );
		if ( ! $seminar_id ) {
			return $files;
		}

		// Der Themenplan braucht keine PDF-Erzeugung – er ist eine fertige Datei.
		// Deshalb vor der Prüfung auf FPDF, damit er auch ohne sie mitgeht.
		if ( $will_plan && class_exists( 'BI_Themenplan' ) ) {
			$file = BI_Themenplan::anhang_datei( $seminar_id );
			if ( $file ) {
				$files[] = $file;
			}
		}

		if ( ! $will_pdf ) {
			return $files;
		}
		if ( ! class_exists( 'BI_PDF' ) || ! BI_PDF::available() ) {
			error_log( '[BI-Mailer] PDF-Anhänge angefordert, aber die PDF-Erzeugung steht nicht bereit.' );
			return $files;
		}

		if ( ! empty( $trigger['attach_seminar'] ) ) {
			$english = 'teilnehmer' === ( $trigger['type'] ?? '' ) && 'en' === ( $submission['data']['_lang'] ?? '' );
			$file = BI_PDF::seminar_file( $seminar_id, $english );
			if ( $file ) {
				$files[] = $file;
			} else {
				error_log( '[BI-Mailer] Seminar-PDF konnte nicht erzeugt werden (Seminar ' . $seminar_id . ').' );
			}
		}
		if ( ! empty( $trigger['attach_beschluss'] ) ) {
			// Word-Datei, nicht PDF: Der Betriebsrat muss das Schreiben noch ergänzen.
			$file = class_exists( 'BI_Beschluss' ) ? BI_Beschluss::datei( $seminar_id, $submission ) : '';
			if ( $file ) {
				$files[] = $file;
			} else {
				error_log( '[BI-Mailer] Beschlussvorlage konnte nicht erzeugt werden (Seminar ' . $seminar_id . ').' );
			}
		}
		return $files;
	}

	/**
	 * Das Ausfüll-Modul für PDF-Formulare nachladen – erst, wenn wirklich ein
	 * PDF angehängt wird. Mit file_exists, damit eine beim Handdeploy
	 * vergessene Datei nur das Ausfüllen kostet, nicht die Website.
	 */
	public static function pdf_formular_laden() {
		if ( ! class_exists( 'BI_PDF_Formular' ) ) {
			$datei = BI_PATH . 'includes/class-bi-pdf-formular.php';
			if ( ! file_exists( $datei ) ) {
				return false;
			}
			require_once $datei;
		}
		return class_exists( 'BI_PDF_Formular' );
	}

	/** Platzhalter-Werte zu einer Anmeldung – für Vorschauen außerhalb des Versands. */
	public static function kontext_fuer( $submission ) {
		return self::build_context( $submission );
	}

	/** Eine erfundene Beispielanmeldung (Max Mustermann) – für Vorschauen. */
	public static function beispiel_anmeldung( $to = '' ) {
		return self::sample_submission( '' !== $to ? $to : 'max.mustermann@example.org' );
	}

	private static function resolve_recipient( $trigger, $submission, $ctx ) {
		switch ( $trigger['type'] ?? 'custom' ) {
			case 'geschaeftsstelle':
				return $ctx['{geschaeftsstelle_email}'];
			case 'teilnehmer':
				return $submission['email'];
			// Beide Typen meinen dasselbe: das zuständige Bildungszentrum.
			// „ansprechpartner" ist der Altbestand – gespeicherte Trigger werden
			// beim Aktualisieren umgeschrieben (siehe bi_migrate_bz_email), aber
			// ein übersehener soll nicht ins Leere laufen, sondern weiter dorthin
			// zustellen, wo er es immer tat.
			case 'bildungszentrum':
			case 'ansprechpartner':
				return self::bildungszentrum_email( $submission['seminar_id'] );
			case 'custom':
			default:
				return self::replace( $trigger['recipient'] ?? '', $ctx );
		}
	}

	/**
	 * Quelle einer Bedingung, die nicht am Seminar hängt, sondern an der Anmeldung:
	 * die Freistellung, die die Person im Formular gewählt hat. Ein Seminar kann
	 * § 37,6 UND Bildungsurlaub anbieten – erst die Wahl im Formular sagt, wer
	 * die Kosten trägt und wer deshalb informiert werden muss.
	 */
	const COND_ANMELDUNG_FREI = 'anmeldung:freistellung';

	/**
	 * Geht diese Benachrichtigung zu dieser Anmeldung raus?
	 *
	 * Seit 1.147.0 aus dem gemeinsamen Regelwerk: Sie geht, wenn mindestens
	 * eine eingeschaltete Regel „Benachrichtigung verschicken" für sie zutrifft.
	 * Solange das Regelwerk nicht läuft, gilt die eigene Bedingung wie bisher.
	 */
	private static function soll_senden( $trigger, $submission ) {
		if ( BI_Settings::regelwerk() ) {
			return BI_Regeln::sendet( (int) ( $trigger['id'] ?? 0 ), $submission );
		}
		return self::condition_met( $trigger, $submission );
	}

	private static function condition_met( $trigger, $submission ) {
		// Seminarform: leer = beide. Ohne diese Prüfung würde jede Präsenz-Vorlage
		// auch bei Online-Anmeldungen feuern (und umgekehrt).
		if ( ! self::form_matches( $trigger, $submission ) ) {
			return false;
		}
		$values = self::cond_values( $trigger );
		if ( empty( $trigger['cond_tax'] ) || ! $values ) {
			return true;
		}
		$has = self::cond_value_matches( $values, self::cond_actual( $trigger['cond_tax'], $submission ) );
		return ( 'not' === ( $trigger['cond_op'] ?? 'is' ) ) ? ! $has : $has;
	}

	/**
	 * Die Werte einer Bedingung als Liste. Gespeichert wird „A|B|C“ – ein
	 * einzelner Wert aus dem Altbestand ist schlicht eine Liste mit einem Eintrag.
	 *
	 * @return string[]
	 */
	public static function cond_values( $t ) {
		$raw  = $t['cond_value'] ?? '';
		$list = is_array( $raw ) ? $raw : explode( '|', (string) $raw );
		return array_values( array_unique( array_filter( array_map( 'trim', $list ), 'strlen' ) ) );
	}

	/**
	 * Was hat die Anmeldung (bzw. ihr Seminar) für diese Quelle tatsächlich?
	 *
	 * @return string[] Begriffsnamen am Seminar oder die gewählte Freistellung (0–1 Einträge).
	 */
	private static function cond_actual( $source, $submission ) {
		if ( self::COND_ANMELDUNG_FREI === $source ) {
			$d = $submission['data'] ?? array();
			if ( is_string( $d ) ) {
				$d = json_decode( $d, true );
			}
			$v = is_array( $d ) ? trim( (string) ( $d['freistellung'] ?? '' ) ) : '';
			return '' === $v ? array() : array( $v );
		}
		$terms = wp_get_object_terms( (int) $submission['seminar_id'], $source, array( 'fields' => 'names' ) );
		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Trifft mindestens einer der Bedingungswerte einen der vorhandenen Namen?
	 *
	 * Verglichen wird nachsichtig – in derselben Vergleichsform, die das Plugin
	 * überall dort benutzt, wo Freistellungen verglichen werden (BI_Settings::norm):
	 * „§ 37,6 BetrVG", „§ 37 Abs. 6 BetrVG" und „§37.6 BetrVG" gelten als derselbe
	 * Wert; Groß-/Kleinschreibung und Leerraum spielen keine Rolle. § 37,6 und
	 * § 37,7 bleiben verschieden.
	 *
	 * Bis 1.127.1 wurde buchstäblich verglichen. Ein Wert, der vom Begriffsnamen
	 * auch nur um ein Leerzeichen abwich, traf dann nie – die Benachrichtigung
	 * blieb bei „hat" still aus und ging bei „nicht hat" immer raus. Der Fehler
	 * war unsichtbar: nichts Falsches passierte, es fehlte nur eine Mail.
	 *
	 * Bewusst KEIN „enthält": „Betriebsrat" soll nicht auch „Betriebsratsvorsitzende"
	 * treffen. Bruchstücke wie „37,6" fängt stattdessen die Auswahlliste in der
	 * Bearbeiten-Maske ab, und die Warnung beim Speichern bzw. im Konsistenz-Check.
	 *
	 * @param string|string[] $values Bedingungswert(e) des Triggers.
	 * @param string[]        $names  Vorhandene Namen (am Seminar, in der Anmeldung, in der Taxonomie).
	 */
	public static function cond_value_matches( $values, $names ) {
		$keys = array();
		foreach ( (array) $values as $v ) {
			$k = BI_Settings::norm( $v );
			if ( '' !== $k ) {
				$keys[ $k ] = true;
			}
		}
		if ( ! $keys ) {
			return false;
		}
		foreach ( (array) $names as $name ) {
			if ( isset( $keys[ BI_Settings::norm( $name ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Alle Begriffsnamen einer Taxonomie – auch die, an denen gerade kein Seminar
	 * hängt. Je Seitenaufruf einmal geladen; die Listentabelle fragt sonst für
	 * jede Zeile neu.
	 *
	 * @return string[]
	 */
	public static function term_names( $tax ) {
		static $cache = array();
		if ( ! isset( $cache[ $tax ] ) ) {
			$names = function_exists( 'get_terms' )
				? get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'fields' => 'names' ) )
				: array();
			$cache[ $tax ] = is_array( $names ) ? array_values( $names ) : array();
		}
		return $cache[ $tax ];
	}

	/**
	 * Welche Werte kann eine Quelle überhaupt annehmen? Für Taxonomien die
	 * Begriffe; für die Freistellung laut Anmeldung die Begriffe plus die feste
	 * Liste, auf die das Formular zurückfällt, wenn am Seminar nichts gepflegt ist.
	 *
	 * @return string[]
	 */
	public static function cond_options( $source ) {
		if ( self::COND_ANMELDUNG_FREI === $source ) {
			$list = self::term_names( BI_TAX_FREI );
			if ( method_exists( 'BI_Registration', 'freistellung_kanon' ) ) {
				$list = array_merge( $list, BI_Registration::freistellung_kanon() );
			}
			return array_values( array_unique( $list ) );
		}
		return self::term_names( $source );
	}

	/** Alle Quellen für die Auswahl „nur senden, wenn …“: Anmeldung zuerst, dann die Taxonomien. */
	public static function cond_sources( $taxes ) {
		$out = array( self::COND_ANMELDUNG_FREI => 'Freistellung laut Anmeldung' );
		foreach ( $taxes as $slug => $cfg ) {
			$out[ $slug ] = $cfg['single'];
		}
		return $out;
	}

	/** Lesbarer Name einer Quelle. */
	public static function cond_source_label( $source, $taxes ) {
		$all = self::cond_sources( $taxes );
		return $all[ $source ] ?? (string) $source;
	}

	/**
	 * Bedingungswerte, zu denen es keinen Begriff gibt. Ein solcher Wert ist fast
	 * immer ein Tippfehler – und einer, der sich nur durch fehlende Mails
	 * bemerkbar macht.
	 *
	 * @return string[] leer = alles in Ordnung (auch ohne Bedingung).
	 */
	public static function cond_unknown_values( $t ) {
		if ( empty( $t['cond_tax'] ) ) {
			return array();
		}
		$known = self::cond_options( $t['cond_tax'] );
		$bad   = array();
		foreach ( self::cond_values( $t ) as $v ) {
			if ( ! self::cond_value_matches( $v, $known ) ) {
				$bad[] = $v;
			}
		}
		return $bad;
	}

	/** Gibt es zu jedem Bedingungswert einen Begriff? Ohne Bedingung: true. */
	public static function cond_term_exists( $t ) {
		return ! self::cond_unknown_values( $t );
	}
	/**
	 * Gilt diese Benachrichtigung für die Seminarform der Anmeldung?
	 * Feld cond_form: leer = beide Formen, sonst der Beitragstyp.
	 * Bestandstrigger ohne Feld verhalten sich wie bisher (beide Formen).
	 */
	private static function form_matches( $trigger, $submission ) {
		$want = $trigger['cond_form'] ?? '';
		if ( '' === $want || ! in_array( $want, bi_seminar_post_types(), true ) ) {
			return true;
		}
		$have = get_post_type( (int) $submission['seminar_id'] );
		// Ist der Seminar-Post bereits gelöscht, entscheidet die Spalte der Anmeldung.
		if ( ! $have ) {
			$have = $submission['post_type'] ?? BI_CPT;
		}
		return $want === $have;
	}

	/**
	 * Die Zustelladresse eines Seminars.
	 *
	 * ZWEI QUELLEN, EINE RANGFOLGE:
	 *   1. `_bi_bz_email` am Seminar – die Ausnahme schlägt die Regel. Ein
	 *      einzelnes Seminar darf eine abweichende Anmeldestelle haben.
	 *   2. Term-Meta `email` am Begriff des zuständigen Bildungszentrums –
	 *      die Regel. An einer Stelle gepflegt, gilt für alle seine Seminare.
	 *
	 * DIE ADRESSE DER ANSPRECHPERSON KOMMT HIER NICHT VOR. Sie stand bis
	 * 1.115.0 im selben Feld und war deshalb faktisch der Empfänger; seit der
	 * Trennung ist sie eine reine Kontaktangabe für die Detailseite. Wer sie
	 * hier wieder einhängt, schickt Anmeldungen in ein persönliches Postfach.
	 */
	public static function bildungszentrum_email( $seminar_id ) {
		$eigen = trim( (string) get_post_meta( $seminar_id, '_bi_bz_email', true ) );
		if ( $eigen && is_email( $eigen ) ) {
			return $eigen;
		}
		$terms = wp_get_object_terms( $seminar_id, BI_TAX_ORT );
		if ( is_array( $terms ) && $terms ) {
			$mail = get_term_meta( $terms[0]->term_id, 'email', true );
			if ( $mail && is_email( $mail ) ) {
				return $mail;
			}
		}
		return '';
	}

	/** ---------- Wöchentliche Zusammenfassung ---------- */

	/** 'instant' oder 'weekly' (Altbestand ohne Feld gilt als 'instant') */
	public static function schedule_of( $trigger ) {
		return ( 'weekly' === ( $trigger['schedule'] ?? 'instant' ) ) ? 'weekly' : 'instant';
	}

	/**
	 * Stabiler Gruppierungs-Schlüssel eines Triggers: die feste ID. Der Array-Index taugt
	 * dafür nicht – er verschiebt sich beim Löschen und würde Warteschlangen-Einträge
	 * falsch zusammenwerfen. Für Einträge, die noch vor der ID-Umstellung eingereiht
	 * wurden, bleibt der alte Schlüssel aus Bezeichnung/Typ/Adresse als Rückfall bestehen;
	 * sie gruppieren untereinander weiter korrekt.
	 */
	private static function trigger_key( $trigger ) {
		if ( ! empty( $trigger['id'] ) ) {
			return 'id:' . (int) $trigger['id'];
		}
		return md5( strtolower(
			( $trigger['name'] ?? '' ) . '|' . ( $trigger['type'] ?? '' ) . '|' . ( $trigger['recipient'] ?? '' )
		) );
	}

	public static function get_queue() {
		$q = get_option( self::QUEUE_OPTION, array() );
		return is_array( $q ) ? $q : array();
	}

	private static function queue_add( $item ) {
		$q   = self::get_queue();
		$q[] = $item;
		update_option( self::QUEUE_OPTION, $q, false );
	}

	/** Warteschlange nach Benachrichtigung gruppiert: [Bezeichnung => Anzahl] */
	public static function queue_summary() {
		$out = array();
		foreach ( self::get_queue() as $it ) {
			$name         = $it['trigger'] !== '' ? $it['trigger'] : 'ohne Bezeichnung';
			$out[ $name ] = ( $out[ $name ] ?? 0 ) + 1;
		}
		return $out;
	}

	/** Cron-Callback */
	public static function run_weekly() {
		$res = self::flush_queue();
		if ( $res['items'] ) {
			error_log( sprintf( '[BI-Mailer] Wochenzusammenfassung: %d Anmeldungen in %d Mail(s).', $res['items'], $res['mails'] ) );
		}
	}

	/**
	 * Warteschlange abarbeiten: je Benachrichtigung und Empfänger eine Sammelmail.
	 *
	 * @return array ['mails' => versendete Mails, 'items' => enthaltene Anmeldungen]
	 */
	public static function flush_queue() {
		$queue = self::get_queue();
		// Zuerst leeren, dann senden: Falls ein wp_mail() hängt oder der Job doppelt
		// startet, geht lieber eine Zusammenfassung verloren als dass sie doppelt kommt.
		update_option( self::QUEUE_OPTION, array(), false );

		if ( ! $queue ) {
			return array( 'mails' => 0, 'items' => 0 );
		}

		$groups = array();
		foreach ( $queue as $it ) {
			$key              = ( $it['group'] ?? '' ) . '|' . strtolower( $it['to'] ?? '' );
			$groups[ $key ][] = $it;
		}

		$sent = 0;
		foreach ( $groups as $items ) {
			$first = $items[0];
			$to    = $first['to'] ?? '';
			if ( ! is_email( $to ) ) {
				error_log( '[BI-Mailer] Wochenzusammenfassung ohne gültigen Empfänger verworfen (Benachrichtigung: ' . ( $first['trigger'] ?? '?' ) . ')' );
				continue;
			}

			$ctx     = self::digest_context( $items );
			$tpl     = trim( (string) ( $first['digest_subject'] ?? '' ) );
			$subject = self::replace( $tpl !== '' ? $tpl : 'Wochenzusammenfassung: {anzahl} neue Anmeldungen', $ctx );
			$body    = self::build_digest_body( $items, $ctx );

			if ( ! empty( $first['test'] ) ) {
				$subject = '[TEST] ' . $subject;
				$body    = self::test_hint( 'diese Zusammenfassung wäre an „' . ( $first['orig'] ?: 'kein Empfänger ermittelt' ) . '“ gegangen' ) . $body;
			}

			// Antwortadressen aller gesammelten Anmeldungen zusammenfassen: Bei {email}
			// erreicht eine Antwort auf die Zusammenfassung alle enthaltenen Personen.
			$reply_to = array();
			foreach ( $items as $it ) {
				$r = trim( (string) ( $it['reply_to'] ?? '' ) );
				if ( '' !== $r && ! in_array( $r, $reply_to, true ) ) {
					$reply_to[] = $r;
				}
			}

			// DIE KOPIE WIRD NICHT ZUSAMMENGEFASST, sondern die des ersten
			// Eintrags genommen. Bei den Antwortadressen ist das Sammeln richtig
			// – eine Antwort soll alle enthaltenen Personen erreichen. Bei der
			// Kopie wäre es ein Datenleck: Steht dort ein Platzhalter wie
			// {email}, bekäme jede angemeldete Person die Zusammenfassung samt
			// den Adressen aller anderen zu sehen. Eine Kopie ist als fester
			// Mitleser gedacht (Archiv, Postfach), und der ist über alle
			// Einträge einer Gruppe derselbe.
			$cc = '';
			foreach ( $items as $it ) {
				$c = trim( (string) ( $it['cc'] ?? '' ) );
				if ( '' !== $c ) {
					$cc = $c;
					break;
				}
			}

			if ( self::send( $to, $subject, $body, $first['from'] ?? '', implode( ', ', $reply_to ), array(), $cc ) ) {
				$sent++;
			} else {
				error_log( '[BI-Mailer] Wochenzusammenfassung an ' . $to . ' fehlgeschlagen (Benachrichtigung: ' . ( $first['trigger'] ?? '?' ) . ')' );
			}
		}

		return array( 'mails' => $sent, 'items' => count( $queue ) );
	}

	/** Platzhalter, die zusätzlich nur in der Wochenzusammenfassung gefüllt werden */
	public static function digest_placeholders() {
		return array(
			'{anzahl}'          => 'Anzahl der gesammelten Anmeldungen',
			'{zeitraum}'        => 'Zeitraum der gesammelten Anmeldungen (TT.MM.JJJJ – TT.MM.JJJJ)',
			'{benachrichtigung}' => 'Bezeichnung der Benachrichtigung',
			'{datum}'           => 'Heutiges Datum',
		);
	}

	private static function digest_context( $items ) {
		$stamps = array();
		foreach ( $items as $it ) {
			$ts = strtotime( $it['created'] ?? '' );
			if ( $ts ) {
				$stamps[] = $ts;
			}
		}
		$von      = $stamps ? date_i18n( 'd.m.Y', min( $stamps ) ) : date_i18n( 'd.m.Y' );
		$bis      = $stamps ? date_i18n( 'd.m.Y', max( $stamps ) ) : date_i18n( 'd.m.Y' );
		$zeitraum = ( $von === $bis ) ? $von : $von . ' – ' . $bis;

		return array(
			'{anzahl}'           => (string) count( $items ),
			'{zeitraum}'         => $zeitraum,
			'{benachrichtigung}' => $items[0]['trigger'] ?? '',
			'{datum}'            => date_i18n( 'd.m.Y' ),
		);
	}

	private static function build_digest_body( $items, $ctx ) {
		$intro = trim( (string) ( $items[0]['digest_intro'] ?? '' ) );
		if ( '' === $intro ) {
			$intro = "Hallo,\n\nhier die gesammelten Anmeldungen aus dem Zeitraum {zeitraum} – insgesamt {anzahl}.";
		}

		$total = count( $items );
		$out   = self::replace( $intro, $ctx ) . "\n\n";

		foreach ( $items as $i => $it ) {
			$ts   = strtotime( $it['created'] ?? '' );
			$out .= "---\n\n";
			$out .= sprintf(
				"## Anmeldung %d von %d — eingegangen am %s\n\n",
				$i + 1,
				$total,
				$ts ? date_i18n( 'd.m.Y H:i', $ts ) : '—'
			);
			$out .= trim( (string) $it['body'] ) . "\n\n";
		}

		$out .= "---\n\n_automatisch erzeugte Wochenzusammenfassung_\n";
		return $out;
	}

	/** ---------- Cron-Steuerung ---------- */

	public static function cron_schedules( $schedules ) {
		$schedules[ self::CRON_SCHED ] = array(
			'interval' => WEEK_IN_SECONDS,
			'display'  => 'Wöchentlich (Bildungsprogramm)',
		);
		return $schedules;
	}

	/** Versandzeitpunkt: Wochentag (1 = Montag … 7 = Sonntag) + Uhrzeit in Website-Zeitzone */
	public static function get_schedule() {
		$s = get_option( self::SCHED_OPTION, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), array( 'weekday' => 1, 'hour' => 8, 'minute' => 0 ) );

		$s['weekday'] = max( 1, min( 7, (int) $s['weekday'] ) );
		$s['hour']    = max( 0, min( 23, (int) $s['hour'] ) );
		$s['minute']  = ( (int) $s['minute'] >= 30 ) ? 30 : 0;
		return $s;
	}

	public static function weekday_labels() {
		return array( 1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag' );
	}

	/** Nächster Versandzeitpunkt als UTC-Timestamp (berechnet in der Website-Zeitzone) */
	private static function next_run_ts() {
		$s   = self::get_schedule();
		$tz  = wp_timezone();
		$now = new DateTime( 'now', $tz );

		$target = array( 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday' );
		$day    = $target[ $s['weekday'] ];

		$next = new DateTime( 'now', $tz );
		$next->setTime( $s['hour'], $s['minute'], 0 );
		if ( $next->format( 'l' ) !== $day || $next <= $now ) {
			$next->modify( 'next ' . $day );
			$next->setTime( $s['hour'], $s['minute'], 0 );
		}
		return $next->getTimestamp();
	}

	/**
	 * Der Aktivierungshook läuft nach plugins_loaded – init() und damit der
	 * cron_schedules-Filter sind dort noch nicht registriert, und wp_schedule_event()
	 * würde das unbekannte Intervall ablehnen. Deshalb vor jedem Planen absichern.
	 */
	private static function ensure_interval() {
		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		}
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::ensure_interval();
			wp_schedule_event( self::next_run_ts(), self::CRON_SCHED, self::CRON_HOOK );
		}
	}

	public static function reschedule_cron() {
		self::ensure_interval();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_event( self::next_run_ts(), self::CRON_SCHED, self::CRON_HOOK );
	}

	public static function clear_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** ---------- Platzhalter ---------- */

	public static function placeholders() {
		// Eigene Felder aus der Datenpflege kommen hinten dran; ein Kern-Platzhalter
		// wird dabei nie überschrieben (siehe BI_Felder::platzhalter_labels()).
		$kern = array(
			'{anrede}'               => 'Anrede',
			'{titel}'                => 'Titel',
			'{vorname}'              => 'Vorname',
			'{nachname}'             => 'Nachname',
			'{name}'                 => 'Vor- und Nachname',
			'{strasse}'              => 'Straße + Hausnr. (privat)',
			'{plz_privat}'           => 'PLZ (privat)',
			'{ort}'                  => 'Ort (privat)',
			'{telefon}'              => 'Telefon',
			'{mobil}'                => 'Mobiltelefon',
			'{email}'                => 'E-Mail des Teilnehmers',
			'{mitglied}'             => 'IG-Metall-Mitglied (ja/nein)',
			'{mitgliedsnummer}'      => 'Mitgliedsnummer',
			'{einwilligung}'         => 'Einwilligung Datenverarbeitung („ja" oder leer)',
			'{funktion}'             => 'Funktion im Betriebsrat',
			'{betrieb}'              => 'Betrieb',
			'{betrieb_strasse}'      => 'Straße + Hausnr. (Betrieb)',
			'{plz}'                  => 'Betriebs-PLZ',
			'{betrieb_ort}'          => 'Ort (Betrieb)',
			'{betrieb_email}'        => 'E-Mail (Betrieb)',
			'{freistellung}'         => 'Gewählte Freistellung',
			'{bemerkungen}'          => 'Bemerkungen',
			'{nachricht}'            => 'Bemerkungen (Alias)',
			'{geschaeftsstelle}'     => 'Name der zuständigen Geschäftsstelle',
			'{geschaeftsstelle_email}' => 'E-Mail der Geschäftsstelle',
			'{seminar_titel}'        => 'Seminartitel',
			'{seminar_nummer}'       => 'Seminarnummer',
			'{seminar_startdatum}'   => 'Startdatum (TT.MM.JJJJ)',
			'{seminar_startuhrzeit}' => 'Startuhrzeit',
			'{seminar_enddatum}'     => 'Enddatum',
			'{seminar_enduhrzeit}'   => 'Enduhrzeit',
			'{seminar_anreisedatum}' => 'Anreisedatum',
			'{seminar_anreiseuhrzeit}' => 'Anreiseuhrzeit',
			'{seminar_themen}'       => 'Themen im Seminar',
			'{seminar_voraussetzungen}' => 'Voraussetzungen (Klartext, leer wenn keine)',
			'{seminar_ort}'          => 'Zuständiges Bildungszentrum (Online: Veranstalter*in)',
			'{seminar_seminarort}'   => 'Seminarort (tatsächlicher Veranstaltungsort)',
			'{seminar_kosten}'       => 'Kosten / Hinweis (Freitext)',
			'{seminar_kostenaufstellung}' => 'Aufstellung der Kostenposten (mehrzeilig, ab Programm 2027)',
			'{seminar_gesamtkosten}' => 'Summe der Kostenposten (ab Programm 2027)',
			'{seminar_kinderbetreuung}' => 'Kinderbetreuung („wird angeboten" oder leer)',
			'{seminar_form}'         => 'Seminarform (Präsenz / Online)',
			'{seminar_untertitel}'   => 'Untertitel (nur Online-Seminare)',
			'{seminar_referenten}'   => 'Referent*innen (nur Online-Seminare)',
			'{seminar_plattform}'    => 'Webinar-Tool (nur Online-Seminare)',
			'{seminar_online_link}'  => 'Öffentlicher Online-Link (nur Online-Seminare)',
			'{seminar_anmeldelink}'  => 'Externer Anmeldelink (nur Teams-Webinare)',
			'{ansprechpartner}'         => 'Name der Ansprechperson',
			'{ansprechpartner_telefon}' => 'Telefon der Ansprechperson (leer, wenn nicht gepflegt)',
			'{bildungszentrum_email}'   => 'E-Mail des zuständigen Bildungszentrums – die Zustelladresse',
			// Alt-Name derselben Adresse. Er steht in Vorlagen, die es seit
			// Jahren gibt, und wird deshalb nicht abgeschafft – aber als das
			// beschriftet, was er liefert. Neue Vorlagen nehmen den Namen oben.
			'{ansprechpartner_email}'   => 'dasselbe wie {bildungszentrum_email} (alter Name)',
			// Ausbildungsreihen. Bei einer Anmeldung zu einem einzelnen Seminar
			// bleiben sie leer – bis auf {termine}, das dann die eine Zeile trägt.
			'{reihe_titel}'          => 'Titel der Ausbildungsreihe (nur bei Reihenanmeldung)',
			'{reihe_gruppe}'         => 'Feste Gruppe, z. B. „Reihe 1" (nur bei Reihenanmeldung)',
			'{reihe_teile}'          => 'Anzahl der Teile in dieser Mail (nur bei Reihenanmeldung)',
			'{teil}'                 => 'Nummer des Teils (nur bei Reihenanmeldung)',
			'{termine}'              => 'Alle Termine dieser Anmeldung als Liste (Titel, Zeitraum, Ort, Nummer)',
			'{datum}'                => 'Heutiges Datum',
		);
		// Erst die eigenen Seminarfelder, dann die eigenen Anmeldefelder. Beide
		// treten hinter den Kern zurück: Ein selbst angelegtes Feld darf einen
		// Kern-Platzhalter nie überschreiben, sonst stünde in {email} plötzlich
		// etwas anderes als die Mailadresse der anmeldenden Person.
		$mit_seminar = array_merge( $kern, BI_Felder::platzhalter_labels( $kern ) );
		return array_merge( $mit_seminar, BI_Anmeldefelder::platzhalter_labels( $mit_seminar ) );
	}

	/**
	 * Nur die Platzhalter, die eine E-Mail-Adresse liefern – für Felder, in denen
	 * alles andere keinen Sinn ergibt („Antworten an", feste Empfängeradresse).
	 */
	public static function email_placeholders() {
		$all  = self::placeholders();
		$keys = array( '{email}', '{betrieb_email}', '{geschaeftsstelle_email}', '{bildungszentrum_email}', '{ansprechpartner_email}' );
		$out  = array();
		foreach ( $keys as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$out[ $key ] = $all[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Kostenposten als mehrzeilige Liste für den Platzhalter
	 * {seminar_kostenaufstellung} – je Zeile „- Posten: Betrag", zuletzt die
	 * Summe. Leer, solange keine aufgeschlüsselten Kosten gepflegt sind.
	 */
	private static function kostenaufstellung( $seminar_id ) {
		$posten = BI_CPT::kosten_posten( $seminar_id );
		if ( ! $posten ) {
			return '';
		}
		$zeilen = array();
		foreach ( $posten as $p ) {
			$zeilen[] = '- ' . $p['label'] . ': ' . BI_CPT::money_format( $p['betrag'] );
		}
		$gesamt = BI_CPT::gesamtkosten( $seminar_id );
		if ( null !== $gesamt ) {
			$zeilen[] = '- Gesamtkosten: ' . BI_CPT::money_format( $gesamt );
		}
		return implode( "\n", $zeilen );
	}

	private static function build_context( $submission ) {
		$sid       = (int) $submission['seminar_id'];
		$is_online = bi_is_online( $sid );
		$gs      = BI_PLZ::lookup( $submission['plz'] );
		$ort     = wp_get_object_terms( $sid, BI_TAX_ORT, array( 'fields' => 'names' ) );
		$start   = get_post_meta( $sid, '_bi_startdatum', true );
		$end     = get_post_meta( $sid, '_bi_enddatum', true );
		$anreise = get_post_meta( $sid, '_bi_anreisedatum', true );

		$d = ( isset( $submission['data'] ) && is_array( $submission['data'] ) ) ? $submission['data'] : array();

		$ctx = array(
			'{anrede}'                 => $d['anrede'] ?? '',
			'{titel}'                  => $d['titel'] ?? '',
			'{vorname}'                => $submission['vorname'],
			'{nachname}'               => $submission['nachname'],
			'{name}'                   => trim( $submission['vorname'] . ' ' . $submission['nachname'] ),
			'{strasse}'                => $d['strasse'] ?? '',
			'{plz_privat}'             => $d['plz'] ?? '',
			'{ort}'                    => $d['ort'] ?? '',
			'{telefon}'                => $submission['telefon'],
			'{mobil}'                  => $d['mobil'] ?? '',
			'{email}'                  => $submission['email'],
			'{mitglied}'               => $d['mitglied'] ?? '',
			'{mitgliedsnummer}'        => $d['mitgliedsnummer'] ?? '',
			'{einwilligung}'           => '1' === (string) ( $d['einwilligung'] ?? '' ) ? 'ja' : '',
			'{funktion}'               => $d['funktion'] ?? '',
			'{betrieb}'                => $submission['betrieb'],
			'{betrieb_strasse}'        => $d['betrieb_strasse'] ?? '',
			'{plz}'                    => $submission['plz'],
			'{betrieb_ort}'            => $d['betrieb_ort'] ?? '',
			'{betrieb_email}'          => $d['betrieb_email'] ?? '',
			'{freistellung}'           => $d['freistellung'] ?? '',
			'{bemerkungen}'            => $submission['nachricht'],
			'{nachricht}'              => $submission['nachricht'],
			'{geschaeftsstelle}'       => $gs ? $gs['geschaeftsstelle'] : '',
			'{geschaeftsstelle_email}' => $gs ? $gs['email'] : '',
			'{seminar_titel}'          => get_the_title( $sid ),
			'{seminar_nummer}'         => get_post_meta( $sid, '_bi_seminarnummer', true ),
			'{seminar_startdatum}'     => $start ? date_i18n( 'd.m.Y', strtotime( $start ) ) : '',
			'{seminar_startuhrzeit}'   => get_post_meta( $sid, '_bi_startuhrzeit', true ),
			'{seminar_enddatum}'       => $end ? date_i18n( 'd.m.Y', strtotime( $end ) ) : '',
			'{seminar_enduhrzeit}'     => get_post_meta( $sid, '_bi_enduhrzeit', true ),
			'{seminar_anreisedatum}'   => $anreise ? date_i18n( 'd.m.Y', strtotime( $anreise ) ) : '',
			'{seminar_anreiseuhrzeit}' => get_post_meta( $sid, '_bi_anreiseuhrzeit', true ),
			'{seminar_themen}'         => get_post_meta( $sid, '_bi_themen', true ),
			'{seminar_voraussetzungen}' => trim( (string) get_post_meta( $sid, '_bi_voraussetzungen', true ) ),
			'{seminar_ort}'            => ( is_array( $ort ) && $ort ) ? $ort[0] : '',
			'{seminar_seminarort}'     => get_post_meta( $sid, '_bi_seminarort', true ),
			'{seminar_kosten}'         => get_post_meta( $sid, '_bi_kosten', true ),
			'{seminar_kostenaufstellung}' => self::kostenaufstellung( $sid ),
			'{seminar_gesamtkosten}'   => ( null !== BI_CPT::gesamtkosten( $sid ) ) ? BI_CPT::money_format( BI_CPT::gesamtkosten( $sid ) ) : '',
			'{seminar_kinderbetreuung}' => BI_CPT::meta_bool( $sid, '_bi_kinderbetreuung' ) ? 'wird angeboten' : '',
			// Online-Seminare: zusätzliche Angaben. Bei Präsenz-Seminaren bleiben die
			// Platzhalter leer, damit dieselbe Vorlage für beide Formen taugt.
			'{seminar_form}'           => $is_online ? 'Online-Seminar' : 'Präsenz-Seminar',
			'{seminar_untertitel}'     => $is_online ? (string) get_post_meta( $sid, '_bi_untertitel', true ) : '',
			'{seminar_referenten}'     => $is_online ? (string) get_post_meta( $sid, '_bi_referenten', true ) : '',
			'{seminar_plattform}'      => $is_online ? BI_Online::tool_label( $sid ) : '',
			'{seminar_online_link}'    => $is_online ? BI_Online::online_link( $sid ) : '',
			'{seminar_anmeldelink}'    => $is_online ? BI_Online::anmeldelink( $sid ) : '',
			'{ansprechpartner}'         => get_post_meta( $sid, '_bi_ansprechpartner', true ),
			'{ansprechpartner_telefon}' => get_post_meta( $sid, '_bi_ansprechpartner_telefon', true ),
			// Beide Namen liefern die ZUSTELLADRESSE, nicht die der Ansprechperson.
			// {ansprechpartner_email} steht in bestehenden Vorlagen und muss
			// weiter das treffen, was er immer traf – vor der Trennung war das
			// dasselbe Feld.
			'{bildungszentrum_email}'   => self::bildungszentrum_email( $sid ),
			'{ansprechpartner_email}'   => self::bildungszentrum_email( $sid ),
			'{datum}'                  => date_i18n( 'd.m.Y' ),
		);

		// Reihen-Platzhalter. Bei einer Einzelanmeldung bleiben sie leer, damit
		// dieselbe Vorlage für beides taugt; {termine} trägt dann die eine Zeile.
		$rid = (int) ( $submission['reihe_id'] ?? 0 );
		$ctx['{reihe_titel}']  = $rid ? get_the_title( $rid ) : '';
		$ctx['{reihe_gruppe}'] = ( $rid && ! empty( $submission['durchgang'] ) ) ? BI_Reihen::gruppe_label( $rid, $submission['durchgang'] ) : '';
		$ctx['{reihe_teile}']  = '';
		$ctx['{teil}']         = ! empty( $submission['teil'] ) ? (string) (int) $submission['teil'] : '';
		$ctx['{termine}']      = self::terminliste( array( $submission ) );

		// Eigene Felder mit gesetztem Mail-Schalter. Gilt ein Feld nur für die
		// jeweils andere Seminarform, bleibt der Platzhalter leer statt stehen
		// zu bleiben – dieselbe Vorlage taugt so für beide Formen.
		$ctx = array_merge( $ctx, BI_Felder::platzhalter_werte( $sid, $ctx ) );

		// Eigene Anmeldefelder. Fragt das benutzte Formular eines davon nicht ab,
		// bleibt der Platzhalter leer statt stehen zu bleiben – dieselbe Vorlage
		// taugt so für alle Formulare.
		return array_merge( $ctx, BI_Anmeldefelder::platzhalter_werte( $d, $ctx ) );
	}

	/**
	 * Kontext für mehrere Teile einer Reihenanmeldung, die an dieselbe Adresse
	 * gehen.
	 *
	 * Grundlage ist der Kontext des ersten Teils – die Angaben zur Person sind in
	 * allen Zeilen dieselben. Überschrieben werden nur die Platzhalter, die sich
	 * auf „das Seminar" beziehen: Für eine Empfängerin, die mehrere Teile auf
	 * einmal gebucht bekommt, IST der Gegenstand der Anmeldung die Reihe.
	 *
	 * Bei genau einem Teil bleibt alles, wie es war – das ist der Normalfall für
	 * ein einzelnes Bildungszentrum.
	 */
	private static function build_context_gruppe( $submissions ) {
		$ctx = self::build_context( $submissions[0] );
		$rid = (int) ( $submissions[0]['reihe_id'] ?? 0 );

		$ctx['{termine}']     = self::terminliste( $submissions );
		$ctx['{reihe_teile}'] = (string) count( $submissions );

		if ( count( $submissions ) < 2 ) {
			return $ctx;
		}

		$nummern = array();
		$orte    = array();
		$starts  = array();
		foreach ( $submissions as $s ) {
			$sid = (int) $s['seminar_id'];
			$nr  = trim( (string) $s['seminar_nummer'] );
			if ( '' !== $nr ) {
				$nummern[] = $nr;
			}
			$ort = wp_get_object_terms( $sid, BI_TAX_ORT, array( 'fields' => 'names' ) );
			if ( is_array( $ort ) && $ort && ! in_array( $ort[0], $orte, true ) ) {
				$orte[] = $ort[0];
			}
			$start = get_post_meta( $sid, '_bi_startdatum', true );
			if ( $start ) {
				$starts[] = $start;
			}
		}
		sort( $starts );

		$ctx['{seminar_titel}']      = $rid ? get_the_title( $rid ) : $ctx['{seminar_titel}'];
		$ctx['{seminar_nummer}']     = implode( ', ', $nummern );
		$ctx['{seminar_ort}']        = implode( ', ', $orte );
		$ctx['{seminar_startdatum}'] = $starts ? date_i18n( 'd.m.Y', strtotime( $starts[0] ) ) : '';
		$ctx['{seminar_enddatum}']   = '';
		// Bei einer Reihe gelten die Voraussetzungen der Reihe, nicht die eines Teils.
		$ctx['{seminar_voraussetzungen}'] = $rid ? trim( (string) get_post_meta( $rid, '_bir_voraussetzungen', true ) ) : '';

		// Angaben, die nur für ein einzelnes Seminar gelten, wären hier eine
		// Behauptung über alle Teile – lieber leer als falsch.
		foreach ( array( '{seminar_anreisedatum}', '{seminar_anreiseuhrzeit}', '{seminar_startuhrzeit}',
			'{seminar_enduhrzeit}', '{seminar_themen}', '{seminar_kostenaufstellung}',
			'{seminar_gesamtkosten}', '{seminar_kosten}' ) as $key ) {
			$ctx[ $key ] = '';
		}

		return $ctx;
	}

	/**
	 * Die Termine einer Anmeldung als Liste für den Mailtext – eine Zeile je
	 * Teil, mit Nummer, Zeitraum und Ort.
	 */
	private static function terminliste( $submissions ) {
		$zeilen = array();
		foreach ( $submissions as $s ) {
			$sid  = (int) $s['seminar_id'];
			$ort  = wp_get_object_terms( $sid, BI_TAX_ORT, array( 'fields' => 'names' ) );
			$teil = ! empty( $s['teil'] ) ? 'Teil ' . (int) $s['teil'] . ': ' : '';

			$teile = array_filter( array(
				trim( (string) $s['seminar_termin'] ),
				( is_array( $ort ) && $ort ) ? $ort[0] : '',
				trim( (string) $s['seminar_nummer'] ) ? 'Nr. ' . trim( (string) $s['seminar_nummer'] ) : '',
			) );

			$zeilen[] = '- ' . $teil . '**' . trim( (string) $s['seminar_titel'] ) . '**'
				. ( $teile ? ' – ' . implode( ', ', $teile ) : '' );
		}
		return implode( "\n", $zeilen );
	}

	private static function replace( $text, $ctx ) {
		return strtr( (string) $text, $ctx );
	}

	/** ---------- Rich Text: Steuerzeichen -> HTML bzw. Klartext ---------- */

	/** Werden HTML-Mails verschickt? (Die Klartext-Fassung geht immer mit raus.) */
	public static function html_enabled() {
		return 'plain' !== get_option( self::FORMAT_OPTION, 'html' );
	}

	/**
	 * Adressfelder beim Speichern bereinigen (Absender, Antworten an).
	 *
	 * Bewusst NICHT sanitize_text_field(): das ruft wp_strip_all_tags() auf und hält
	 * "<mail@domain.de>" für ein HTML-Tag – aus "Name <mail@domain.de>" würde beim
	 * Speichern nur noch "Name", und der Header wäre unbrauchbar. Hier werden nur
	 * Steuerzeichen und Zeilenumbrüche entfernt (Schutz vor Header-Injection); die
	 * inhaltliche Prüfung macht clean_address_header() beim Versand.
	 */
	private static function sanitize_address_field( $value ) {
		$value = wp_check_invalid_utf8( (string) $value );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		return trim( $value );
	}

	/**
	 * Adress-Header bereinigen: akzeptiert "mail@x.de" und "Name <mail@x.de>",
	 * mehrere Adressen mit Komma getrennt. Ungültige Teile fallen weg; bleibt
	 * nichts übrig, kommt '' zurück (dann wird der Header gar nicht gesetzt).
	 *
	 * Zeilenumbrüche werden entfernt – sonst könnten Platzhalterwerte weitere
	 * Header in die Mail schmuggeln (Header-Injection).
	 */
	private static function clean_address_header( $value ) {
		$value = trim( preg_replace( '/[\r\n]+/', ' ', (string) $value ) );
		if ( '' === $value ) {
			return '';
		}

		$out = array();
		foreach ( explode( ',', $value ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( preg_match( '/^(.*?)<([^<>]+)>$/', $part, $m ) ) {
				$name = trim( $m[1], " \t\"'" );
				$addr = trim( $m[2] );
				if ( is_email( $addr ) ) {
					$out[] = ( '' !== $name ) ? $name . ' <' . $addr . '>' : $addr;
				}
			} elseif ( is_email( $part ) ) {
				$out[] = $part;
			}
		}
		return implode( ', ', array_unique( $out ) );
	}

	/**
	 * Mail versenden: HTML-Fassung als Body, Klartext-Fassung als Fallback.
	 *
	 * @param string $to       Empfänger.
	 * @param string $subject  Betreff (bereits gerendert).
	 * @param string $text     Quelltext mit Steuerzeichen (bereits gerendert).
	 * @param string   $from        Absender-Header oder ''.
	 * @param string   $reply_to    Antwortadresse(n), bereits gerendert, oder ''.
	 * @param string[] $attachments Dateipfade für Anhänge (werden hier nicht gelöscht).
	 * @param string   $cc          Kopie an, bereits gerendert, oder ''.
	 */
	private static function send( $to, $subject, $text, $from = '', $reply_to = '', $attachments = array(), $cc = '', $english = false ) {
		$headers = array();

		$from_clean = self::clean_address_header( $from );
		if ( '' !== $from_clean ) {
			$headers[] = 'From: ' . $from_clean;
		} elseif ( '' !== trim( (string) $from ) ) {
			// Ohne gültige Adresse würde wp_mail() den Header ohnehin verwerfen und den
			// WordPress-Standardabsender nehmen – hier wenigstens sichtbar protokollieren.
			error_log( '[BI-Mailer] Absender verworfen (keine gültige E-Mail): ' . $from );
		}

		// Antworten an: nur setzen, wenn nach dem Einsetzen der Platzhalter eine
		// gültige Adresse übrig bleibt – sonst würde die Mail komplett scheitern.
		$reply_clean = self::clean_address_header( $reply_to );
		if ( '' !== $reply_clean ) {
			$headers[] = 'Reply-To: ' . $reply_clean;
		} elseif ( '' !== trim( (string) $reply_to ) ) {
			error_log( '[BI-Mailer] Antwortadresse verworfen (keine gültige E-Mail): ' . $reply_to );
		}

		// Kopie an: dieselbe Behandlung wie beim Empfänger. Bleibt nach dem
		// Einsetzen der Platzhalter keine gültige Adresse übrig, wird der Header
		// weggelassen – die Mail geht trotzdem an den Hauptempfänger. Ein
		// leerlaufender Platzhalter darf keine Benachrichtigung verhindern.
		$cc_clean = self::clean_address_header( $cc );
		if ( '' !== $cc_clean ) {
			$headers[] = 'Cc: ' . $cc_clean;
		} elseif ( '' !== trim( (string) $cc ) ) {
			error_log( '[BI-Mailer] Kopie-Adresse verworfen (keine gültige E-Mail): ' . $cc );
		}

		$plain = self::markup_to_plain( $text );

		if ( self::html_enabled() ) {
			$headers[]      = 'Content-Type: text/html; charset=UTF-8';
			$body           = self::html_document( self::markup_to_html( $text ), $subject, $english );
			self::$alt_body = $plain;
		} else {
			$headers[] = 'Content-Type: text/plain; charset=UTF-8';
			$body      = $plain;
		}

		// Nur vorhandene Dateien übergeben – ein fehlender Pfad lässt wp_mail() scheitern.
		$files = array();
		foreach ( (array) $attachments as $path ) {
			if ( $path && file_exists( $path ) ) {
				$files[] = $path;
			}
		}

		$ok = wp_mail( $to, $subject, $body, $headers, $files );

		// Immer zurücksetzen, damit fremde Mails keinen AltBody von uns erben.
		self::$alt_body = '';
		return $ok;
	}

	/** Hängt die Klartext-Fassung an die gerade versendete Mail (Hook phpmailer_init). */
	public static function apply_alt_body( $phpmailer ) {
		if ( '' !== self::$alt_body ) {
			$phpmailer->AltBody = self::$alt_body;
		}
	}

	/** Hinweiszeile für Testmails – als Markup, damit sie in beiden Fassungen passt */
	private static function test_hint( $satz ) {
		return '**TEST-VERSAND** — ' . $satz . ".\n\n---\n\n";
	}

	/**
	 * Steuerzeichen -> HTML.
	 *
	 * Der Quelltext wird zuerst vollständig escaped: Die Texte sind reiner Text,
	 * eingesetzte Platzhalterwerte (Namen, Betriebe, Bemerkungen) dürfen kein
	 * Markup in die Mail schmuggeln. Erst danach entstehen die erlaubten Tags.
	 */
	private static function markup_to_html( $text ) {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$lines = explode( "\n", esc_html( $text ) );

		$html = '';
		$para = array();
		$list = array();

		$flush_para = function () use ( &$html, &$para ) {
			if ( $para ) {
				$html .= '<p style="margin:0 0 14px;line-height:1.55">' . implode( '<br>', $para ) . '</p>';
				$para  = array();
			}
		};
		$flush_list = function () use ( &$html, &$list ) {
			if ( $list ) {
				$html .= '<ul style="margin:0 0 14px;padding-left:22px;line-height:1.55">';
				foreach ( $list as $li ) {
					$html .= '<li style="margin:0 0 5px">' . $li . '</li>';
				}
				$html .= '</ul>';
				$list  = array();
			}
		};

		$sizes = array( 1 => 21, 2 => 17, 3 => 15 );

		foreach ( $lines as $line ) {
			$t = trim( $line );

			// Leerzeile beendet Absatz bzw. Liste
			if ( '' === $t ) {
				$flush_list();
				$flush_para();
				continue;
			}

			// Trennlinie (vor der Listen-Prüfung, sonst schluckt „- " die Striche)
			if ( preg_match( '/^(?:-{3,}|={3,})$/', $t ) ) {
				$flush_list();
				$flush_para();
				$html .= '<hr style="border:0;border-top:1px solid #e3e3e6;margin:20px 0">';
				continue;
			}

			// Überschriften
			if ( preg_match( '/^(#{1,3})\s+(.+)$/', $t, $m ) ) {
				$flush_list();
				$flush_para();
				$lvl   = strlen( $m[1] );
				$tag   = 'h' . ( $lvl + 1 );
				$html .= '<' . $tag . ' style="margin:22px 0 8px;font-size:' . $sizes[ $lvl ] . 'px;line-height:1.3;color:#17171a">'
					. self::inline_html( $m[2] ) . '</' . $tag . '>';
				continue;
			}

			// Aufzählung
			if ( preg_match( '/^[-*•]\s+(.+)$/', $t, $m ) ) {
				$flush_para();
				$list[] = self::inline_html( $m[1] );
				continue;
			}

			$flush_list();
			$para[] = self::inline_html( $t );
		}

		$flush_list();
		$flush_para();

		return $html;
	}

	/** Zeichen-Auszeichnungen innerhalb einer Zeile (Eingabe ist bereits escaped) */
	private static function inline_html( $s ) {
		$s = preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/',
			function ( $m ) {
				// esc_html() hat „&" zu „&amp;" gemacht – für esc_url() zurückdrehen.
				$url = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
				return '<a href="' . esc_url( $url ) . '" style="color:#e2001a">' . $m[1] . '</a>';
			},
			$s
		);
		$s = preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<strong>$1</strong>', $s );
		// Unterstriche nur an Wortgrenzen, damit E-Mail-Adressen und Dateinamen heil bleiben
		$s = preg_replace( '/(?<![\w\/])_(?=\S)(.+?)(?<=\S)_(?![\w\/])/s', '<em>$1</em>', $s );
		return $s;
	}

	/** Steuerzeichen -> Klartext (Fallback-Fassung, nichts wird escaped) */
	private static function markup_to_plain( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$out  = array();

		foreach ( explode( "\n", $text ) as $line ) {
			$t = rtrim( $line );

			if ( preg_match( '/^\s*(?:-{3,}|={3,})\s*$/', $t ) ) {
				$out[] = str_repeat( '-', 56 );
				continue;
			}

			$t = preg_replace( '/^(\s*)#{1,3}\s+/', '$1', $t );
			$t = preg_replace( '/^(\s*)[*•]\s+/', '$1- ', $t );
			$out[] = self::inline_plain( $t );
		}

		return implode( "\n", $out );
	}

	private static function inline_plain( $s ) {
		$s = preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/',
			function ( $m ) {
				return $m[1] . ' (' . $m[2] . ')';
			},
			$s
		);
		$s = preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '$1', $s );
		$s = preg_replace( '/(?<![\w\/])_(?=\S)(.+?)(?<=\S)_(?![\w\/])/s', '$1', $s );
		return $s;
	}

	/** Gestalteter Rahmen um den HTML-Inhalt (Tabellenlayout + Inline-Styles wegen der Mailclients) */
	private static function html_document( $body_html, $subject = '', $english = false ) {
		$site = get_bloginfo( 'name' );

		return '<!DOCTYPE html><html lang="' . ( $english ? 'en' : 'de' ) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f4f6;-webkit-text-size-adjust:100%">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f6;padding:24px 12px">'
			. '<tr><td align="center">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e3e3e6;border-radius:8px">'
			. '<tr><td style="height:6px;background:#e2001a;border-radius:8px 8px 0 0;font-size:0;line-height:0">&nbsp;</td></tr>'
			. '<tr><td style="padding:28px 32px;font-family:Helvetica,Arial,sans-serif;font-size:15px;color:#17171a">'
			. $body_html
			. '</td></tr></table>'
			. '<div style="max-width:600px;margin:14px auto 0;font-family:Helvetica,Arial,sans-serif;font-size:12px;color:#8a8a90">'
			. esc_html( $site ) . '</div>'
			. '</td></tr></table></body></html>';
	}

	/** ---------- Admin-Seite ---------- */

	/**
	 * Router der Seite „Benachrichtigungen".
	 *
	 * Ohne action die Übersicht (Hero + Listentabelle), mit action=edit|new die
	 * Bearbeiten-Maske einer einzelnen Benachrichtigung.
	 */
	public static function render_page() {
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		if ( 'edit' === $action || 'new' === $action ) {
			self::render_edit( 'new' === $action ? 0 : (int) ( $_GET['id'] ?? 0 ) );
			return;
		}
		self::render_list();
	}

	/** URL der Seite, optional mit zusätzlichen Parametern */
	public static function page_url( $args = array() ) {
		return add_query_arg(
			array_merge( array( 'page' => self::PAGE ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/** Bearbeiten-Link einer Benachrichtigung */
	public static function edit_url( $id ) {
		return self::page_url( array( 'action' => 'edit', 'id' => (int) $id ) );
	}

	/**
	 * Übersicht: Hero mit den drei seitenweiten Einstellungen, darunter der
	 * Konsistenz-Check und die Listentabelle aller Benachrichtigungen.
	 */
	private static function render_list() {
		require_once BI_PATH . 'includes/class-bi-mail-table.php';

		$triggers = self::get_triggers();
		$taxes    = BI_CPT::taxonomies();

		$table = new BI_Mail_Table();
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">Benachrichtigungen</h1>
			<a href="<?php echo esc_url( self::page_url( array( 'action' => 'new' ) ) ); ?>" class="page-title-action">Neu hinzufügen</a>
			<hr class="wp-header-end">

			<?php echo self::url_notices(); // phpcs:ignore – intern escaped ?>

			<p>Jede Benachrichtigung ist ein eigener Eintrag. Sie wird nach einer Anmeldung verschickt, sofern
				sie aktiv ist und <?php if ( BI_Settings::regelwerk() ) : ?>eine ihrer
				<a href="<?php echo esc_url( BI_Regeln::page_url() . '#bi-rg-mail' ); ?>">Regeln</a><?php else : ?>ihre Bedingung<?php endif; ?>
				zutrifft – entweder <strong>sofort</strong> oder gesammelt als
				<strong>wöchentliche Zusammenfassung</strong>.</p>

			<div class="bi-hero">
				<?php echo self::schedule_box(); // phpcs:ignore – intern escaped ?>
				<?php echo self::test_box(); // phpcs:ignore – intern escaped ?>
				<?php echo self::format_box(); // phpcs:ignore – intern escaped ?>
			</div>

			<?php $cons = self::consistency_notices( $triggers, $taxes ); ?>
			<?php if ( $cons ) : ?>
				<div class="notice notice-warning" style="padding:10px 14px">
					<p style="margin:0 0 6px"><strong>Konsistenz-Check der aktiven Benachrichtigungen:</strong></p>
					<ul style="margin:0;list-style:disc;padding-left:20px">
						<?php foreach ( $cons as $n ) : ?>
							<li><?php echo esc_html( $n ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="hidden" name="bi_bulk" value="1">
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Bearbeiten-Maske einer einzelnen Benachrichtigung.
	 *
	 * @param int $id 0 = neu anlegen.
	 */
	private static function render_edit( $id ) {
		$id     = (int) $id;
		$taxes  = BI_CPT::taxonomies();
		$t      = $id ? self::get_trigger( $id ) : null;

		if ( $id && ! $t ) {
			?>
			<div class="wrap">
				<h1>Benachrichtigung</h1>
				<div class="notice notice-error"><p>Diese Benachrichtigung gibt es nicht (mehr).</p></div>
				<p><a href="<?php echo esc_url( self::page_url() ); ?>">&larr; Zurück zur Übersicht</a></p>
			</div>
			<?php
			return;
		}
		if ( ! $t ) {
			$t = self::empty_trigger();
		}
		$schedule = self::schedule_of( $t );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo $id ? 'Benachrichtigung bearbeiten' : 'Neue Benachrichtigung'; ?></h1>
			<a href="<?php echo esc_url( self::page_url() ); ?>" class="page-title-action">Zur Übersicht</a>
			<hr class="wp-header-end">

			<?php echo self::url_notices(); // phpcs:ignore – intern escaped ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bi-trigger-form">
				<input type="hidden" name="action" value="bi_save_trigger">
				<input type="hidden" name="id" value="<?php echo $id; ?>">
				<?php wp_nonce_field( 'bi_save_trigger_' . $id ); ?>

				<table class="form-table">
					<tr>
						<th><label for="bi_name">Bezeichnung</label></th>
						<td>
							<input type="text" id="bi_name" class="regular-text" name="name" value="<?php echo esc_attr( $t['name'] ); ?>" placeholder="z. B. Benachrichtigung an Geschäftsstelle">
							<p class="description">Nur zur internen Unterscheidung – erscheint in der Übersicht und in der Warteschlange.</p>
						</td>
					</tr>
					<tr>
						<th>Status</th>
						<td><label><input type="checkbox" name="active" value="1" <?php checked( ! empty( $t['active'] ) ); ?>> aktiv</label>
							<p class="description">Inaktive Benachrichtigungen werden bei Anmeldungen übersprungen.</p></td>
					</tr>
					<tr>
						<th><label for="bi_type">Empfänger-Typ</label></th>
						<td>
							<select id="bi_type" name="type" class="bi-trigger-type">
								<?php foreach ( array(
									'geschaeftsstelle' => 'Zuständige Geschäftsstelle (per PLZ)',
									'teilnehmer'       => 'Teilnehmer (Bestätigung)',
									'bildungszentrum'  => 'Zuständiges Bildungszentrum',
									'custom'           => 'Feste/eigene Adresse',
								) as $val => $lbl ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $t['type'], $val ); ?>><?php echo esc_html( $lbl ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Außer bei „Feste/eigene Adresse" wird der Empfänger automatisch aus der Anmeldung bzw. dem Seminar ermittelt.</p>
						</td>
					</tr>
					<tr data-when-type="custom">
						<th><label for="bi_recipient">Feste Adresse</label></th>
						<td>
							<input type="text" id="bi_recipient" class="regular-text" name="recipient" value="<?php echo esc_attr( $t['recipient'] ); ?>" placeholder="z. B. anmeldung@example.de">
							<p class="description">Eine fest hinterlegte E-Mail-Adresse, an die diese Benachrichtigung immer geht (z. B. ein zentrales
								Postfach oder Archiv). Platzhalter sind erlaubt – z. B. <code>{bildungszentrum_email}</code> oder <code>{betrieb_email}</code>.</p>
						</td>
					</tr>
					<tr>
						<th><label for="bi_from">Absender (From)</label></th>
						<td><input type="text" id="bi_from" class="regular-text" name="from" value="<?php echo esc_attr( $t['from'] ); ?>" placeholder="Name &lt;mail@domain.de&gt;"></td>
					</tr>
					<tr>
						<th><label for="bi_reply_to">Antworten an (Reply-To)</label></th>
						<td>
							<?php echo self::placeholder_field( 'reply_to', $t['reply_to'] ?? '', 'bi_reply_to', 'z. B. {email} oder service@example.de', self::email_placeholders() ); // phpcs:ignore – intern escaped ?>
							<p class="description">Adresse, die beim Klick auf „Antworten" eingesetzt wird – unabhängig vom Absender.
								<strong>Leer lassen</strong>, damit Antworten an den Absender gehen.
								Erlaubt sind feste Adressen, die Platzhalter aus der Liste und die Form <code>Name &lt;mail@domain.de&gt;</code>;
								mehrere Adressen mit Komma trennen. Typisch: <code>{email}</code>, damit die Geschäftsstelle direkt
								der angemeldeten Person antworten kann.
								Ergibt der Platzhalter keine gültige Adresse, wird der Header weggelassen – die Mail geht trotzdem raus.
								In der <strong>Wochenzusammenfassung</strong> werden die Antwortadressen aller gesammelten Anmeldungen
								zusammengefasst.</p>
						</td>
					</tr>
					<tr>
						<th><label for="bi_cc">Kopie an (Cc)</label></th>
						<td>
							<?php echo self::placeholder_field( 'cc', $t['cc'] ?? '', 'bi_cc', 'z. B. archiv@example.de', self::email_placeholders() ); // phpcs:ignore – intern escaped ?>
							<p class="description">Wer diese Benachrichtigung zusätzlich bekommt – etwa ein Archiv oder ein
								zweites Postfach. <strong>Leer lassen</strong>, wenn niemand mitlesen soll.
								Erlaubt sind feste Adressen, die Platzhalter aus der Liste und die Form
								<code>Name &lt;mail@domain.de&gt;</code>; mehrere Adressen mit Komma trennen.
								Ergibt der Platzhalter keine gültige Adresse, entfällt die Kopie – die Mail geht trotzdem raus.<br>
								<strong>Eine Kopie ist sichtbar.</strong> Alle Empfänger sehen, wer sonst noch mitliest, und die
								Adresse im Cc steht in jeder Mail. Für stille Mitleser ist das der falsche Weg – dafür gibt es
								Bcc, das dieses Feld bewusst nicht ist.<br>
								Beim <strong>Probeversand</strong> wird keine Kopie verschickt; der Hinweis in der Testmail nennt
								stattdessen, wer sie bekommen hätte.
								In der <strong>Wochenzusammenfassung</strong> geht genau eine Kopie an die Adresse der Gruppe –
								anders als die Antwortadressen werden die Kopien nicht zusammengefasst.</p>
						</td>
					</tr>
					<?php if ( BI_Settings::regelwerk() ) : ?>
					<tr>
						<th>Wird verschickt</th>
						<td>
							<?php if ( $id ) : ?>
								<?php
								$liste = BI_Regeln::kurzliste_html( 'mail', $id );
								echo $liste ? $liste : '<p><strong>Keine Regel – diese Benachrichtigung geht nie raus.</strong></p>'; // phpcs:ignore – intern escaped
								?>
								<a class="button button-small" href="<?php echo esc_url( BI_Regeln::neu_fuer_mail( 'mail', $id ) ); ?>">+ Bedingung</a>
								<a href="<?php echo esc_url( BI_Regeln::page_url() . '#bi-rg-mail-' . $id ); ?>">alle Regeln dieser Benachrichtigung</a>
							<?php else : ?>
								<p>Eine neue Benachrichtigung geht zunächst <strong>bei jeder Anmeldung</strong> raus.
									Einschränken lässt sie sich nach dem Speichern über die Regeln.</p>
							<?php endif; ?>
							<p class="description">Wann eine Benachrichtigung rausgeht (Seminarform, Freistellung, Angaben der Anmeldung …),
								steht seit Version 1.147.0 unter <a href="<?php echo esc_url( BI_Regeln::page_url() ); ?>">Bildungsprogramm → Regeln</a>.
								Sie geht, wenn sie aktiv ist und <strong>mindestens eine</strong> ihrer Regeln zutrifft.</p>
						</td>
					</tr>
					<?php else : ?>
					<tr>
						<th><label for="bi_cond_form">Seminarform</label></th>
						<td>
							<select id="bi_cond_form" name="cond_form">
								<option value="" <?php selected( $t['cond_form'] ?? '', '' ); ?>>Präsenz- und Online-Seminare</option>
								<option value="<?php echo esc_attr( BI_CPT ); ?>" <?php selected( $t['cond_form'] ?? '', BI_CPT ); ?>>nur Präsenz-Seminare</option>
								<option value="<?php echo esc_attr( BI_ONLINE ); ?>" <?php selected( $t['cond_form'] ?? '', BI_ONLINE ); ?>>nur Online-Seminare</option>
							</select>
							<p class="description">Online-Seminare brauchen oft einen anderen Wortlaut als Präsenz-Seminare
								(kein Anreisetag, dafür Zugangslink). Mit dieser Einschränkung lassen sich zwei
								Benachrichtigungen desselben Typs sauber trennen. <strong>Bestehende Benachrichtigungen
								gelten weiterhin für beide Formen</strong> – wer für Online einen eigenen Text will,
								legt eine zweite an und schränkt beide ein.</p>
						</td>
					</tr>
					<tr>
						<th><label for="bi_cond_tax">Bedingung</label></th>
						<td>
							nur senden, wenn
							<select id="bi_cond_tax" name="cond_tax">
								<option value="">— keine Bedingung —</option>
								<optgroup label="Aus der Anmeldung">
									<option value="<?php echo esc_attr( self::COND_ANMELDUNG_FREI ); ?>" <?php selected( $t['cond_tax'], self::COND_ANMELDUNG_FREI ); ?>>Freistellung laut Anmeldung</option>
								</optgroup>
								<optgroup label="Am Seminar">
								<?php foreach ( $taxes as $slug => $cfg ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $t['cond_tax'], $slug ); ?>><?php echo esc_html( $cfg['single'] ); ?></option>
								<?php endforeach; ?>
								</optgroup>
							</select>
							<select name="cond_op">
								<option value="is" <?php selected( $t['cond_op'] ?? 'is', 'is' ); ?>>einen dieser Werte hat</option>
								<option value="not" <?php selected( $t['cond_op'] ?? 'is', 'not' ); ?>>keinen dieser Werte hat</option>
							</select>
							<?php
							// Auswahlliste statt Freitext: Der Wert muss ein Begriffsname sein –
							// bis 1.127.1 stand hier ein Textfeld, und ein Tippfehler („37,6" statt
							// „§ 37,6 BetrVG") fiel erst auf, wenn Mails ausblieben. Die Listen
							// aller Quellen kommen als JSON mit; mail-editor.js tauscht sie
							// beim Wechsel der Quelle aus. Mehrfachauswahl = „oder“.
							$term_lists = array();
							foreach ( array_keys( self::cond_sources( $taxes ) ) as $src ) {
								$term_lists[ $src ] = self::cond_options( $src );
							}
							$cur_list = $term_lists[ $t['cond_tax'] ] ?? array();
							$cur_vals = self::cond_values( $t );
							$cur_bad  = array_values( array_diff( $cur_vals, $cur_list ) );
							?>
							<br>
							<select name="cond_value[]" id="bi_cond_value" class="bi-cond-value" multiple size="8" style="min-width:320px;margin-top:6px"
								data-terms="<?php echo esc_attr( wp_json_encode( $term_lists ) ); ?>"
								data-current="<?php echo esc_attr( wp_json_encode( $cur_vals ) ); ?>">
								<?php foreach ( $cur_bad as $v ) : ?>
									<option value="<?php echo esc_attr( $v ); ?>" selected><?php echo esc_html( $v ); ?> (kein solcher Begriff!)</option>
								<?php endforeach; ?>
								<?php foreach ( $cur_list as $name ) : ?>
									<option value="<?php echo esc_attr( $name ); ?>" <?php selected( in_array( $name, $cur_vals, true ) ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Ohne Bedingung wird diese Benachrichtigung bei <strong>jeder</strong> Anmeldung verschickt.
								Mehrere Werte mit Strg- bzw. Cmd-Klick wählen: Bei „einen dieser Werte hat“ genügt es, wenn <em>einer</em>
								zutrifft („oder“); bei „keinen dieser Werte hat“ darf keiner zutreffen.
								<strong>Freistellung laut Anmeldung</strong> ist das, was die Person im Formular gewählt hat – bietet ein
								Seminar § 37,6 <em>und</em> Bildungsurlaub an, entscheidet erst diese Wahl, wer die Kosten trägt.
								Die Werte „am Seminar“ sind dagegen die Begriffe, die am Seminar selbst gepflegt sind.
								Sollen sich zwei Benachrichtigungen an denselben Empfänger gegenseitig ausschließen, gib ihnen
								gegenteilige Bedingungen auf dieselben Werte – z. B. eine mit „einen dieser Werte hat“
								„§ 37,6 BetrVG“, „§ 179,4 SGB IX“ und eine mit „keinen dieser Werte hat“ auf dieselben beiden.
								So greift bei jeder Anmeldung genau eine der beiden.</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><label for="bi_subject">Betreff</label></th>
						<td><input type="text" id="bi_subject" class="large-text" name="subject" value="<?php echo esc_attr( $t['subject'] ); ?>"></td>
					</tr>
					<tr>
						<th><label>Text</label></th>
						<td><?php echo self::editor_field( 'body', $t['body'], 14, '', self::placeholders() ); // phpcs:ignore – intern escaped ?></td>
					</tr>
					<?php if ( BI_Settings::regelwerk() ) : ?>
					<tr data-when-schedule="instant">
						<th>Anhänge</th>
						<td>
							<?php if ( $id ) : ?>
								<?php
								$liste = BI_Regeln::kurzliste_html( 'anhang', $id );
								echo $liste ? $liste : '<p>Keine Anhänge.</p>'; // phpcs:ignore – intern escaped
								?>
								<a class="button button-small" href="<?php echo esc_url( BI_Regeln::neu_fuer_mail( 'anhang', $id ) ); ?>">+ Anhang</a>
							<?php else : ?>
								<p>Anhänge lassen sich nach dem Speichern hinzufügen.</p>
							<?php endif; ?>
							<p class="description">Seminardetails (PDF), Beschlussvorlage (Word), Themenplan oder eine Datei aus der Mediathek –
								immer oder nur unter einer Bedingung, z. B. Datenschutzhinweise nur, wenn die Person kein Mitglied ist.
								Bei der <strong>Wochenzusammenfassung</strong> gibt es keine Anhänge – dort stecken mehrere Seminare in einer Mail.</p>
						</td>
					</tr>
					<?php else : ?>
					<tr data-when-schedule="instant">
						<th>Anhänge</th>
						<td>
							<label style="display:block;margin-bottom:6px">
								<input type="checkbox" name="attach_seminar" value="1" <?php checked( ! empty( $t['attach_seminar'] ) ); ?>>
								<strong>Seminardetails (PDF)</strong> – alle Angaben zum gebuchten Seminar auf einem Blatt, mit Logo oben rechts
							</label>
							<label style="display:block">
								<input type="checkbox" name="attach_beschluss" value="1" <?php checked( ! empty( $t['attach_beschluss'] ) ); ?>>
								<strong>Beschlussvorlage (Word)</strong> – „Mitteilung über Seminarteilnahme nach § 37 Abs. 6 BetrVG" an den
								Arbeitgeber, mit Betrieb und Anschrift, Name, Seminar und Terminen vorausgefüllt.
								Bewusst als <code>.docx</code>, damit der Betriebsrat Sitzungsdatum sowie Ort und Datum noch ergänzen kann.
							</label>
							<?php if ( ! empty( $t['attach_themenplan'] ) || ( class_exists( 'BI_Themenplan' ) && BI_Themenplan::vorhanden() ) ) : ?>
							<label style="display:block;margin-top:6px">
								<input type="checkbox" name="attach_themenplan" value="1" <?php checked( ! empty( $t['attach_themenplan'] ) ); ?>>
								<strong>Themenplan</strong> – die Datei aus
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . BI_Datenpflege::PAGE . '&tab=themenplaene' ) ); ?>">Datenpflege → Themenpläne</a>,
								die zur Seminarnummer passt. Gibt es zum gebuchten Seminar keinen, geht die Mail ohne ihn raus.
							</label>
							<?php endif; ?>
							<p class="description">Die Anhänge werden beim Versand aus den Seminar- und Anmeldedaten erzeugt und danach wieder gelöscht.
								Logo und Veranstalteranschrift kommen aus
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=bi-einstellungen&tab=pdf' ) ); ?>">Einstellungen → PDF-Anhänge</a>;
								dort gibt es auch eine Vorschau.
								Bei der <strong>Wochenzusammenfassung</strong> gibt es keine Anhänge – dort stecken mehrere Seminare in einer Mail.</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><label for="bi_schedule">Versandart</label></th>
						<td>
							<select id="bi_schedule" name="schedule" class="bi-trigger-schedule">
								<option value="instant" <?php selected( $schedule, 'instant' ); ?>>Sofort – eine Mail je Anmeldung</option>
								<option value="weekly" <?php selected( $schedule, 'weekly' ); ?>>Wöchentliche Zusammenfassung</option>
							</select>
							<p class="description">Bei <strong>Wöchentliche Zusammenfassung</strong> wird zur Anmeldung nichts versendet.
								Der obenstehende Text wird gerendert und gesammelt; zum eingestellten Wochentermin
								(<?php echo esc_html( self::schedule_label() ); ?>, einstellbar in der Übersicht) geht <em>eine</em> Mail
								mit allen gesammelten Anmeldungen an denselben Empfänger raus. Für Teilnehmer-Bestätigungen ist das
								nicht sinnvoll – dort „Sofort" lassen.</p>
						</td>
					</tr>
					<tr data-when-schedule="weekly">
						<th><label for="bi_digest_subject">Betreff (Zusammenfassung)</label></th>
						<td>
							<input type="text" id="bi_digest_subject" class="large-text" name="digest_subject" value="<?php echo esc_attr( $t['digest_subject'] ?? '' ); ?>" placeholder="Wochenzusammenfassung: {anzahl} neue Anmeldungen">
							<p class="description">Leer lassen für den Standardbetreff. Erlaubt sind <code>{anzahl}</code>,
								<code>{zeitraum}</code>, <code>{benachrichtigung}</code>, <code>{datum}</code>.</p>
						</td>
					</tr>
					<tr data-when-schedule="weekly">
						<th><label>Einleitung (Zusammenfassung)</label></th>
						<td>
							<?php echo self::editor_field( 'digest_intro', $t['digest_intro'] ?? '', 5, 'Hallo, hier die gesammelten Anmeldungen aus dem Zeitraum {zeitraum} – insgesamt {anzahl}.', self::digest_placeholders() ); // phpcs:ignore – intern escaped ?>
							<p class="description">Text vor der Auflistung der einzelnen Anmeldungen. Leer lassen für den Standardtext.</p>
						</td>
					</tr>
				</table>

				<p class="submit bi-editactions">
					<button type="submit" name="bi_after" value="stay" class="button button-primary">Speichern</button>
					<button type="submit" name="bi_after" value="list" class="button">Speichern und zurück</button>
					<a class="button-link" href="<?php echo esc_url( self::page_url() ); ?>">Abbrechen</a>
					<?php if ( $id ) : ?>
						<a class="button-link button-link-delete bi-editactions__del"
							href="<?php echo esc_url( self::row_action_url( 'delete', $id ) ); ?>"
							onclick="return confirm('Diese Benachrichtigung wirklich löschen?');">Löschen</a>
					<?php endif; ?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Textfeld mit Formatier-Leiste.
	 *
	 * Die Knöpfe fügen nur Steuerzeichen in das Textfeld ein – gespeichert wird
	 * weiterhin reiner Text. Das Auswahlfeld rechts setzt Platzhalter an der
	 * Cursorposition ein.
	 *
	 * @param string $name         name-Attribut des Textfelds.
	 * @param string $value        Aktueller Inhalt.
	 * @param int    $rows         Höhe.
	 * @param string $placeholder  placeholder-Attribut.
	 * @param array  $placeholders Platzhalter für das Auswahlfeld [{tag} => Beschreibung].
	 */
	private static function editor_field( $name, $value, $rows, $placeholder = '', $placeholders = array() ) {
		$buttons = array(
			array( 'label' => 'F',  'title' => 'Fett',        'style' => 'font-weight:700',    'wrap' => '**' ),
			array( 'label' => 'K',  'title' => 'Kursiv',      'style' => 'font-style:italic',  'wrap' => '_' ),
			array( 'label' => 'H',  'title' => 'Überschrift', 'style' => 'font-weight:700',    'block' => '## ' ),
			array( 'label' => '•',  'title' => 'Aufzählung',  'style' => '',                   'block' => '- ' ),
			array( 'label' => '🔗', 'title' => 'Link',        'style' => '',                   'link' => '1' ),
			array( 'label' => '—',  'title' => 'Trennlinie',  'style' => '',                   'insert' => "\n---\n" ),
		);

		ob_start();
		echo '<div class="bi-mailedit">';
		echo '<div class="bi-mailedit__bar">';
		foreach ( $buttons as $b ) {
			printf(
				'<button type="button" class="button bi-mailedit__btn" title="%s" style="%s"%s%s%s%s>%s</button>',
				esc_attr( $b['title'] ),
				esc_attr( $b['style'] ),
				isset( $b['wrap'] ) ? ' data-wrap="' . esc_attr( $b['wrap'] ) . '"' : '',
				isset( $b['block'] ) ? ' data-block="' . esc_attr( $b['block'] ) . '"' : '',
				isset( $b['insert'] ) ? ' data-insert="' . esc_attr( $b['insert'] ) . '"' : '',
				isset( $b['link'] ) ? ' data-link="1"' : '',
				esc_html( $b['label'] )
			);
		}
		if ( $placeholders ) {
			echo '<select class="bi-mailedit__ph"><option value="">Platzhalter einfügen …</option>';
			foreach ( $placeholders as $tag => $desc ) {
				echo '<option value="' . esc_attr( $tag ) . '">' . esc_html( $tag . ' – ' . $desc ) . '</option>';
			}
			echo '</select>';
		}
		echo '</div>';

		printf(
			'<textarea class="large-text bi-mailedit__area" rows="%d" name="%s" placeholder="%s">%s</textarea>',
			intval( $rows ),
			esc_attr( $name ),
			esc_attr( $placeholder ),
			esc_textarea( $value )
		);
		echo '</div>';

		return ob_get_clean();
	}

	/**
	 * Einzeiliges Textfeld mit Platzhalter-Auswahl darüber (ohne Formatier-Knöpfe).
	 * Für Felder, in denen Auszeichnungen sinnlos sind – Adressen, Betreffzeilen.
	 *
	 * @param string $name         name-Attribut.
	 * @param string $value        Aktueller Inhalt.
	 * @param string $id           id-Attribut (für das <label>).
	 * @param string $placeholder  placeholder-Attribut.
	 * @param array  $placeholders Platzhalter für das Auswahlfeld [{tag} => Beschreibung].
	 */
	private static function placeholder_field( $name, $value, $id, $placeholder = '', $placeholders = array() ) {
		ob_start();
		echo '<div class="bi-mailedit bi-mailedit--inline">';
		echo '<div class="bi-mailedit__bar">';
		echo '<span class="bi-mailedit__hint">Platzhalter oder feste Adresse</span>';
		if ( $placeholders ) {
			echo '<select class="bi-mailedit__ph"><option value="">Platzhalter einfügen …</option>';
			foreach ( $placeholders as $tag => $desc ) {
				echo '<option value="' . esc_attr( $tag ) . '">' . esc_html( $tag . ' – ' . $desc ) . '</option>';
			}
			echo '</select>';
		}
		echo '</div>';

		printf(
			'<input type="text" id="%s" class="large-text bi-mailedit__field" name="%s" value="%s" placeholder="%s">',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $placeholder )
		);
		echo '</div>';

		return ob_get_clean();
	}

	private static function empty_trigger() {
		return array(
			'id' => 0,
			'active' => 0, 'name' => '', 'type' => 'custom', 'recipient' => '',
			'from' => get_bloginfo( 'name' ) . ' <' . get_option( 'admin_email' ) . '>',
			'reply_to' => '',
			'cc' => '',
			'subject' => '', 'body' => '', 'cond_tax' => '', 'cond_value' => '', 'cond_op' => 'is',
			'cond_form' => '', // leer = beide Seminarformen
			'schedule' => 'instant', 'digest_subject' => '', 'digest_intro' => '',
			'attach_seminar' => 0, 'attach_beschluss' => 0, 'attach_themenplan' => 0,
		);
	}

	public static function type_labels() {
		return array(
			'geschaeftsstelle' => 'Geschäftsstelle',
			'teilnehmer'       => 'Teilnehmer',
			'bildungszentrum'  => 'Zuständiges Bildungszentrum',
			// Altbestand: gespeicherte Trigger, die noch nicht umgeschrieben sind.
			'ansprechpartner'  => 'Zuständiges Bildungszentrum',
			'custom'           => 'Feste Adresse',
		);
	}

	/** Lesbare Kurzform der Bedingung eines Triggers, z. B. „Bildungszentrum = Kritische Akademie“; leer ohne Bedingung. */
	public static function condition_label( $t, $taxes ) {
		$parts = array();

		$form = $t['cond_form'] ?? '';
		if ( in_array( $form, bi_seminar_post_types(), true ) ) {
			$parts[] = ( BI_ONLINE === $form ) ? 'nur Online-Seminare' : 'nur Präsenz-Seminare';
		}

		$values = self::cond_values( $t );
		if ( ! empty( $t['cond_tax'] ) && $values ) {
			$src  = self::cond_source_label( $t['cond_tax'], $taxes );
			$not  = ( 'not' === ( $t['cond_op'] ?? 'is' ) );
			$q    = array_map( function ( $v ) { return '„' . $v . '“'; }, $values );
			// Mehrere Werte: „hat A oder B“ bzw. „hat weder A noch B“.
			$list = ( count( $q ) > 1 )
				? implode( $not ? ' noch ' : ' oder ', $q )
				: $q[0];
			$parts[] = $src . ' ' . ( $not ? ( count( $q ) > 1 ? 'weder ' : '≠ ' ) : '= ' ) . $list;
			$bad = self::cond_unknown_values( $t );
			if ( $bad ) {
				$parts[] = 'kein solcher Begriff: „' . implode( '“, „', $bad ) . '“!';
			}
		}

		return implode( ' · ', $parts );
	}

	/** z. B. „jeden Montag um 08:00 Uhr“ */
	private static function schedule_label() {
		$s    = self::get_schedule();
		$days = self::weekday_labels();
		return sprintf( 'jeden %s um %02d:%02d Uhr', $days[ $s['weekday'] ], $s['hour'], $s['minute'] );
	}

	/**
	 * Konsistenz-Check: prüft die aktiven Trigger je Empfänger (Typ bzw. bei fester
	 * Adresse je Empfängeradresse) auf Doppelversand und Lücken. Rein informativ –
	 * greift nicht in den Versand ein.
	 *
	 * @return string[] Hinweise für den Admin.
	 */
	private static function consistency_notices( $triggers, $taxes ) {
		$type_labels = self::type_labels();

		// Mit dem Regelwerk stehen die Bedingungen nicht mehr hier – die
		// Prüfung auf Lücken und Mehrfachversand macht dann die Regelseite.
		// Hier bleibt, was an der Benachrichtigung selbst hängt.
		$regelwerk = BI_Settings::regelwerk();

		$groups = array();
		foreach ( $triggers as $t ) {
			if ( empty( $t['active'] ) ) {
				continue;
			}
			$key = $t['type'] ?? 'custom';
			if ( 'custom' === $key ) {
				$key .= ':' . strtolower( trim( $t['recipient'] ?? '' ) );
			}
			// Nach Seminarform getrennt gruppieren: zwei Benachrichtigungen, von denen
			// eine nur für Präsenz und eine nur für Online gilt, überschneiden sich nicht.
			$groups[ ( $t['cond_form'] ?? '' ) . '||' . $key ][] = $t;
		}

		$names = function ( $list ) {
			$n = array();
			foreach ( $list as $t ) {
				$n[] = '„' . ( $t['name'] !== '' ? $t['name'] : 'ohne Bezeichnung' ) . '“';
			}
			return implode( ', ', $n );
		};

		$notices = array();

		// Teilnehmer-Bestätigung als Wochenzusammenfassung ist fast immer ein Versehen:
		// Der Teilnehmer bekäme eine Sammelmail mit fremden Anmeldungen.
		foreach ( $triggers as $t ) {
			if ( ! empty( $t['active'] ) && 'teilnehmer' === ( $t['type'] ?? '' ) && 'weekly' === self::schedule_of( $t ) ) {
				$notices[] = sprintf(
					'%s geht an den Teilnehmer, ist aber auf „wöchentliche Zusammenfassung" gestellt: Die Bestätigung käme erst Tage später – und alle Anmeldungen desselben Teilnehmers landen in einer Mail. In der Regel gehört hier „Sofort" hin.',
					$names( array( $t ) )
				);
			}
		}

		if ( $regelwerk ) {
			foreach ( $triggers as $t ) {
				if ( ! empty( $t['active'] ) && ! BI_Regeln::regeln_fuer( 'mail', (string) (int) $t['id'] ) ) {
					$notices[] = sprintf(
						'%s ist aktiv, hat aber keine eingeschaltete Regel – sie wird nie verschickt. Unter „Regeln" eine Bedingung anlegen.',
						$names( array( $t ) )
					);
				}
			}
			return $notices;
		}

		// Ein Bedingungswert, zu dem es keinen Begriff gibt, ist fast immer ein
		// Tippfehler – und einer, der sich nur durch fehlende Mails bemerkbar macht.
		foreach ( $triggers as $t ) {
			if ( empty( $t['active'] ) ) {
				continue;
			}
			$bad = self::cond_unknown_values( $t );
			if ( ! $bad ) {
				continue;
			}
			$notices[] = sprintf(
				'Wert nicht gefunden bei %s: Unter „%s“ gibt es keinen Begriff „%s“. Ein solcher Wert trifft nie zu – bei „hat“ fehlt die Mail, bei „nicht hat“ kommt sie immer. In der Bearbeiten-Maske die Werte aus der Liste wählen.',
				$names( array( $t ) ), self::cond_source_label( $t['cond_tax'], $taxes ), implode( '“, „', $bad )
			);
		}

		foreach ( $groups as $gkey => $list ) {
			list( $form, $key ) = array_pad( explode( '||', $gkey, 2 ), 2, '' );
			$type  = strtok( $key, ':' );
			$label = $type_labels[ $type ] ?? $type;
			if ( 'custom' === $type ) {
				$addr   = substr( $key, strlen( 'custom:' ) );
				$label .= $addr ? ' ' . $addr : '';
			}
			if ( '' !== $form ) {
				$label .= ' (' . ( BI_ONLINE === $form ? 'nur Online' : 'nur Präsenz' ) . ')';
			}

			$uncond = array();
			$cond   = array();
			foreach ( $list as $t ) {
				if ( empty( $t['cond_tax'] ) || empty( $t['cond_value'] ) ) {
					$uncond[] = $t;
				} else {
					$cond[] = $t;
				}
			}

			if ( count( $uncond ) >= 2 ) {
				$notices[] = sprintf(
					'Mehrfachversand an %s: %s haben alle keine Bedingung – bei jeder Anmeldung werden sie alle verschickt.',
					$label, $names( $uncond )
				);
			}
			if ( $uncond && $cond ) {
				$notices[] = sprintf(
					'Überschneidung bei %s: %s wird bei jeder Anmeldung verschickt; trifft zusätzlich die Bedingung von %s zu, gehen mehrere Mails an denselben Empfänger. Falls ungewollt: der Benachrichtigung ohne Bedingung die gegenteilige Bedingung („nicht hat“) geben.',
					$label, $names( $uncond ), $names( $cond )
				);
			}
			if ( ! $uncond && $cond ) {
				$notices = array_merge( $notices, self::coverage_notices( $label, $cond, $names, $taxes ) );
			}
		}
		return $notices;
	}

	/**
	 * Lücken und Überschneidungen zwischen Benachrichtigungen MIT Bedingung an
	 * denselben Empfänger – gerechnet je möglichem Wert.
	 *
	 * Beispiel: „hat § 37,6 oder § 179,4“ und „hat § 37,7 oder Bildungsurlaub“ –
	 * dann bleibt „keine Freistellung“ ohne Mail, und genau das steht im Hinweis.
	 * Ein Paar „hat X“ / „nicht hat X“ deckt alles ab; das war bis 1.128.0 die
	 * einzige Form, die der Check als vollständig erkannte.
	 *
	 * Gerechnet wird je Wert, als hätte jede Anmeldung genau einen. Für die
	 * Freistellung laut Anmeldung stimmt das (ein Auswahlfeld). Für Begriffe am
	 * Seminar ist es eine Näherung: Ein Seminar mit zwei Begriffen kann zwei
	 * „hat“-Bedingungen zugleich treffen.
	 *
	 * Haben die Bedingungen verschiedene Quellen, lässt sich nichts je Wert
	 * rechnen – dann bleibt nur der allgemeine Hinweis.
	 *
	 * @param string   $label Empfänger (für den Text).
	 * @param array[]  $cond  Aktive Trigger mit Bedingung an diesen Empfänger.
	 * @param callable $names Formatiert Trigger-Namen.
	 * @return string[]
	 */
	private static function coverage_notices( $label, $cond, $names, $taxes ) {
		$out     = array();
		$sources = array_unique( array_map( function ( $t ) { return $t['cond_tax']; }, $cond ) );

		if ( 1 !== count( $sources ) ) {
			$out[] = sprintf(
				'Lücke möglich bei %s: Alle Benachrichtigungen an diesen Empfänger (%s) haben Bedingungen aus verschiedenen Quellen. Anmeldungen, bei denen keine davon zutrifft, lösen keine Mail an ihn aus.',
				$label, $names( $cond )
			);
			return $out;
		}

		$source = reset( $sources );
		// Wertebereich: alle bekannten Werte plus die Werte der Bedingungen selbst
		// (falls einer nicht bekannt ist, meldet das schon „Wert nicht gefunden“).
		$domain = array(); // norm-Schlüssel => Anzeigename
		foreach ( self::cond_options( $source ) as $v ) {
			$domain[ BI_Settings::norm( $v ) ] = $v;
		}
		foreach ( $cond as $t ) {
			foreach ( self::cond_values( $t ) as $v ) {
				$k = BI_Settings::norm( $v );
				if ( '' !== $k && ! isset( $domain[ $k ] ) ) {
					$domain[ $k ] = $v;
				}
			}
		}
		unset( $domain[''] );

		// Je Trigger: welche Schlüssel deckt er ab?
		$covers = array(); // trigger-index => [key => true]
		foreach ( $cond as $i => $t ) {
			$own = array();
			foreach ( self::cond_values( $t ) as $v ) {
				$own[ BI_Settings::norm( $v ) ] = true;
			}
			$not = ( 'not' === ( $t['cond_op'] ?? 'is' ) );
			$set = array();
			foreach ( $domain as $k => $name ) {
				if ( isset( $own[ $k ] ) !== $not ) {
					$set[ $k ] = true;
				}
			}
			$covers[ $i ] = $set;
		}

		// Doppel: zwei Trigger decken exakt dasselbe ab.
		$n = count( $cond );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				if ( $covers[ $i ] === $covers[ $j ] && $covers[ $i ] ) {
					$out[] = sprintf(
						'Doppelte Bedingung bei %s: %s decken dieselben Werte ab und werden immer gemeinsam verschickt.',
						$label, $names( array( $cond[ $i ], $cond[ $j ] ) )
					);
				}
			}
		}

		// Überschneidung: ein Wert, den mehrere (nicht identische) Trigger treffen.
		$overlap = array();
		foreach ( $domain as $k => $name ) {
			$hits = array();
			foreach ( $covers as $i => $set ) {
				if ( isset( $set[ $k ] ) ) {
					$hits[] = $i;
				}
			}
			if ( count( $hits ) > 1 ) {
				$identical = true;
				foreach ( $hits as $h ) {
					if ( $covers[ $h ] !== $covers[ $hits[0] ] ) {
						$identical = false;
					}
				}
				if ( ! $identical ) {
					$overlap[] = '„' . $name . '“';
				}
			}
		}
		if ( $overlap ) {
			$out[] = sprintf(
				'Überschneidung bei %s: Bei %s treffen mehrere Bedingungen zu – es gehen mehrere Mails an denselben Empfänger.',
				$label, implode( ', ', $overlap )
			);
		}

		// Lücke: Werte, die kein Trigger trifft.
		$gap = array();
		foreach ( $domain as $k => $name ) {
			$hit = false;
			foreach ( $covers as $set ) {
				if ( isset( $set[ $k ] ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				$gap[] = $name;
			}
		}
		if ( $gap ) {
			// Ein „nicht hat“ fängt Anmeldungen ohne Wert mit ab – der Nachsatz
			// gilt nur, wenn alle Bedingungen „hat“ sind.
			$ohne = '';
			if ( ! self::has_not_trigger( $cond ) ) {
				$ohne = ( self::COND_ANMELDUNG_FREI === $source )
					? ' Dasselbe gilt für Anmeldungen ohne Freistellungsangabe.'
					: ' Dasselbe gilt für Seminare ohne einen solchen Begriff.';
			}
			$out[] = sprintf(
				'Lücke bei %s: Bei %s „%s“ bekommt dieser Empfänger keine Mail – keine Bedingung von %s trifft dann zu.%s',
				$label, self::cond_source_label( $source, $taxes ), implode( '“, „', $gap ), $names( $cond ), $ohne
			);
		} elseif ( ! self::has_not_trigger( $cond ) ) {
			// Alles abgedeckt, aber nur über „hat“: Eine Anmeldung ganz ohne Wert
			// fällt trotzdem durch. Bei der Freistellung laut Anmeldung ist das nur
			// möglich, wenn das Formular das Feld nicht verlangt.
			$out[] = sprintf(
				'Hinweis zu %s: Alle Werte sind abgedeckt. Nur %s lösen keine Mail aus – dafür bräuchte eine der Bedingungen ein „nicht hat“.',
				$label,
				( self::COND_ANMELDUNG_FREI === $source ) ? 'Anmeldungen ohne Freistellungsangabe (falls das Formular das Feld nicht verlangt)' : 'Seminare ohne einen solchen Begriff'
			);
		}
		return $out;
	}

	private static function has_not_trigger( $cond ) {
		foreach ( $cond as $t ) {
			if ( 'not' === ( $t['cond_op'] ?? 'is' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Eine Benachrichtigung speichern (Bearbeiten-Maske) */
	public static function save_trigger() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		$id = (int) ( $_POST['id'] ?? 0 );
		check_admin_referer( 'bi_save_trigger_' . $id );

		$row = wp_unslash( $_POST );

		$data = array(
			'id'             => $id,
			'active'         => ! empty( $row['active'] ) ? 1 : 0,
			'name'           => sanitize_text_field( $row['name'] ?? '' ),
			'type'           => in_array( $row['type'] ?? '', array( 'geschaeftsstelle', 'teilnehmer', 'bildungszentrum', 'ansprechpartner', 'custom' ), true ) ? $row['type'] : 'custom',
			'recipient'      => sanitize_text_field( $row['recipient'] ?? '' ),
			'from'           => self::sanitize_address_field( $row['from'] ?? '' ),
			'reply_to'       => self::sanitize_address_field( $row['reply_to'] ?? '' ),
			// Altbestand kennt das Feld nicht – ?? '' macht daraus einen leeren
			// Wert, und leer heißt „keine Kopie".
			'cc'             => self::sanitize_address_field( $row['cc'] ?? '' ),
			'subject'        => sanitize_text_field( $row['subject'] ?? '' ),
			'body'           => sanitize_textarea_field( $row['body'] ?? '' ),
			'cond_tax'       => sanitize_text_field( $row['cond_tax'] ?? '' ),
			// Mehrere Werte (Auswahlliste mit Mehrfachauswahl) werden als „A|B“ abgelegt.
			'cond_value'     => implode( '|', array_filter( array_map( 'sanitize_text_field', (array) ( $row['cond_value'] ?? array() ) ), 'strlen' ) ),
			'cond_op'        => ( 'not' === ( $row['cond_op'] ?? 'is' ) ) ? 'not' : 'is',
			'cond_form'      => in_array( $row['cond_form'] ?? '', bi_seminar_post_types(), true ) ? $row['cond_form'] : '',
			'schedule'       => ( 'weekly' === ( $row['schedule'] ?? 'instant' ) ) ? 'weekly' : 'instant',
			'digest_subject' => sanitize_text_field( $row['digest_subject'] ?? '' ),
			'digest_intro'   => sanitize_textarea_field( $row['digest_intro'] ?? '' ),
			'attach_seminar'  => ! empty( $row['attach_seminar'] ) ? 1 : 0,
			'attach_beschluss' => ! empty( $row['attach_beschluss'] ) ? 1 : 0,
			'attach_themenplan' => ! empty( $row['attach_themenplan'] ) ? 1 : 0,
		);

		// Läuft das Regelwerk, stehen Bedingung und Anhänge nicht mehr in der
		// Maske. Die gespeicherten alten Werte bleiben dann, wie sie sind
		// (Rückweg auf 1.146.0) – sonst würde jedes Speichern sie löschen.
		$regelwerk = BI_Settings::regelwerk();
		if ( $regelwerk ) {
			$alt = $id ? self::get_trigger( $id ) : null;
			foreach ( array( 'cond_tax', 'cond_value', 'cond_op', 'cond_form', 'attach_seminar', 'attach_beschluss', 'attach_themenplan' ) as $k ) {
				$data[ $k ] = $alt[ $k ] ?? ( 'cond_op' === $k ? 'is' : ( 0 === strpos( $k, 'attach_' ) ? 0 : '' ) );
			}
		}
		$neu = ! $id || ! self::get_trigger( $id );

		$id  = self::put_trigger( $data );
		if ( $regelwerk && $neu ) {
			BI_Regeln::immer_regel( $id );
		}
		$msg = sprintf(
			'%s gespeichert (%s).',
			$data['name'] !== '' ? '„' . $data['name'] . '"' : 'Benachrichtigung',
			$data['active'] ? 'aktiv' : 'inaktiv'
		);

		// Gespeichert wird trotzdem – aber nicht stillschweigend: Ein Wert ohne
		// Begriff fiele sonst erst auf, wenn Mails ausbleiben.
		$warn = '';
		$bad  = $regelwerk ? array() : self::cond_unknown_values( $data );
		if ( $bad ) {
			$warn = sprintf(
				'Achtung: Unter „%s“ gibt es keinen Begriff „%s“. Ein solcher Wert trifft nie zu – bei „hat“ fehlt die Mail, bei „nicht hat“ kommt sie immer. Bitte die Werte aus der Liste wählen.',
				self::cond_source_label( $data['cond_tax'], BI_CPT::taxonomies() ),
				implode( '“, „', $bad )
			);
		}

		// „Speichern" bleibt in der Maske, „Speichern und zurück" geht in die Übersicht.
		$after = sanitize_key( wp_unslash( $_POST['bi_after'] ?? 'stay' ) );
		if ( 'list' === $after ) {
			self::redirect_msg( $msg, array(), $warn );
		}
		self::redirect_msg( $msg, array( 'action' => 'edit', 'id' => $id ), $warn );
	}

	/** Darstellung (HTML-Fassung an/aus) – eigene Karte im Hero */
	public static function save_format() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_save_format' );

		update_option( self::FORMAT_OPTION, ! empty( $_POST['mail_format_html'] ) ? 'html' : 'plain' );
		self::redirect_msg( 'Darstellung gespeichert: ' . ( self::html_enabled() ? 'HTML mit Text-Fallback' : 'nur Text' ) . '.' );
	}

	/** ---------- Zeilen- und Sammelaktionen der Listentabelle ---------- */

	/** Link einer Zeilenaktion inkl. Nonce */
	public static function row_action_url( $do, $id ) {
		return wp_nonce_url(
			self::page_url( array( 'bi_do' => $do, 'id' => (int) $id ) ),
			'bi_row_' . $do . '_' . (int) $id
		);
	}

	/**
	 * Läuft auf admin_init, also vor jeder Ausgabe – nur so ist nach der Aktion ein
	 * Redirect möglich (und ein erneutes Absenden beim Neuladen ausgeschlossen).
	 */
	public static function handle_actions() {
		if ( ! is_admin() || ! self::is_page() || ! current_user_can( BI_CAP ) ) {
			return;
		}

		// Sammelaktion aus der Listentabelle
		if ( ! empty( $_POST['bi_bulk'] ) ) {
			check_admin_referer( 'bulk-' . self::TABLE_PLURAL );

			$do = sanitize_key( wp_unslash( $_POST['action'] ?? '-1' ) );
			if ( '-1' === $do || '' === $do ) {
				$do = sanitize_key( wp_unslash( $_POST['action2'] ?? '-1' ) );
			}
			$ids = array_map( 'intval', (array) ( $_POST['bi_ids'] ?? array() ) );
			$ids = array_filter( $ids );

			if ( ! $ids || ! in_array( $do, array( 'activate', 'deactivate', 'delete' ), true ) ) {
				return;
			}

			$n = 0;
			foreach ( $ids as $id ) {
				if ( 'delete' === $do ) {
					$n += self::delete_trigger( $id ) ? 1 : 0;
				} else {
					$n += self::set_active( $id, 'activate' === $do ) ? 1 : 0;
				}
			}

			$labels = array( 'activate' => 'aktiviert', 'deactivate' => 'deaktiviert', 'delete' => 'gelöscht' );
			self::redirect_msg( sprintf( '%d Benachrichtigung(en) %s.', $n, $labels[ $do ] ) );
		}

		// Einzelne Zeilenaktion
		$do = isset( $_GET['bi_do'] ) ? sanitize_key( wp_unslash( $_GET['bi_do'] ) ) : '';
		if ( ! in_array( $do, array( 'activate', 'deactivate', 'delete', 'duplicate' ), true ) ) {
			return;
		}
		$id = (int) ( $_GET['id'] ?? 0 );
		check_admin_referer( 'bi_row_' . $do . '_' . $id );

		$t    = self::get_trigger( $id );
		$name = $t && $t['name'] !== '' ? '„' . $t['name'] . '"' : 'Benachrichtigung';

		switch ( $do ) {
			case 'delete':
				self::delete_trigger( $id );
				self::redirect_msg( $name . ' gelöscht.' );
				break;
			case 'duplicate':
				$copy = self::duplicate_trigger( $id );
				if ( $copy ) {
					self::redirect_msg( $name . ' dupliziert – die Kopie ist zunächst inaktiv.', array( 'action' => 'edit', 'id' => $copy ) );
				}
				self::redirect_msg( 'Die Benachrichtigung gibt es nicht mehr.' );
				break;
			default:
				self::set_active( $id, 'activate' === $do );
				self::redirect_msg( $name . ( 'activate' === $do ? ' aktiviert.' : ' deaktiviert.' ) );
		}
	}

	/** ---------- Hero-Karte: Wöchentlicher Versand ---------- */

	private static function schedule_box() {
		$s       = self::get_schedule();
		$days    = self::weekday_labels();
		$summary = self::queue_summary();
		$total   = array_sum( $summary );
		$next    = wp_next_scheduled( self::CRON_HOOK );

		$weekly_triggers = 0;
		foreach ( self::get_triggers() as $t ) {
			if ( ! empty( $t['active'] ) && 'weekly' === self::schedule_of( $t ) ) {
				$weekly_triggers++;
			}
		}

		ob_start();
		?>
		<div class="bi-card bi-card--sched">
			<h2>Wöchentlicher Versand</h2>
			<p class="description">Zeitpunkt für alle Benachrichtigungen auf <strong>„Wöchentliche Zusammenfassung"</strong>.
				Gesammelt wird je Benachrichtigung <em>und</em> Empfänger – jede Geschäftsstelle bekommt also nur
				ihre eigenen Anmeldungen.
				<?php if ( ! $weekly_triggers ) : ?>
					<br><em>Derzeit ist keine aktive Benachrichtigung auf wöchentlich gestellt – der Termin bleibt ohne Wirkung.</em>
				<?php endif; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bi-card__form">
				<input type="hidden" name="action" value="bi_save_schedule">
				<?php wp_nonce_field( 'bi_save_schedule' ); ?>

				<div class="bi-card__row">
					<label class="bi-card__label" for="bi_sched_weekday">Versandtermin</label>
					<select id="bi_sched_weekday" name="sched_weekday">
						<?php foreach ( $days as $num => $lbl ) : ?>
							<option value="<?php echo (int) $num; ?>" <?php selected( $s['weekday'], $num ); ?>><?php echo esc_html( $lbl ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="sched_hour">
						<?php for ( $h = 0; $h < 24; $h++ ) : ?>
							<option value="<?php echo $h; ?>" <?php selected( $s['hour'], $h ); ?>><?php echo esc_html( sprintf( '%02d', $h ) ); ?></option>
						<?php endfor; ?>
					</select>
					:
					<select name="sched_minute">
						<option value="0" <?php selected( $s['minute'], 0 ); ?>>00</option>
						<option value="30" <?php selected( $s['minute'], 30 ); ?>>30</option>
					</select>
					Uhr
					<p class="description">Nächster Lauf:
						<strong><?php echo $next ? esc_html( wp_date( 'l, d.m.Y H:i', $next ) . ' Uhr' ) : 'nicht geplant'; ?></strong>.
						WP-Cron läuft nur, wenn die Seite besucht wird – der tatsächliche Versand kann sich dadurch
						um einige Minuten verschieben.</p>
				</div>

				<div class="bi-card__row">
					<span class="bi-card__label">Warteschlange</span>
					<?php if ( $total ) : ?>
						<strong><?php echo (int) $total; ?> Anmeldung(en)</strong> warten auf die nächste Zusammenfassung:
						<ul class="bi-card__list">
							<?php foreach ( $summary as $name => $cnt ) : ?>
								<li><?php echo esc_html( $name ); ?> – <?php echo (int) $cnt; ?></li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<span class="bi-muted">Leer – derzeit wartet keine Anmeldung auf den Sammelversand.</span>
					<?php endif; ?>
				</div>

				<div class="bi-card__actions">
					<button type="submit" name="bi_do" value="save" class="button button-secondary">Termin speichern</button>
					<button type="submit" name="bi_do" value="flush" class="button"<?php disabled( ! $total ); ?>>Warteschlange jetzt versenden</button>
				</div>
				<p class="description">„Jetzt versenden" leert die Warteschlange sofort und verschiebt den regulären Termin nicht.</p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function save_schedule() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_save_schedule' );

		$opt = array(
			'weekday' => max( 1, min( 7, (int) ( $_POST['sched_weekday'] ?? 1 ) ) ),
			'hour'    => max( 0, min( 23, (int) ( $_POST['sched_hour'] ?? 8 ) ) ),
			'minute'  => ( (int) ( $_POST['sched_minute'] ?? 0 ) >= 30 ) ? 30 : 0,
		);
		update_option( self::SCHED_OPTION, $opt );
		self::reschedule_cron();

		$do = sanitize_text_field( wp_unslash( $_POST['bi_do'] ?? 'save' ) );

		if ( 'flush' === $do ) {
			$res = self::flush_queue();
			self::redirect_msg( sprintf(
				'%d Anmeldung(en) in %d Zusammenfassungs-Mail(s) versendet. Nächster regulärer Lauf: %s.',
				$res['items'],
				$res['mails'],
				self::schedule_label()
			) );
		}

		self::redirect_msg( 'Versandtermin gespeichert: ' . self::schedule_label() . '.' );
	}

	/** ---------- Hero-Karte: Test-Versand ---------- */

	/** EIN Formular – Test-Modus + Testadresse (persistent) + Soforttest */
	private static function test_box() {
		$test    = self::get_test();
		$address = $test['address'] ?: wp_get_current_user()->user_email;

		ob_start();
		?>
		<div class="bi-card bi-card--test">
			<h2>Test-Versand</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bi-card__form">
				<input type="hidden" name="action" value="bi_save_test">
				<?php wp_nonce_field( 'bi_save_test' ); ?>

				<div class="bi-card__row">
					<label><input type="checkbox" name="test_enabled" value="1" <?php checked( ! empty( $test['enabled'] ) ); ?>>
						<strong>Test-Modus aktiv</strong></label>
					<p class="description">Solange aktiv, gehen <em>alle</em> Benachrichtigungen (auch bei echten Anmeldungen)
						ausschließlich an die Testadresse statt an echte Empfänger; der Betreff bekommt „[TEST]" vorangestellt.
						Wöchentliche Benachrichtigungen landen weiterhin erst in der Warteschlange – nur eben mit der
						Testadresse als Empfänger.</p>
				</div>

				<div class="bi-card__row">
					<label class="bi-card__label" for="bi_test_address">Testadresse</label>
					<input type="email" id="bi_test_address" name="test_address" value="<?php echo esc_attr( $address ); ?>" class="regular-text" placeholder="test@example.de">
				</div>

				<div class="bi-card__actions">
					<button type="submit" name="bi_do" value="save" class="button button-secondary">Speichern</button>
					<button type="submit" name="bi_do" value="send" class="button button-primary">Speichern &amp; Testmail senden</button>
				</div>
				<p class="description">„Testmail senden" verschickt zu allen <strong>aktiven</strong> Benachrichtigungen je eine
					Beispiel-Mail (mit Testdaten, Bedingungen werden ignoriert) an die gespeicherte Testadresse – auch zu den
					wöchentlichen, damit du Betreff und Text sofort siehst. Wie die Sammelmail aussieht, zeigt
					„Warteschlange jetzt versenden".</p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/** ---------- Hero-Karte: Darstellung ---------- */

	private static function format_box() {
		ob_start();
		?>
		<div class="bi-card bi-card--format">
			<h2>Darstellung</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bi-card__form">
				<input type="hidden" name="action" value="bi_save_format">
				<?php wp_nonce_field( 'bi_save_format' ); ?>

				<div class="bi-card__row">
					<label><input type="checkbox" name="mail_format_html" value="1" <?php checked( self::html_enabled() ); ?>>
						<strong>Gestaltete Mails senden (HTML)</strong></label>
					<p class="description">Jede Mail geht dann in zwei Fassungen raus: gestaltet als HTML und zusätzlich als
						reiner Text. Mailprogramme, die kein HTML anzeigen (oder es abschalten), nehmen automatisch die
						Textfassung – es geht also nichts verloren. Ohne diese Option wird nur die Textfassung verschickt;
						die Steuerzeichen werden auch dann entfernt.</p>
				</div>

				<div class="bi-card__actions">
					<button type="submit" class="button button-secondary">Darstellung speichern</button>
				</div>
				<p class="description">Aktuell: <strong><?php echo self::html_enabled() ? 'HTML mit Text-Fallback' : 'nur Text'; ?></strong>.</p>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function save_test() {
		if ( ! current_user_can( BI_CAP ) ) {
			wp_die( 'Keine Berechtigung.' );
		}
		check_admin_referer( 'bi_save_test' );

		$opt = array(
			'enabled' => ! empty( $_POST['test_enabled'] ) ? 1 : 0,
			'address' => sanitize_email( wp_unslash( $_POST['test_address'] ?? '' ) ),
		);
		update_option( self::TEST_OPTION, $opt );

		$do = sanitize_text_field( wp_unslash( $_POST['bi_do'] ?? 'save' ) );

		if ( 'send' === $do ) {
			if ( ! is_email( $opt['address'] ) ) {
				self::redirect_msg( 'Bitte zuerst eine gültige Testadresse eintragen.' );
			}
			$sent = self::dispatch( self::sample_submission( $opt['address'] ), $opt['address'] );
			self::redirect_msg( sprintf(
				'%d Testmail(s) an %s gesendet (Posteingang/Spam prüfen; bei 0 → SMTP/Mailversand prüfen). Test-Modus: %s.',
				$sent,
				$opt['address'],
				$opt['enabled'] ? 'AKTIV' : 'inaktiv'
			) );
		}

		$msg = $opt['enabled']
			? ( is_email( $opt['address'] )
				? 'Gespeichert. Test-Modus AKTIV – alle Mails gehen an ' . $opt['address'] . '.'
				: 'Test-Modus aktiviert, aber es fehlt eine gültige Testadresse!' )
			: 'Gespeichert. Test-Modus inaktiv.';
		self::redirect_msg( $msg );
	}

	/** Beispiel-Anmeldung mit Testdaten; nimmt das neueste Seminar für Seminar-Platzhalter */
	private static function sample_submission( $to ) {
		$latest = get_posts( array( 'post_type' => bi_seminar_post_types(), 'numberposts' => 1, 'fields' => 'ids', 'post_status' => 'publish' ) );
		$sid    = $latest ? (int) $latest[0] : 0;

		$data = array(
			'vorname'         => 'Max',
			'nachname'        => 'Mustermann',
			'strasse'         => 'Musterstraße 1',
			'plz'             => '01067',
			'ort'             => 'Dresden',
			'telefon'         => '0123 456789',
			'email'           => $to,
			'mobil'           => '0151 1234567',
			// Nichtmitglied mit Einwilligung: So zeigt der Soforttest auch das
			// ausgefüllte Einwilligungs-PDF, wenn eine Regel es anhängt.
			'mitglied'        => 'nein',
			'einwilligung'    => '1',
			'funktion'        => 'BR-Mitglied',
			'betrieb'         => 'Muster GmbH',
			'betrieb_strasse' => 'Werkstraße 2',
			'betrieb_plz'     => '01067',
			'betrieb_ort'     => 'Dresden',
			'betrieb_email'   => 'personal@muster-gmbh.de',
			'freistellung'    => 'Bildungsurlaub',
			'bemerkungen'     => 'Dies ist eine automatische Testanmeldung.',
		);

		return array(
			'seminar_id' => $sid,
			'post_type'  => $sid ? get_post_type( $sid ) : BI_CPT,
			'vorname'    => 'Max',
			'nachname'   => 'Mustermann',
			'email'      => $to,
			'telefon'    => '0123 456789',
			'betrieb'    => 'Muster GmbH',
			'plz'        => '01067', // betriebliche PLZ -> Geschäftsstellen-Lookup
			'nachricht'  => 'Dies ist eine automatische Testanmeldung.',
			'data'       => $data,
		);
	}

	/**
	 * Zurück zur Seite „Benachrichtigungen" mit Erfolgsmeldung.
	 *
	 * @param string $msg  Meldung.
	 * @param array  $args Zusätzliche Parameter, z. B. zurück in die Bearbeiten-Maske.
	 * @param string $warn Zusätzliche Warnung (gelber Kasten), leer = keine.
	 */
	private static function redirect_msg( $msg, $args = array(), $warn = '' ) {
		$args['bi_msg'] = rawurlencode( $msg );
		if ( '' !== $warn ) {
			$args['bi_warn'] = rawurlencode( $warn );
		}
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/** Meldungen aus der URL (nach einem Redirect) als Hinweiskästen. */
	private static function url_notices() {
		$msg  = isset( $_GET['bi_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['bi_msg'] ) ) : '';
		$warn = isset( $_GET['bi_warn'] ) ? sanitize_text_field( wp_unslash( $_GET['bi_warn'] ) ) : '';
		$html = '';
		if ( '' !== $msg ) {
			$html .= '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		if ( '' !== $warn ) {
			$html .= '<div class="notice notice-warning"><p>' . esc_html( $warn ) . '</p></div>';
		}
		return $html;
	}
}
