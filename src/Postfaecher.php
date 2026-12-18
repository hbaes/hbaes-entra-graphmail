<?php
/**
 * E-Mail-Adressen des Mandanten für die Auswahlliste des Absenderpostfachs (User.ReadBasic.All).
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest die Adressen der Benutzer und freigegebenen Postfächer über Graph und hält sie einen Tag im Transient. Die
 * Liste ist nur ein Vorschlag: Das Feld Absenderpostfach nimmt weiter jede Adresse an, ohne Berechtigung bleibt es
 * eine freie Eingabe.
 */
final class Postfaecher {

	/** Präfix des Transients (dazu md5 aus Mandant und Client-ID). */
	public const TRANSIENT = 'hbaes_entra_graphmail_postfaecher_';

	/** Höchstzahl der Adressen in der Liste. */
	public const MAX_ADRESSEN = 5000;

	/** Nach so vielen Sekunden gilt der gespeicherte Stand als veraltet (die Seite fragt dann neu). */
	private const ALTER = DAY_IN_SECONDS;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param GraphClient   $graph         Graph-Client.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph
	) {
	}

	/**
	 * Name des Transients für Mandant und Client-ID.
	 *
	 * @return string
	 */
	public function transient(): string {
		return self::TRANSIENT . md5( $this->einstellungen->mandant_id() . '|' . $this->einstellungen->client_id() );
	}

	/**
	 * Verwirft den gespeicherten Stand.
	 *
	 * @return void
	 */
	public function zuruecksetzen(): void {
		delete_transient( $this->transient() );
	}

	/**
	 * Fragt die Adressen bei Graph ab und speichert das Ergebnis (bei Fehlern mit Fehlertext).
	 *
	 * @return array{adressen: array<int, array{mail: string, name: string}>, vollstaendig: bool, fehler: string, zeit: int}
	 */
	public function aktualisieren(): array {
		$stand = array(
			'adressen'     => array(),
			'vollstaendig' => true,
			'fehler'       => '',
			'zeit'         => time(),
		);
		try {
			$this->graph->wartezeit_zuruecksetzen();
			$stand = array_merge( $stand, $this->graph->postfaecher_abrufen( self::MAX_ADRESSEN ) );
		} catch ( GraphFehler $e ) {
			$stand['fehler'] = $e->getMessage();
		}
		set_transient( $this->transient(), $stand, 2 * self::ALTER );
		return $stand;
	}

	/**
	 * Gespeicherter Stand, ohne gespeicherten (oder bei veraltetem) Stand optional neu abgefragt.
	 *
	 * @param bool $abrufen Bei fehlendem oder veraltetem Stand Graph fragen.
	 * @return array{adressen: array<int, array{mail: string, name: string}>, vollstaendig: bool, fehler: string, zeit: int}|null
	 */
	public function stand( bool $abrufen = true ): ?array {
		$stand = get_transient( $this->transient() );
		$stand = is_array( $stand ) && isset( $stand['adressen'], $stand['zeit'] ) ? $stand : null;
		if ( $abrufen && $this->einstellungen->vollstaendig() && ( null === $stand || time() - (int) $stand['zeit'] > self::ALTER ) ) {
			$stand = $this->aktualisieren();
		}
		return $stand;
	}
}
