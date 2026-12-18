<?php
/**
 * Einstiegspunkt: baut die Dienste und registriert alle Hooks.
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton mit den gemeinsam genutzten Diensten.
 */
final class Plugin {

	/** Täglicher Cron: Mail-Protokoll aufräumen, Wiederholungen nachplanen, Ablauf des Secrets prüfen. */
	public const AUFRAEUMEN_HOOK = 'hbaes_entra_graphmail_aufraeumen';

	/** Ab dieser Version verschickt Sync for Microsoft Entra ID selbst keine Mails mehr über Graph. */
	public const ENTRASYNC_OHNE_MAIL = '3.0.0';

	/**
	 * Einzige Instanz.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instanz = null;

	/**
	 * Zugriff auf die Einstellungen.
	 *
	 * @var Einstellungen
	 */
	public readonly Einstellungen $einstellungen;

	/**
	 * Client für Microsoft Graph.
	 *
	 * @var GraphClient
	 */
	public readonly GraphClient $graph;

	/**
	 * Mail-Protokoll (eigene Tabelle).
	 *
	 * @var MailProtokoll
	 */
	public readonly MailProtokoll $mailprotokoll;

	/**
	 * SMTP als Ausweichweg.
	 *
	 * @var SmtpVersand
	 */
	public readonly SmtpVersand $smtp;

	/**
	 * E-Mail-Versand über Microsoft Graph.
	 *
	 * @var Mailversand
	 */
	public readonly Mailversand $mailversand;

	/**
	 * Ablauf des Client-Secrets mit Warnung und Erinnerung.
	 *
	 * @var SecretAblauf
	 */
	public readonly SecretAblauf $secretablauf;

	/**
	 * E-Mail-Adressen des Mandanten für die Auswahl des Absenderpostfachs.
	 *
	 * @var Postfaecher
	 */
	public readonly Postfaecher $postfaecher;

	/**
	 * Übernahme der Maildaten aus Sync for Microsoft Entra ID 2.x.
	 *
	 * @var Uebernahme
	 */
	public readonly Uebernahme $uebernahme;

	/**
	 * Erzeugt die Dienste (keine Hooks, keine Datenbankzugriffe).
	 */
	private function __construct() {
		$this->einstellungen = new Einstellungen();
		$this->graph         = new GraphClient( $this->einstellungen );
		$this->mailprotokoll = new MailProtokoll();
		$this->smtp          = new SmtpVersand( $this->einstellungen );
		$this->mailversand   = new Mailversand( $this->einstellungen, $this->graph, $this->mailprotokoll, $this->smtp );
		$this->secretablauf  = new SecretAblauf( $this->einstellungen, $this->graph );
		$this->postfaecher   = new Postfaecher( $this->einstellungen, $this->graph );
		$this->uebernahme    = new Uebernahme( $this->mailprotokoll );
	}

	/**
	 * Liefert die einzige Instanz.
	 *
	 * @return self
	 */
	public static function instanz(): self {
		return self::$instanz ??= new self();
	}

	/**
	 * Registriert alle Hooks.
	 *
	 * @return void
	 */
	public function starten(): void {
		// Der Aktivierungs-Hook läuft bei Updates nicht, deshalb das Schema hier nachziehen.
		add_action( 'plugins_loaded', array( $this->mailprotokoll, 'schema_aktualisieren' ) );
		// Erst jetzt ist bekannt, ob eine ältere Version von Sync for Microsoft Entra ID selbst über Graph sendet.
		add_action( 'plugins_loaded', array( $this, 'versand_registrieren' ), 0 );
		// Nach der Migration von Sync for Microsoft Entra ID (Priorität 5, Daten aus 1.x).
		add_action( 'plugins_loaded', array( $this->uebernahme, 'bei_bedarf' ), 20 );

		add_action( self::AUFRAEUMEN_HOOK, array( $this->mailprotokoll, 'aufraeumen' ) );
		add_action( 'init', array( $this, 'aufraeumen_planen' ) );
		$this->secretablauf->registrieren();
		add_filter( 'hbaes_entrasync_bericht_mails', array( $this->mailprotokoll, 'zusammenfassung' ), 10, 3 );

		// Übersetzungen aus languages/ lädt WordPress ab 6.8 selbst über „Domain Path“ im Plugin-Header (Quellsprache ist Deutsch).

		if ( is_admin() ) {
			( new Admin\Einstellungsseite( $this->einstellungen, $this->mailversand, $this->mailprotokoll, $this->smtp, $this->secretablauf, $this->postfaecher ) )->registrieren();
			( new Admin\Hinweise( $this->einstellungen, $this->mailversand ) )->registrieren();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'graphmail', new Cli( $this->einstellungen, $this->mailversand, $this->mailprotokoll, $this->smtp, $this->secretablauf ) );
		}
	}

	/**
	 * Hängt den Versand ein (plugins_loaded), außer Sync for Microsoft Entra ID 2.x ist noch aktiv: Es sendet dann
	 * selbst, und beide würden sich an wp_mail() in die Quere kommen.
	 *
	 * @return void
	 */
	public function versand_registrieren(): void {
		if ( self::entrasync_sendet() ) {
			return;
		}
		$this->mailversand->registrieren();
		add_action( self::AUFRAEUMEN_HOOK, array( $this->mailversand, 'wiederholung_planen' ), 20 );
	}

	/**
	 * Ob eine Version von Sync for Microsoft Entra ID aktiv ist, die selbst über Graph sendet (vor 3.0.0).
	 *
	 * @return bool
	 */
	public static function entrasync_sendet(): bool {
		return defined( 'HBAES_ENTRASYNC_VERSION' ) && version_compare( (string) constant( 'HBAES_ENTRASYNC_VERSION' ), self::ENTRASYNC_OHNE_MAIL, '<' );
	}

	/**
	 * Aktivierung: Tabelle und Option (ohne Autoload) anlegen, Maildaten übernehmen, Crons planen.
	 *
	 * @return void
	 */
	public function aktivieren(): void {
		$this->mailprotokoll->tabelle_anlegen();
		$this->uebernahme->bei_bedarf();
		add_option( Einstellungen::OPTION, array(), '', false );
		$this->aufraeumen_planen();
		$this->mailversand->wiederholung_planen();
	}

	/**
	 * Deaktivierung: Crons entfernen (Daten bleiben erhalten).
	 *
	 * @return void
	 */
	public function deaktivieren(): void {
		wp_clear_scheduled_hook( self::AUFRAEUMEN_HOOK );
		wp_clear_scheduled_hook( Mailversand::WIEDERHOLEN_HOOK );
	}

	/**
	 * Plant das tägliche Aufräumen, falls es noch nicht geplant ist.
	 *
	 * @return void
	 */
	public function aufraeumen_planen(): void {
		if ( ! wp_next_scheduled( self::AUFRAEUMEN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::AUFRAEUMEN_HOOK );
		}
	}

	/**
	 * Deinstallation: Crons, Token, Tabelle und Optionen entfernen.
	 *
	 * @return void
	 */
	public function deinstallieren(): void {
		$this->deaktivieren();
		delete_transient( $this->graph->token_schluessel() );
		$this->secretablauf->zuruecksetzen();
		$this->postfaecher->zuruecksetzen();
		$this->mailprotokoll->tabelle_loeschen();
		delete_option( Einstellungen::OPTION );
		delete_option( MailProtokoll::OPTION_SCHEMA );
		delete_option( SecretAblauf::OPTION_ERINNERT );
		delete_option( Uebernahme::OPTION );
		delete_option( Uebernahme::SPERRE );
	}
}
