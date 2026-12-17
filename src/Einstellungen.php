<?php
/**
 * Zugriff auf die Plugin-Einstellungen (eine Option als Array).
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest, prüft und bereinigt die Einstellungen. Zugangsdaten für Graph: die eigenen, sonst die von Sync for Microsoft
 * Entra ID, wenn es aktiv ist. Mandant, Client-ID und Secret kommen immer zusammen aus einer Quelle.
 */
final class Einstellungen {

	/** Name der Option (Autoload aus, enthält ggf. Client-Secret und SMTP-Passwort, beide verschlüsselt). */
	public const OPTION = 'hbaes_entra_graphmail_einstellungen';

	/** Konstante für das eigene Client-Secret in wp-config.php (Vorrang vor der Option). */
	public const KONSTANTE_SECRET = 'HBAES_ENTRA_GRAPHMAIL_CLIENT_SECRET';

	/** Standardwerte. */
	private const STANDARD = array(
		'mandant_id'               => '',
		'client_id'                => '',
		'client_secret'            => '',
		'secret_ablauf'            => '',
		'secret_erinnerung'        => true,
		'secret_erinnerung_an'     => array(),
		'mail_aktiv'               => false,
		'mail_absender'            => '',
		'mail_gesendete_speichern' => true,
		'mail_immer_cc'            => array(),
		'mail_immer_bcc'           => array(),
		'mail_wiederholen'         => true,
		'mail_wiederholungen'      => 3,
		'mail_wiederholen_minuten' => 5,
		'smtp_aktiv'               => false,
		'smtp_host'                => '',
		'smtp_port'                => 587,
		'smtp_verschluesselung'    => 'tls',
		'smtp_benutzer'            => '',
		'smtp_passwort'            => '',
		'smtp_absender'            => '',
		'smtp_alle_zertifikate'    => false,
		'smtp_sofort'              => false,
	);

	/** Höchstzahl automatischer Wiederholungen einer nicht zugestellten Mail. */
	public const MAX_WIEDERHOLUNGEN = 5;

	/** Höchstzahl Adressen je Liste „Immer CC“ bzw. „Immer BCC“. */
	public const MAX_IMMER_ADRESSEN = 20;

	/** Felder je Tab der Einstellungsseite (bereinigen() übernimmt nur die Felder des abgeschickten Tabs). */
	public const TABS = array(
		'verbindung' => array( 'mandant_id', 'client_id', 'client_secret', 'secret_ablauf', 'secret_erinnerung', 'secret_erinnerung_an' ),
		'mail'       => array(
			'mail_aktiv',
			'mail_absender',
			'mail_gesendete_speichern',
			'mail_immer_cc',
			'mail_immer_bcc',
			'mail_wiederholen',
			'mail_wiederholungen',
			'mail_wiederholen_minuten',
			'smtp_aktiv',
			'smtp_host',
			'smtp_port',
			'smtp_verschluesselung',
			'smtp_benutzer',
			'smtp_passwort',
			'smtp_absender',
			'smtp_alle_zertifikate',
			'smtp_sofort',
		),
	);

	/**
	 * Alle Einstellungen, mit Standardwerten ergänzt.
	 *
	 * @return array<string, mixed>
	 */
	public function alle(): array {
		$werte = get_option( self::OPTION, array() );
		return array_merge( self::STANDARD, is_array( $werte ) ? $werte : array() );
	}

	/**
	 * Ein einzelner Wert.
	 *
	 * @param string $schluessel Schlüssel aus STANDARD.
	 * @return mixed
	 */
	public function wert( string $schluessel ): mixed {
		return $this->alle()[ $schluessel ] ?? null;
	}

	/**
	 * Ob das eigene Client-Secret aus wp-config.php kommt.
	 *
	 * @return bool
	 */
	public static function secret_aus_konstante(): bool {
		return defined( self::KONSTANTE_SECRET ) && '' !== (string) constant( self::KONSTANTE_SECRET );
	}

	/**
	 * Zugangsdaten für Graph samt Herkunft (eigene, entrasync oder '' = unvollständig).
	 *
	 * @return array{herkunft: string, mandant_id: string, client_id: string, client_secret: string}
	 */
	private function zugangsdaten(): array {
		$werte  = $this->alle();
		$eigene = array(
			'mandant_id'    => (string) $werte['mandant_id'],
			'client_id'     => (string) $werte['client_id'],
			'client_secret' => self::secret_aus_konstante()
				? (string) constant( self::KONSTANTE_SECRET )
				: (string) Tresor::entschluesseln( (string) $werte['client_secret'] ),
		);
		if ( ! in_array( '', $eigene, true ) ) {
			return array( 'herkunft' => 'eigene' ) + $eigene;
		}

		$fremde = null;
		if ( class_exists( '\Hbaes\EntraSync\Plugin' ) ) {
			$sync   = \Hbaes\EntraSync\Plugin::instanz()->einstellungen;
			$fremde = array(
				'mandant_id'    => (string) $sync->wert( 'mandant_id' ),
				'client_id'     => (string) $sync->wert( 'client_id' ),
				'client_secret' => $sync->client_secret(),
			);
		}

		/**
		 * Filtert die Zugangsdaten von Sync for Microsoft Entra ID, die ohne eigene Zugangsdaten verwendet werden.
		 *
		 * @param array<string, string>|null $fremde mandant_id, client_id und client_secret, null = nicht aktiv.
		 */
		$fremde = apply_filters( 'hbaes_entra_graphmail_entrasync_zugangsdaten', $fremde );
		if ( is_array( $fremde ) ) {
			$fremde = array_map( 'strval', array_merge( array_fill_keys( array_keys( $eigene ), '' ), array_intersect_key( $fremde, $eigene ) ) );
			if ( ! in_array( '', $fremde, true ) ) {
				return array( 'herkunft' => 'entrasync' ) + $fremde;
			}
		}
		return array( 'herkunft' => '' ) + $eigene;
	}

	/**
	 * Woher die verwendeten Zugangsdaten kommen.
	 *
	 * @return string eigene, entrasync oder '' (unvollständig).
	 */
	public function herkunft(): string {
		return $this->zugangsdaten()['herkunft'];
	}

	/**
	 * Mandant der verwendeten Zugangsdaten.
	 *
	 * @return string
	 */
	public function mandant_id(): string {
		return $this->zugangsdaten()['mandant_id'];
	}

	/**
	 * Client-ID der verwendeten Zugangsdaten.
	 *
	 * @return string
	 */
	public function client_id(): string {
		return $this->zugangsdaten()['client_id'];
	}

	/**
	 * Client-Secret der verwendeten Zugangsdaten.
	 *
	 * @return string
	 */
	public function client_secret(): string {
		return $this->zugangsdaten()['client_secret'];
	}

	/**
	 * Ob alle Zugangsdaten für Graph vorhanden sind.
	 *
	 * @return bool
	 */
	public function vollstaendig(): bool {
		return '' !== $this->herkunft();
	}

	/**
	 * Sanitize-Callback der Settings API. Leere Felder für Secret und SMTP-Passwort behalten den gespeicherten Wert.
	 *
	 * Enthält die Eingabe `_tab`, werden nur die Felder dieses Tabs übernommen, alle anderen bleiben, wie sie sind.
	 *
	 * @param mixed $eingabe Formulardaten.
	 * @return array<string, mixed>
	 */
	public function bereinigen( mixed $eingabe ): array {
		$eingabe = is_array( $eingabe ) ? $eingabe : array();
		$alt     = $this->alle();
		$tab     = (string) ( $eingabe['_tab'] ?? '' );
		$felder  = self::TABS[ $tab ] ?? array_merge( ...array_values( self::TABS ) );

		$neu = array(
			// Mandant: GUID oder Domäne (contoso.onmicrosoft.com).
			'mandant_id'               => (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['mandant_id'] ?? '' ) ),
			'client_id'                => self::guid( $eingabe['client_id'] ?? '' ),
			'client_secret'            => self::geheim( $eingabe, 'client_secret', (string) $alt['client_secret'], __( 'Das Client-Secret konnte nicht verschlüsselt werden (OpenSSL fehlt) und wurde nicht gespeichert.', 'hbaes-entra-graphmail' ) ),
			// Ablaufdatum von Hand (JJJJ-MM-TT), gilt nur, wenn Entra ID keins liefert.
			'secret_ablauf'            => null !== SecretAblauf::datum( trim( (string) ( $eingabe['secret_ablauf'] ?? '' ) ) ) ? trim( (string) $eingabe['secret_ablauf'] ) : '',
			'secret_erinnerung'        => ! empty( $eingabe['secret_erinnerung'] ),
			'secret_erinnerung_an'     => in_array( 'secret_erinnerung_an', $felder, true ) ? self::adressen_bereinigen( $eingabe['secret_erinnerung_an'] ?? '', __( 'Erinnerung an', 'hbaes-entra-graphmail' ) ) : array(),
			'mail_aktiv'               => ! empty( $eingabe['mail_aktiv'] ),
			'mail_absender'            => strtolower( (string) sanitize_email( (string) ( $eingabe['mail_absender'] ?? '' ) ) ),
			'mail_gesendete_speichern' => ! empty( $eingabe['mail_gesendete_speichern'] ),
			'mail_immer_cc'            => in_array( 'mail_immer_cc', $felder, true ) ? self::adressen_bereinigen( $eingabe['mail_immer_cc'] ?? '', __( 'Immer CC', 'hbaes-entra-graphmail' ) ) : array(),
			'mail_immer_bcc'           => in_array( 'mail_immer_bcc', $felder, true ) ? self::adressen_bereinigen( $eingabe['mail_immer_bcc'] ?? '', __( 'Immer BCC', 'hbaes-entra-graphmail' ) ) : array(),
			'mail_wiederholen'         => ! empty( $eingabe['mail_wiederholen'] ),
			'mail_wiederholungen'      => max( 1, min( self::MAX_WIEDERHOLUNGEN, absint( $eingabe['mail_wiederholungen'] ?? self::STANDARD['mail_wiederholungen'] ) ) ),
			'mail_wiederholen_minuten' => max( 1, min( 60, absint( $eingabe['mail_wiederholen_minuten'] ?? self::STANDARD['mail_wiederholen_minuten'] ) ) ),
			'smtp_aktiv'               => ! empty( $eingabe['smtp_aktiv'] ),
			'smtp_host'                => strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['smtp_host'] ?? '' ) ) ),
			'smtp_port'                => max( 1, min( 65535, absint( $eingabe['smtp_port'] ?? self::STANDARD['smtp_port'] ) ) ),
			'smtp_verschluesselung'    => in_array( (string) ( $eingabe['smtp_verschluesselung'] ?? '' ), SmtpVersand::VERSCHLUESSELUNGEN, true ) ? (string) $eingabe['smtp_verschluesselung'] : 'tls',
			'smtp_benutzer'            => sanitize_text_field( (string) ( $eingabe['smtp_benutzer'] ?? '' ) ),
			'smtp_passwort'            => self::geheim( $eingabe, 'smtp_passwort', (string) $alt['smtp_passwort'], __( 'Das SMTP-Passwort konnte nicht verschlüsselt werden (OpenSSL fehlt) und wurde nicht gespeichert.', 'hbaes-entra-graphmail' ) ),
			'smtp_absender'            => strtolower( (string) sanitize_email( (string) ( $eingabe['smtp_absender'] ?? '' ) ) ),
			'smtp_alle_zertifikate'    => ! empty( $eingabe['smtp_alle_zertifikate'] ),
			'smtp_sofort'              => ! empty( $eingabe['smtp_sofort'] ),
		);

		// Nur die Felder des Tabs übernehmen, den Rest aus dem gespeicherten Stand.
		$ergebnis = array();
		foreach ( array_keys( self::STANDARD ) as $schluessel ) {
			$ergebnis[ $schluessel ] = in_array( $schluessel, $felder, true ) ? $neu[ $schluessel ] : $alt[ $schluessel ];
		}
		return $ergebnis;
	}

	/**
	 * Geheimes Feld: leer behält den gespeicherten Wert, „<feld>_loeschen“ löscht ihn, gespeichert wird nur
	 * verschlüsselt (Tresor).
	 *
	 * @param array<string, mixed> $eingabe     Formulardaten.
	 * @param string               $feld        Feldname.
	 * @param string               $gespeichert Gespeicherter (verschlüsselter) Wert.
	 * @param string               $fehler      Meldung, wenn nicht verschlüsselt werden kann.
	 * @return string
	 */
	private static function geheim( array $eingabe, string $feld, string $gespeichert, string $fehler ): string {
		if ( ! empty( $eingabe[ $feld . '_loeschen' ] ) ) {
			return '';
		}
		$wert = (string) ( $eingabe[ $feld ] ?? '' );
		if ( '' === $wert ) {
			return $gespeichert;
		}
		// Schon verschlüsselt (WordPress ruft den Callback beim ersten Speichern zweimal auf, die Übernahme speichert den
		// verschlüsselten Wert): unverändert lassen, auch wenn er nach einem Schlüsselwechsel nicht mehr lesbar ist.
		if ( $wert === $gespeichert || Tresor::ist_verschluesselt( $wert ) ) {
			return $wert;
		}
		$neu = Tresor::verschluesseln( $wert );
		if ( '' === $neu ) {
			add_settings_error( self::OPTION, 'hbaes_entra_graphmail_' . $feld, $fehler );
		}
		return $neu;
	}

	/**
	 * Adressliste (Immer CC/BCC, Erinnerung): getrennt durch Komma, Semikolon, Leerzeichen oder Zeilenumbruch. Gültige Adressen klein
	 * und ohne Duplikate, höchstens MAX_IMMER_ADRESSEN. Ungültige werden verworfen und gemeldet.
	 *
	 * @param mixed  $eingabe Text oder Array.
	 * @param string $feld    Bezeichnung für die Meldung.
	 * @return string[]
	 */
	public static function adressen_bereinigen( mixed $eingabe, string $feld = '' ): array {
		$text      = is_array( $eingabe ) ? implode( ',', array_map( 'strval', $eingabe ) ) : (string) $eingabe;
		$teile     = preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$liste     = array();
		$verworfen = array();
		foreach ( (array) $teile as $teil ) {
			$adresse = strtolower( (string) sanitize_email( (string) $teil ) );
			if ( '' === $adresse || ! is_email( $adresse ) ) {
				$verworfen[] = sanitize_text_field( (string) $teil );
				continue;
			}
			$liste[ $adresse ] = $adresse;
		}
		$liste = array_slice( array_values( $liste ), 0, self::MAX_IMMER_ADRESSEN );
		if ( $verworfen && '' !== $feld && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'hbaes_entra_graphmail_' . sanitize_key( $feld ),
				sprintf(
					/* translators: 1: Feld (z. B. Immer CC), 2: verworfene Einträge */
					__( '%1$s: ungültige Adressen verworfen: %2$s', 'hbaes-entra-graphmail' ),
					$feld,
					implode( ', ', $verworfen )
				)
			);
		}
		return $liste;
	}

	/**
	 * Lässt nur eine GUID durch, sonst ''.
	 *
	 * @param mixed $wert Eingabe.
	 * @return string
	 */
	private static function guid( mixed $wert ): string {
		$wert = strtolower( trim( (string) $wert ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $wert ) ? $wert : '';
	}
}
