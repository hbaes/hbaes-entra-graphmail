<?php
/**
 * WP-CLI-Befehle (wp graphmail …).
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * E-Mail-Versand über Microsoft Graph.
 */
final class Cli {

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param Mailversand   $mailversand   Mailversand.
	 * @param MailProtokoll $mailprotokoll Mail-Protokoll.
	 * @param SmtpVersand   $smtp          SMTP als Ausweichweg.
	 * @param SecretAblauf  $secretablauf  Ablauf des Client-Secrets.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Mailversand $mailversand,
		private readonly MailProtokoll $mailprotokoll,
		private readonly SmtpVersand $smtp,
		private readonly SecretAblauf $secretablauf
	) {}

	/**
	 * Zeigt Zugangsdaten (ohne Secret), Versand, Wiederholung und SMTP-Ausweichweg.
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function status( array $args, array $assoc ): void {
		$werte    = $this->einstellungen->alle();
		$herkunft = array(
			'eigene'    => 'vollständig (eigene)',
			'entrasync' => 'vollständig (von Sync for Microsoft Entra ID)',
		);
		$naechst  = wp_next_scheduled( Mailversand::WIEDERHOLEN_HOOK );
		\WP_CLI::log( 'Zugangsdaten:      ' . ( $herkunft[ $this->einstellungen->herkunft() ] ?? 'unvollständig' ) );
		\WP_CLI::log( 'Secret läuft ab:   ' . $this->secret_ablauf_text() );
		\WP_CLI::log(
			'E-Mail über Graph: ' . ( $this->mailversand->aktiv()
				? 'an, als ' . $werte['mail_absender'] . ( $werte['mail_gesendete_speichern'] ? ', in Gesendete Elemente' : '' )
				: ( $werte['mail_aktiv'] ? 'eingeschaltet, aber unvollständig (Zugangsdaten bzw. Absenderpostfach)' : 'aus' ) )
		);
		if ( Plugin::entrasync_sendet() ) {
			\WP_CLI::warning( 'Sync for Microsoft Entra ID vor ' . Plugin::ENTRASYNC_OHNE_MAIL . ' ist aktiv und verschickt Mails noch selbst.' );
		}
		\WP_CLI::log( 'Wiederholung:      ' . ( $werte['mail_wiederholen'] ? 'bis zu ' . (int) $werte['mail_wiederholungen'] . ' Versuche im Abstand von ' . (int) $werte['mail_wiederholen_minuten'] . ' min' : 'aus' ) . ( $naechst ? ', nächste ' . wp_date( 'Y-m-d H:i:s', $naechst ) : '' ) );
		\WP_CLI::log( 'SMTP-Ausweichweg:  ' . ( $this->smtp->aktiv() ? $werte['smtp_host'] . ':' . (int) $werte['smtp_port'] . ' (' . $werte['smtp_verschluesselung'] . ( $werte['smtp_alle_zertifikate'] ? ', alle Zertifikate' : '' ) . '), als ' . $this->smtp->absender() : ( $werte['smtp_aktiv'] ? 'eingeschaltet, aber unvollständig (Server bzw. Absender)' : 'aus' ) ) );
		\WP_CLI::log( 'Nicht zugestellt:  ' . $this->mailprotokoll->anzahl_nicht_zugestellt() );
	}

	/**
	 * Ablauf des Client-Secrets für status: Datum, Resttage und Quelle bzw. warum er unbekannt ist.
	 *
	 * @return string
	 */
	private function secret_ablauf_text(): string {
		if ( ! $this->einstellungen->vollstaendig() ) {
			return '–';
		}
		$ablauf = $this->secretablauf->ablauf();
		if ( null === $ablauf ) {
			$stand = $this->secretablauf->stand( false );
			return 'unbekannt' . ( null !== $stand && '' !== $stand['fehler'] ? ' (' . $stand['fehler'] . ')' : ' (verwendetes Secret in Entra ID nicht gefunden)' );
		}
		return wp_date( 'Y-m-d', $ablauf['ende'] )
			. ( $ablauf['tage'] < 0 ? ' (abgelaufen' : ' (in ' . $ablauf['tage'] . ' Tagen' )
			. ', ' . ( 'graph' === $ablauf['quelle'] ? 'aus Entra ID' : 'von Hand eingetragen' ) . ')';
	}
	/**
	 * Sendet eine Testmail über Microsoft Graph bzw. direkt per SMTP.
	 *
	 * ## OPTIONS
	 *
	 * <an>
	 * : Empfängeradresse.
	 *
	 * [--smtp]
	 * : Direkt über den SMTP-Ausweichweg senden, ohne Graph.
	 *
	 * ## EXAMPLES
	 *
	 *     wp graphmail testmail ich@firma.de
	 *     wp graphmail testmail ich@firma.de --smtp
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function testmail( array $args, array $assoc ): void {
		$smtp     = ! empty( $assoc['smtp'] );
		$an       = (string) ( $args[0] ?? '' );
		$ergebnis = $smtp ? $this->mailversand->smtp_testmail( $an ) : $this->mailversand->testmail( $an );
		if ( true !== $ergebnis ) {
			\WP_CLI::error( $ergebnis );
		}
		\WP_CLI::success( ( $smtp ? 'SMTP-Testmail an ' : 'Testmail an ' ) . $an . ' gesendet.' );
	}

	/**
	 * Zeigt die letzten Einträge des Mail-Protokolls (ohne Inhalt).
	 *
	 * ## OPTIONS
	 *
	 * [--anzahl=<anzahl>]
	 * : Anzahl der Einträge.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Ausgabeformat.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp graphmail protokoll --anzahl=50
	 *
	 * @param array<int, string>   $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 * @return void
	 */
	public function protokoll( array $args, array $assoc ): void {
		$zeilen = array_map( static fn( $zeile ) => (array) $zeile, $this->mailprotokoll->letzte( (int) $assoc['anzahl'] ) );
		\WP_CLI\Utils\format_items(
			(string) $assoc['format'],
			$zeilen,
			array( 'id', 'zeitpunkt', 'ausloeser', 'status', 'verfahren', 'absender', 'empfaenger', 'betreff', 'anhaenge', 'groesse', 'dauer_ms', 'meldung' )
		);
	}
}
