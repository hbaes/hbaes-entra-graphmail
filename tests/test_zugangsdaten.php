<?php
/**
 * Zugangsdaten: eigene vor denen von Sync for Microsoft Entra ID, Bereinigung, Verschlüsselung des Secrets.
 *
 * @package HbaesEntraGraphmail
 */

use Hbaes\EntraGraphmail\Admin\Hinweise;
use Hbaes\EntraGraphmail\Einstellungen;
use Hbaes\EntraGraphmail\Plugin;
use Hbaes\EntraGraphmail\Tresor;

require __DIR__ . '/bootstrap.php';

$einstellungen = Plugin::instanz()->einstellungen;

// Zugangsdaten von Sync for Microsoft Entra ID nur aus dem Test, unabhängig davon, ob es aktiv ist.
$GLOBALS['az_fremde'] = null;
add_filter( 'hbaes_entra_graphmail_entrasync_zugangsdaten', static fn() => $GLOBALS['az_fremde'], PHP_INT_MAX );

$eigenes_secret = Einstellungen::secret_aus_konstante();
az_pruefen( 'eigene' === $einstellungen->herkunft() && 'aztest-mandant' === $einstellungen->mandant_id() && 'aztest-client' === $einstellungen->client_id(), 'Eigene Zugangsdaten' );
az_pruefen( $eigenes_secret || 'aztest-secret' === $einstellungen->client_secret(), 'Eigenes Secret wird entschlüsselt' );

$GLOBALS['az_fremde'] = array(
	'mandant_id'    => 'sync-mandant',
	'client_id'     => 'sync-client',
	'client_secret' => 'sync-secret',
);
az_pruefen( 'eigene' === $einstellungen->herkunft(), 'Eigene haben Vorrang' );

$GLOBALS['az_einstellungen']['client_id'] = '';
az_pruefen( 'entrasync' === $einstellungen->herkunft() && 'sync-mandant' === $einstellungen->mandant_id() && 'sync-secret' === $einstellungen->client_secret(), 'Eigene unvollständig: alle Werte von Sync for Microsoft Entra ID, nie gemischt' );

// Das Token wird mit diesen Zugangsdaten geholt.
$graph = Plugin::instanz()->graph;
delete_transient( $graph->token_schluessel() );
$graph->mail_senden( 'aztest-postfach@example.test', array( 'subject' => 'AZTEST' ), false );
az_pruefen( 'sync-client' === ( $GLOBALS['az_token']['client_id'] ?? '' ) && str_contains( (string) $GLOBALS['az_token']['url'], '/sync-mandant/' ), 'Token mit den Zugangsdaten von Sync for Microsoft Entra ID' );
delete_transient( $graph->token_schluessel() );

$GLOBALS['az_fremde']['client_secret'] = '';
az_pruefen( '' === $einstellungen->herkunft() && ! $einstellungen->vollstaendig(), 'Beide unvollständig: keine Zugangsdaten' );
$GLOBALS['az_fremde'] = null;
az_pruefen( ! $einstellungen->vollstaendig(), 'Ohne Sync for Microsoft Entra ID und ohne eigene: unvollständig' );

// Hinweis im Backend.
$GLOBALS['az_einstellungen']['mail_aktiv']    = true;
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';
$hinweise                                     = new Hinweise( $einstellungen, Plugin::instanz()->mailversand );
az_pruefen( str_contains( $hinweise->text(), 'über den Server' ), 'Eingeschaltet ohne Zugangsdaten: Hinweis' );
$GLOBALS['az_einstellungen']['client_id'] = 'aztest-client';
az_pruefen( '' === $hinweise->text(), 'Vollständig: kein Hinweis' );

// Bereinigung.
$w = $einstellungen->bereinigen(
	array(
		'_tab'          => 'verbindung',
		'mandant_id'    => ' contoso.onmicrosoft.com ',
		'client_id'     => 'kaputt',
		'client_secret' => 'neues-secret',
		'mail_aktiv'    => '',
	)
);
az_pruefen( 'contoso.onmicrosoft.com' === $w['mandant_id'] && '' === $w['client_id'], 'Bereinigung: Mandant und Client-ID' );
az_pruefen( ! str_contains( $w['client_secret'], 'neues-secret' ) && 'neues-secret' === Tresor::entschluesseln( $w['client_secret'] ), 'Secret wird nur verschlüsselt gespeichert' );
az_pruefen( true === $w['mail_aktiv'] && 'aztest-postfach@example.test' === $w['mail_absender'], 'Anderer Tab bleibt unverändert' );
$w = $einstellungen->bereinigen( array( '_tab' => 'verbindung' ) );
az_pruefen( $GLOBALS['az_einstellungen']['client_secret'] === $w['client_secret'], 'Leeres Secret-Feld behält den Wert' );
$w = $einstellungen->bereinigen(
	array(
		'_tab'                   => 'verbindung',
		'client_secret_loeschen' => '1',
	)
);
az_pruefen( '' === $w['client_secret'], 'Secret löschen' );
$unlesbar = substr_replace( Tresor::verschluesseln( 'x' ), 'AAAA', 10, 4 );
az_pruefen( null === Tresor::entschluesseln( $unlesbar ) && Tresor::ist_verschluesselt( $unlesbar ) && ! Tresor::ist_verschluesselt( 'v1:passwort' ), 'Verschlüsseltes Format wird auch mit falschem Schlüssel erkannt' );
