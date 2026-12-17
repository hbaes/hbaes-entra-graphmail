<?php
/**
 * Übernahme aus Sync for Microsoft Entra ID 2.x: Einstellungen und Mail-Protokoll.
 *
 * Arbeitet nur mit eigenen Optionen (aztest_…) und einer eigenen alten Tabelle, nie mit den echten Daten.
 *
 * @package HbaesEntraGraphmail
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Testtabelle.

use Hbaes\EntraGraphmail\MailProtokoll;
use Hbaes\EntraGraphmail\Plugin;
use Hbaes\EntraGraphmail\Tresor;
use Hbaes\EntraGraphmail\Uebernahme;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$alt_tab = $wpdb->prefix . 'aztest_alt_mail';
$neu_tab = MailProtokoll::tabelle();

/**
 * Entfernt Testoptionen und Testtabelle.
 *
 * @return void
 */
function az_uebernahme_aufraeumen(): void {
	global $wpdb;
	foreach ( array( 'aztest_alt', 'aztest_neu', 'aztest_merker' ) as $option ) {
		delete_option( $option );
	}
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'aztest_alt_mail' ) );
}
az_uebernahme_aufraeumen();
register_shutdown_function( 'az_uebernahme_aufraeumen' );

// Der Lauf entfernt den alten Cron der Wiederholung. Ein echter bekäme ihn danach zurück.
$alter_cron = (int) wp_next_scheduled( Uebernahme::ALT_CRON );
register_shutdown_function(
	static function () use ( $alter_cron ): void {
		if ( $alter_cron && ! wp_next_scheduled( Uebernahme::ALT_CRON ) ) {
			wp_schedule_single_event( $alter_cron, Uebernahme::ALT_CRON );
		}
	}
);

// --- Alte Daten ---
$passwort = Tresor::verschluesseln( 'smtp-geheim' );
$alt      = array(
	'mandant_id'     => 'bleibt',
	'bericht_an'     => array( 'x@example.test' ),
	'mail_aktiv'     => true,
	'mail_absender'  => 'aztest-postfach@example.test',
	'smtp_passwort'  => $passwort,
	'smtp_port'      => 465,
	'mail_unbekannt' => 'weg',
);
add_option( 'aztest_alt', $alt, '', false );
// Tabelle wie in 2.x, aber ohne die jüngste Spalte (Stand vor 1.20.0).
$wpdb->query(
	$wpdb->prepare(
		"CREATE TABLE %i (id INT NOT NULL AUTO_INCREMENT, zeitpunkt DATETIME NOT NULL, ausloeser VARCHAR(20) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT '', absender VARCHAR(190) NOT NULL DEFAULT '', empfaenger TEXT NULL, betreff VARCHAR(255) NOT NULL DEFAULT '', meldung TEXT NULL, inhalt LONGTEXT NULL, PRIMARY KEY (id))",
		$alt_tab
	)
);
$inhalt = Tresor::verschluesseln( 'Inhalt' );
foreach ( array( 'AZTEST eins', 'AZTEST zwei' ) as $i => $betreff ) {
	$wpdb->insert(
		$alt_tab,
		array(
			'zeitpunkt'  => gmdate( 'Y-m-d H:i:s' ),
			'ausloeser'  => 'wp_mail',
			'status'     => $i ? 'fehler' : 'gesendet',
			'absender'   => 'aztest-postfach@example.test',
			'empfaenger' => 'aztest_a@example.test',
			'betreff'    => $betreff,
			'inhalt'     => $i ? $inhalt : null,
		)
	);
}
$vorher = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu_tab ) );

$uebernahme = new Uebernahme( Plugin::instanz()->mailprotokoll, 'aztest_alt', array( 'aztest_fehlt', 'aztest_alt_mail' ), 'aztest_neu', 'aztest_merker' );

// --- Gesperrt: nichts passiert ---
add_option( Uebernahme::SPERRE, time(), '', false );
$e = $uebernahme->ausfuehren();
az_pruefen( ! $e['fertig'] && get_option( 'aztest_alt' ) === $alt, 'Läuft schon eine Übernahme: nichts geändert' );
delete_option( Uebernahme::SPERRE );

// --- Übernehmen ---
$e = $uebernahme->ausfuehren();
az_pruefen( $e['fertig'] && 2 === $e['zeilen'] && 4 === $e['einstellungen'], 'Übernahme: 2 Einträge, 4 Einstellungen (' . $e['zeilen'] . ', ' . $e['einstellungen'] . ')' );
$neu = (array) get_option( 'aztest_neu' );
az_pruefen( true === $neu['mail_aktiv'] && 465 === $neu['smtp_port'] && 'smtp-geheim' === Tresor::entschluesseln( (string) $neu['smtp_passwort'] ), 'Einstellungen und lesbares SMTP-Passwort' );
az_pruefen( ! isset( $neu['mandant_id'], $neu['mail_unbekannt'] ) && ! isset( $neu['bericht_an'] ), 'Nur Mail-Einstellungen, keine Zugangsdaten' );
az_pruefen(
	array(
		'mandant_id' => 'bleibt',
		'bericht_an' => array( 'x@example.test' ),
	) === get_option( 'aztest_alt' ),
	'Alte Option: nur Mail-Einstellungen entfernt'
);
az_pruefen( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu_tab ) ) === $vorher + 2, 'Einträge im neuen Protokoll' );
$z = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE betreff = %s', $neu_tab, 'AZTEST zwei' ) );
az_pruefen( $z && 'Inhalt' === Tresor::entschluesseln( (string) $z->inhalt ) && 0 === (int) $z->versuche, 'Nicht zugestellte Mail bleibt lesbar, fehlende Spalten mit Standardwert' );
az_pruefen( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $alt_tab ) ) ), 'Alte Tabelle gelöscht' );
az_pruefen( HBAES_ENTRA_GRAPHMAIL_VERSION === get_option( 'aztest_merker' ) && false === get_option( Uebernahme::SPERRE ), 'Merker gesetzt, Sperre gelöst' );

// --- Zweiter Lauf ---
$e = $uebernahme->ausfuehren();
az_pruefen( $e['fertig'] && 0 === $e['zeilen'] && 0 === $e['einstellungen'] && get_option( 'aztest_neu' ) === $neu, 'Zweiter Lauf ändert nichts' );

// --- Eigene Einstellungen gelten ---
update_option( 'aztest_alt', $alt, false );
update_option( 'aztest_neu', array( 'mail_absender' => 'eigen@example.test' ), false );
$e = $uebernahme->ausfuehren();
az_pruefen( array( 'mail_absender' => 'eigen@example.test' ) === get_option( 'aztest_neu' ) && ! isset( get_option( 'aztest_alt' )['mail_aktiv'] ), 'Eigener Absender vorhanden: eigene Einstellungen gelten, alte werden entfernt' );
