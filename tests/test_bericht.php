<?php
/**
 * Schnittstelle zu Sync for Microsoft Entra ID: Mails für die Zusammenfassung (Filter) und Auslöser (Action).
 *
 * @package HbaesEntraGraphmail
 */

use Hbaes\EntraGraphmail\GraphMailer;
use Hbaes\EntraGraphmail\MailProtokoll;
use Hbaes\EntraGraphmail\Plugin;

require __DIR__ . '/bootstrap.php';

$protokoll = Plugin::instanz()->mailprotokoll;
$von       = strtotime( '2001-03-05 00:00:00 UTC' );

/**
 * Eintrag mit Zeitpunkt im Testzeitraum.
 *
 * @param string $zeitpunkt Zeitpunkt (UTC).
 * @param string $ausloeser Auslöser.
 * @param string $status    Status.
 * @return void
 */
function az_eintrag( string $zeitpunkt, string $ausloeser, string $status ): void {
	global $wpdb;
	$id = Plugin::instanz()->mailprotokoll->schreiben(
		array(
			'ausloeser'  => $ausloeser,
			'status'     => $status,
			'absender'   => 'aztest-postfach@example.test',
			'empfaenger' => 'aztest_a@example.test',
			'betreff'    => 'AZTEST ' . $zeitpunkt,
			'meldung'    => MailProtokoll::FEHLER === $status ? 'Graph-Fehler 404' : '',
		)
	);
	$wpdb->update( MailProtokoll::tabelle(), array( 'zeitpunkt' => $zeitpunkt ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
az_eintrag( '2001-03-05 01:00:00', 'wp_mail', MailProtokoll::GESENDET );
az_eintrag( '2001-03-05 02:00:00', 'wp_mail', MailProtokoll::FEHLER );
az_eintrag( '2001-03-05 03:00:00', 'bericht', MailProtokoll::GESENDET );
az_eintrag( '2001-03-06 00:00:00', 'wp_mail', MailProtokoll::GESENDET );

$daten = apply_filters( 'hbaes_entrasync_bericht_mails', null, $von, $von + DAY_IN_SECONDS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Schnittstelle des Schwester-Plugins.
az_pruefen( 1 === $daten['gesendet'] && 1 === count( $daten['gescheitert'] ), 'Filter: Mails des Zeitraums ohne Zusammenfassungen' );
az_pruefen( strtotime( '2001-03-05 02:00:00 UTC' ) === $daten['gescheitert'][0]['zeitpunkt'] && 'Graph-Fehler 404' === $daten['gescheitert'][0]['meldung'] && ! isset( $daten['gescheitert'][0]['inhalt'] ), 'Gescheiterte Mail mit Zeitpunkt und Fehler, ohne Inhalt' );

// Auslöser per Action. Ein Schutz mit Priorität 20 verhindert jeden echten Versand ohne GraphMailer.
remove_filter( 'pre_wp_mail', '__return_true', 5 );
add_filter( 'pre_wp_mail', static fn( $vorher ) => $GLOBALS['phpmailer'] instanceof GraphMailer ? $vorher : true, 20 );
$GLOBALS['az_einstellungen']['mail_aktiv']    = true;
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';
do_action( 'hbaes_entra_graphmail_ausloeser', 'bericht' );
wp_mail( 'aztest_a@example.test', 'AZTEST Bericht', 'Text' );
az_pruefen( 'bericht' === ( $protokoll->letzte( 1 )[0]->ausloeser ?? '' ), 'Action setzt den Auslöser' );
do_action( 'hbaes_entra_graphmail_ausloeser', '' );
wp_mail( 'aztest_a@example.test', 'AZTEST normal', 'Text' );
az_pruefen( 'wp_mail' === ( $protokoll->letzte( 1 )[0]->ausloeser ?? '' ), 'Leerer Wert setzt ihn zurück' );
$GLOBALS['az_einstellungen']['mail_aktiv'] = false;
