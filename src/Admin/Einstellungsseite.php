<?php
/**
 * Einstellungsseite unter Einstellungen → Graph Mail for Microsoft Entra.
 *
 * @package HbaesEntraGraphmail
 */

namespace Hbaes\EntraGraphmail\Admin;

use Hbaes\EntraGraphmail\Einstellungen;
use Hbaes\EntraGraphmail\MailProtokoll;
use Hbaes\EntraGraphmail\Mailversand;
use Hbaes\EntraGraphmail\Postfaecher;
use Hbaes\EntraGraphmail\SecretAblauf;
use Hbaes\EntraGraphmail\SmtpVersand;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formulare (Settings API), Testmails (admin-post), Mail-Protokoll und nicht zugestellte Mails.
 */
final class Einstellungsseite {

	private const SEITE  = 'hbaes-entra-graphmail';
	private const GRUPPE = 'hbaes_entra_graphmail';

	/** Aktion „Testmail senden“. */
	private const AKTION_TESTMAIL = 'hbaes_entra_graphmail_testmail';

	/** Aktion „SMTP-Testmail senden“. */
	private const AKTION_SMTP_TESTMAIL = 'hbaes_entra_graphmail_smtp_testmail';

	/** Aktion „Jetzt prüfen“ (Ablauf des Client-Secrets). */
	private const AKTION_SECRET = 'hbaes_entra_graphmail_secret_pruefen';

	/** Aktion „Liste aktualisieren“ für die Auswahl des Absenderpostfachs. */
	private const AKTION_POSTFAECHER = 'hbaes_entra_graphmail_postfaecher';

	/**
	 * Tab „Nicht zugestellt“.
	 *
	 * @var NichtZugestellt
	 */
	private readonly NichtZugestellt $nichtzugestellt;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param Mailversand   $mailversand   Mailversand.
	 * @param MailProtokoll $mailprotokoll Mail-Protokoll.
	 * @param SmtpVersand   $smtp          SMTP als Ausweichweg.
	 * @param SecretAblauf  $secretablauf  Ablauf des Client-Secrets.
	 * @param Postfaecher   $postfaecher   Adressen des Mandanten für das Absenderpostfach.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Mailversand $mailversand,
		private readonly MailProtokoll $mailprotokoll,
		private readonly SmtpVersand $smtp,
		private readonly SecretAblauf $secretablauf,
		private readonly Postfaecher $postfaecher
	) {
		$this->nichtzugestellt = new NichtZugestellt( $mailversand, $mailprotokoll );
	}

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'admin_menu', array( $this, 'menue' ) );
		add_action( 'admin_init', array( $this, 'einstellungen_registrieren' ) );
		add_action( 'admin_post_' . self::AKTION_TESTMAIL, array( $this, 'testmail' ) );
		add_action( 'admin_post_' . self::AKTION_SMTP_TESTMAIL, array( $this, 'testmail' ) );
		add_action( 'admin_post_' . self::AKTION_SECRET, array( $this, 'secret_pruefen' ) );
		add_action( 'admin_post_' . self::AKTION_POSTFAECHER, array( $this, 'postfaecher_aktualisieren' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'skripte' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( HBAES_ENTRA_GRAPHMAIL_FILE ), array( $this, 'plugin_links' ) );
		$this->nichtzugestellt->registrieren();
	}

	/**
	 * Stylesheet (nur auf dieser Seite).
	 *
	 * @param string $seite Hook-Suffix der Seite.
	 * @return void
	 */
	public function skripte( string $seite ): void {
		if ( 'settings_page_' . self::SEITE === $seite ) {
			wp_enqueue_style( 'hbaes-entra-graphmail-admin', plugins_url( 'assets/admin.css', HBAES_ENTRA_GRAPHMAIL_FILE ), array(), HBAES_ENTRA_GRAPHMAIL_VERSION );
		}
	}

	/**
	 * Link „Einstellungen“ in der Plugin-Liste.
	 *
	 * @param string[] $links Vorhandene Links.
	 * @return string[]
	 */
	public function plugin_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'mail' ) ) . '">' . esc_html__( 'Einstellungen', 'hbaes-entra-graphmail' ) . '</a>' );
		return $links;
	}

	/**
	 * Handler für den Button „Testmail senden“ (admin-post.php).
	 *
	 * @return void
	 */
	public function testmail(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entra-graphmail' ), 403 );
		}
		$smtp = 'admin_post_' . self::AKTION_SMTP_TESTMAIL === current_action();
		check_admin_referer( $smtp ? self::AKTION_SMTP_TESTMAIL : self::AKTION_TESTMAIL );

		$an       = sanitize_email( wp_unslash( (string) ( $_POST['empfaenger'] ?? '' ) ) );
		$ergebnis = $smtp ? $this->mailversand->smtp_testmail( $an ) : $this->mailversand->testmail( $an );
		set_transient(
			'hbaes_entra_graphmail_testmail_' . get_current_user_id(),
			true === $ergebnis
				? array(
					'ok'   => true,
					'text' => $smtp
						? sprintf( /* translators: %s: E-Mail-Adresse */ __( 'SMTP-Testmail an %s gesendet.', 'hbaes-entra-graphmail' ), $an )
						: sprintf( /* translators: %s: E-Mail-Adresse */ __( 'Testmail an %s gesendet.', 'hbaes-entra-graphmail' ), $an ),
				)
				: array(
					'ok'   => false,
					'text' => $smtp
						? sprintf( /* translators: %s: Fehlermeldung */ __( 'SMTP-Testmail fehlgeschlagen: %s', 'hbaes-entra-graphmail' ), $ergebnis )
						: sprintf( /* translators: %s: Fehlermeldung */ __( 'Testmail fehlgeschlagen: %s', 'hbaes-entra-graphmail' ), $ergebnis ),
				),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::url( 'mail' ) );
		exit;
	}

	/**
	 * Handler für den Link „Jetzt prüfen“ beim Ablauf des Client-Secrets (admin-post.php).
	 *
	 * @return void
	 */
	public function secret_pruefen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entra-graphmail' ), 403 );
		}
		check_admin_referer( self::AKTION_SECRET );
		if ( $this->einstellungen->vollstaendig() ) {
			$this->secretablauf->aktualisieren();
		}
		wp_safe_redirect( self::url( 'verbindung' ) );
		exit;
	}

	/**
	 * Handler für den Link „Liste aktualisieren“ beim Absenderpostfach (admin-post.php).
	 *
	 * @return void
	 */
	public function postfaecher_aktualisieren(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entra-graphmail' ), 403 );
		}
		check_admin_referer( self::AKTION_POSTFAECHER );
		if ( $this->einstellungen->vollstaendig() ) {
			$this->postfaecher->aktualisieren();
		}
		wp_safe_redirect( self::url( 'mail' ) );
		exit;
	}
	/**
	 * Menüeintrag.
	 *
	 * @return void
	 */
	public function menue(): void {
		add_options_page(
			__( 'Graph Mail for Microsoft Entra', 'hbaes-entra-graphmail' ),
			__( 'Graph Mail for Microsoft Entra', 'hbaes-entra-graphmail' ),
			'manage_options',
			self::SEITE,
			array( $this, 'anzeigen' )
		);
	}

	/**
	 * Option bei der Settings API anmelden.
	 *
	 * @return void
	 */
	public function einstellungen_registrieren(): void {
		register_setting(
			self::GRUPPE,
			Einstellungen::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->einstellungen, 'bereinigen' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Gibt die Seite mit Statusübersicht und Tabs aus.
	 *
	 * @return void
	 */
	public function anzeigen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'verbindung'      => __( 'Entra ID', 'hbaes-entra-graphmail' ),
			'mail'            => __( 'E-Mail', 'hbaes-entra-graphmail' ),
			'protokoll'       => __( 'Mail-Protokoll', 'hbaes-entra-graphmail' ),
			'nichtzugestellt' => $this->nichtzugestellt->tab_titel(),
			'ueber'           => __( 'Über', 'hbaes-entra-graphmail' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige.
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = $this->einstellungen->vollstaendig() ? 'mail' : 'verbindung';
		}
		?>
		<div class="wrap hbaes-entra-graphmail-seite">
			<h1><?php esc_html_e( 'Graph Mail for Microsoft Entra', 'hbaes-entra-graphmail' ); ?></h1>
			<?php $this->status_anzeigen(); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $schluessel => $bezeichnung ) : ?>
					<a href="<?php echo esc_url( self::url( $schluessel ) ); ?>" class="nav-tab <?php echo $schluessel === $tab ? 'nav-tab-active' : ''; ?>"
						<?php echo $schluessel === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $bezeichnung ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			match ( $tab ) {
				'verbindung'      => $this->tab_verbindung(),
				'protokoll'       => $this->tab_mailprotokoll(),
				'nichtzugestellt' => $this->nichtzugestellt->tab(),
				'ueber'           => Ueber::anzeigen(),
				default           => $this->tab_mail(),
			};
		?>
		</div>
		<?php
	}

	/**
	 * Zeitpunkt im Datums- und Zeitformat der Site (Einstellungen → Allgemein), Zeitzone der Site.
	 *
	 * @param int $zeit Unix-Zeit.
	 * @return string
	 */
	public static function zeitpunkt( int $zeit ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $zeit );
	}

	/**
	 * Wie zeitpunkt(), für einen in UTC gespeicherten Wert (DATETIME aus den Protokolltabellen).
	 *
	 * @param string $utc Zeitpunkt „Y-m-d H:i:s“ in UTC.
	 * @return string Leer, wenn der Wert nicht lesbar ist.
	 */
	public static function zeitpunkt_utc( string $utc ): string {
		$zeit = strtotime( $utc . ' UTC' );
		return false === $zeit ? '' : self::zeitpunkt( $zeit );
	}

	/**
	 * URL der Seite mit Tab.
	 *
	 * @param string $tab Tab-Schlüssel.
	 * @return string
	 */
	public static function url( string $tab ): string {
		return add_query_arg(
			array(
				'page' => self::SEITE,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Beginn eines Einstellungsformulars für einen Tab (bereinigen() übernimmt nur dessen Felder).
	 *
	 * @param string $tab Tab-Schlüssel aus Einstellungen::TABS.
	 * @return void
	 */
	private function formular_beginn( string $tab ): void {
		echo '<form method="post" action="options.php">';
		settings_fields( self::GRUPPE );
		printf( '<input type="hidden" name="%s[_tab]" value="%s">', esc_attr( Einstellungen::OPTION ), esc_attr( $tab ) );
	}

	/**
	 * Tab „Entra ID“ (Schlüssel verbindung): eigene Zugangsdaten der App-Registrierung, sonst die von Sync for Microsoft
	 * Entra ID, Ablauf des Client-Secrets und Erinnerung.
	 *
	 * @return void
	 */
	private function tab_verbindung(): void {
		$werte    = $this->einstellungen->alle();
		$name     = Einstellungen::OPTION;
		$herkunft = $this->einstellungen->herkunft();
		?>
		<p>
			<?php esc_html_e( 'App-Registrierung in Entra ID, über die Mails gesendet werden. Sie braucht Mail.Send, für Anhänge über 3 MB zusätzlich Mail.ReadWrite, beide am besten per RBAC for Applications in Exchange Online nur für das Absenderpostfach. Optional Application.Read.All (Anwendungsberechtigung in Entra ID) für den Ablauf des Secrets.', 'hbaes-entra-graphmail' ); ?>
		</p>
		<?php if ( 'entrasync' === $herkunft ) : ?>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'Verwendet werden die Zugangsdaten von Sync for Microsoft Entra ID. Für eine eigene App-Registrierung nur für Mails hier eigene Zugangsdaten eintragen.', 'hbaes-entra-graphmail' ); ?></p></div>
		<?php elseif ( ! $this->einstellungen->vollstaendig() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Die Zugangsdaten sind unvollständig.', 'hbaes-entra-graphmail' ); ?></p></div>
		<?php endif; ?>
		<?php $this->formular_beginn( 'verbindung' ); ?>
			<div class="hbaes-entra-graphmail-karte">
			<h2><?php esc_html_e( 'Zugangsdaten (App-Registrierung)', 'hbaes-entra-graphmail' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-mandant"><?php esc_html_e( 'Mandanten-ID (Tenant)', 'hbaes-entra-graphmail' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-entra-graphmail-mandant" name="<?php echo esc_attr( $name ); ?>[mandant_id]" value="<?php echo esc_attr( $werte['mandant_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-client"><?php esc_html_e( 'Client-ID (Anwendungs-ID)', 'hbaes-entra-graphmail' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-entra-graphmail-client" name="<?php echo esc_attr( $name ); ?>[client_id]" value="<?php echo esc_attr( $werte['client_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-secret"><?php esc_html_e( 'Client-Secret', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<?php if ( Einstellungen::secret_aus_konstante() ) : ?>
							<p>
								<?php
								/* translators: %s: Name der Konstante */
								echo esc_html( sprintf( __( 'Wird aus %s in wp-config.php gelesen.', 'hbaes-entra-graphmail' ), Einstellungen::KONSTANTE_SECRET ) );
								?>
							</p>
						<?php else : ?>
							<input type="password" class="regular-text" id="hbaes-entra-graphmail-secret" name="<?php echo esc_attr( $name ); ?>[client_secret]" value="" autocomplete="new-password"
								placeholder="<?php echo '' !== $werte['client_secret'] ? esc_attr__( 'gespeichert, leer lassen zum Behalten', 'hbaes-entra-graphmail' ) : ''; ?>">
							<?php if ( '' !== $werte['client_secret'] ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[client_secret_loeschen]" value="1"> <?php esc_html_e( 'Secret löschen', 'hbaes-entra-graphmail' ); ?></label>
							<?php endif; ?>
							<p class="description">
								<?php
								/* translators: %s: Name der Konstante */
								echo esc_html( sprintf( __( 'Wird verschlüsselt gespeichert und nie angezeigt. Alternativ in wp-config.php: %s.', 'hbaes-entra-graphmail' ), Einstellungen::KONSTANTE_SECRET ) );
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-secret-ablauf"><?php esc_html_e( 'Secret läuft ab', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<?php $this->secret_ablauf_anzeigen(); ?>
						<input type="date" id="hbaes-entra-graphmail-secret-ablauf" name="<?php echo esc_attr( $name ); ?>[secret_ablauf]" value="<?php echo esc_attr( $werte['secret_ablauf'] ); ?>">
						<p class="description"><?php esc_html_e( 'Ablaufdatum von Hand (aus Entra ID unter „Zertifikate & Geheimnisse“). Wird nur verwendet, wenn das Datum nicht aus Entra ID kommt, z. B. ohne Application.Read.All.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-secret-erinnerung-an"><?php esc_html_e( 'Erinnerung per E-Mail', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung]" value="1" <?php checked( $werte['secret_erinnerung'] ); ?>>
							<?php esc_html_e( 'Vor dem Ablauf des Secrets täglich erinnern', 'hbaes-entra-graphmail' ); ?></label><br>
						<input type="text" class="large-text" id="hbaes-entra-graphmail-secret-erinnerung-an" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung_an]" value="<?php echo esc_attr( implode( ', ', (array) $werte['secret_erinnerung_an'] ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<?php if ( 'entrasync' === $herkunft ) : ?>
							<p class="description"><strong><?php esc_html_e( 'Die Zugangsdaten kommen von Sync for Microsoft Entra ID, deshalb warnt und erinnert jenes Plugin. Diese Einstellung gilt erst mit eigenen Zugangsdaten.', 'hbaes-entra-graphmail' ); ?></strong></p>
						<?php endif; ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: Tage (Erinnerung), 2: Tage (Administratoren) */
								esc_html__( 'Ab %1$d Tagen vor Ablauf kommt täglich eine Mail an diese Adressen (leer = Administrator-Adresse der Site, mehrere mit Komma trennen), ab %2$d Tagen zusätzlich an alle Administratoren, auch nach dem Ablauf, bis ein neues Secret eingetragen ist. Nach dem Ablauf kommt sie nur noch per SMTP an, wenn der Ausweichweg eingerichtet ist.', 'hbaes-entra-graphmail' ),
								(int) SecretAblauf::ERINNERUNG_TAGE,
								(int) SecretAblauf::ADMIN_TAGE
							);
							?>
						</p>
					</td>
				</tr>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Ablauf des Client-Secrets auf dem Tab „Entra ID“: verwendetes Secret mit Resttagen (farbig ab der Warnschwelle),
	 * weitere Secrets der App, Fehler und Link „Jetzt prüfen“.
	 *
	 * @return void
	 */
	private function secret_ablauf_anzeigen(): void {
		if ( ! $this->einstellungen->vollstaendig() ) {
			echo '<p>' . esc_html__( 'Erst nach vollständigen Zugangsdaten.', 'hbaes-entra-graphmail' ) . '</p>';
			return;
		}
		$stand     = $this->secretablauf->stand();
		$ablauf    = $this->secretablauf->ablauf( false );
		$format    = (string) get_option( 'date_format' );
		$verwendet = null !== $stand ? $this->secretablauf->verwendete( $stand['secrets'] ) : array();

		if ( null !== $ablauf ) {
			if ( $ablauf['tage'] < 0 ) {
				$farbe = '#d63638';
				/* translators: %s: Datum */
				$text = sprintf( __( 'Abgelaufen am %s', 'hbaes-entra-graphmail' ), wp_date( $format, $ablauf['ende'] ) );
			} else {
				$farbe = $ablauf['tage'] <= SecretAblauf::warntage() ? '#b32d2e' : '';
				/* translators: 1: Datum, 2: Anzahl Tage */
				$text = sprintf( _n( '%1$s (in %2$d Tag)', '%1$s (in %2$d Tagen)', $ablauf['tage'], 'hbaes-entra-graphmail' ), wp_date( $format, $ablauf['ende'] ), $ablauf['tage'] );
			}
			$quelle = 'graph' === $ablauf['quelle']
				/* translators: %s: Beschreibung des Secrets in Entra ID */
				? sprintf( __( 'aus Entra ID, Secret „%s“', 'hbaes-entra-graphmail' ), '' !== $ablauf['name'] ? $ablauf['name'] : '–' )
				: __( 'von Hand eingetragen', 'hbaes-entra-graphmail' );
			printf(
				'<p><strong%1$s>%2$s</strong> – %3$s</p>',
				'' !== $farbe ? ' style="color:' . esc_attr( $farbe ) . '"' : '',
				esc_html( $text ),
				esc_html( $quelle )
			);
		} else {
			echo '<p>' . esc_html__( 'Unbekannt.', 'hbaes-entra-graphmail' ) . '</p>';
		}

		if ( null !== $stand && '' !== $stand['fehler'] ) {
			echo '<p class="description" style="color:#b32d2e">' . esc_html( $stand['fehler'] ) . '</p>';
		} elseif ( null !== $stand && ! $verwendet ) {
			echo '<p class="description">' . esc_html__( 'Das verwendete Secret wurde in der App-Registrierung nicht gefunden (anderes Secret oder schon gelöscht).', 'hbaes-entra-graphmail' ) . '</p>';
		}

		$weitere = null !== $stand ? array_filter( $stand['secrets'], static fn( array $s ): bool => ! in_array( $s, $verwendet, true ) ) : array();
		if ( $weitere ) {
			echo '<details><summary>' . esc_html(
				/* translators: %d: Anzahl */
				sprintf( _n( '%d weiteres Secret der App', '%d weitere Secrets der App', count( $weitere ), 'hbaes-entra-graphmail' ), count( $weitere ) )
			) . '</summary><ul>';
			foreach ( $weitere as $secret ) {
				printf(
					'<li>%1$s: %2$s</li>',
					esc_html( '' !== $secret['name'] ? $secret['name'] : '–' ),
					esc_html(
						$secret['ende'] <= time()
							/* translators: %s: Datum */
							? sprintf( __( 'abgelaufen am %s', 'hbaes-entra-graphmail' ), wp_date( $format, (int) $secret['ende'] ) )
							/* translators: %s: Datum */
							: sprintf( __( 'läuft ab am %s', 'hbaes-entra-graphmail' ), wp_date( $format, (int) $secret['ende'] ) )
					)
				);
			}
			echo '</ul></details>';
		}

		if ( null !== $stand ) {
			printf(
				'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html(
					/* translators: %s: Datum und Uhrzeit */
					sprintf( __( 'Geprüft: %s.', 'hbaes-entra-graphmail' ), wp_date( $format . ' ' . get_option( 'time_format' ), (int) $stand['zeit'] ) )
				),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION_SECRET ), self::AKTION_SECRET ) ),
				esc_html__( 'Jetzt prüfen', 'hbaes-entra-graphmail' )
			);
		}
	}
	/**
	 * Auswahlliste der Adressen des Mandanten für das Absenderpostfach (datalist) samt Stand und Hinweis. Ohne
	 * Zugangsdaten oder ohne User.ReadBasic.All bleibt das Feld eine freie Eingabe.
	 *
	 * @return void
	 */
	private function postfaecher_anzeigen(): void {
		if ( ! $this->einstellungen->vollstaendig() ) {
			return;
		}
		$stand = $this->postfaecher->stand();
		if ( null === $stand ) {
			return;
		}
		echo '<datalist id="hbaes-entra-graphmail-postfaecher">';
		foreach ( $stand['adressen'] as $adresse ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $adresse['mail'] ), esc_html( $adresse['name'] ) );
		}
		echo '</datalist>';

		$link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION_POSTFAECHER ), self::AKTION_POSTFAECHER ) ),
			esc_html__( 'Liste aktualisieren', 'hbaes-entra-graphmail' )
		);
		if ( '' !== $stand['fehler'] ) {
			printf(
				'<p class="description">%1$s <span style="color:#b32d2e">%2$s</span> %3$s</p>',
				esc_html__( 'Keine Auswahlliste, die Adresse bitte von Hand eingeben. Für die Liste braucht die App die Anwendungsberechtigung User.ReadBasic.All (optional).', 'hbaes-entra-graphmail' ),
				esc_html( $stand['fehler'] ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Oben escaped.
			);
			return;
		}
		$text = sprintf(
			/* translators: 1: Anzahl Adressen, 2: Datum und Uhrzeit */
			_n( '%1$d Adresse aus Entra ID zur Auswahl (Stand: %2$s), Eingabe filtert die Liste. Jede andere Adresse ist ebenfalls möglich.', '%1$d Adressen aus Entra ID zur Auswahl (Stand: %2$s), Eingabe filtert die Liste. Jede andere Adresse ist ebenfalls möglich.', count( $stand['adressen'] ), 'hbaes-entra-graphmail' ),
			count( $stand['adressen'] ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $stand['zeit'] )
		);
		if ( empty( $stand['vollstaendig'] ) ) {
			/* translators: %d: Höchstzahl Adressen */
			$text .= ' ' . sprintf( __( 'Nur die ersten %d Adressen.', 'hbaes-entra-graphmail' ), Postfaecher::MAX_ADRESSEN );
		}
		printf(
			'<p class="description">%1$s %2$s</p>',
			esc_html( $text ),
			$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Oben escaped.
		);
	}

	/**
	 * Tab „E-Mail“: Versand über Microsoft Graph und Testmail.
	 *
	 * @return void
	 */
	private function tab_mail(): void {
		$werte = $this->einstellungen->alle();
		$name  = Einstellungen::OPTION;
		$schl  = 'hbaes_entra_graphmail_testmail_' . get_current_user_id();
		$notiz = get_transient( $schl );
		$aktiv = $this->mailversand->aktiv();
		$an    = wp_get_current_user()->user_email;
		if ( is_array( $notiz ) ) {
			delete_transient( $schl );
			printf( '<div class="notice %1$s inline"><p>%2$s</p></div>', $notiz['ok'] ? 'notice-success' : 'notice-error', esc_html( (string) $notiz['text'] ) );
		}
		?>
		<p>
			<?php esc_html_e( 'Alle E-Mails von WordPress (wp_mail) werden über Microsoft Graph aus einem Exchange-Online-Postfach gesendet statt über den Server. Benötigt die Anwendungsberechtigung Mail.Send mit Administratorzustimmung.', 'hbaes-entra-graphmail' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Mail.Send erlaubt der App, als jedes Postfach des Mandanten zu senden. Beschränke das in Exchange Online auf das Absenderpostfach (RBAC for Applications bzw. Application Access Policy).', 'hbaes-entra-graphmail' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Anhänge über 3 MB (bis 150 MB) gehen als Entwurf mit Upload-Session raus. Dafür braucht die App zusätzlich Mail.ReadWrite, wie Mail.Send per RBAC for Applications nur für dieses Postfach und nicht in Entra ID. Diese Mails liegen immer in „Gesendete Elemente“.', 'hbaes-entra-graphmail' ); ?>
		</p>
		<?php $this->formular_beginn( 'mail' ); ?>
			<div class="hbaes-entra-graphmail-karte">
			<h2><?php esc_html_e( 'Versand über Microsoft Graph', 'hbaes-entra-graphmail' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Versand über Graph', 'hbaes-entra-graphmail' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_aktiv]" value="1" <?php checked( $werte['mail_aktiv'] ); ?>>
							<?php esc_html_e( 'E-Mails über Microsoft Graph senden', 'hbaes-entra-graphmail' ); ?></label>
						<p class="description"><?php esc_html_e( 'Scheitert der Versand, gibt es keinen Rückfall auf den Server. Jede Mail steht im Mail-Protokoll.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-mail-absender"><?php esc_html_e( 'Absenderpostfach', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-entra-graphmail-mail-absender" name="<?php echo esc_attr( $name ); ?>[mail_absender]" value="<?php echo esc_attr( $werte['mail_absender'] ); ?>" placeholder="noreply@firma.de" list="hbaes-entra-graphmail-postfaecher" autocomplete="off">
						<?php $this->postfaecher_anzeigen(); ?>
						<p class="description"><?php esc_html_e( 'Postfach oder freigegebenes Postfach in Exchange Online. Absender ist immer diese Adresse, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur Antwortadresse.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Gesendete Elemente', 'hbaes-entra-graphmail' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_gesendete_speichern]" value="1" <?php checked( $werte['mail_gesendete_speichern'] ); ?>>
							<?php esc_html_e( 'Gesendete E-Mails im Ordner „Gesendete Elemente“ des Postfachs ablegen', 'hbaes-entra-graphmail' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-mail-immer-cc"><?php esc_html_e( 'Immer CC', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-entra-graphmail-mail-immer-cc" name="<?php echo esc_attr( $name ); ?>[mail_immer_cc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_cc'] ) ); ?>" placeholder="archiv@firma.de">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-mail-immer-bcc"><?php esc_html_e( 'Immer BCC', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-entra-graphmail-mail-immer-bcc" name="<?php echo esc_attr( $name ); ?>[mail_immer_bcc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_bcc'] ) ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: %d: Höchstzahl Adressen */
								esc_html__( 'Diese Adressen bekommen jede Mail über Graph zusätzlich als Kopie bzw. Blindkopie, auch die Testmail. Mehrere Adressen mit Komma trennen, höchstens %d je Feld. Ist eine Adresse schon Empfänger der Mail, wird sie nicht doppelt eingetragen.', 'hbaes-entra-graphmail' ),
								(int) Einstellungen::MAX_IMMER_ADRESSEN
							);
							?>
						</p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-entra-graphmail-karte">
			<h2><?php esc_html_e( 'Wiederholung und Ausweichweg', 'hbaes-entra-graphmail' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Automatisch wiederholen', 'hbaes-entra-graphmail' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen]" value="1" <?php checked( ! empty( $werte['mail_wiederholen'] ) ); ?>>
							<?php esc_html_e( 'Bei vorübergehenden Fehlern von Graph (Drosselung, Serverfehler, Verbindung) erneut senden', 'hbaes-entra-graphmail' ); ?>
						</label>
						<p>
							<label for="hbaes-entra-graphmail-wiederholungen"><?php esc_html_e( 'Bis zu', 'hbaes-entra-graphmail' ); ?></label>
							<input type="number" class="small-text" id="hbaes-entra-graphmail-wiederholungen" name="<?php echo esc_attr( $name ); ?>[mail_wiederholungen]" min="1" max="<?php echo esc_attr( (string) Einstellungen::MAX_WIEDERHOLUNGEN ); ?>" value="<?php echo esc_attr( (string) $werte['mail_wiederholungen'] ); ?>">
							<label for="hbaes-entra-graphmail-wiederholen-minuten"><?php esc_html_e( 'Versuche im Abstand von', 'hbaes-entra-graphmail' ); ?></label>
							<input type="number" class="small-text" id="hbaes-entra-graphmail-wiederholen-minuten" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen_minuten]" min="1" max="60" value="<?php echo esc_attr( (string) $werte['mail_wiederholen_minuten'] ); ?>">
							<?php esc_html_e( 'Minuten', 'hbaes-entra-graphmail' ); ?>
						</p>
						<p class="description"><?php esc_html_e( 'Dauerhafte Fehler (z. B. fehlende Berechtigung, ungültige Adresse) werden nicht wiederholt. wp_mail() meldet die Mail trotzdem als gescheitert, sie steht bis zur Zustellung im Tab „Nicht zugestellt“.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'SMTP als Ausweichweg', 'hbaes-entra-graphmail' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_aktiv]" value="1" <?php checked( ! empty( $werte['smtp_aktiv'] ) ); ?>>
							<?php esc_html_e( 'Mails per SMTP senden, wenn Graph sie auch nach allen Wiederholungen nicht zustellen kann', 'hbaes-entra-graphmail' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Bei dauerhaften Fehlern (z. B. abgelaufenes Client-Secret) sofort, sonst nach dem letzten Versuch.', 'hbaes-entra-graphmail' ); ?></p>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_sofort]" value="1" <?php checked( ! empty( $werte['smtp_sofort'] ) ); ?>>
								<?php esc_html_e( 'SMTP auch bei vorübergehenden Fehlern sofort verwenden', 'hbaes-entra-graphmail' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Die Mail kommt dann ohne Wartezeit an und wp_mail() meldet Erfolg (z. B. beim Passwort-Reset). Scheitert auch SMTP, folgen die automatischen Wiederholungen über Graph.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-smtp-host"><?php esc_html_e( 'SMTP-Server', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-entra-graphmail-smtp-host" name="<?php echo esc_attr( $name ); ?>[smtp_host]" value="<?php echo esc_attr( (string) $werte['smtp_host'] ); ?>" placeholder="smtp.example.com">
						<label for="hbaes-entra-graphmail-smtp-port"><?php esc_html_e( 'Port', 'hbaes-entra-graphmail' ); ?></label>
						<input type="number" class="small-text" id="hbaes-entra-graphmail-smtp-port" name="<?php echo esc_attr( $name ); ?>[smtp_port]" min="1" max="65535" value="<?php echo esc_attr( (string) $werte['smtp_port'] ); ?>">
						<label for="hbaes-entra-graphmail-smtp-verschluesselung"><?php esc_html_e( 'Verschlüsselung', 'hbaes-entra-graphmail' ); ?></label>
						<select id="hbaes-entra-graphmail-smtp-verschluesselung" name="<?php echo esc_attr( $name ); ?>[smtp_verschluesselung]">
							<?php
							foreach ( array(
								'tls'   => __( 'STARTTLS (587)', 'hbaes-entra-graphmail' ),
								'ssl'   => __( 'SSL/TLS (465)', 'hbaes-entra-graphmail' ),
								'keine' => __( 'Keine', 'hbaes-entra-graphmail' ),
							) as $wert => $text ) {
								printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $wert ), selected( $werte['smtp_verschluesselung'], $wert, false ), esc_html( $text ) );
							}
							?>
						</select>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_alle_zertifikate]" value="1" <?php checked( $werte['smtp_alle_zertifikate'] ); ?>>
								<?php esc_html_e( 'Alle Zertifikate akzeptieren', 'hbaes-entra-graphmail' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Nur wenn das Zertifikat des Servers selbstsigniert ist oder nicht zum eingetragenen Namen passt. Die Verbindung bleibt verschlüsselt, der Server wird aber nicht mehr geprüft. Besser: den Namen aus dem Zertifikat als Server eintragen.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-smtp-benutzer"><?php esc_html_e( 'SMTP-Anmeldung', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-entra-graphmail-smtp-benutzer" name="<?php echo esc_attr( $name ); ?>[smtp_benutzer]" value="<?php echo esc_attr( (string) $werte['smtp_benutzer'] ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Benutzername (leer = ohne Anmeldung)', 'hbaes-entra-graphmail' ); ?>">
						<?php if ( SmtpVersand::passwort_aus_konstante() ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Das Passwort kommt aus %s in wp-config.php.', 'hbaes-entra-graphmail' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php else : ?>
							<p>
								<label for="hbaes-entra-graphmail-smtp-passwort" class="screen-reader-text"><?php esc_html_e( 'SMTP-Passwort', 'hbaes-entra-graphmail' ); ?></label>
								<input type="password" class="regular-text" id="hbaes-entra-graphmail-smtp-passwort" name="<?php echo esc_attr( $name ); ?>[smtp_passwort]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== (string) $werte['smtp_passwort'] ? __( 'gespeichert, leer lassen zum Behalten', 'hbaes-entra-graphmail' ) : __( 'Passwort', 'hbaes-entra-graphmail' ) ); ?>">
								<?php if ( '' !== (string) $werte['smtp_passwort'] ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_passwort_loeschen]" value="1"> <?php esc_html_e( 'Passwort löschen', 'hbaes-entra-graphmail' ); ?></label>
								<?php endif; ?>
							</p>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Wird verschlüsselt gespeichert und nie angezeigt. Alternativ in wp-config.php: %s.', 'hbaes-entra-graphmail' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entra-graphmail-smtp-absender"><?php esc_html_e( 'SMTP-Absender', 'hbaes-entra-graphmail' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-entra-graphmail-smtp-absender" name="<?php echo esc_attr( $name ); ?>[smtp_absender]" value="<?php echo esc_attr( (string) $werte['smtp_absender'] ); ?>" placeholder="<?php echo esc_attr( (string) $werte['mail_absender'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leer = Absenderpostfach von Graph. Der SMTP-Server muss diese Adresse als Absender erlauben.', 'hbaes-entra-graphmail' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<?php submit_button(); ?>
		</form>

		<div class="hbaes-entra-graphmail-karte">
		<h2><?php esc_html_e( 'Testmail', 'hbaes-entra-graphmail' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_TESTMAIL ); ?>
			<label for="hbaes-entra-graphmail-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-entra-graphmail' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-entra-graphmail-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $aktiv ); ?>><?php esc_html_e( 'Testmail senden', 'hbaes-entra-graphmail' ); ?></button>
			<?php if ( ! $aktiv ) : ?>
				<p class="description"><?php esc_html_e( 'Erst den Versand einschalten, ein Absenderpostfach eintragen und speichern.', 'hbaes-entra-graphmail' ); ?></p>
			<?php endif; ?>
		</form>
		<?php $smtp_aktiv = $this->smtp->aktiv(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_SMTP_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_SMTP_TESTMAIL ); ?>
			<label for="hbaes-entra-graphmail-smtp-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-entra-graphmail' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-entra-graphmail-smtp-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $smtp_aktiv ); ?>><?php esc_html_e( 'SMTP-Testmail senden', 'hbaes-entra-graphmail' ); ?></button>
			<p class="description">
				<?php
				$smtp_aktiv
					? esc_html_e( 'Sendet direkt über den SMTP-Ausweichweg, ohne Graph. Zum Prüfen von Server, Anmeldung und Absender.', 'hbaes-entra-graphmail' )
					: esc_html_e( 'Erst SMTP als Ausweichweg einschalten, Server und Absender eintragen und speichern.', 'hbaes-entra-graphmail' );
				?>
			</p>
		</form>
		</div>
		<?php
	}

	/**
	 * Tab „Mail-Protokoll“: die letzten 50 Mails (Empfänger, Betreff, Anhänge, Verfahren, Fehler, kein Inhalt).
	 *
	 * @return void
	 */
	private function tab_mailprotokoll(): void {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: Anzahl Monate */
				__( 'Jede über Microsoft Graph gesendete oder gescheiterte Mail, ohne Inhalt (nur nicht zugestellte Mails bleiben 30 Tage verschlüsselt gespeichert, Tab „Nicht zugestellt“). Einträge werden nach %d Monaten automatisch gelöscht.', 'hbaes-entra-graphmail' ),
				MailProtokoll::AUFBEWAHRUNG_MONATE
			)
		) . '</p>';
		$zeilen = $this->mailprotokoll->letzte( 50 );
		if ( ! $zeilen ) {
			echo '<p>' . esc_html__( 'Noch keine Einträge.', 'hbaes-entra-graphmail' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Empfänger', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Betreff', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Anhänge', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Verfahren', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Dauer', 'hbaes-entra-graphmail' ); ?></th>
					<th><?php esc_html_e( 'Meldung', 'hbaes-entra-graphmail' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td class="hbaes-entra-graphmail-zeit"><?php echo esc_html( self::zeitpunkt_utc( (string) $zeile->zeitpunkt ) ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( 'test' === $zeile->ausloeser ? ' ' . __( '(Testmail)', 'hbaes-entra-graphmail' ) : '' ) . ( Mailversand::AUSLOESER_ERNEUT === $zeile->ausloeser ? ' ' . __( '(erneut gesendet)', 'hbaes-entra-graphmail' ) : '' ) ); ?>
							<?php if ( ! empty( $zeile->gespeichert ) ) : ?>
								<br><a href="<?php echo esc_url( self::url( 'nichtzugestellt' ) ); ?>"><?php esc_html_e( 'Ansehen / erneut senden', 'hbaes-entra-graphmail' ); ?></a>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $zeile->empfaenger ); ?></td>
						<td><?php echo esc_html( (string) $zeile->betreff ); ?></td>
						<td><?php echo (int) $zeile->anhaenge ? esc_html( (int) $zeile->anhaenge . ' (' . size_format( (int) $zeile->groesse ) . ')' ) : '0'; ?></td>
						<td><?php echo esc_html( (string) $zeile->verfahren ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $zeile->dauer_ms ) . ' ms' ); ?></td>
						<td><?php echo nl2br( esc_html( (string) $zeile->meldung ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Kacheln für die Statusübersicht: Verbindung, Versand, SMTP-Ausweichweg, nicht zugestellte Mails. Liest nur
	 * gespeicherte Stände (keine Anfrage an Graph).
	 *
	 * @return array<int, array{titel: string, wert: string, zusatz: string, stufe: string, tab: string}>
	 */
	public function status_kacheln(): array {
		$werte  = $this->einstellungen->alle();
		$voll   = $this->einstellungen->vollstaendig();
		$aktiv  = $this->mailversand->aktiv();
		$smtp   = $this->smtp->aktiv();
		$offen  = $this->mailprotokoll->anzahl_nicht_zugestellt();
		$secret = $voll ? $this->secretablauf->ablauf( false ) : null;
		$zusatz = array();
		if ( 'entrasync' === $this->einstellungen->herkunft() ) {
			$zusatz[] = __( 'von Sync for Microsoft Entra ID', 'hbaes-entra-graphmail' );
		}
		if ( null !== $secret ) {
			$zusatz[] = $secret['tage'] < 0
				? __( 'Client-Secret abgelaufen', 'hbaes-entra-graphmail' )
				/* translators: %d: Anzahl Tage */
				: sprintf( _n( 'Client-Secret noch %d Tag', 'Client-Secret noch %d Tage', $secret['tage'], 'hbaes-entra-graphmail' ), $secret['tage'] );
		}
		$kacheln = array(
			array(
				'titel'  => __( 'Verbindung', 'hbaes-entra-graphmail' ),
				'wert'   => $voll ? __( 'Eingerichtet', 'hbaes-entra-graphmail' ) : __( 'Zugangsdaten fehlen', 'hbaes-entra-graphmail' ),
				'zusatz' => implode( ' · ', $zusatz ),
				'stufe'  => ! $voll || ( null !== $secret && $secret['tage'] < 0 ) ? 'fehler' : ( null !== $secret && $secret['tage'] <= SecretAblauf::warntage() ? 'warnung' : 'ok' ),
				'tab'    => 'verbindung',
			),
			array(
				'titel'  => __( 'Versand', 'hbaes-entra-graphmail' ),
				'wert'   => $aktiv ? __( 'Über Microsoft Graph', 'hbaes-entra-graphmail' ) : __( 'Server (WordPress)', 'hbaes-entra-graphmail' ),
				'zusatz' => $aktiv ? (string) $werte['mail_absender'] : '',
				'stufe'  => $aktiv ? 'ok' : ( $werte['mail_aktiv'] ? 'warnung' : 'neutral' ),
				'tab'    => 'mail',
			),
			array(
				'titel'  => __( 'SMTP-Ausweichweg', 'hbaes-entra-graphmail' ),
				'wert'   => $smtp ? __( 'Eingeschaltet', 'hbaes-entra-graphmail' ) : __( 'Aus', 'hbaes-entra-graphmail' ),
				'zusatz' => $werte['mail_wiederholen'] ? __( 'Wiederholung an', 'hbaes-entra-graphmail' ) : __( 'Wiederholung aus', 'hbaes-entra-graphmail' ),
				'stufe'  => $smtp ? 'ok' : 'neutral',
				'tab'    => 'mail',
			),
		);

		$wert = __( 'Keine', 'hbaes-entra-graphmail' );
		if ( $offen > 0 ) {
			/* translators: %d: Anzahl Mails */
			$wert = sprintf( _n( '%d Mail', '%d Mails', $offen, 'hbaes-entra-graphmail' ), $offen );
		}
		$kacheln[] = array(
			'titel'  => __( 'Nicht zugestellt', 'hbaes-entra-graphmail' ),
			'wert'   => $wert,
			'zusatz' => $offen > 0 ? __( 'Ansehen und erneut senden', 'hbaes-entra-graphmail' ) : '',
			'stufe'  => 0 === $offen ? 'ok' : 'warnung',
			'tab'    => 'nichtzugestellt',
		);
		return $kacheln;
	}

	/**
	 * Statusübersicht über den Tabs.
	 *
	 * @return void
	 */
	private function status_anzeigen(): void {
		$stufen = array(
			'ok'      => __( 'In Ordnung', 'hbaes-entra-graphmail' ),
			'warnung' => __( 'Achtung', 'hbaes-entra-graphmail' ),
			'fehler'  => __( 'Problem', 'hbaes-entra-graphmail' ),
			'neutral' => __( 'Hinweis', 'hbaes-entra-graphmail' ),
		);
		echo '<ul class="hbaes-entra-graphmail-status" aria-label="' . esc_attr__( 'Status', 'hbaes-entra-graphmail' ) . '">';
		foreach ( $this->status_kacheln() as $kachel ) {
			printf(
				'<li class="hbaes-entra-graphmail-status-%1$s"><a href="%2$s"><span class="hbaes-entra-graphmail-status-titel">%3$s</span><span class="screen-reader-text">%4$s: </span><strong>%5$s</strong><span class="hbaes-entra-graphmail-status-zusatz">%6$s</span></a></li>',
				esc_attr( $kachel['stufe'] ),
				esc_url( self::url( $kachel['tab'] ) ),
				esc_html( $kachel['titel'] ),
				esc_html( $stufen[ $kachel['stufe'] ] ?? '' ),
				esc_html( $kachel['wert'] ),
				esc_html( $kachel['zusatz'] )
			);
		}
		echo '</ul>';
	}
}
