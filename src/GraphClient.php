<?php
/**
 * Minimaler Client für Microsoft Graph (Client-Credentials-Flow): Mailversand (sendMail bzw. Entwurf mit Upload-Session
 * im Absenderpostfach) und Ablauf des Client-Secrets.
 *
 * Benötigte Anwendungsberechtigungen: Mail.Send, für Anhänge über 3 MB zusätzlich Mail.ReadWrite. Beide am besten per
 * RBAC for Applications in Exchange Online nur für das Absenderpostfach erteilen. Optional Application.Read.All (in
 * Entra ID) für das Ablaufdatum des Client-Secrets.
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sendet Mails über Graph. Alle HTTP-Aufrufe laufen über wp_remote_*() (in Tests per pre_http_request gemockt).
 */
final class GraphClient {

	private const GRAPH = 'https://graph.microsoft.com/v1.0';

	/** Wiederholungen nach Drosselung (429) oder vorübergehendem Ausfall (503, 504). */
	public const MAX_WIEDERHOLUNGEN = 3;

	/** Längste Wartezeit je Wiederholung in Sekunden. Verlangt Retry-After mehr, bricht die Anfrage ab. */
	public const MAX_WARTEZEIT = 30;

	/** Längste Wartezeit je Mail in Sekunden, danach Abbruch statt Warten. */
	public const MAX_WARTEZEIT_GESAMT = 60;

	/** Anhänge ab dieser Größe gehen per Upload-Session (eine Anfrage an Graph darf höchstens 4 MB groß sein). */
	public const UPLOAD_AB = 3 * MB_IN_BYTES;

	/** Größe eines Teils beim Hochladen (Vielfaches von 320 KiB, wie Graph es verlangt). */
	public const UPLOAD_TEIL = 10 * 320 * 1024;

	/** Größter Anhang, den eine Upload-Session annimmt. */
	public const MAX_ANHANG_BYTES = 150 * MB_IN_BYTES;

	/**
	 * Beim Senden der laufenden Mail schon gewartete Sekunden (vor dem Filter, siehe warten()).
	 *
	 * @var int
	 */
	private int $gewartet = 0;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 */
	public function __construct( private readonly Einstellungen $einstellungen ) {
	}

	/**
	 * Beginnt eine neue Mail: Die Wartezeit bei Drosselung zählt wieder ab 0.
	 *
	 * @return void
	 */
	public function wartezeit_zuruecksetzen(): void {
		$this->gewartet = 0;
	}

	/**
	 * Client-Secrets der eigenen App-Registrierung (nur Metadaten, nie die Secrets selbst). Braucht die
	 * Anwendungsberechtigung Application.Read.All.
	 *
	 * @return array<int, array{name: string, hinweis: string, start: int, ende: int}> Nach Ablauf sortiert.
	 * @throws GraphFehler Bei Fehlern (403 ohne Application.Read.All).
	 */
	public function secrets_abrufen(): array {
		$client  = (string) $this->einstellungen->client_id();
		$daten   = json_decode(
			$this->roh_anfrage( self::GRAPH . "/applications(appId='" . rawurlencode( $client ) . "')?\$select=passwordCredentials", 'GET', null, 'Application.Read.All' ),
			true
		);
		$secrets = array();
		foreach ( (array) ( is_array( $daten ) ? ( $daten['passwordCredentials'] ?? array() ) : array() ) as $eintrag ) {
			$ende = strtotime( (string) ( $eintrag['endDateTime'] ?? '' ) );
			if ( ! is_array( $eintrag ) || false === $ende ) {
				continue;
			}
			$start     = strtotime( (string) ( $eintrag['startDateTime'] ?? '' ) );
			$secrets[] = array(
				'name'    => (string) ( $eintrag['displayName'] ?? '' ),
				'hinweis' => (string) ( $eintrag['hint'] ?? '' ),
				'start'   => false !== $start ? $start : 0,
				'ende'    => $ende,
			);
		}
		usort( $secrets, static fn( array $a, array $b ): int => $a['ende'] <=> $b['ende'] );
		return $secrets;
	}

	/**
	 * E-Mail-Adressen der Benutzer des Mandanten (GET /users, Feld mail, auch freigegebene Postfächer), für die
	 * Auswahlliste des Absenderpostfachs. Braucht die Anwendungsberechtigung User.ReadBasic.All (oder User.Read.All).
	 *
	 * @param int $hoechstens Höchstzahl der Adressen (Seiten zu 999 werden bis dahin nachgeladen).
	 * @return array{adressen: array<int, array{mail: string, name: string}>, vollstaendig: bool} Nach Adresse sortiert.
	 * @throws GraphFehler Bei Fehlern (403 ohne User.ReadBasic.All).
	 */
	public function postfaecher_abrufen( int $hoechstens ): array {
		$url          = self::GRAPH . '/users?$select=displayName,mail&$top=999';
		$adressen     = array();
		$vollstaendig = true;
		while ( '' !== $url ) {
			$daten = json_decode( $this->roh_anfrage( $url, 'GET', null, 'User.ReadBasic.All' ), true );
			$daten = is_array( $daten ) ? $daten : array();
			foreach ( (array) ( $daten['value'] ?? array() ) as $benutzer ) {
				$mail = is_array( $benutzer ) ? strtolower( (string) ( $benutzer['mail'] ?? '' ) ) : '';
				// Gleiche Adresse mehrfach: der erste Anzeigename bleibt.
				if ( '' === $mail || ! is_email( $mail ) || isset( $adressen[ $mail ] ) ) {
					continue;
				}
				$adressen[ $mail ] = (string) ( $benutzer['displayName'] ?? '' );
			}
			$url = (string) ( $daten['@odata.nextLink'] ?? '' );
			// Nur Folgeseiten von Graph selbst laden.
			if ( '' !== $url && ! str_starts_with( $url, self::GRAPH . '/' ) ) {
				$url = '';
			}
			if ( '' !== $url && count( $adressen ) >= $hoechstens ) {
				$vollstaendig = false;
				break;
			}
		}
		ksort( $adressen );
		$liste = array();
		foreach ( array_slice( $adressen, 0, $hoechstens, true ) as $mail => $name ) {
			$liste[] = array(
				'mail' => (string) $mail,
				'name' => $name,
			);
		}
		return array(
			'adressen'     => $liste,
			'vollstaendig' => $vollstaendig && count( $adressen ) <= $hoechstens,
		);
	}
	/**
	 * Transient-Schlüssel des Tokens (je Mandant und App).
	 *
	 * @return string
	 */
	public function token_schluessel(): string {
		return 'hbaes_entra_graphmail_token_' . md5( $this->einstellungen->mandant_id() . '|' . $this->einstellungen->client_id() );
	}

	/**
	 * Sendet eine E-Mail als das angegebene Postfach (POST /users/{postfach}/sendMail, Anwendungsberechtigung Mail.Send).
	 *
	 * @param string               $postfach  Absenderpostfach (UPN, E-Mail oder Objekt-ID).
	 * @param array<string, mixed> $nachricht Graph-Ressource message (subject, body, toRecipients …).
	 * @param bool                 $speichern In „Gesendete Elemente“ ablegen.
	 * @return void
	 * @throws GraphFehler Bei Fehlern.
	 */
	public function mail_senden( string $postfach, array $nachricht, bool $speichern ): void {
		$this->roh_anfrage(
			self::GRAPH . '/users/' . rawurlencode( $postfach ) . '/sendMail',
			'POST',
			array(
				'message'         => $nachricht,
				'saveToSentItems' => $speichern,
			),
			'Mail.Send (oder eine Exchange-Zugriffsrichtlinie sperrt das Postfach)'
		);
	}

	/**
	 * Sendet eine E-Mail mit großen Anhängen: Entwurf im Absenderpostfach anlegen (POST /messages), Anhänge unter
	 * UPLOAD_AB direkt anhängen, größere per Upload-Session in Teilen hochladen, dann senden (POST /messages/{id}/send).
	 * Braucht Mail.ReadWrite (Entwurf) und Mail.Send. Die Mail landet immer in „Gesendete Elemente“. Scheitert ein
	 * Schritt, wird der Entwurf wieder gelöscht.
	 *
	 * @param string                           $postfach  Absenderpostfach.
	 * @param array<string, mixed>             $nachricht Graph-Ressource message ohne attachments.
	 * @param array<int, array<string, mixed>> $anhaenge  Je Anhang: name, typ, daten, inline (bool), cid.
	 * @return void
	 * @throws GraphFehler Bei Fehlern.
	 */
	public function mail_mit_upload_senden( string $postfach, array $nachricht, array $anhaenge ): void {
		$recht   = 'Mail.ReadWrite (für Anhänge über 3 MB) und Mail.Send (oder eine Exchange-Zugriffsrichtlinie sperrt das Postfach)';
		$basis   = self::GRAPH . '/users/' . rawurlencode( $postfach ) . '/messages';
		$entwurf = json_decode( $this->roh_anfrage( $basis, 'POST', $nachricht, $recht ), true );
		$id      = is_array( $entwurf ) ? (string) ( $entwurf['id'] ?? '' ) : '';
		if ( '' === $id ) {
			throw new GraphFehler( 'Graph-Fehler: Entwurf ohne ID angelegt.', 0 );
		}
		$url = $basis . '/' . rawurlencode( $id );
		try {
			foreach ( $anhaenge as $anhang ) {
				$daten = (string) $anhang['daten'];
				if ( strlen( $daten ) > self::MAX_ANHANG_BYTES ) {
					throw new GraphFehler( esc_html( sprintf( 'Anhang %s ist größer als 150 MB.', (string) $anhang['name'] ) ), 0 );
				}
				$kopf = array(
					'name'        => (string) $anhang['name'],
					'contentType' => (string) $anhang['typ'],
					'isInline'    => ! empty( $anhang['inline'] ),
				);
				if ( '' !== (string) ( $anhang['cid'] ?? '' ) ) {
					$kopf['contentId'] = (string) $anhang['cid'];
				}
				if ( strlen( $daten ) < self::UPLOAD_AB ) {
					$this->roh_anfrage(
						$url . '/attachments',
						'POST',
						array(
							'@odata.type'  => '#microsoft.graph.fileAttachment',
							'contentBytes' => base64_encode( $daten ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format von Graph.
						) + $kopf,
						$recht
					);
					continue;
				}
				$sitzung = json_decode(
					$this->roh_anfrage(
						$url . '/attachments/createUploadSession',
						'POST',
						array(
							'AttachmentItem' => array(
								'attachmentType' => 'file',
								'size'           => strlen( $daten ),
							) + $kopf,
						),
						$recht
					),
					true
				);
				$ziel    = is_array( $sitzung ) ? (string) ( $sitzung['uploadUrl'] ?? '' ) : '';
				if ( '' === $ziel ) {
					throw new GraphFehler( 'Graph-Fehler: Upload-Session ohne uploadUrl.', 0 );
				}
				$this->hochladen( $ziel, $daten );
			}
			$this->roh_anfrage( $url . '/send', 'POST', null, $recht, array( 'koerper' => '' ) );
		} catch ( GraphFehler $fehler ) {
			try {
				$this->roh_anfrage( $url, 'DELETE', null, $recht );
			} catch ( GraphFehler ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Entwurf bleibt liegen, der eigentliche Fehler ist wichtiger.
			}
			throw $fehler;
		}
	}

	/**
	 * Lädt Daten in Teilen von UPLOAD_TEIL Bytes an eine Upload-Session (PUT mit Content-Range, die URL ist schon
	 * vorab berechtigt und bekommt kein Token).
	 *
	 * @param string $url   uploadUrl der Sitzung.
	 * @param string $daten Daten.
	 * @return void
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function hochladen( string $url, string $daten ): void {
		$gesamt = strlen( $daten );
		for ( $start = 0; $start < $gesamt; $start += self::UPLOAD_TEIL ) {
			$teil = substr( $daten, $start, self::UPLOAD_TEIL );
			$this->roh_anfrage(
				$url,
				'PUT',
				null,
				'Mail.ReadWrite',
				array(
					'koerper'    => $teil,
					'ohne_token' => true,
					'timeout'    => 60,
					'header'     => array(
						'Content-Type'  => 'application/octet-stream',
						'Content-Range' => sprintf( 'bytes %d-%d/%d', $start, $start + strlen( $teil ) - 1, $gesamt ),
					),
				)
			);
		}
	}

	/**
	 * Anfrage an Graph, Rückgabe des unveränderten Antwortkörpers.
	 *
	 * @param string                    $url          Vollständige URL.
	 * @param string                    $methode      HTTP-Methode.
	 * @param array<string, mixed>|null $json         Körper als JSON (nur bei POST).
	 * @param string                    $berechtigung Benötigte Berechtigung für den Hinweis bei 403.
	 * @param array<string, mixed>      $extra        Optional: koerper (Rohdaten statt JSON), header (zusätzlich),
	 *                                                ohne_token (bool, z. B. Upload-URL), timeout (Sekunden).
	 * @return string
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function roh_anfrage( string $url, string $methode, ?array $json, string $berechtigung, array $extra = array() ): string {
		$argumente = array(
			'method'  => $methode,
			'timeout' => (int) ( $extra['timeout'] ?? 20 ),
			'headers' => empty( $extra['ohne_token'] )
				? array(
					'Authorization'    => 'Bearer ' . $this->token(),
					'ConsistencyLevel' => 'eventual',
				)
				: array(),
		);
		if ( null !== $json ) {
			$argumente['headers']['Content-Type'] = 'application/json';
			$argumente['body']                    = (string) wp_json_encode( $json );
		} elseif ( isset( $extra['koerper'] ) ) {
			$argumente['body'] = (string) $extra['koerper'];
		}
		$argumente['headers'] = array_merge( $argumente['headers'], (array) ( $extra['header'] ?? array() ) );
		$versuch              = 0;
		while ( true ) {
			$antwort = wp_remote_request( $url, $argumente );
			if ( is_wp_error( $antwort ) ) {
				throw new GraphFehler( esc_html( $antwort->get_error_message() ), 0 );
			}
			$code = (int) wp_remote_retrieve_response_code( $antwort );
			if ( $versuch >= self::MAX_WIEDERHOLUNGEN || ! self::wiederholbar( $code, $methode ) ) {
				break;
			}
			++$versuch;
			$this->warten( $antwort, $code, $versuch, $url );
		}
		$koerper = (string) wp_remote_retrieve_body( $antwort );
		if ( $code < 200 || $code >= 300 ) {
			$daten = json_decode( $koerper, true );
			// Token beim nächsten Versuch neu holen: Bei 401 ist es abgelaufen oder widerrufen. Bei 403 fehlen ihm
			// Berechtigungen, und erst ein neues Token enthält eine inzwischen erteilte Administratorzustimmung.
			if ( 401 === $code || 403 === $code ) {
				delete_transient( $this->token_schluessel() );
			}
			$meldung = is_array( $daten ) ? (string) ( $daten['error']['message'] ?? '' ) : '';
			$meldung = sprintf( 'Graph-Fehler %d: %s', $code, '' !== $meldung ? $meldung : 'unbekannt' );
			if ( $versuch > 0 ) {
				$meldung .= sprintf( ' (nach %d Wiederholungen)', $versuch );
			}
			if ( 403 === $code ) {
				$meldung .= ' – Der App fehlt die Anwendungsberechtigung (nicht „delegiert“) ' . $berechtigung . ' oder die Administratorzustimmung.';
			}
			throw new GraphFehler( esc_html( $meldung ), (int) $code );
		}
		return $koerper;
	}

	/**
	 * Ob eine Antwort wiederholt werden darf: 429 (Drosselung) und 503 immer, 504 nur bei GET. Ein POST mit 504 kann
	 * schon ausgeführt worden sein (z. B. eine gesendete Mail), eine Wiederholung würde ihn verdoppeln.
	 *
	 * @param int    $code    HTTP-Status.
	 * @param string $methode HTTP-Methode.
	 * @return bool
	 */
	private static function wiederholbar( int $code, string $methode ): bool {
		return 429 === $code || 503 === $code || ( 504 === $code && 'GET' === $methode );
	}

	/**
	 * Wartet vor einer Wiederholung: so lange, wie Retry-After verlangt (Sekunden oder HTTP-Datum), sonst 2, 4, 8 …
	 * Sekunden. Verlangt Graph mehr als MAX_WARTEZEIT oder wäre das Budget der Mail (MAX_WARTEZEIT_GESAMT, Filter
	 * hbaes_entra_graphmail_drosselung_budget) erschöpft, wird nicht gewartet, sondern abgebrochen. Der GraphFehler nennt
	 * dann in wiederholen_nach(), wann ein neuer Versuch sinnvoll ist.
	 *
	 * @param array<string, mixed> $antwort Antwort von wp_remote_request().
	 * @param int                  $code    HTTP-Status.
	 * @param int                  $versuch Nummer der Wiederholung (ab 1).
	 * @param string               $url     Angefragte URL.
	 * @return void
	 * @throws GraphFehler Wenn statt zu warten abgebrochen wird.
	 */
	private function warten( array $antwort, int $code, int $versuch, string $url ): void {
		$kopf = wp_remote_retrieve_header( $antwort, 'retry-after' );
		$kopf = trim( (string) ( is_array( $kopf ) ? reset( $kopf ) : $kopf ) );
		if ( is_numeric( $kopf ) ) {
			$sekunden = (int) ceil( (float) $kopf );
		} elseif ( '' !== $kopf && false !== strtotime( $kopf ) ) {
			$sekunden = (int) strtotime( $kopf ) - time();
		} else {
			$sekunden = 2 ** $versuch;
		}
		$sekunden = max( 1, $sekunden );

		/**
		 * Filtert die längste Wartezeit je Mail bei Drosselung in Sekunden.
		 *
		 * @param int $budget Sekunden (Standard MAX_WARTEZEIT_GESAMT).
		 */
		$budget = (int) apply_filters( 'hbaes_entra_graphmail_drosselung_budget', self::MAX_WARTEZEIT_GESAMT );
		if ( $sekunden > self::MAX_WARTEZEIT || $this->gewartet + $sekunden > $budget ) {
			throw new GraphFehler(
				esc_html( sprintf( 'Graph-Fehler %d: Microsoft Graph drosselt die Anfragen (Retry-After %d s, schon %d s gewartet) – abgebrochen statt zu warten.', $code, $sekunden, $this->gewartet ) ),
				(int) $code,
				null,
				max( $sekunden, 60 ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Zahl.
			);
		}
		$this->gewartet += $sekunden;

		/**
		 * Filtert die Wartezeit vor einer Wiederholung nach 429, 503 oder 504 (Tests setzen sie auf 0).
		 *
		 * @param int    $sekunden Wartezeit (1 bis MAX_WARTEZEIT, zählt vor dem Filter für das Budget).
		 * @param int    $code     HTTP-Status.
		 * @param int    $versuch  Nummer der Wiederholung (ab 1).
		 * @param string $url      Angefragte URL.
		 */
		$sekunden = (int) apply_filters( 'hbaes_entra_graphmail_drosselung_wartezeit', $sekunden, $code, $versuch, $url );
		if ( $sekunden > 0 ) {
			sleep( $sekunden );
		}
	}

	/**
	 * Zugriffstoken (gecacht als Transient bis kurz vor Ablauf).
	 *
	 * @return string
	 * @throws GraphFehler Bei unvollständigen Zugangsdaten oder Anmeldefehlern.
	 */
	private function token(): string {
		$schluessel = $this->token_schluessel();
		$token      = get_transient( $schluessel );
		if ( is_string( $token ) && '' !== $token ) {
			return $token;
		}
		if ( ! $this->einstellungen->vollstaendig() ) {
			throw new GraphFehler( 'Zugangsdaten unvollständig (Mandant, Client-ID, Client-Secret).', 0 );
		}

		$antwort = wp_remote_post(
			'https://login.microsoftonline.com/' . rawurlencode( $this->einstellungen->mandant_id() ) . '/oauth2/v2.0/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => $this->einstellungen->client_id(),
					'client_secret' => $this->einstellungen->client_secret(),
					'scope'         => 'https://graph.microsoft.com/.default',
					'grant_type'    => 'client_credentials',
				),
			)
		);
		if ( is_wp_error( $antwort ) ) {
			throw new GraphFehler( esc_html( $antwort->get_error_message() ), 0 );
		}
		$code  = (int) wp_remote_retrieve_response_code( $antwort );
		$daten = json_decode( (string) wp_remote_retrieve_body( $antwort ), true );
		if ( 200 !== $code || ! is_array( $daten ) || empty( $daten['access_token'] ) ) {
			$meldung = is_array( $daten ) ? (string) ( $daten['error_description'] ?? $daten['error'] ?? '' ) : '';
			throw new GraphFehler( esc_html( sprintf( 'Anmeldung an Entra ID fehlgeschlagen (%d): %s', $code, '' !== $meldung ? $meldung : 'unbekannt' ) ), (int) $code );
		}

		$token = (string) $daten['access_token'];
		set_transient( $schluessel, $token, max( 60, (int) ( $daten['expires_in'] ?? 3600 ) - 120 ) );
		return $token;
	}
}
