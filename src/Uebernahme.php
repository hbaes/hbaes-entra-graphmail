<?php
/**
 * Einmalige Übernahme der Maildaten aus Sync for Microsoft Entra ID (bis 2.x war der Mailversand dort enthalten).
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kopiert Mail-Einstellungen (samt verschlüsseltem SMTP-Passwort) und Mail-Protokoll mit den nicht zugestellten Mails
 * und entfernt danach die alten Daten. Version 3.0.0 von Sync for Microsoft Entra ID lässt sie bis dahin unberührt.
 */
final class Uebernahme {

	/** Merker: Version, mit der die Übernahme zuletzt gelaufen ist. */
	public const OPTION = 'hbaes_entra_graphmail_uebernommen';

	/** Sperre gegen gleichzeitige Läufe (sonst stünden Protokolleinträge doppelt). */
	public const SPERRE = 'hbaes_entra_graphmail_uebernahme_sperre';

	/** Option von Sync for Microsoft Entra ID. */
	public const ALT_OPTION = 'hbaes_entrasync_einstellungen';

	/** Alte Mail-Protokolle (ohne Präfix), aus 2.x und aus 1.x („Azure-Sync“). */
	public const ALT_TABELLEN = array( 'hbaes_entrasync_mail_protokoll', 'hbaes_azuresync_mail_protokoll' );

	/** Alter Cron der automatischen Wiederholung. */
	public const ALT_CRON = 'hbaes_entrasync_mail_wiederholen';

	/** Präfixe der Mail-Einstellungen in der alten Option. */
	private const PRAEFIXE = array( 'mail_', 'smtp_' );

	/**
	 * Konstruktor. Die Namen sind nur für Tests einstellbar.
	 *
	 * @param MailProtokoll $mailprotokoll Mail-Protokoll.
	 * @param string        $alt_option    Alte Option.
	 * @param string[]      $alt_tabellen  Alte Tabellen ohne Präfix.
	 * @param string        $neu_option    Neue Option.
	 * @param string        $merker        Option für den Merker.
	 */
	public function __construct(
		private readonly MailProtokoll $mailprotokoll,
		private readonly string $alt_option = self::ALT_OPTION,
		private readonly array $alt_tabellen = self::ALT_TABELLEN,
		private readonly string $neu_option = Einstellungen::OPTION,
		private readonly string $merker = self::OPTION
	) {}

	/**
	 * Führt die Übernahme aus, wenn es alte Maildaten gibt (plugins_loaded, Aktivierung).
	 *
	 * Ist sie schon gelaufen, wird nur bei aktivem Sync for Microsoft Entra ID weiter geprüft: Dessen Migration kann
	 * Maildaten aus 1.x auch später noch bereitstellen, und seine Option ist dann ohnehin geladen.
	 *
	 * @return void
	 */
	public function bei_bedarf(): void {
		if ( Plugin::entrasync_sendet() ) {
			return;
		}
		$gelaufen = (bool) get_option( $this->merker );
		if ( $gelaufen && ( ! defined( 'HBAES_ENTRASYNC_VERSION' ) || ! $this->alte_werte() ) ) {
			return;
		}
		$this->ausfuehren();
	}

	/**
	 * Übernimmt alle alten Maildaten. Ohne alte Daten passiert nichts.
	 *
	 * Reihenfolge: zuerst das Protokoll, zuletzt die alten Einstellungen entfernen. Bricht ein Lauf ab, sind sie noch da
	 * und der nächste Aufruf versucht es erneut.
	 *
	 * @return array{einstellungen: int, zeilen: int, fertig: bool} Übernommene Einstellungen und Protokolleinträge.
	 */
	public function ausfuehren(): array {
		$ergebnis = array(
			'einstellungen' => 0,
			'zeilen'        => 0,
			'fertig'        => false,
		);
		if ( ! $this->sperren() ) {
			return $ergebnis;
		}
		try {
			foreach ( $this->alt_tabellen as $tabelle ) {
				$zeilen = $this->protokoll( $tabelle );
				if ( null === $zeilen ) {
					return $ergebnis;
				}
				$ergebnis['zeilen'] += $zeilen;
			}
			$anzahl = $this->einstellungen();
			if ( null === $anzahl ) {
				return $ergebnis;
			}
			$ergebnis['einstellungen'] = $anzahl;
			$ergebnis['fertig']        = true;
			wp_clear_scheduled_hook( self::ALT_CRON );
			update_option( $this->merker, HBAES_ENTRA_GRAPHMAIL_VERSION, false );
		} finally {
			delete_option( self::SPERRE );
		}
		if ( $ergebnis['zeilen'] > 0 ) {
			Plugin::instanz()->mailversand->wiederholung_planen();
		}
		return $ergebnis;
	}

	/**
	 * Mail-Einstellungen in der alten Option.
	 *
	 * @return array<string, mixed>
	 */
	private function alte_werte(): array {
		return array_filter(
			(array) get_option( $this->alt_option, array() ),
			static function ( $schluessel ): bool {
				foreach ( self::PRAEFIXE as $praefix ) {
					if ( str_starts_with( (string) $schluessel, $praefix ) ) {
						return true;
					}
				}
				return false;
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Kopiert die Mail-Einstellungen und entfernt sie aus der alten Option. Ist hier schon ein Absender eingetragen,
	 * gelten die eigenen Einstellungen.
	 *
	 * @return int|null Übernommene Einstellungen, null wenn sie nicht gespeichert werden konnten (alte bleiben dann).
	 */
	private function einstellungen(): ?int {
		$alt = $this->alte_werte();
		if ( ! $alt ) {
			return 0;
		}
		$neu    = get_option( $this->neu_option, array() );
		$neu    = is_array( $neu ) ? $neu : array();
		$anzahl = 0;
		if ( '' === (string) ( $neu['mail_absender'] ?? '' ) ) {
			$werte  = array_intersect_key( $alt, array_flip( Einstellungen::TABS['mail'] ) );
			$anzahl = count( $werte );
			$neu    = array_merge( $neu, $werte );
			// Neu angelegt wird sie ohne Autoload.
			if ( ! add_option( $this->neu_option, $neu, '', false ) ) {
				update_option( $this->neu_option, $neu, false );
			}
			$gespeichert = (array) get_option( $this->neu_option, array() );
			foreach ( $werte as $schluessel => $wert ) {
				if ( ( $gespeichert[ $schluessel ] ?? null ) !== $wert ) {
					return null;
				}
			}
		}
		update_option( $this->alt_option, array_diff_key( (array) get_option( $this->alt_option, array() ), $alt ), false );
		return $anzahl;
	}

	/**
	 * Kopiert ein altes Mail-Protokoll (auch verschlüsselte Inhalte nicht zugestellter Mails) und löscht die alte Tabelle.
	 *
	 * @param string $tabelle Alte Tabelle ohne Präfix.
	 * @return int|null Übernommene Einträge, null bei Fehlern (die alte Tabelle bleibt dann stehen).
	 */
	private function protokoll( string $tabelle ): ?int {
		global $wpdb;
		$alt = $wpdb->prefix . $tabelle;
		$neu = MailProtokoll::tabelle();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- einmalige Übernahme.
		if ( $alt !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $alt ) ) ) ) {
			return 0;
		}
		$this->mailprotokoll->tabelle_anlegen();
		$spalten = array_values(
			array_diff(
				array_intersect(
					$wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $alt ) ),
					$wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $neu ) )
				),
				array( 'id' )
			)
		);
		if ( ! $spalten ) {
			return null;
		}
		$anzahl = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $alt ) );
		if ( $anzahl > 0 ) {
			$liste  = implode( ', ', array_fill( 0, count( $spalten ), '%i' ) );
			$vorher = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu ) );
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $liste besteht nur aus %i-Platzhaltern.
				$wpdb->prepare( "INSERT INTO %i ({$liste}) SELECT {$liste} FROM %i ORDER BY id", array_merge( array( $neu ), $spalten, $spalten, array( $alt ) ) )
			);
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu ) ) < $vorher + $anzahl ) {
				return null;
			}
		}
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $alt ) );
		// phpcs:enable
		return $anzahl;
	}

	/**
	 * Setzt die Sperre (atomar über add_option()). Nach fünf Minuten gilt sie als verwaist.
	 *
	 * @return bool Ob dieser Lauf die Sperre hat.
	 */
	private function sperren(): bool {
		if ( add_option( self::SPERRE, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::SPERRE ) < 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		delete_option( self::SPERRE );
		return add_option( self::SPERRE, time(), '', false );
	}
}
