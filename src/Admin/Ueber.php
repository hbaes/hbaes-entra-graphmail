<?php
/**
 * Abschnitt „Über Graph Mail for Microsoft Entra ID“ (Tab Über).
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail\Admin;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Beschreibt Plugin, Autor und Funktionen. Angaben wie Version, Autor und Lizenz kommen aus dem Kopf der Plugin-Datei.
 */
final class Ueber {

	/** Repository auf GitHub. */
	public const GITHUB = 'https://github.com/hbaes/hbaes-entra-graphmail';

	/**
	 * Angaben aus dem Kopf der Plugin-Datei.
	 *
	 * @return array<string, string>
	 */
	public static function kopf(): array {
		return get_file_data(
			HBAES_ENTRA_GRAPHMAIL_FILE,
			array(
				'name'      => 'Plugin Name',
				'version'   => 'Version',
				'autor'     => 'Author',
				'autor_url' => 'Author URI',
				'lizenz'    => 'License',
				'wp'        => 'Requires at least',
				'php'       => 'Requires PHP',
			)
		);
	}

	/**
	 * Funktionen des Plugins: Überschrift → Beschreibung.
	 *
	 * @return array<string, string>
	 */
	public static function funktionen(): array {
		return array(
			__( 'Versand über Graph', 'hbaes-entra-graphmail' ) => __( 'Alle Mails von wp_mail() gehen über ein Exchange-Postfach, auch die anderer Plugins. Abweichende Absender werden zu Reply-To, Immer CC und Immer BCC sind einstellbar.', 'hbaes-entra-graphmail' ),
			__( 'Große Anhänge', 'hbaes-entra-graphmail' ) => __( 'Anhänge über 3 MB bis zusammen 150 MB gehen per Entwurf und Upload-Session.', 'hbaes-entra-graphmail' ),
			__( 'Mail-Protokoll', 'hbaes-entra-graphmail' ) => __( 'Jede gesendete oder gescheiterte Mail mit Empfänger, Betreff und Dauer, ohne Inhalt.', 'hbaes-entra-graphmail' ),
			__( 'Nicht zugestellte Mails', 'hbaes-entra-graphmail' ) => __( '30 Tage verschlüsselt gespeichert, ansehen, erneut senden oder verwerfen.', 'hbaes-entra-graphmail' ),
			__( 'Wiederholung und SMTP', 'hbaes-entra-graphmail' ) => __( 'Vorübergehende Fehler werden automatisch wiederholt, danach oder sofort folgt SMTP als Ausweichweg.', 'hbaes-entra-graphmail' ),
			__( 'Ablauf des Client-Secrets', 'hbaes-entra-graphmail' ) => __( 'Anzeige auf dem Tab Entra ID, Warnung im Backend und tägliche Erinnerung per E-Mail, bevor das Secret abläuft.', 'hbaes-entra-graphmail' ),
			__( 'Zusammen mit Sync for Microsoft Entra ID', 'hbaes-entra-graphmail' ) => __( 'Optional: Ist das Schwester-Plugin aktiv, werden ohne eigene Angaben dessen Zugangsdaten verwendet, und seine Zusammenfassung per E-Mail enthält auch die Mails.', 'hbaes-entra-graphmail' ),
		);
	}

	/**
	 * Gibt den Abschnitt aus.
	 *
	 * @return void
	 */
	public static function anzeigen(): void {
		$kopf = self::kopf();
		?>
		<div class="hbaes-entra-graphmail-karte hbaes-entra-graphmail-ueber" id="hbaes-entra-graphmail-ueber">
			<h2><?php esc_html_e( 'Über Graph Mail for Microsoft Entra ID', 'hbaes-entra-graphmail' ); ?></h2>
			<p>
				<?php esc_html_e( 'Graph Mail for Microsoft Entra ID verschickt alle Mails von WordPress über Microsoft Graph statt über den Server. Es läuft eigenständig oder zusammen mit Sync for Microsoft Entra ID.', 'hbaes-entra-graphmail' ); ?>
			</p>
			<table class="widefat striped hbaes-entra-graphmail-ueber-daten" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Version', 'hbaes-entra-graphmail' ); ?></th>
						<td><?php echo esc_html( $kopf['version'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Autor', 'hbaes-entra-graphmail' ); ?></th>
						<td>
							<?php echo esc_html( $kopf['autor'] ); ?>
							<?php if ( '' !== $kopf['autor_url'] ) : ?>
								· <a href="<?php echo esc_url( $kopf['autor_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) wp_parse_url( $kopf['autor_url'], PHP_URL_HOST ) ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Quellcode', 'hbaes-entra-graphmail' ); ?></th>
						<td><a href="<?php echo esc_url( self::GITHUB ); ?>" target="_blank" rel="noopener">github.com/hbaes/hbaes-entra-graphmail</a></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Voraussetzungen', 'hbaes-entra-graphmail' ); ?></th>
						<td>
							<?php
							/* translators: 1: WordPress-Version, 2: PHP-Version */
							echo esc_html( sprintf( __( 'WordPress ab %1$s, PHP ab %2$s', 'hbaes-entra-graphmail' ), $kopf['wp'], $kopf['php'] ) );
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Lizenz', 'hbaes-entra-graphmail' ); ?></th>
						<td><?php echo esc_html( $kopf['lizenz'] ); ?></td>
					</tr>
				</tbody>
			</table>
			<h3><?php esc_html_e( 'Funktionen', 'hbaes-entra-graphmail' ); ?></h3>
			<dl class="hbaes-entra-graphmail-ueber-funktionen">
				<?php foreach ( self::funktionen() as $titel => $text ) : ?>
					<div>
						<dt><?php echo esc_html( $titel ); ?></dt>
						<dd><?php echo esc_html( $text ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</div>
		<?php
	}
}
