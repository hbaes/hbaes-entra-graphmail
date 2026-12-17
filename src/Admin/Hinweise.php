<?php
/**
 * Hinweise im Backend, wenn der eingeschaltete Versand nicht über Graph laufen kann.
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail\Admin;

use Hbaes\EntraGraphmail\Einstellungen;
use Hbaes\EntraGraphmail\Mailversand;
use Hbaes\EntraGraphmail\Plugin;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ohne Hinweis fiele nicht auf, dass WordPress wieder über den Server sendet, z. B. wenn Sync for Microsoft Entra ID
 * deaktiviert wurde und damit seine Zugangsdaten fehlen.
 */
final class Hinweise {

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param Mailversand   $mailversand   Mailversand.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Mailversand $mailversand
	) {}

	/**
	 * Registriert den Hook.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'admin_notices', array( $this, 'anzeigen' ) );
	}

	/**
	 * Gibt den Hinweis aus (nur für Administratoren).
	 *
	 * @return void
	 */
	public function anzeigen(): void {
		$text = current_user_can( 'manage_options' ) ? $this->text() : '';
		if ( '' !== $text ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html( $text ),
				esc_url( Einstellungsseite::url( 'verbindung' ) ),
				esc_html__( 'Einstellungen', 'hbaes-entra-graphmail' )
			);
		}
	}

	/**
	 * Text des Hinweises.
	 *
	 * @return string Leer, wenn alles in Ordnung ist.
	 */
	public function text(): string {
		if ( Plugin::entrasync_sendet() ) {
			/* translators: %s: Version */
			return sprintf( __( 'Graph Mail for Microsoft Entra ID wartet: Die aktive Version von Sync for Microsoft Entra ID verschickt Mails noch selbst. Bitte auf Version %s aktualisieren, danach werden Einstellungen und Mail-Protokoll übernommen.', 'hbaes-entra-graphmail' ), Plugin::ENTRASYNC_OHNE_MAIL );
		}
		if ( $this->einstellungen->wert( 'mail_aktiv' ) && ! $this->mailversand->aktiv() ) {
			return __( 'Graph Mail for Microsoft Entra ID: Der Versand über Microsoft Graph ist eingeschaltet, aber Zugangsdaten oder Absenderpostfach fehlen. WordPress verschickt Mails deshalb über den Server.', 'hbaes-entra-graphmail' );
		}
		return '';
	}
}
