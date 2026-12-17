<?php
/**
 * Drosselung beim Versand: 429 und 503 wiederholen, 504 nie (doppelte Mails), Abbruch statt langem Warten.
 *
 * @package HbaesEntraGraphmail
 */

use Hbaes\EntraGraphmail\GraphFehler;
use Hbaes\EntraGraphmail\Plugin;

require __DIR__ . '/bootstrap.php';

/**
 * Sendet eine Mail über den Mock, vorher antwortet er mit den angegebenen Fehlern.
 *
 * @param array $drosseln Vorgeschaltete Antworten.
 * @return GraphFehler|null
 */
function az_senden( array $drosseln ): ?GraphFehler {
	$GLOBALS['az_drosseln'] = $drosseln;
	$GLOBALS['az_warten']   = array();
	$GLOBALS['az_anfragen'] = array();
	$GLOBALS['az_mails']    = array();
	$graph                  = Plugin::instanz()->graph;
	$graph->wartezeit_zuruecksetzen();
	try {
		$graph->mail_senden( 'aztest-postfach@example.test', array( 'subject' => 'AZTEST' ), false );
	} catch ( GraphFehler $e ) {
		return $e;
	}
	return null;
}

/**
 * Anzahl der Anfragen an Graph (ohne Token).
 *
 * @return int
 */
function az_graph_anfragen(): int {
	return count( array_filter( $GLOBALS['az_anfragen'], static fn( $a ) => str_starts_with( $a, 'https://graph.microsoft.com/' ) ) );
}

$fehler = az_senden( array( array( 429, '2' ), array( 503, '' ) ) );
az_pruefen( null === $fehler && 1 === count( $GLOBALS['az_mails'] ) && 3 === az_graph_anfragen(), '429 und 503 wiederholt, Mail genau einmal gesendet' );
az_pruefen( array( 2, 4 ) === $GLOBALS['az_warten'], 'Wartezeiten: Retry-After, sonst 2, 4, 8 Sekunden' );

$fehler = az_senden( array( array( 504, '' ) ) );
az_pruefen( $fehler && 504 === $fehler->getCode() && 1 === az_graph_anfragen() && ! $GLOBALS['az_mails'], '504 wird nicht wiederholt (keine doppelte Mail)' );

$fehler = az_senden( array( array( 429, '120' ) ) );
az_pruefen( $fehler && 120 === $fehler->wiederholen_nach() && ! $GLOBALS['az_warten'] && 1 === az_graph_anfragen(), 'Retry-After 120: Abbruch ohne Warten' );

$budget = static fn(): int => 10;
add_filter( 'hbaes_entra_graphmail_drosselung_budget', $budget );
$fehler = az_senden( array( array( 429, '7' ), array( 429, '7' ) ) );
remove_filter( 'hbaes_entra_graphmail_drosselung_budget', $budget );
az_pruefen( $fehler && array( 7 ) === $GLOBALS['az_warten'] && 60 === $fehler->wiederholen_nach(), 'Budget erschöpft: Abbruch' );

$fehler = az_senden( array_fill( 0, 4, array( 429, '1' ) ) );
az_pruefen( $fehler && 4 === az_graph_anfragen() && str_contains( $fehler->getMessage(), 'nach 3 Wiederholungen' ), 'Nach 3 Wiederholungen: Fehler' );
