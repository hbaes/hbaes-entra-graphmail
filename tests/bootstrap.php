<?php
/**
 * Gemeinsamer Start aller Testskripte: Schutzabfrage, Graph-Mock, Sicherheitsnetz und Hilfsfunktionen.
 *
 * Ausführen nur über WP-CLI (`studio wp eval-file …` bzw. tests/alle-tests.ps1) und nur in einer lokalen oder
 * Entwicklungsumgebung. Es gibt keine echten Aufrufe an Microsoft: pre_http_request beantwortet Token- und
 * Graph-Anfragen. Die Einstellungen kommen per pre_option-Filter, die echte Option bleibt unangetastet. SMTP läuft nur
 * über den Filter hbaes_entra_graphmail_smtp_versand.
 *
 * Sicherheitsnetz beim Skriptende (auch nach Abbruch): löscht Einträge im Mail-Protokoll mit dem Testpostfach bzw.
 * aztest-Empfängern und das Test-Token, der Cron der Wiederholung bekommt seinen alten Stand. Nie mehr.
 *
 * @package HbaesEntraGraphmail
 */

use Hbaes\EntraGraphmail\MailProtokoll;
use Hbaes\EntraGraphmail\Mailversand;
use Hbaes\EntraGraphmail\Plugin;
use Hbaes\EntraGraphmail\Tresor;

// Nur im WordPress-Kontext über WP-CLI.
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	echo 'Abbruch: Die Tests laufen nur in einer lokalen oder Entwicklungsumgebung, nicht in „' . wp_get_environment_type() . '“.' . PHP_EOL;
	exit( 1 );
}

if ( ! class_exists( Plugin::class ) ) {
	echo 'Abbruch: Plugin hbaes-entra-graphmail ist nicht aktiv.' . PHP_EOL;
	exit( 1 );
}

if ( Plugin::entrasync_sendet() ) {
	echo 'Abbruch: Sync for Microsoft Entra ID vor 3.0.0 ist aktiv und sendet selbst.' . PHP_EOL;
	exit( 1 );
}

/**
 * Entfernt Testdaten aus dem Mail-Protokoll (Testpostfach bzw. aztest-Empfänger).
 *
 * @return void
 */
function az_testdaten_entfernen(): void {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE absender = %s OR empfaenger LIKE %s', MailProtokoll::tabelle(), 'aztest-postfach@example.test', '%' . $wpdb->esc_like( 'aztest_' ) . '%' )
	);
}
az_testdaten_entfernen();

$GLOBALS['az_http_code'] = 200;      // Für Fehlertests auf z. B. 500 setzen.
$GLOBALS['az_anfragen']  = array();  // Protokoll der gemockten URLs.
$GLOBALS['az_mails']     = array();  // Über den Graph-Mock gesendete Mails (postfach, methode, daten).
$GLOBALS['az_drosseln']  = array();  // Vorgeschaltete Antworten: je Eintrag array( code, Retry-After oder '' ), dann normal.
$GLOBALS['az_warten']    = array();  // Wartezeiten, die das Plugin vor Wiederholungen verlangt hat (Sekunden).
$GLOBALS['az_fehler']    = array();  // Regulärer Ausdruck => HTTP-Status für einzelne Graph-Adressen.
$GLOBALS['az_entwuerfe'] = array();  // Entwürfe im Mock-Postfach (Upload-Session): id => postfach, nachricht, anhaenge, gesendet, geloescht.
$GLOBALS['az_uploads']   = array();  // Upload-Sessions: URL => array( entwurf, name, size, empfangen, teile, token ).
$GLOBALS['az_secrets']   = array();  // Secrets der App-Registrierung wie von Graph (passwordCredentials).
$GLOBALS['az_benutzer']  = array();  // Benutzer des Mandanten wie von Graph (displayName, mail), je Seite 3 (GET /users).
$GLOBALS['az_token']     = array();  // Zuletzt an den Token-Endpunkt geschickte Daten samt URL.

// Vor Wiederholungen nie wirklich warten, nur merken.
add_filter(
	'hbaes_entra_graphmail_drosselung_wartezeit',
	static function ( int $sekunden ): int {
		$GLOBALS['az_warten'][] = $sekunden;
		return 0;
	}
);

// Testeinstellungen statt der echten Option.
$GLOBALS['az_einstellungen'] = array(
	'mandant_id'       => 'aztest-mandant',
	'client_id'        => 'aztest-client',
	'client_secret'    => Tresor::verschluesseln( 'aztest-secret' ),
	'mail_wiederholen' => false, // test_wiederholung.php schaltet sie ein.
	'smtp_aktiv'       => false,
);
add_filter( 'pre_option_hbaes_entra_graphmail_einstellungen', static fn() => $GLOBALS['az_einstellungen'] );

// Cron der Mail-Wiederholung: Stand merken, am Ende wiederherstellen (Tests planen ihn evtl. neu).
$GLOBALS['az_wiederholen_cron'] = (int) wp_next_scheduled( Mailversand::WIEDERHOLEN_HOOK );

// Keine E-Mails.
add_filter( 'pre_wp_mail', '__return_true', 5 );

// Graph-Mock.
add_filter(
	'pre_http_request',
	static function ( $vorher, array $argumente, string $url ) {
		$antwort = static fn( int $code, array|string $daten ) => array(
			'headers'  => array(),
			'body'     => is_string( $daten ) ? $daten : wp_json_encode( $daten ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		// Upload-Session (vorab berechtigte URL, ohne Token): Teile mit Content-Range.
		if ( str_starts_with( $url, 'https://aztest-upload.example.test/' ) ) {
			if ( ! isset( $GLOBALS['az_uploads'][ $url ] ) || 'PUT' !== ( $argumente['method'] ?? '' ) ) {
				return $antwort( 404, array( 'error' => array( 'message' => 'Upload unbekannt' ) ) );
			}
			$sitzung = &$GLOBALS['az_uploads'][ $url ];
			$bereich = (string) ( $argumente['headers']['Content-Range'] ?? '' );
			$teil    = (string) ( $argumente['body'] ?? '' );
			// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Vergleich zweier berechneter Werte.
			if ( ! preg_match( '/^bytes (\d+)-(\d+)\/(\d+)$/', $bereich, $b ) || (int) $b[1] !== $sitzung['empfangen'] || (int) $b[2] - (int) $b[1] + 1 !== strlen( $teil ) || (int) $b[3] !== $sitzung['size'] ) {
				return $antwort( 416, array( 'error' => array( 'message' => 'Content-Range passt nicht' ) ) );
			}
			$sitzung['empfangen'] += strlen( $teil );
			++$sitzung['teile'];
			$sitzung['token'] = $sitzung['token'] || isset( $argumente['headers']['Authorization'] );
			if ( $sitzung['empfangen'] < $sitzung['size'] ) {
				return $antwort( 200, array( 'nextExpectedRanges' => array( $sitzung['empfangen'] . '-' ) ) );
			}
			$GLOBALS['az_entwuerfe'][ $sitzung['entwurf'] ]['anhaenge'][] = array(
				'name'      => $sitzung['name'],
				'groesse'   => $sitzung['size'],
				'verfahren' => 'upload',
			);
			return $antwort( 201, '' );
		}
		if ( str_starts_with( $url, 'https://login.microsoftonline.com/' ) ) {
			$GLOBALS['az_token']      = array_merge( (array) ( $argumente['body'] ?? array() ), array( 'url' => $url ) );
			$GLOBALS['az_anfragen'][] = 'token';
			return $antwort(
				200,
				array(
					'access_token' => 'AZTEST-TOKEN',
					'expires_in'   => 3600,
				)
			);
		}
		if ( ! str_starts_with( $url, 'https://graph.microsoft.com/' ) ) {
			return $vorher;
		}

		$GLOBALS['az_anfragen'][] = $url;
		if ( $GLOBALS['az_drosseln'] ) {
			list( $code, $retry_after ) = array_shift( $GLOBALS['az_drosseln'] );
			$gedrosselt                 = $antwort( $code, array( 'error' => array( 'message' => 'AZTEST-Drosselung' ) ) );
			if ( '' !== $retry_after ) {
				$gedrosselt['headers'] = array( 'retry-after' => $retry_after );
			}
			return $gedrosselt;
		}
		foreach ( $GLOBALS['az_fehler'] as $muster => $code ) {
			if ( preg_match( $muster, $url ) ) {
				return $antwort( $code, array( 'error' => array( 'message' => 'AZTEST-Fehler' ) ) );
			}
		}
		if ( 200 !== $GLOBALS['az_http_code'] ) {
			return $antwort( $GLOBALS['az_http_code'], array( 'error' => array( 'message' => 'AZTEST-Fehler' ) ) );
		}
		if ( str_contains( $url, '/applications(appId=' ) ) {
			return $antwort( 200, array( 'passwordCredentials' => $GLOBALS['az_secrets'] ) );
		}
		// Benutzerliste in Seiten zu 3 mit @odata.nextLink ($skiptoken = Beginn der nächsten Seite).
		if ( preg_match( '#/v1\.0/users\?#', $url ) ) {
			$beginn = preg_match( '/[?&]\$skiptoken=(\d+)/', $url, $t ) ? (int) $t[1] : 0;
			$seite  = array( 'value' => array_slice( $GLOBALS['az_benutzer'], $beginn, 3 ) );
			if ( $beginn + 3 < count( $GLOBALS['az_benutzer'] ) ) {
				$seite['@odata.nextLink'] = 'https://graph.microsoft.com/v1.0/users?$select=displayName,mail&$top=999&$skiptoken=' . ( $beginn + 3 );
			}
			return $antwort( 200, $seite );
		}
		if ( preg_match( '#/v1\.0/users/([^/?]+)/sendMail$#', $url, $treffer ) ) {
			$GLOBALS['az_mails'][] = array(
				'postfach' => rawurldecode( $treffer[1] ),
				'methode'  => (string) ( $argumente['method'] ?? '' ),
				'daten'    => json_decode( (string) ( $argumente['body'] ?? '' ), true ),
			);
			return $antwort( 202, '' );
		}
		// Entwurf mit Upload-Session: anlegen, Anhänge, Upload-Session, senden, löschen.
		if ( preg_match( '#/v1\.0/users/([^/?]+)/messages(?:/([^/?]+))?(/attachments/createUploadSession|/attachments|/send)?$#', $url, $treffer ) ) {
			$methode = (string) ( $argumente['method'] ?? '' );
			$daten   = json_decode( (string) ( $argumente['body'] ?? '' ), true );
			$id      = rawurldecode( $treffer[2] ?? '' );
			$teil    = $treffer[3] ?? '';
			if ( '' === $id && 'POST' === $methode ) {
				$id                             = 'aztest-entwurf-' . ( count( $GLOBALS['az_entwuerfe'] ) + 1 );
				$GLOBALS['az_entwuerfe'][ $id ] = array(
					'postfach'  => rawurldecode( $treffer[1] ),
					'nachricht' => $daten,
					'anhaenge'  => array(),
					'gesendet'  => false,
					'geloescht' => false,
				);
				return $antwort( 201, array( 'id' => $id ) );
			}
			if ( ! isset( $GLOBALS['az_entwuerfe'][ $id ] ) ) {
				return $antwort( 404, array( 'error' => array( 'message' => 'Entwurf unbekannt' ) ) );
			}
			if ( 'DELETE' === $methode && '' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['geloescht'] = true;
				return $antwort( 204, '' );
			}
			if ( '/attachments' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['anhaenge'][] = array(
					'name'      => (string) ( $daten['name'] ?? '' ),
					'groesse'   => strlen( (string) base64_decode( (string) ( $daten['contentBytes'] ?? '' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Format von Graph.
					'verfahren' => 'direkt',
				);
				return $antwort( 201, array( 'id' => 'aztest-anhang' ) );
			}
			if ( '/attachments/createUploadSession' === $teil ) {
				$ziel                           = 'https://aztest-upload.example.test/' . rawurlencode( $id ) . '/' . ( count( $GLOBALS['az_uploads'] ) + 1 );
				$GLOBALS['az_uploads'][ $ziel ] = array(
					'entwurf'   => $id,
					'name'      => (string) ( $daten['AttachmentItem']['name'] ?? '' ),
					'size'      => (int) ( $daten['AttachmentItem']['size'] ?? 0 ),
					'empfangen' => 0,
					'teile'     => 0,
					'token'     => false,
				);
				return $antwort( 201, array( 'uploadUrl' => $ziel ) );
			}
			if ( '/send' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['gesendet'] = true;
				$GLOBALS['az_mails'][]                      = array(
					'postfach' => $GLOBALS['az_entwuerfe'][ $id ]['postfach'],
					'methode'  => 'entwurf',
					'daten'    => array( 'message' => $GLOBALS['az_entwuerfe'][ $id ]['nachricht'] ),
				);
				return $antwort( 202, '' );
			}
		}
		return $antwort( 404, array( 'error' => array( 'message' => 'Unbekannte Adresse im Mock' ) ) );
	},
	10,
	3
);

register_shutdown_function(
	static function (): void {
		az_testdaten_entfernen();
		delete_transient( Plugin::instanz()->graph->token_schluessel() );
		Plugin::instanz()->secretablauf->zuruecksetzen();
		if ( (int) wp_next_scheduled( Mailversand::WIEDERHOLEN_HOOK ) !== $GLOBALS['az_wiederholen_cron'] ) {
			wp_clear_scheduled_hook( Mailversand::WIEDERHOLEN_HOOK );
			if ( $GLOBALS['az_wiederholen_cron'] ) {
				wp_schedule_single_event( $GLOBALS['az_wiederholen_cron'], Mailversand::WIEDERHOLEN_HOOK );
			}
		}
	}
);

/**
 * Gibt eine Prüfzeile aus.
 *
 * @param bool   $bedingung Ergebnis.
 * @param string $text      Beschreibung.
 * @return void
 */
function az_pruefen( bool $bedingung, string $text ): void {
	echo ( $bedingung ? 'OK ' : 'FEHLER ' ) . $text . PHP_EOL;
}
