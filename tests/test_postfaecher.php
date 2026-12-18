<?php
/**
 * Auswahlliste des Absenderpostfachs: Abfrage über Graph (gemockt, mit Folgeseiten), Filter, Cache, Höchstzahl,
 * Fehler ohne User.ReadBasic.All, Ausgabe als datalist.
 *
 * @package HbaesEntraGraphmail
 */

use Hbaes\EntraGraphmail\Admin\Einstellungsseite;
use Hbaes\EntraGraphmail\Plugin;

require __DIR__ . '/bootstrap.php';

$postfaecher = Plugin::instanz()->postfaecher;
$postfaecher->zuruecksetzen();

$GLOBALS['az_benutzer'] = array(
	array(
		'displayName' => 'AZTest Zentrale',
		'mail'        => 'aztest_Zentrale@example.test',
	),
	array(
		'displayName' => 'AZTest ohne Postfach',
		'mail'        => null,
	),
	array(
		'displayName' => 'AZTest Noreply',
		'mail'        => 'aztest_noreply@example.test',
	),
	array(
		'displayName' => 'AZTest <b>Info</b>',
		'mail'        => 'aztest_info@example.test',
	),
	array(
		'displayName' => 'AZTest doppelt',
		'mail'        => 'AZTEST_NOREPLY@example.test',
	),
	array(
		'displayName' => 'AZTest ungültig',
		'mail'        => 'kein-mail',
	),
	array(
		'displayName' => 'AZTest Buchhaltung',
		'mail'        => 'aztest_buchhaltung@example.test',
	),
);

// Abfrage mit Folgeseiten, nur gültige Adressen, klein, ohne Duplikate, sortiert.
$GLOBALS['az_anfragen'] = array();
$stand                  = $postfaecher->aktualisieren();
$mails                  = array_column( $stand['adressen'], 'mail' );
$seiten                 = count( preg_grep( '#/v1\.0/users\?#', $GLOBALS['az_anfragen'] ) );
az_pruefen( 3 === $seiten, 'Alle Folgeseiten geladen' );
az_pruefen( array( 'aztest_buchhaltung@example.test', 'aztest_info@example.test', 'aztest_noreply@example.test', 'aztest_zentrale@example.test' ) === $mails, 'Nur gültige Adressen, klein, ohne Duplikate, sortiert' );
az_pruefen( '' === $stand['fehler'] && true === $stand['vollstaendig'], 'Stand ohne Fehler und vollständig' );
az_pruefen( (bool) preg_grep( '#/v1\.0/users\?\$select=displayName,mail&#', $GLOBALS['az_anfragen'] ), 'Nur displayName und mail abgefragt' );

// Cache: kein neuer Aufruf, solange der Stand frisch ist.
$GLOBALS['az_anfragen'] = array();
$postfaecher->stand();
az_pruefen( array() === $GLOBALS['az_anfragen'], 'Gespeicherter Stand ohne neue Abfrage' );
$alt         = get_transient( $postfaecher->transient() );
$alt['zeit'] = time() - 2 * DAY_IN_SECONDS;
set_transient( $postfaecher->transient(), $alt, DAY_IN_SECONDS );
$postfaecher->stand();
az_pruefen( count( $GLOBALS['az_anfragen'] ) > 0, 'Veralteter Stand wird neu abgefragt' );
$GLOBALS['az_anfragen'] = array();
az_pruefen( null !== $postfaecher->stand( false ) && array() === $GLOBALS['az_anfragen'], 'stand( false ) fragt nie' );

// Höchstzahl: Abbruch nach der Seite, die sie erreicht.
$liste = Plugin::instanz()->graph->postfaecher_abrufen( 2 );
az_pruefen( 2 === count( $liste['adressen'] ) && false === $liste['vollstaendig'], 'Höchstzahl begrenzt die Liste' );

// Ohne Berechtigung: Fehlertext mit Hinweis auf User.ReadBasic.All, leere Liste.
$GLOBALS['az_fehler'] = array( '#/v1\.0/users\?#' => 403 );
$stand                = $postfaecher->aktualisieren();
az_pruefen( array() === $stand['adressen'] && str_contains( $stand['fehler'], 'User.ReadBasic.All' ), '403: Fehler mit Hinweis auf User.ReadBasic.All' );

// Seite: Feld mit datalist, Hinweis und Link, bei Fehler freie Eingabe mit Hinweis.
require_once ABSPATH . 'wp-admin/includes/admin.php';
$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
$seite = new Einstellungsseite( Plugin::instanz()->einstellungen, Plugin::instanz()->mailversand, Plugin::instanz()->mailprotokoll, Plugin::instanz()->smtp, Plugin::instanz()->secretablauf, $postfaecher );

/**
 * Rendert den Tab „E-Mail“.
 *
 * @param Einstellungsseite $seite Seite.
 * @return string
 */
function az_tab_mail( Einstellungsseite $seite ): string {
	$_GET['tab'] = 'mail';
	ob_start();
	$seite->anzeigen();
	return (string) ob_get_clean();
}

$html = az_tab_mail( $seite );
az_pruefen( str_contains( $html, 'Keine Auswahlliste' ) && str_contains( $html, 'User.ReadBasic.All' ), 'Seite: Hinweis ohne Berechtigung' );

$GLOBALS['az_fehler'] = array();
$postfaecher->aktualisieren();
$html = az_tab_mail( $seite );
az_pruefen( str_contains( $html, 'list="hbaes-entra-graphmail-postfaecher"' ) && str_contains( $html, '<datalist id="hbaes-entra-graphmail-postfaecher">' ), 'Seite: Feld mit datalist' );
az_pruefen( str_contains( $html, '<option value="aztest_noreply@example.test">AZTest Noreply</option>' ), 'Seite: Adresse mit Anzeigename' );
az_pruefen( str_contains( $html, 'AZTest &lt;b&gt;Info&lt;/b&gt;' ) && ! str_contains( $html, '<b>Info</b>' ), 'Seite: Anzeigename escaped' );
az_pruefen( str_contains( $html, '4 Adressen aus Entra ID' ) && str_contains( $html, 'hbaes_entra_graphmail_postfaecher' ), 'Seite: Anzahl und „Liste aktualisieren“' );

// Ohne vollständige Zugangsdaten: keine Abfrage, keine Liste.
$postfaecher->zuruecksetzen();
$client                                   = $GLOBALS['az_einstellungen']['client_id'];
$GLOBALS['az_einstellungen']['client_id'] = '';
add_filter( 'hbaes_entra_graphmail_entrasync_zugangsdaten', '__return_null', PHP_INT_MAX );
$GLOBALS['az_anfragen'] = array();
az_pruefen( null === $postfaecher->stand() && array() === $GLOBALS['az_anfragen'], 'Ohne Zugangsdaten keine Abfrage' );
remove_filter( 'hbaes_entra_graphmail_entrasync_zugangsdaten', '__return_null', PHP_INT_MAX );
$GLOBALS['az_einstellungen']['client_id'] = $client;

unset( $_GET['tab'] );
$postfaecher->zuruecksetzen();
delete_transient( Plugin::instanz()->graph->token_schluessel() );
wp_set_current_user( 0 );
